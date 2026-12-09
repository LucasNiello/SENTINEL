<?php

namespace App\Http\Controllers;

use App\Services\AiAgentService;
use App\Services\AuditoriaService;
use App\Services\ConfirmacoesPendentes;
use App\Services\ConsultasExportaveis;
use App\Services\ConversaAgente;
use App\Support\Front;
use App\Services\PlanilhaCsv;
use App\Services\ReautenticacaoAdmin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;

class AgenteController extends Controller
{
    /** Chaves que nunca valem como valor de formulário: senha, PIN e CRMV só vão nos campos próprios do Confirmar. */
    private const CHAVES_SECRETAS = ['email_admin', 'senha_admin', 'senha', 'password', 'pin', 'crmv'];

    public function __construct(
        private AiAgentService $aiAgentService,
        private ConversaAgente $conversa,
        private ConfirmacoesPendentes $pendentes,
        private ReautenticacaoAdmin $reautenticacao,
        private ConsultasExportaveis $exportaveis,
    ) {
    }

    public function index(Request $request)
    {
        if (app(\App\Services\ContextoUsuario::class)->ehAdminDaClinica()) {
            // 03/12: o Administrador não usa o agente; a tela inicial dele avisa que o módulo está em desenvolvimento.
            if (! Front::react()) {
                return redirect('/supervisao');
            }
            // 08/12 (Lucas): a Administração vê o dinheiro (só leitura aqui) e a equipe.
            $painel = app(\App\Services\PainelGerencial::class);
            $tenant = app(\App\Services\ContextoUsuario::class)->tenantId();

            return \Inertia\Inertia::render('InicioAdministrador', [
                'financeiro' => $painel->financeiro($tenant, is_string(request()->query('mes')) ? request()->query('mes') : null),
                'equipe' => $painel->equipe($tenant),
            ]);
        }

        return Front::tela('agente', 'Agente', Front::react()
            ? $this->propsDoAgente($request)
            : []);
    }

    /**
     * O histórico da conversa e as propostas abertas DESTA conversa. A proposta não expira por tempo e sobrevive ao F5; termina
     * junto com a conversa (07/12). "propostas" traz só as que o histórico já não mostra (conversa longa); cards de outras telas
     * e de conversas antigas não aparecem.
     *
     * @return array{historico: list<array<string, mixed>>, propostas: list<array<string, mixed>>}
     */
    private function propsDoAgente(Request $request): array
    {
        $historico = $this->historicoParaTela($this->conversa->lerParaTela($request->session()), $request->session());
        $naTela = array_filter(array_map(fn ($m) => is_array($m['proposta'] ?? null) ? ($m['proposta']['proposta'] ?? null) : null, $historico));
        $propostas = [];
        $conversa = $this->conversa->idAtual($request->session());
        foreach ($conversa === null ? [] : $this->pendentes->abertas() as $aberta) {
            if (($aberta['conversa'] ?? null) !== $conversa || in_array($aberta['proposta_id'], $naTela, true)) {
                continue;
            }
            try {
                $propostas[] = $this->cartaoDaProposta($aberta);
            } catch (\Illuminate\Auth\AuthenticationException $e) {
                throw $e;
            } catch (\Throwable) {
                // tool que o papel de hoje já não enxerga, ou registro que sumiu: o card não volta (a linha segue no banco).
            }
        }

        return ['historico' => $historico, 'propostas' => $propostas];
    }

    /**
     * O card de uma proposta aberta, como o /agente/comando o devolveu (argumentos mascarados, formulário refeito com o estado de agora).
     * "criado_em" é o instante da proposta (a tela mostra "criado há X").
     *
     * @param  array<string, mixed>  $aberta  rascunho + proposta_id
     * @return array<string, mixed>
     */
    private function cartaoDaProposta(array $aberta): array
    {
        $tool = $aberta['tool'];
        $argumentos = $aberta['argumentos'];

        return [
            'tipo' => 'confirmacao_pendente',
            'tool' => $tool,
            'proposta' => $aberta['proposta_id'],
            'risco' => $this->aiAgentService->risco($tool),
            'segurar' => $this->aiAgentService->exigeSegurar($tool, $argumentos),
            'segurar_quando' => $this->aiAgentService->condicaoSegurar($tool),
            'passo_unico' => $this->aiAgentService->confirmaEmUmPasso($tool),
            'argumentos' => AuditoriaService::mascararParaTela($argumentos),
            'formulario' => $this->aiAgentService->formulario($tool, $argumentos, [], ConfirmacoesPendentes::loteIds($aberta)),
            'prazo_s' => null,
            'criado_em' => \Illuminate\Support\Carbon::createFromTimestamp((int) ($aberta['criado_em'] ?? 0))->toIso8601String(),
        ];
    }

    /** Guarda, na proposta, a fotografia do estado de que ela depende (preço, estoque, cobrança); o Confirmar a compara. */
    private function guardarFotografia(string $proposta, string $tool, array $argumentos): void
    {
        try {
            $this->pendentes->guardarReferencia($proposta, $this->aiAgentService->fotografiaDoEstado($tool, $argumentos));
        } catch (\Illuminate\Auth\AuthenticationException $e) {
            throw $e;
        } catch (\Throwable) {
            // sem fotografia a proposta só perde a conferência extra; o service continua conferindo sob a trava
        }
    }

    /**
     * 29/11 (substitui o prazo de 5 min): no Confirmar, o estado de que a proposta depende (preço, estoque, cobrança, o que resta
     * estornar) tem de ser o da proposta. Mudou: 422 AI_STATE_CHANGED, nada gravado, a proposta SEGUE ABERTA com o card refeito
     * (e a fotografia nova), para o humano revisar de novo. Roda antes do PIN: estado velho não gasta tentativa de PIN.
     */
    private function estadoMudou(Request $request, string $proposta, array $rascunho, ?string $revisaoDoToken): ?JsonResponse
    {
        $esperada = $rascunho['referencia'] ?? null;
        if (! is_string($esperada) || $esperada === '') {
            return null;
        }
        $tool = $rascunho['tool'];
        $atual = $this->aiAgentService->fotografiaDoEstado($tool, $rascunho['argumentos']);
        if ($atual === null || hash_equals($esperada, $atual)) {
            $revisao = $rascunho['argumentos']['revisao_financeira'] ?? null;
            if ($revisao === null || $revisao === $request->input('revisao_financeira') || $revisao === $revisaoDoToken || $revisao === $request->input('plano_ref')) {
                return null;
            }

            return response()->json(['tipo' => 'erro', 'codigo' => 'AI_STATE_CHANGED', 'proposta_aberta' => true,
                'mensagem' => 'Revise os valores atualizados e confirme novamente.',
                'formulario' => $this->aiAgentService->formulario($tool, $rascunho['argumentos'])], 422);
        }

        // O card reabre com o estado de hoje: a versão que a proposta carregava (receber) é trocada; a da edição vem do editor refeito.
        $argumentos = $rascunho['argumentos'];
        unset($argumentos['versao']);
        $mensagem = 'Algo mudou desde que esta proposta foi criada (preço, estoque ou o estado da cobrança ou da venda). Confira o card de novo e confirme. Nada foi gravado.';
        try {
            if ($tool === 'receber_cobranca') {
                $argumentos = $this->aiAgentService->prepararRecebimento($argumentos, app(\App\Services\ContextoUsuario::class)->tenantId());
            } else {
                $argumentos = $this->aiAgentService->prepararPlanoEstorno($tool, $argumentos);
            }
            if (in_array($tool, ['receber_cobranca', 'estornar_cobranca', 'estornar_venda'], true)) {
                $argumentos['revisao_financeira'] = (string) \Illuminate\Support\Str::uuid();
            }
            $formulario = $this->aiAgentService->formulario($tool, $argumentos, [], ConfirmacoesPendentes::loteIds($rascunho));
            $this->pendentes->atualizarRascunho($request->session(), $proposta, $rascunho, $argumentos);
            $this->pendentes->guardarReferencia($proposta, $atual);
        } catch (\App\Exceptions\RegraDeNegocioException $e) {
            // O alvo já não aceita esta ação (ex.: a cobrança foi paga ou cancelada): a frase de negócio, sem card refeito; a proposta segue aberta para Cancelar.
            $mensagem = $e->getMessage().' Nada foi gravado. Cancele esta proposta.';
            $formulario = null;
        } catch (\Illuminate\Auth\AuthenticationException $e) {
            throw $e;
        } catch (\Throwable) {
            // Sem permissão ou registro fora do setor (ModelNotFound): nunca refaz o card para quem já não pode; mesma frase, sem detalhe.
            $mensagem = 'Esta proposta não pode mais ser confirmada. Nada foi gravado. Cancele esta proposta.';
            $formulario = null;
        }
        $this->aiAgentService->auditarDesfecho($tool, ConfirmacoesPendentes::propostos($rascunho), AuditoriaService::REVISAO_COM_ERRO, $mensagem,
            ConfirmacoesPendentes::origem($rascunho), entidadeId: ConfirmacoesPendentes::entidadeId($rascunho), tempoIaMs: ConfirmacoesPendentes::tempoIa($rascunho));

        return response()->json(['tipo' => 'erro', 'categoria' => 'validation_error', 'codigo' => 'AI_STATE_CHANGED', 'http_status' => 422,
            'mensagem' => $mensagem, 'proposta' => $proposta, 'proposta_aberta' => true, 'risco' => $this->aiAgentService->risco($tool),
            'segurar' => $this->aiAgentService->exigeSegurar($tool, $argumentos), 'segurar_quando' => $this->aiAgentService->condicaoSegurar($tool),
            ...($formulario === null ? [] : ['formulario' => $formulario])], 422);
    }

    /**
     * O histórico como a tela precisa ao recarregar (26/11, UX): texto como antes; card e tabela viram uma "tira" (título, desfecho,
     * hora; nunca dados), para o que esteve na tela não sumir como se tivesse dado erro. Só campos explícitos saem daqui: o resumo da
     * proposta e o id dela ficam no servidor. "Confirmei a proposta no card." é uma fala sintética do servidor: não aparece.
     *
     * @param  list<array<string, mixed>>  $mensagens
     * @return list<array<string, mixed>>
     */
    private function historicoParaTela(array $mensagens, \Illuminate\Contracts\Session\Session $sessao): array
    {
        $saida = [];
        foreach ($mensagens as $m) {
            if ((($m['role'] ?? null) === 'user' && ($m['content'] ?? null) === 'Confirmei a proposta no card.') || ($m['oculta'] ?? false)) {
                continue;
            }
            // 26/11: o que a tela mostrou (tabela já mascarada, card) volta como estava, dentro do prazo da conversa. O card só volta
            // com botões se a proposta ainda existe na sessão e não teve desfecho; senão fica a tira.
            $tela = $m['tela'] ?? null;
            if (is_array($tela) && is_array($tela['dados'] ?? null)) {
                if (($tela['tipo'] ?? null) === 'consulta') {
                    // O resultado de uma escrita (ex.: "Agendamento remarcado.") leva a tabela do registro: o texto vem antes dela.
                    if (! isset($m['tabela']) && is_string($m['content'] ?? null) && $m['content'] !== '') {
                        $saida[] = ['role' => 'assistant', 'content' => $m['content']];
                    }
                    $saida[] = ['role' => 'assistant', 'consulta' => $tela['dados']];

                    continue;
                }
                if (($tela['tipo'] ?? null) === 'proposta' && is_string($m['proposta'] ?? null) && ! isset($m['desfecho'])
                    && $this->pendentes->rascunho($sessao, $m['proposta']) !== null) {
                    $saida[] = ['role' => 'assistant', 'proposta' => $tela['dados']];

                    continue;
                }
            }
            $conteudo = is_string($m['content'] ?? null) ? $m['content'] : '';
            // Mensagens gravadas antes de 26/11 não têm os campos novos: reconhece pelo texto fixo que o servidor escrevia.
            if (! isset($m['titulo']) && ! isset($m['tabela']) && ($m['role'] ?? null) === 'assistant') {
                if (preg_match('/^Mostrei ao usuário uma tabela com (\d+) linhas? \(/u', $conteudo, $t) === 1) {
                    $saida[] = ['role' => 'assistant', 'tira' => ['tipo' => 'consulta', 'linhas' => (int) $t[1]]];

                    continue;
                }
                if (preg_match('/^\[Proposta: (.+?)(?: \(.*\))? — (.*)\]$/su', $conteudo, $p) === 1) {
                    $fim = mb_strtolower($p[2]);
                    $desfecho = match (true) {
                        str_starts_with($fim, 'confirmada') => 'confirmada',
                        str_starts_with($fim, 'cancelada') => 'cancelada',
                        str_starts_with($fim, 'substituída') => 'substituida',
                        str_starts_with($fim, 'expirou') => 'expirada',
                        str_starts_with($fim, 'não foi executada') => 'falhou',
                        default => 'pendente',
                    };
                    $saida[] = ['role' => 'assistant', 'tira' => ['tipo' => 'proposta', 'titulo' => mb_substr($p[1], 0, 120), 'desfecho' => $desfecho, 'hora' => null]];

                    continue;
                }
            }
            if (isset($m['titulo']) && is_string($m['titulo'])) {
                $saida[] = ['role' => 'assistant', 'tira' => ['tipo' => 'proposta', 'titulo' => $m['titulo'],
                    'desfecho' => is_string($m['desfecho'] ?? null) ? $m['desfecho'] : 'pendente', 'hora' => is_string($m['hora'] ?? null) ? $m['hora'] : null]];
            } elseif (isset($m['tabela']) && is_int($m['tabela'])) {
                $saida[] = ['role' => 'assistant', 'tira' => ['tipo' => 'consulta', 'linhas' => $m['tabela']]];
            } else {
                $saida[] = ['role' => $m['role'] ?? null, 'content' => $m['content'] ?? null];
            }
        }

        return $saida;
    }

    /**
     * A3 (RF02): baixa em CSV uma tabela de consulta do agente. O servidor reexecuta a consulta
     * guardada na sessão (RBAC, tenant e máscara de agora); do corpo só vem o id dela.
     *
     * Contrato: { "consulta": "<uuid recebido na resposta da consulta, campo exportar>" }.
     */
    public function exportar(Request $request)
    {
        $validador = Validator::make($request->all(), ['consulta' => 'required|string|uuid']);
        $consulta = $validador->fails() ? null : $this->exportaveis->ler($request->session(), $validador->validated()['consulta']);

        if ($consulta === null) {
            return response()->json(['tipo' => 'erro', 'categoria' => 'validation_error', 'codigo' => 'AI_EXPORT_UNAVAILABLE', 'http_status' => 422,
                'mensagem' => 'Esta tabela não está mais disponível para exportar. Faça a consulta de novo.'], 422);
        }

        try {
            $resultado = $this->aiAgentService->exportar($consulta['tool'], $consulta['argumentos'], ($consulta['origem'] ?? null) === 'manual' ? 'manual' : 'agente');
        } catch (\Illuminate\Auth\AuthenticationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $resultado = $this->aiAgentService->erroTecnicoTool($e);
        }

        if (($resultado['tipo'] ?? null) !== 'exportacao') {
            return response()->json($resultado, $resultado['http_status'] ?? (($resultado['tipo'] ?? null) === 'negado' ? 403 : 422));
        }

        $arquivo = Str::after($consulta['tool'], 'consultar_').'-'.now()->format('Y-m-d-His').'.csv';

        return response(PlanilhaCsv::gerar($resultado['colunas'], $resultado['linhas']), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$arquivo.'"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Recebe o comando em linguagem natural do usuário e delega ao agente.
     *
     * Quando o agente propõe uma escrita, a proposta fica guardada na sessão como
     * rascunho (o formulário do card, prazo de 5 min). O token que autoriza o
     * /confirmar só sai no /revisar (RNF02, Bloco 2b).
     */
    public function processar(Request $request)
    {
        // Array ou tipo errado vira 422 com frase amigável, nunca 500 (B4); o teto limita o custo por chamada (RNF10).
        $validador = Validator::make($request->all(), ['mensagem' => 'required|string|max:1000'], [
            'mensagem.required' => 'Escreva o seu pedido.',
            'mensagem.string' => 'O pedido deve ser um texto.',
            'mensagem.max' => 'O pedido aceita no máximo 1000 caracteres.',
        ]);

        if ($validador->fails()) {
            return response()->json(['tipo' => 'erro', 'categoria' => 'validation_error', 'codigo' => 'AI_VALIDATION_ERROR', 'mensagem' => $validador->errors()->first()], 422);
        }

        $mensagem = $validador->validated()['mensagem'];

        // T1 (resposta F): o Administrador da clínica só gerencia PINs; nenhum pedido dele vai à IA (nem gasta chamada).
        if (app(\App\Services\ContextoUsuario::class)->ehAdminDaClinica()) {
            return response()->json(['tipo' => 'negado', 'categoria' => 'authorization_error', 'codigo' => 'AI_FORBIDDEN', 'http_status' => 403,
                'mensagem' => 'O Administrador só gera e revoga os PINs, na tela Supervisão.'], 403);
        }

        // Ciclo de vida (23/11): uma pendência nunca sobrevive a um novo pedido. A anterior é descartada, auditada como
        // cancelada e marcada no histórico (fala do servidor) ANTES de a IA ver a conversa.
        $this->descartarPendencias($request);

        try {
            $resposta = $this->aiAgentService->processar($mensagem, $this->conversa->ler($request->session()), $this->conversa->lerLista($request->session()));
        } catch (\Illuminate\Auth\AuthenticationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $resposta = $this->aiAgentService->erroTecnicoTool($e);
        }
        $this->conversa->guardar($request->session(), $mensagem, $resposta);
        $resposta = $this->realcarUltimoLote($request, $resposta);

        // P-C1: a tabela mostrada fica congelada na sessão (ids em ordem); o front não recebe esta chave.
        if (isset($resposta['lista'])) {
            $this->conversa->guardarLista($request->session(), $resposta['lista']);
            unset($resposta['lista']);
        }

        // A3: a consulta (tool + argumentos) fica na sessão; o front só recebe o id para o Exportar.
        if (isset($resposta['consulta'])) {
            $resposta['exportar'] = $this->exportaveis->guardar($request->session(), $resposta['tool'], $resposta['consulta']);
            unset($resposta['consulta']);
        }

        if (($resposta['tipo'] ?? null) === 'confirmacao_pendente') {
            // A sessão guarda a proposta crua; o front só vê CPF/salário/documento mascarados (LGPD).
            $resposta['proposta'] = $this->pendentes->guardarRascunho($request->session(), $resposta['tool'], $resposta['argumentos'], $resposta['propostos'] ?? null,
                tempoIaMs: $resposta['tempo_ia_ms'] ?? null, loteIds: $resposta['lote_ids'] ?? null,
                conversa: $this->conversa->idDaConversa($request->session()));
            $this->guardarFotografia($resposta['proposta'], $resposta['tool'], $resposta['argumentos']);
            $resposta['criado_em'] = now()->toIso8601String();
            $this->conversa->vincularProposta($request->session(), $resposta['proposta']);
            // 25/11: quanto tempo a proposta vale (s); o front só cria o contador se vier número (contrato para o React também).
            $resposta['prazo_s'] = ConfirmacoesPendentes::prazoS('agente');
            $resposta['argumentos'] = AuditoriaService::mascararParaTela($resposta['argumentos']);
            unset($resposta['propostos'], $resposta['tempo_ia_ms'], $resposta['lote_ids']);
        }

        // UX (26/11): o que a tela vai mostrar (tabela mascarada ou card) fica guardado na conversa, por 2 h, para recarregar não apagar o trabalho.
        $this->conversa->guardarTela($request->session(), $resposta);

        return response()->json($resposta, $resposta['http_status'] ?? match ($resposta['tipo'] ?? null) {
            'negado' => 403,
            'erro' => 422,
            default => 200,
        });
    }

    /**
     * 26/11: numa consulta da agenda, os agendamentos do último lote remarcado por este usuário ficam realçados (e a frase diz isso),
     * onde quer que apareçam ("dia 1 só tem esses?", "quais foram transferidos para esse dia?"). Só realce: o resultado não muda.
     *
     * @param  array<string, mixed>  $resposta
     * @return array<string, mixed>
     */
    private function realcarUltimoLote(Request $request, array $resposta): array
    {
        if (($resposta['tipo'] ?? null) !== 'resultado_leitura' || ($resposta['tool'] ?? null) !== 'consultar_agenda' || ! is_array($resposta['resultado'] ?? null)) {
            return $resposta;
        }
        $lote = $this->conversa->lerUltimoLote($request->session());
        $nesta = $lote === [] ? [] : array_values(array_intersect($lote, array_map(fn ($l) => is_array($l) ? (int) ($l['id'] ?? 0) : 0, $resposta['resultado'])));
        if ($nesta === []) {
            return $resposta;
        }

        $n = count($nesta);
        $resposta['destacar'] = $nesta; // só os remarcados (uma lista curta já realçaria todas as linhas, e isso apagaria a diferença)
        $nota = $n === 1 ? ' O agendamento realçado foi remarcado por você há pouco.' : " Os {$n} realçados foram remarcados por você há pouco.";
        if (is_string($resposta['frase'] ?? null) && ! str_contains($resposta['frase'], 'foram remarcados por você')) {
            $resposta['frase'] = rtrim($resposta['frase']).$nota;
        }

        return $resposta;
    }

    /**
     * "Nova conversa" (07/12): a conversa termina e tudo nela termina: as propostas do chat são canceladas (auditadas) e somem
     * as falas, tabelas, cards e a lista de posições. Não grava nada de negócio.
     */
    public function nova(Request $request)
    {
        $this->descartarPendencias($request);
        if (($conversa = $this->conversa->idAtual($request->session())) !== null) {
            $this->pendentes->encerrarAbertas($request->session(), $this->aiAgentService, 'Conversa encerrada. Nada foi gravado.', $conversa);
        }
        $this->conversa->esquecer($request->session());

        return response()->json(['tipo' => 'ok']);
    }

    /**
     * Descarta as propostas ainda abertas (rascunho ou token) quando chega um novo pedido: auditadas como "cancelado"
     * (motivo: substituída por novo pedido) e marcadas no histórico da conversa. O card antigo que ainda estiver na tela
     * recebe "Confirmação inválida ou já utilizada" se alguém clicar. A que expirou já sai como "expirado".
     */
    private function descartarPendencias(Request $request): void
    {
        foreach ($this->pendentes->retirarTodas($request->session()) as $pendente) {
            $expirou = $this->pendentes->expirou($pendente);
            $this->aiAgentService->auditarDesfecho($pendente['tool'], ConfirmacoesPendentes::propostos($pendente), $expirou ? 'expirado' : 'cancelado',
                $expirou ? 'A confirmação expirou sem resposta. Nada foi gravado.' : 'Substituída por novo pedido. Nada foi gravado.',
                ConfirmacoesPendentes::origem($pendente), entidadeId: ConfirmacoesPendentes::entidadeId($pendente), tempoIaMs: ConfirmacoesPendentes::tempoIa($pendente));
            if (isset($pendente['proposta_id'])) {
                $this->conversa->marcarProposta($request->session(), $pendente['proposta_id'], $expirou ? 'expirada' : 'substituida');
            }
        }
    }

    /**
     * Bloco 2b: o humano revisa o formulário e o servidor valida sem gravar (RBAC,
     * tenant e as regras da tool). Com erro, o formulário volta com a frase de cada
     * campo, sem token, e a proposta segue em rascunho. Sem erro, os valores
     * revisados ficam na sessão e sai o token de confirmação (uso único, sem
     * prazo desde 25/11), e o /confirmar com {token} só usa estes valores (no passo único, o Confirmar revalida os do card). "segurar" diz à
     * tela se o Confirmar pede o gesto de 2 s (ações destrutivas; decisão B, 13/11).
     *
     * Contrato: { "proposta": "<uuid do /agente/comando>", "valores": { campo: valor } }.
     */
    public function revisar(Request $request)
    {
        $lido = $this->lerRascunho($request);

        if ($lido instanceof JsonResponse) {
            return $lido;
        }

        ['proposta' => $proposta, 'rascunho' => $rascunho, 'valores' => $valores] = $lido;
        $tool = $rascunho['tool'];

        // Prévia (23/11): avisos e plano para o card, sem token, sem auditoria, sem gravar. Ramo à parte, que nem chama o
        // service->revisar (é lá que mora a auditoria); ver previa().
        if ($request->boolean('previa')) {
            return $this->previa($request, $proposta, $rascunho, $valores);
        }

        $preparo = $this->prepararRevisao($tool, $rascunho, $valores);

        if ($preparo instanceof JsonResponse) {
            return $preparo;
        }

        if ($resposta = $this->respostaDaRecusa($request, $proposta, $rascunho, $preparo)) {
            return $resposta;
        }

        $revisados = $preparo['revisados'];

        // T2: no estorno por itens, o card mostra de novo o que vai ser estornado, com os valores REVISADOS (o humano pode
        // ter mudado o modo ou as quantidades), antes do segurar.
        // Só nas tools do estorno: nas outras, o resumo pode rodar uma prévia (transação desfeita) sem necessidade.
        $refeito = $this->aiAgentService->tipoReautenticacao($tool) === 'estorno' || $this->aiAgentService->avisaNoRevisar($tool)
            ? $this->aiAgentService->formulario($tool, $revisados, [], ConfirmacoesPendentes::loteIds($rascunho)) : null;

        return response()->json([
            'tipo' => 'revisada',
            'proposta' => $proposta,
            'token' => $this->pendentes->emitirToken($request->session(), $proposta, $rascunho, $revisados),
            'risco' => $this->aiAgentService->risco($tool),
            'segurar' => $this->aiAgentService->exigeSegurar($tool, $revisados),
            'segurar_quando' => $this->aiAgentService->condicaoSegurar($tool),
            // Agendar e remarcar: o aviso "já há N agendamentos neste horário" vale para o horário REVISADO, antes do confirmar.
            ...($refeito !== null && (isset($refeito['itens_estorno']) || isset($refeito['avisos']) || $this->aiAgentService->avisaNoRevisar($tool)) ? ['formulario' => $refeito] : []),
        ]);
    }

    /**
     * Corpo comum do Revisar e do Confirmar em um passo: confere a proposta e acha o rascunho vivo (no prazo).
     *
     * @return JsonResponse|array{proposta: string, rascunho: array, valores: array}
     */
    private function lerRascunho(Request $request): JsonResponse|array
    {
        $validador = Validator::make($request->all(), ['proposta' => 'required|string|uuid']);
        $valores = $request->input('valores', []);

        if (! is_array($valores)) {
            return response()->json(['tipo' => 'erro', 'categoria' => 'validation_error', 'codigo' => 'AI_VALIDATION_ERROR',
                'http_status' => 422, 'mensagem' => 'Os dados do formulário vieram num formato inválido. Tente de novo.'], 422);
        }

        $proposta = $validador->fails() ? null : $validador->validated()['proposta'];
        $rascunho = $proposta === null ? null : $this->pendentes->rascunho($request->session(), $proposta);

        if (! $rascunho) {
            return $this->propostaIndisponivel();
        }

        // Rascunho vencido, ou token de segurar dele já vencido (a proposta expirou): a varredura,
        // que roda depois desta ação, dá o desfecho "expirado". Revisar não ressuscita a proposta.
        if ($this->pendentes->expirou($rascunho) || $this->pendentes->temTokenVencido($request->session(), $proposta)) {
            return response()->json(['tipo' => 'erro', 'categoria' => 'validation_error', 'codigo' => 'AI_PROPOSAL_EXPIRED',
                'http_status' => 422, 'mensagem' => 'O prazo para revisar terminou. Nada foi gravado. Peça de novo.'], 422);
        }

        // R2 (24/11): segredo nunca entra em "valores" (não vai a 422, rascunho nem auditoria); a mesma lista vale para Revisar, prévia e Confirmar.
        return ['proposta' => $proposta, 'rascunho' => $rascunho, 'valores' => Arr::except($valores, self::CHAVES_SECRETAS)];
    }

    /**
     * Miolo comum do Revisar e do Confirmar em um passo: aplica os valores do card, confere (RBAC, tenant, Form Request,
     * auditando revisao_com_erro / negado) e, sem recusa, congela o plano do estorno com ESTES valores. Não mexe na sessão.
     *
     * @return JsonResponse|array{revisados: array, recusa: ?array, formulario: ?array}
     */
    private function prepararRevisao(string $tool, array $rascunho, array $valores, bool $renovarPlano = true): JsonResponse|array
    {
        // T2: as linhas do estorno só com item_id e quantidade (nada a mais do navegador vai para a sessão ou a auditoria).
        $revisados = $this->aiAgentService->limparLinhasDoEstorno($tool, $this->aiAgentService->aplicarValores($tool, $rascunho['argumentos'], $valores));

        try {
            $recusa = $this->aiAgentService->revisar($tool, $revisados, ConfirmacoesPendentes::propostos($rascunho), ConfirmacoesPendentes::origem($rascunho),
                ConfirmacoesPendentes::tempoIa($rascunho), ConfirmacoesPendentes::loteIds($rascunho));
            $formulario = $recusa === null ? null : $this->aiAgentService->formulario($tool, $revisados, $recusa['erros'] ?? [], ConfirmacoesPendentes::loteIds($rascunho));
            // T2: o plano do estorno que o card vai mostrar fica congelado em linhas explícitas (o Confirmar não recalcula "tudo").
            if ($recusa === null) {
                try {
                    if ($renovarPlano) {
                        $revisados = $this->aiAgentService->congelarEstorno($tool, $revisados);
                    }
                } catch (\App\Exceptions\RegraDeNegocioException $e) {
                    // Corrida entre o conferir e o congelar (ex.: outro estorno esgotou o registro): a frase de negócio, não um 500.
                    $recusa = ['tipo' => 'erro', 'categoria' => 'business_rule', 'codigo' => 'AI_BUSINESS_RULE', 'http_status' => 422,
                        'mensagem' => $e->getMessage(), 'erros' => ['_acao' => $e->getMessage()]];
                    $formulario = $this->aiAgentService->formulario($tool, $revisados, $recusa['erros'], ConfirmacoesPendentes::loteIds($rascunho));
                }
            }
        } catch (\Illuminate\Auth\AuthenticationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Mesmo tratamento do /confirmar: log só com metadados (AI-003), resposta no contrato, nunca 500 cru.
            $erro = $this->aiAgentService->erroTecnicoTool($e);

            return response()->json($erro, $erro['http_status']);
        }

        return ['revisados' => $revisados, 'recusa' => $recusa, 'formulario' => $formulario];
    }

    /**
     * A resposta de uma revisão recusada (ou null se passou). Negado: a proposta acaba. Recusa de validação: o rascunho
     * guarda o que o humano editou, a proposta segue aberta e o formulário volta com a frase de cada campo.
     *
     * @param  array{revisados: array, recusa: ?array, formulario: ?array}  $preparo
     */
    private function respostaDaRecusa(Request $request, string $proposta, array $rascunho, array $preparo): ?JsonResponse
    {
        $recusa = $preparo['recusa'];

        if (($recusa['tipo'] ?? null) === 'negado') {
            // Sem permissão a proposta não tem mais futuro: a negação (já auditada) é o desfecho dela.
            $this->pendentes->concluir($proposta);
            $this->pendentes->encerrar($request->session(), $proposta);
            $this->conversa->marcarProposta($request->session(), $proposta, 'falhou');

            return response()->json($recusa, 403);
        }

        if ($recusa !== null) {
            // O rascunho guarda o que já foi editado: na próxima revisão, sensível em branco mantém o editado.
            $this->pendentes->atualizarRascunho($request->session(), $proposta, $rascunho, $preparo['revisados']);
            $this->guardarFotografia($proposta, $rascunho['tool'], $preparo['revisados']);

            return response()->json([...$recusa, 'proposta' => $proposta, 'risco' => $this->aiAgentService->risco($rascunho['tool']),
                'segurar' => $this->aiAgentService->exigeSegurar($rascunho['tool'], $preparo['revisados']),
                'segurar_quando' => $this->aiAgentService->condicaoSegurar($rascunho['tool']),
                'formulario' => $preparo['formulario']], $recusa['http_status'] ?? 422);
        }

        return null;
    }

    /**
     * Prévia do Revisar (POST /agente/revisar?previa=1): o card refeito com os valores digitados (plano do estorno,
     * agenda ocupada, estoque negativo, campos da cirurgia), para o front mostrar antes do Confirmar. Sem emitir token,
     * sem auditar. O plano de estorno mostrado fica na sessão para a confirmação. Nunca lê senha, PIN nem CRMV: o corpo deles é ignorado e, por segurança,
     * até as chaves com esses nomes saem de "valores". Não chama o service->revisar (onde estão as auditorias): "sem
     * auditoria" vale por construção. O formulário() só lê; a prévia de cobrança/venda roda numa transação desfeita
     * num finally (previaDaCobranca/previa).
     */
    private function previa(Request $request, string $proposta, array $rascunho, array $valores): JsonResponse
    {
        $tool = $rascunho['tool'];

        if (! $this->aiAgentService->podeExecutar($tool)) {
            // Sem permissão: só a frase, sem auditar (a negação auditada é a do Revisar/Confirmar de verdade).
            return response()->json(['tipo' => 'negado', 'categoria' => 'authorization_error', 'codigo' => 'AI_FORBIDDEN', 'http_status' => 403,
                'mensagem' => 'Seu perfil não permite esta ação.'], 403);
        }

        try {
            $revisados = $this->aiAgentService->limparLinhasDoEstorno($tool, $this->aiAgentService->aplicarValores($tool, $rascunho['argumentos'], $valores));
            $revisados = $this->aiAgentService->prepararPlanoEstorno($tool, $revisados);
            $formulario = $this->aiAgentService->formulario($tool, $revisados, [], ConfirmacoesPendentes::loteIds($rascunho));
            if (in_array($tool, ['estornar_cobranca', 'estornar_venda'], true)) {
                // Guarda exatamente o plano devolvido à tela; confirmar nunca o renova silenciosamente.
                $this->pendentes->atualizarRascunho($request->session(), $proposta, $rascunho, $revisados);
            }
        } catch (\Illuminate\Auth\AuthenticationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $erro = $this->aiAgentService->erroTecnicoTool($e);

            return response()->json($erro, $erro['http_status']);
        }

        return response()->json([
            'tipo' => 'previa',
            'proposta' => $proposta,
            // Referência auxiliar da tela. O plano guardado no servidor é a autoridade na confirmação.
            ...(($ref = $this->aiAgentService->referenciaDoPlano($tool, $revisados)) === null ? [] : ['plano_ref' => $ref]),
            'risco' => $this->aiAgentService->risco($tool),
            'segurar' => $this->aiAgentService->exigeSegurar($tool, $revisados),
            'segurar_quando' => $this->aiAgentService->condicaoSegurar($tool),
            'formulario' => $formulario,
        ]);
    }

    /**
     * Confirmar em um passo (23/11, decisão do Lucas, opção B): faz o Revisar e o Confirmar na mesma requisição.
     * Aplica os valores, confere o estorno contra o plano já apresentado, confere senha/CRMV/PIN e executa. Recusa de
     * validação: 422 com o formulário (valores preservados), auditada como revisao_com_erro, e a proposta segue em
     * rascunho para tentar de novo. A proposta só é "concluída" depois da validação (o duplo clique perde aí: 409); a senha/PIN/CRMV vêm depois, e uma recusa deles encerra a proposta (como no contrato antigo).
     *
     * Contrato: { "proposta": "<uuid do /agente/comando>", "valores"?: {...}, "email_admin"?, "senha_admin"? }.
     */
    private function confirmarEmUmPasso(Request $request)
    {
        $lido = $this->lerRascunho($request);

        if ($lido instanceof JsonResponse) {
            return $lido;
        }

        ['proposta' => $proposta, 'rascunho' => $rascunho, 'valores' => $valores] = $lido;
        $preparo = $this->prepararRevisao($rascunho['tool'], $rascunho, $valores, renovarPlano: false);

        if ($preparo instanceof JsonResponse) {
            return $preparo;
        }

        if ($resposta = $this->respostaDaRecusa($request, $proposta, $rascunho, $preparo)) {
            return $resposta;
        }

        // Antes de reapresentar um plano, recuse tentativas que ainda carregam a revisão anterior.
        if ((! $request->filled('plano_ref') || isset($rascunho['argumentos']['revisao_financeira']))
            && $this->aiAgentService->podeExecutar($rascunho['tool'])
            && ($resposta = $this->estadoMudou($request, $proposta, $rascunho, null))) {
            return $resposta;
        }

        $mudou = $this->planoMudou($request, $proposta, $rascunho, $preparo['revisados']);

        if ($mudou !== null) {
            return $mudou;
        }
        $revisada = ConfirmacoesPendentes::montarRevisada($proposta, $rascunho, $preparo['revisados']);

        // 29/11: o PIN que a regra pede pelos VALORES (preço, desconto) pode ser exigido depois de o usuário já ter clicado em Confirmar
        // (a prévia ainda calculava). Sem PIN digitado, a proposta NÃO é consumida: o card continua aberto, agora com o campo do PIN.
        if ($this->aiAgentService->podeExecutar($rascunho['tool']) && $this->aiAgentService->exigePin($rascunho['tool'], $revisada['argumentos'])
            && (! is_string($request->input('senha_admin')) || $request->input('senha_admin') === '')) {
            $this->aiAgentService->auditarDesfecho($rascunho['tool'], ConfirmacoesPendentes::propostos($rascunho), 'negado', 'Sem PIN de quem autoriza.',
                ConfirmacoesPendentes::origem($rascunho), permitido: false, entidadeId: ConfirmacoesPendentes::entidadeId($rascunho), tempoIaMs: ConfirmacoesPendentes::tempoIa($rascunho));

            return response()->json(['tipo' => 'erro', 'categoria' => 'authorization_error', 'codigo' => 'AI_REAUTH_REQUIRED', 'http_status' => 403,
                'mensagem' => 'Esta alteração exige o PIN de um supervisor ou do dono. Digite o PIN e confirme de novo; nada foi gravado.',
                'proposta_aberta' => true, 'campo' => 'senha_admin', 'erros' => ['senha_admin' => 'Digite o PIN de quem autoriza.'],
                'formulario' => $this->aiAgentService->formulario($rascunho['tool'], $preparo['revisados'], [], ConfirmacoesPendentes::loteIds($rascunho))], 403);
        }

        return $this->executarPendente($request, $proposta, $revisada);
    }

    /**
     * R1: 422 AI_PLAN_CHANGED se o Confirmar trouxe "plano_ref" e o plano de estorno recalculado é outro (ex.: alguém estornou
     * uma linha depois da prévia). Auditado como revisao_com_erro; nada é gravado e a proposta continua em rascunho (o
     * plano mostrado é guardado no rascunho da cobrança). A resposta exige uma nova confirmação após a revisão.
     * Sem plano_ref, a conferência obrigatória da cobrança permanece no service, dentro da transação.
     */
    private function planoMudou(Request $request, string $proposta, array $rascunho, array $revisados): ?JsonResponse
    {
        $enviada = $request->input('plano_ref');
        $tool = $rascunho['tool'];

        if ($enviada === null || $enviada === '') {
            $versao = $rascunho['argumentos']['plano_estorno']['versao'] ?? null;
            if ($versao === null) {
                return null;
            }
            $candidato = $this->aiAgentService->prepararPlanoEstorno($tool, $revisados);
            if (($candidato['plano_estorno']['versao'] ?? null) === $versao) {
                return null;
            }
        }

        $atual = $this->aiAgentService->referenciaDoPlano($tool, $revisados);

        if ($atual === null || (is_string($enviada) && hash_equals($atual, $enviada))) {
            return null;
        }

        if (in_array($tool, ['estornar_cobranca', 'estornar_venda'], true)) {
            $revisados = $this->aiAgentService->prepararPlanoEstorno($tool, $revisados);
            $revisados['revisao_financeira'] = $atual;
            $this->pendentes->atualizarRascunho($request->session(), $proposta, $rascunho, $revisados);
        }

        $mensagem = 'O plano mudou desde a prévia. Revise de novo.';
        $this->guardarFotografia($proposta, $tool, $rascunho['argumentos']); // o card é refeito com o estado de agora: a fotografia acompanha
        $this->aiAgentService->auditarDesfecho($tool, ConfirmacoesPendentes::propostos($rascunho), AuditoriaService::REVISAO_COM_ERRO, $mensagem,
            ConfirmacoesPendentes::origem($rascunho), entidadeId: ConfirmacoesPendentes::entidadeId($rascunho), tempoIaMs: ConfirmacoesPendentes::tempoIa($rascunho));

        return response()->json(['tipo' => 'erro', 'categoria' => 'validation_error', 'codigo' => 'AI_PLAN_CHANGED', 'http_status' => 422, 'proposta_aberta' => true,
            'mensagem' => $mensagem, 'proposta' => $proposta, 'risco' => $this->aiAgentService->risco($tool),
            'segurar' => $this->aiAgentService->exigeSegurar($tool, $revisados), 'segurar_quando' => $this->aiAgentService->condicaoSegurar($tool),
            'plano_ref' => $atual,
            'formulario' => $this->aiAgentService->formulario($tool, $revisados, [], ConfirmacoesPendentes::loteIds($rascunho))], 422);
    }

    /**
     * Executa uma tool após confirmação humana no front.
     *
     * Contrato novo (23/11): { "proposta", "valores"?, "email_admin"?, "senha_admin"? } em um passo (ver confirmarEmUmPasso).
     * Contrato antigo (dívida técnica, sai depois da entrega): { "token": "<uuid recebido no /agente/revisar>" }. Nele,
     * tool e valores vêm da proposta revisada na sessão, nunca do corpo (nem "valores" reenviados pelo navegador).
     */
    public function confirmar(Request $request)
    {
        if (! $request->has('token') && $request->has('proposta')) {
            return $this->confirmarEmUmPasso($request);
        }

        // Só UUID: um token com ponto navegaria dentro da sessão (N2); array não vira 500 (B4).
        $validador = Validator::make($request->all(), ['token' => 'required|string|uuid']);

        if ($validador->fails()) {
            return response()->json(['tipo' => 'erro', 'mensagem' => 'Confirmação inválida ou já utilizada.'], 422);
        }

        $token = $validador->validated()['token'];
        $pendente = $this->pendentes->retirarRevisada($request->session(), $token); // uso único

        if (! $pendente) {
            // Proposta ainda em rascunho: confirmar sem revisar é recusado, e o rascunho continua.
            if ($this->pendentes->rascunho($request->session(), $token)) {
                return response()->json(['tipo' => 'erro', 'categoria' => 'validation_error', 'codigo' => 'AI_CONFIRMATION_NOT_REVIEWED',
                    'http_status' => 422, 'mensagem' => 'Revise a proposta antes de confirmar.'], 422);
            }

            return response()->json(['tipo' => 'erro', 'mensagem' => 'Confirmação inválida ou já utilizada.'], 422);
        }

        $proposta = ConfirmacoesPendentes::proposta($token, $pendente);
        $resposta = $this->executarPendente($request, $proposta, $pendente);
        $dados = $resposta->getData(true);

        // 29/11: recusa do PIN que mantém a proposta aberta: o token foi gasto; sai um novo, com os mesmos valores revisados. (Estado que mudou NÃO reemite: o plano congelado é velho e pede novo Revisar.)
        if (is_array($dados) && ($dados['proposta_aberta'] ?? false) === true && ($dados['campo'] ?? null) === 'senha_admin' && ($rascunho = $this->pendentes->rascunho($request->session(), $proposta)) !== null) {
            $dados['token'] = $this->pendentes->emitirToken($request->session(), $proposta, $rascunho, $pendente['argumentos']);

            return response()->json($dados, $resposta->getStatusCode());
        }

        return $resposta;
    }

    /**
     * A segunda metade do Confirmar, comum aos dois contratos: dá o desfecho único da proposta (o duplo clique perde: 409),
     * confere prazo, senha de admin / PIN / CRMV e executa com os valores da pendência: no passo único, os do card já revalidados nesta requisição; no {token}, os revisados guardados na sessão.
     */
    private function executarPendente(Request $request, string $proposta, array $pendente)
    {
        $tool = $pendente['tool'];
        if (in_array($tool, ['receber_cobranca', 'estornar_cobranca', 'estornar_venda'], true)
            && $this->aiAgentService->podeExecutar($tool)) {
            // Serializa a fotografia, o desfecho da proposta e a gravação no mesmo registro.
            // A segunda confirmação vê a primeira antes de consumir a proposta ou conferir o PIN.
            return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $proposta, $pendente, $tool) {
                $tenantId = app(\App\Services\ContextoUsuario::class)->tenantId();
                $id = (int) ($pendente['argumentos']['id'] ?? 0);
                if ($tool === 'receber_cobranca') {
                    app(\App\Services\CobrancaService::class)->projecaoDoCard($id, $tenantId);
                } else {
                    $model = $tool === 'estornar_venda' ? \App\Models\Venda::class : \App\Models\Cobranca::class;
                    $model::where('tenant_id', $tenantId)->whereKey($id)->lockForUpdate()->first();
                }

                return $this->concluirPendente($request, $proposta, $pendente);
            });
        }

        return $this->concluirPendente($request, $proposta, $pendente);
    }

    private function concluirPendente(Request $request, string $proposta, array $pendente)
    {
        // 29/11 (decisão do Lucas): PIN errado, PIN de outro setor, PIN em falta ou bloqueio NÃO encerram a proposta. A conferência do PIN
        // vem ANTES do desfecho único: recusada, nada é consumido (a proposta segue aberta, com o card pedindo o PIN de novo), a tentativa
        // continua contada no bloqueio crescente e a recusa continua auditada como "negado". Vale só para o PIN (estorno, preço, desconto).
        $tool = $pendente['tool'];
        // 29/11: o estado de que a proposta depende (preço, estoque, cobrança, o que resta estornar) é conferido aqui, nos DOIS contratos
        // (passo único e {token}), antes do PIN e do desfecho, e só para quem pode executar a ação (sem permissão, o RBAC abaixo nega). No {token}
        // o token já foi gasto: a tela volta a pedir o Revisar (recusa de estado não reemite token; só a de PIN).
        $pode = $this->aiAgentService->podeExecutar($tool);
        if ($pode && ($rascunho = $this->pendentes->rascunho($request->session(), $proposta)) !== null && $resposta = $this->estadoMudou($request, $proposta, $rascunho, $request->has('token') ? ($pendente['argumentos']['revisao_financeira'] ?? null) : null)) {
            return $resposta;
        }
        $reautentica = $pode && $this->aiAgentService->exigeReautenticacao($tool);
        $porPin = $pode && ($reautentica ? $this->aiAgentService->tipoReautenticacao($tool) === 'estorno' : $this->aiAgentService->exigePin($tool, $pendente['argumentos']));
        $autorizadoPor = null;
        $conferencia = null;

        if ($porPin) {
            // PIN de quem não vale para o setor desta proposta: a MESMA resposta e a MESMA contagem do PIN errado (conferido dentro do lock).
            $autorizacao = $this->reautenticar($request, 'estorno', fn (int $id) => $this->aiAgentService->autorizadorServeAProposta($tool, $pendente['argumentos'], $id));

            if (! isset($autorizacao['admin'])) {
                return $this->reautenticacaoRecusada($pendente, $autorizacao['falha'], 'estorno', (int) ($autorizacao['segundos'] ?? 0), $proposta);
            }

            $autorizadoPor = $autorizacao['admin'];
            $conferencia = 'pin';
        }

        if (! $this->pendentes->concluir($proposta)) {
            return response()->json(['tipo' => 'erro', 'mensagem' => 'Esta confirmação já foi usada.'], 409);
        }

        // Desfecho da proposta: o rascunho dela também sai (R3).
        $this->pendentes->encerrar($request->session(), $proposta);

        // 25/11: nenhuma proposta vence por tempo (expirou() é sempre falso); o resto do bloco fica para o caso de o prazo voltar.
        if ($this->pendentes->expirou($pendente)) {
            $this->aiAgentService->auditarDesfecho($pendente['tool'], ConfirmacoesPendentes::propostos($pendente), 'expirado',
                'Confirmação recebida fora do prazo. Nada foi gravado.', ConfirmacoesPendentes::origem($pendente),
                entidadeId: ConfirmacoesPendentes::entidadeId($pendente), tempoIaMs: ConfirmacoesPendentes::tempoIa($pendente));

            $this->conversa->marcarProposta($request->session(), $proposta, 'expirada');

            return response()->json(['tipo' => 'erro', 'mensagem' => 'Confirmação fora do prazo. Refaça o comando.'], 422);
        }

        // RF10 (Bloco 4): restaurar e excluir de vez pedem a senha de um admin, digitada no card. Ela só
        // existe nesta requisição: vai direto para a conferência, nunca para a sessão, o log ou a auditoria.
        // Ordem: primeiro o que não envolve segredo (proposta revisada, acima; papel e tenant, aqui). Sem permissão,
        // a senha nem é conferida nem gasta tentativa: a execução abaixo nega pelo papel, com a mesma resposta para
        // senha certa ou errada (o card não serve de verificador de senha). Senha de admin e CRMV seguem como antes: recusa encerra.
        if ($reautentica && ! $porPin) {
            $autorizacao = $this->reautenticar($request, 'admin');

            if (! isset($autorizacao['admin'])) {
                $this->conversa->marcarProposta($request->session(), $proposta, 'falhou'); // a proposta já foi consumida: o card guardado sai da sessão

                return $this->reautenticacaoRecusada($pendente, $autorizacao['falha'], 'admin', (int) ($autorizacao['segundos'] ?? 0));
            }

            $autorizadoPor = $autorizacao['admin'];
            $conferencia = 'senha de admin';
        } elseif (! $reautentica && ! $porPin && $pode && $this->aiAgentService->exigeCrmv($tool, $pendente['argumentos'])) {
            // 15/11: cirurgia e internação. O próprio usuário confirma com o CRMV do perfil e a senha (mesmos campos do
            // card: "email_admin" leva o CRMV e "senha_admin" a senha). A regra do CRMV é conferida de novo no service.
            $autorizacao = $this->reautenticar($request, 'crmv');

            if (! isset($autorizacao['admin'])) {
                $this->conversa->marcarProposta($request->session(), $proposta, 'falhou');

                return $this->reautenticacaoRecusada($pendente, $autorizacao['falha'], 'crmv');
            }

            $autorizadoPor = $autorizacao['admin'];
            $conferencia = 'crmv+senha';
        }
        try {
            $resultado = $this->aiAgentService->executarConfirmada($pendente['tool'], $pendente['argumentos'], ConfirmacoesPendentes::propostos($pendente),
                ConfirmacoesPendentes::origem($pendente), $autorizadoPor, ConfirmacoesPendentes::tempoIa($pendente), ConfirmacoesPendentes::loteIds($pendente), $conferencia);
        } catch (InvalidArgumentException $e) {
            $this->conversa->marcarProposta($request->session(), $proposta, 'falhou');

            return response()->json(['tipo' => 'erro', 'categoria' => 'unsupported_operation', 'codigo' => 'AI_UNSUPPORTED_OPERATION', 'mensagem' => 'Esta operação não é suportada pelo agente.'], 422);
        } catch (\Illuminate\Auth\AuthenticationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $resultado = $this->aiAgentService->erroTecnicoTool($e);
        }

        // O agente passa a saber que a escrita aconteceu: só a frase fixa do servidor, sem valores.
        $ligada = $this->conversa->marcarProposta($request->session(), $proposta, ($resultado['tipo'] ?? null) === 'resultado_escrita' ? 'confirmada' : 'falhou');
        if (($resultado['tipo'] ?? null) === 'resultado_escrita') {
            // 26/11 (UX): depois de agendar/remarcar/trocar serviço/mudar status pelo chat, mostra o registro como ficou, igual à consulta
            // inicial. Mesma leitura (papel, tenant, máscara) de "me mostre o agendamento"; sem isso, o usuário não vê o resultado.
            $registro = $ligada ? $this->registroAtualizado($request, $pendente['tool'], $this->idGravado($resultado)) : null;
            if ($registro !== null) {
                $resultado['registro'] = $registro;
            }
            $this->conversa->registrarResultado($request->session(), $resultado['mensagem'], $this->idGravado($resultado), null, ! $ligada, $registro);
        }

        $status = $resultado['http_status'] ?? match ($resultado['tipo'] ?? null) {
            'erro' => 422,
            'negado' => 403,
            default => 200,
        };

        return response()->json($resultado, $status);
    }

    /**
     * "Editar" depois do Revisar: o token de segurar morre sem auditoria e o card
     * volta ao formulário. O rascunho continua, com o prazo de 5 min contado desde a proposta.
     *
     * Contrato: { "token": "<uuid recebido no /agente/revisar>" }.
     */
    public function editar(Request $request)
    {
        $validador = Validator::make($request->all(), ['token' => 'required|string|uuid']);
        $token = $validador->fails() ? null : $validador->validated()['token'];
        // R5: só o dono enxerga a pendência (nem o "expirou" vaza a existência do token).
        $pendente = $token === null ? null : $this->pendentes->doUsuario($request->session(), $token);

        // Token já vencido: a proposta expirou. Fica para a varredura (depois desta ação) dar o "expirado";
        // o Editar não pode apagar esse desfecho nem devolver a proposta ao formulário.
        if (is_array($pendente) && $this->pendentes->expirou($pendente)) {
            return response()->json(['tipo' => 'erro', 'categoria' => 'validation_error', 'codigo' => 'AI_PROPOSAL_EXPIRED',
                'http_status' => 422, 'mensagem' => 'Esse pedido ficou parado por muito tempo e expirou, então não alterei nada. É só me pedir de novo.'], 422);
        }

        $proposta = $token === null ? null : $this->pendentes->invalidarToken($request->session(), $token);

        if ($proposta === null) {
            return response()->json(['tipo' => 'erro', 'categoria' => 'validation_error', 'codigo' => 'AI_CONFIRMATION_INVALID',
                'http_status' => 422, 'mensagem' => 'Confirmação inválida ou já utilizada.'], 422);
        }

        if (! $this->pendentes->rascunho($request->session(), $proposta)) {
            return $this->propostaIndisponivel();
        }

        return response()->json(['tipo' => 'rascunho', 'proposta' => $proposta]);
    }

    /**
     * Encerra uma proposta sem gravar: Cancelar no card ou fim de um prazo.
     *
     * Contrato: { "token": "<uuid de segurar>" } ou { "proposta": "<uuid do rascunho>" }.
     * Se foi "cancelado" ou "expirado", decide o servidor pelo horário, nunca pelo que
     * o front manda, com o mesmo limite das outras rotas: até 5 min depois da proposta
     * (rascunho ou token dela; decisão B, 13/11), encerrar é cancelamento;
     * depois, é expiração. O desfecho vai para a auditoria e a proposta sai da sessão.
     */
    public function cancelar(Request $request)
    {
        $validador = Validator::make($request->all(), [
            'token' => 'required_without:proposta|nullable|string|uuid',
            'proposta' => 'required_without:token|nullable|string|uuid',
        ]);
        $chave = $validador->fails() ? null : ($validador->validated()['token'] ?? $validador->validated()['proposta'] ?? null);
        $pendente = $chave === null ? null : $this->pendentes->retirar($request->session(), $chave);

        if (! $pendente) {
            return response()->json(['tipo' => 'erro', 'categoria' => 'validation_error', 'codigo' => 'AI_CONFIRMATION_INVALID',
                'http_status' => 422, 'mensagem' => 'Confirmação inválida ou já utilizada.'], 422);
        }

        $proposta = ConfirmacoesPendentes::proposta($chave, $pendente);

        // Mesma marca do /confirmar: se a proposta já foi confirmada por uma requisição concorrente, não há o que cancelar.
        if (! $this->pendentes->concluir($proposta)) {
            return response()->json(['tipo' => 'erro', 'categoria' => 'validation_error', 'codigo' => 'AI_CONFIRMATION_USED',
                'http_status' => 409, 'mensagem' => 'Esta confirmação já foi usada.'], 409);
        }

        $this->pendentes->encerrar($request->session(), $proposta);
        $expirou = $this->pendentes->expirou($pendente);
        [$desfecho, $motivo] = $expirou
            ? ['expirado', 'A confirmação expirou sem resposta. Nada foi gravado.']
            : ['cancelado', 'Cancelado pelo usuário. Nada foi gravado.'];
        $this->conversa->marcarProposta($request->session(), $proposta, $expirou ? 'expirada' : 'cancelada');
        $this->aiAgentService->auditarDesfecho($pendente['tool'], ConfirmacoesPendentes::propostos($pendente), $desfecho, $motivo, ConfirmacoesPendentes::origem($pendente),
            entidadeId: ConfirmacoesPendentes::entidadeId($pendente), tempoIaMs: ConfirmacoesPendentes::tempoIa($pendente));

        // Card aberto fora do chat (Cadastros, Agenda, fichas): quem fala é o sistema, não o agente.
        $doFormulario = ConfirmacoesPendentes::origem($pendente) === 'formulario';

        return response()->json($expirou
            ? ['tipo' => 'expirado', 'mensagem' => $doFormulario ? 'O formulário expirou. Nada foi alterado.' : 'Esse pedido ficou parado por muito tempo e expirou, então não alterei nada. É só me pedir de novo.']
            : ['tipo' => 'cancelado', 'mensagem' => $doFormulario ? 'Cancelado. Nada foi alterado.' : 'Tudo bem, cancelei o pedido. Não alterei nada.']);
    }

    /**
     * B2 (RF05/RNF05): modo manual — lista e busca SEM chamar a IA. O servidor confere a tool
     * (só leitura do catálogo) e os filtros; RBAC, tenant e máscara são os da tool.
     *
     * Contrato: { "tool": "consultar_clientes", "filtros"?: { "nome": "Silva" } }.
     */
    public function consultar(Request $request)
    {
        $validador = Validator::make($request->all(), ['tool' => 'required|string|max:64', 'filtros' => 'nullable|array|max:5']);

        if ($validador->fails()) {
            return response()->json(['tipo' => 'erro', 'categoria' => 'validation_error', 'codigo' => 'AI_VALIDATION_ERROR',
                'http_status' => 422, 'mensagem' => 'Não consegui fazer essa consulta. Tente de novo.'], 422);
        }

        $dados = $validador->validated();

        try {
            $resposta = $this->aiAgentService->consultarManual($dados['tool'], $dados['filtros'] ?? []);
        } catch (\Illuminate\Auth\AuthenticationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $resposta = $this->aiAgentService->erroTecnicoTool($e);
        }

        if (isset($resposta['consulta'])) {
            $resposta['exportar'] = $this->exportaveis->guardar($request->session(), $resposta['tool'], $resposta['consulta'], 'manual');
            unset($resposta['consulta']);
        }

        return response()->json($resposta, $resposta['http_status'] ?? match ($resposta['tipo'] ?? null) {
            'negado' => 403,
            'erro' => 422,
            default => 200,
        });
    }

    /**
     * Bloco 3: abre o formulário de uma tool de escrita SEM chamar a IA ("Editar" numa
     * linha de tabela, ou um cadastro em branco). Segue o mesmo caminho da proposta pelo
     * agente: rascunho → Revisar → segurar, com o mesmo RBAC e tenant.
     *
     * Contrato: { "tool": "atualizar_cliente", "id"?: 12 }.
     */
    /**
     * O que a pessoa pediu no chat antes de escolher a linha: só vale para a mesma tool e uma linha daquela tabela, e
     * vem da sessão do servidor, nunca do navegador.
     *
     * @return array<string, mixed>
     */
    private function pedidoDaEscolha(Request $request, array $dados): array
    {
        $lista = $this->conversa->lerLista($request->session());

        // Só o clique dentro da conversa: o botão de uma tela (Agenda) abre o card sem nada proposto pela IA.
        return (bool) ($dados['chat'] ?? false) && ($lista['pedido']['tool'] ?? null) === $dados['tool'] && in_array((int) ($dados['id'] ?? 0), $lista['linhas'] ?? [], true)
            ? $lista['pedido']['propostos']
            : [];
    }

    public function formulario(Request $request)
    {
        // 01/12 (tela Nova venda): "itens" (carrinho montado na tela) só vale para registrar_venda; o servidor refaz preço,
        // setor e estoque no Revisar, então aqui só se confere o formato.
        $validador = Validator::make($request->all(), ['tool' => 'required|string|max:64', 'id' => 'nullable|integer|min:1', 'tutor_id' => 'nullable|integer|min:1',
            'chat' => 'nullable|boolean', 'versao_vista' => 'nullable|string|max:64', 'itens' => 'nullable|array|max:20', 'itens.*' => 'array:catalogo_item_id,quantidade',
            'itens.*.catalogo_item_id' => 'required|integer|min:1', 'itens.*.quantidade' => 'required|integer|min:1|max:100000']);

        if ($validador->fails()) {
            return response()->json(['tipo' => 'erro', 'categoria' => 'validation_error', 'codigo' => 'AI_VALIDATION_ERROR',
                'http_status' => 422, 'mensagem' => 'Não consegui abrir esse formulário. Tente de novo.'], 422);
        }

        $dados = $validador->validated();

        try {
            $resposta = $this->aiAgentService->abrirFormulario($dados['tool'], isset($dados['id']) ? (int) $dados['id'] : null, isset($dados['tutor_id']) ? (int) $dados['tutor_id'] : null, $dados['itens'] ?? null,
                $this->pedidoDaEscolha($request, $dados));
        } catch (\Illuminate\Auth\AuthenticationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $resposta = $this->aiAgentService->erroTecnicoTool($e);
        }

        // 09/12: ação direta da tela (sem card para conferir). Se o registro mudou depois que a tela carregou, não segue.
        // Só serve para recusar: a versão gravada na proposta continua sendo a do servidor.
        if (($resposta['tipo'] ?? null) === 'confirmacao_pendente' && isset($dados['versao_vista'], $resposta['argumentos']['versao'])
            && (string) $resposta['argumentos']['versao'] !== $dados['versao_vista']) {
            return response()->json(['tipo' => 'erro', 'codigo' => 'AI_STATE_CHANGED', 'mensagem' => 'Esse registro mudou depois que a tela carregou. Atualize a página e confira. Nada foi gravado.'], 409);
        }

        if (($resposta['tipo'] ?? null) === 'confirmacao_pendente') {
            // 07/12: "chat" = o botão foi clicado dentro da conversa: o card faz parte dela.
            $doChat = (bool) ($dados['chat'] ?? false);
            $resposta['proposta'] = $this->pendentes->guardarRascunho($request->session(), $resposta['tool'], $resposta['argumentos'],
                $resposta['propostos'] ?? [], 'formulario', conversa: $doChat ? $this->conversa->idDaConversa($request->session()) : null);
            // 25/11: card aberto por tela não vence (null): o front não cria contador (ver ConfirmacoesPendentes::prazoS).
            $resposta['prazo_s'] = ConfirmacoesPendentes::prazoS('formulario');
            $this->guardarFotografia($resposta['proposta'], $resposta['tool'], $resposta['argumentos']);
            $resposta['criado_em'] = now()->toIso8601String();
            $resposta['argumentos'] = AuditoriaService::mascararParaTela($resposta['argumentos']);
            unset($resposta['propostos']);
            if ($doChat) {
                $this->conversa->anexarCartao($request->session(), $resposta);
            }
        }

        return response()->json($resposta, $resposta['http_status'] ?? match ($resposta['tipo'] ?? null) {
            'negado' => 403,
            'erro' => 422,
            default => 200,
        });
    }

    /**
     * Confere o e-mail e a senha do admin que vieram no corpo do /agente/confirmar. Nenhum
     * caminho vira 500 (APP_DEBUG=true no laboratório mostraria o corpo): qualquer falha é "invalido".
     *
     * @return array{admin: int}|array{falha: string}
     */
    private function reautenticar(Request $request, string $tipo = 'admin', ?callable $serve = null): array
    {
        try {
            // H, T1: no estorno, "senha_admin" leva o PIN do supervisor ou do dono (o card é o mesmo).
            // 15/11: no CRMV, "email_admin" leva o CRMV do próprio usuário e "senha_admin" a senha dele.
            return match ($tipo) {
                // 29/11: só o PIN ("senha_admin"); "email_admin" é ignorado.
                'estorno' => $this->reautenticacao->autorizarPorPin($request->input('senha_admin'), $serve),
                'crmv' => $this->reautenticacao->autorizarComCrmv($request->input('email_admin'), $request->input('senha_admin')),
                default => $this->reautenticacao->autorizar($request->input('email_admin'), $request->input('senha_admin')),
            };
        } catch (\Illuminate\Auth\AuthenticationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // AI-003: só a classe e o local, nunca a mensagem da exceção (poderia trazer o que foi digitado).
            Log::warning('AgenteController: falha na reautenticação', [
                'correlation_id' => (string) Str::uuid(),
                'excecao' => $e::class,
                'local' => basename($e->getFile()).':'.$e->getLine(),
            ]);

            return ['falha' => 'invalido'];
        }
    }

    /**
     * Senha de admin recusada (ou em falta, ou tentativas demais): a proposta termina aqui, sem
     * gravar — o desfecho dela é "negado", com quem estava logado e sem o e-mail digitado (ele
     * poderia ser a senha digitada no campo errado). Para tentar de novo, abre-se outro card.
     */
    private function reautenticacaoRecusada(array $pendente, string $falha, string $tipo = 'admin', int $segundos = 0, ?string $propostaAberta = null)
    {
        [$codigo, $status, $motivo, $mensagem] = $tipo === 'crmv' ? match ($falha) {
            'limite' => ['AI_REAUTH_RATE_LIMIT', 429, 'Limite de tentativas de CRMV e senha atingido.',
                'Muitas tentativas com o CRMV ou a senha errados. Aguarde um minuto. Nada foi gravado.'],
            'faltando' => ['AI_REAUTH_REQUIRED', 403, 'Sem CRMV e senha para cirurgia.',
                'Informe o seu CRMV e a sua senha. Nada foi gravado.'],
            default => ['AI_REAUTH_FAILED', 403, 'CRMV e senha não conferiram.',
                'CRMV ou senha inválidos. Nada foi gravado.'],
        } : ($tipo === 'estorno' ? match ($falha) {
            'limite' => ['AI_REAUTH_RATE_LIMIT', 429, 'Limite de tentativas de PIN atingido.',
                'Muitas tentativas com o PIN errado. Aguarde '.($segundos >= 60 ? (int) ceil($segundos / 60).' min' : max($segundos, 1).' s').' para tentar de novo. Nada foi gravado.'],
            'faltando' => ['AI_REAUTH_REQUIRED', 403, 'Sem PIN de quem autoriza.',
                'Informe o PIN do supervisor do setor ou do dono. Nada foi gravado.'],
            default => ['AI_REAUTH_FAILED', 403, 'PIN de autorização não conferiu.',
                'PIN inválido. Nada foi gravado.'],
        } : match ($falha) {
            'limite' => ['AI_REAUTH_RATE_LIMIT', 429, 'Limite de tentativas de senha de administrador atingido.',
                'Muitas tentativas com a senha errada. Aguarde alguns minutos. Nada foi gravado.'],
            'faltando' => ['AI_REAUTH_REQUIRED', 403, 'Sem e-mail e senha de administrador.',
                'Informe o e-mail e a senha de um administrador. Nada foi gravado.'],
            default => ['AI_REAUTH_FAILED', 403, 'Senha de administrador não conferiu.',
                'E-mail ou senha de administrador inválidos. Nada foi gravado.'],
        });

        $this->aiAgentService->auditarDesfecho($pendente['tool'], ConfirmacoesPendentes::propostos($pendente), 'negado', $motivo,
            ConfirmacoesPendentes::origem($pendente), permitido: false,
            // Qual registro era o alvo (só o id; o card aberto sem IA não tem "proposto").
            entidadeId: ConfirmacoesPendentes::entidadeId($pendente), tempoIaMs: ConfirmacoesPendentes::tempoIa($pendente));

        // 29/11: no PIN a proposta segue aberta; o servidor diz qual campo travou a ação (como o Revisar), e no bloqueio, por quanto tempo.
        $pin = $propostaAberta !== null && $tipo === 'estorno';

        return response()->json(['tipo' => 'erro', 'categoria' => $status === 429 ? 'rate_limit' : 'authorization_error',
            'codigo' => $codigo, 'http_status' => $status, 'mensagem' => $mensagem,
            ...($pin ? ['proposta' => $propostaAberta, 'proposta_aberta' => true, 'campo' => 'senha_admin', 'erros' => ['senha_admin' => $mensagem],
                ...($status === 429 ? ['segundos' => max($segundos, 1)] : [])] : [])], $status);
    }

    private function propostaIndisponivel()
    {
        return response()->json(['tipo' => 'erro', 'categoria' => 'validation_error', 'codigo' => 'AI_PROPOSAL_UNAVAILABLE',
            'http_status' => 422, 'mensagem' => 'Esta proposta não está mais disponível. Nada foi gravado. Peça de novo.'], 422);
    }

    /**
     * Qual consulta mostra o registro que cada escrita acabou de gravar (excluir não tem: o registro foi para a lixeira).
     * Regra: o papel de cada escrita da lista precisa estar contido no papel da consulta correspondente; senão a leitura seria
     * negada e deixaria uma linha "negado" na auditoria sem o usuário ter pedido nada.
     */
    private const CONSULTA_DO_REGISTRO = [
        'agendar_atendimento' => 'consultar_agenda', 'remarcar_agendamento' => 'consultar_agenda', 'alterar_servico_agendamento' => 'consultar_agenda',
        'alterar_status_agendamento' => 'consultar_agenda', 'registrar_encaixe_emergencia' => 'consultar_agenda',
        'criar_tutor' => 'consultar_tutores', 'atualizar_tutor' => 'consultar_tutores', 'cadastrar_cliente_com_pets' => 'consultar_tutores',
        'criar_pet' => 'consultar_pets', 'atualizar_pet' => 'consultar_pets', 'arquivar_pet' => 'consultar_pets', 'reativar_pet' => 'consultar_pets',
        'criar_item_catalogo' => 'consultar_catalogo', 'atualizar_item_catalogo' => 'consultar_catalogo',
        'dar_entrada_estoque' => 'consultar_catalogo', 'ajustar_estoque' => 'consultar_catalogo',
        'arquivar_item_catalogo' => 'consultar_catalogo', 'reativar_item_catalogo' => 'consultar_catalogo',
        'cobrar_atendimento' => 'consultar_cobrancas', 'receber_cobranca' => 'consultar_cobrancas', 'cancelar_cobranca' => 'consultar_cobrancas', 'estornar_cobranca' => 'consultar_cobrancas', 'editar_cobranca' => 'consultar_cobrancas',
        'registrar_venda' => 'consultar_vendas', 'estornar_venda' => 'consultar_vendas',
        'receber_venda' => 'consultar_vendas', 'cancelar_venda' => 'consultar_vendas',
    ];

    /** O registro que acabou de ser gravado, como a tabela de consulta o mostra (com Exportar). Falha ou ação sem consulta: nada. */
    private function registroAtualizado(Request $request, string $tool, ?int $id): ?array
    {
        $consulta = self::CONSULTA_DO_REGISTRO[$tool] ?? null;
        if ($id === null || $consulta === null) {
            return null;
        }
        try {
            // Origem 'agente': a leitura vem de uma ação do chat, não de uma consulta manual do usuário (RF06/RF07).
            $resposta = $this->aiAgentService->consultarManual($consulta, ['id' => $id], 'agente');
            if (($resposta['tipo'] ?? null) !== 'resultado_leitura' || (array) ($resposta['resultado'] ?? []) === []) {
                return null;
            }
            if (isset($resposta['consulta'])) {
                $resposta['exportar'] = $this->exportaveis->guardar($request->session(), $resposta['tool'], $resposta['consulta'], 'agente');
                unset($resposta['consulta']);
            }
        } catch (\Illuminate\Auth\AuthenticationException $e) {
            throw $e;
        } catch (\Throwable) {
            return null; // a escrita já aconteceu: ler de volta nunca derruba o Confirmar
        }

        return $resposta;
    }

    /** O id do registro que a escrita confirmada gravou (para o histórico da clínica; ver ConversaAgente::registrarResultado). */
    private function idGravado(array $resultado): ?int
    {
        $id = $resultado['resultado']['id'] ?? null;

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }
}
