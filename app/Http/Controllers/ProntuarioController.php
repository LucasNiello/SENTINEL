<?php

namespace App\Http\Controllers;

use App\Exceptions\RegraDeNegocioException;
use App\Models\Agendamento;
use App\Models\CatalogoItem;
use App\Models\Cobranca;
use App\Models\Pet;
use App\Models\Prontuario;
use App\Services\AgendaService;
use App\Services\PetService;
use App\Services\TutorService;
use App\Services\AuditoriaService;
use App\Services\CobrancaService;
use App\Services\ContextoUsuario;
use App\Services\DetalhesAuditoria;
use App\Services\ProntuarioService;
use App\Services\ReautenticacaoAdmin;
use App\Support\Front;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Atendimento do veterinário (26/11): abrir, preencher, assinar e adendar o prontuário, pela interface. Rotas próprias, FORA do
 * motor do agente: não há tool de prontuário no catálogo e a IA nunca toca nisto (o agente continua recusando prontuário).
 *
 * Regras (decisão do Lucas, 26/11): só veterinário; o dono pode porque é veterinário, e só com CRMV cadastrado. O servidor decide
 * tudo: o autor é sempre o usuário logado, o tenant é o do contexto, e a tela só recebe booleanos (pode_editar, pode_assinar,
 * pode_adendar), nunca o id do veterinário. Assinar e adendar pedem CRMV e senha (o mesmo caminho da cirurgia), com limite de tentativas.
 * O texto clínico NÃO vai para audit_logs: a auditoria leva só ids, tipo e os NOMES dos campos alterados.
 */
class ProntuarioController extends Controller
{
    public const TOOL_ABRIR = 'abrir_prontuario';

    public const TOOL_ATUALIZAR = 'atualizar_prontuario';

    public const TOOL_ASSINAR = 'assinar_prontuario';

    public const TOOL_ADENDAR = 'adendar_prontuario';

    public const TOOL_VER = 'ver_prontuario';

    public const TOOL_VINCULAR = 'vincular_prontuario';

    private const CAMPOS_CLINICOS = ['anamnese', 'exame_fisico', 'diagnostico', 'conduta'];

    public function __construct(
        private ContextoUsuario $contexto,
        private ProntuarioService $prontuarios,
        private AuditoriaService $auditoria,
        private DetalhesAuditoria $detalhes,
        private ReautenticacaoAdmin $reautenticacao,
        private CobrancaService $cobrancas,
    ) {
    }

    // ------------------------------------------------------------------ telas

    /** Novo prontuário de um pet (e, se vier, de um agendamento). Se o agendamento já tem prontuário, abre esse. */
    public function novo(Request $request)
    {
        $this->exigirAtendimento();
        $tenant = $this->contexto->tenantId();

        $petId = filter_var($request->query('pet'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $agId = filter_var($request->query('agendamento'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($petId === false, 404);

        $pet = Pet::query()->where('tenant_id', $tenant)->with(['tutor' => fn ($q) => $q->where('tenant_id', $tenant)])->findOrFail($petId);

        $agendamento = null;
        if ($agId !== false) {
            $agendamento = Agendamento::query()->where('tenant_id', $tenant)->where('pet_id', $pet->id)->with('servico')->findOrFail($agId);
            $existente = Prontuario::query()->where('tenant_id', $tenant)->where('agendamento_id', $agendamento->id)->value('id');
            if ($existente !== null) {
                return redirect('/prontuarios/'.$existente);
            }
        }

        return Front::tela('clinica.prontuario', 'Prontuario', [
            'prontuario' => null,
            'catalogo' => $this->itensParaTela($tenant),
            'encaixes' => [],
            'pet' => $this->petParaTela($pet),
            'agendamento' => $agendamento === null ? null : $this->agendamentoParaTela($agendamento),
            'tipos' => Prontuario::TIPOS,
            'permissoes' => ['editar' => true, 'assinar' => false, 'adendar' => false],
        ]);
    }

    public function mostrar(int $id)
    {
        abort_unless($this->podeLer(), 403);
        $tenant = $this->contexto->tenantId();
        $prontuario = $this->visivel($id, $tenant);

        $pet = Pet::query()->where('tenant_id', $tenant)->with(['tutor' => fn ($q) => $q->where('tenant_id', $tenant)])->findOrFail($prontuario->pet_id);
        $agendamento = $prontuario->agendamento_id === null ? null
            : Agendamento::query()->where('tenant_id', $tenant)->with('servico')->find($prontuario->agendamento_id);

        $this->auditar(self::TOOL_VER, 'consultar', $prontuario->id, [], 'sucesso', 'Prontuário aberto.');

        return Front::tela('clinica.prontuario', 'Prontuario', [
            'prontuario' => $this->paraTela($prontuario),
            'catalogo' => $this->permissoes($prontuario)['editar'] ? $this->itensParaTela($tenant) : [],
            'encaixes' => $this->encaixesParaVincular($prontuario, $tenant),
            'pet' => $this->petParaTela($pet),
            'agendamento' => $agendamento === null ? null : $this->agendamentoParaTela($agendamento),
            'tipos' => Prontuario::TIPOS,
            'permissoes' => $this->permissoes($prontuario),
        ]);
    }

    // ------------------------------------------------------------------ gravações (JSON)

    public function criar(Request $request)
    {
        $this->exigirAtendimento();
        $dados = $this->validar($request, true);
        if ($dados instanceof \Illuminate\Http\JsonResponse) {
            return $dados;
        }

        try {
            $prontuario = $this->prontuarios->abrir($dados, $this->usuarioId(), $this->contexto->tenantId());
        } catch (RegraDeNegocioException $e) {
            $this->auditar(self::TOOL_ABRIR, 'criar', null, $this->parametros($dados), 'recusado', $e->getMessage());

            return response()->json(['tipo' => 'erro', 'mensagem' => $e->getMessage()], 422);
        } catch (ModelNotFoundException) {
            return response()->json(['tipo' => 'erro', 'mensagem' => 'Pet ou agendamento não encontrado.'], 404);
        } catch (UniqueConstraintViolationException) {
            // Dois "Atender" ao mesmo tempo: a unicidade do banco segura o segundo; mensagem fixa, sem o SQL (que traria o texto clínico).
            $this->auditar(self::TOOL_ABRIR, 'criar', null, $this->parametros($dados), 'recusado', 'Este agendamento já tem um prontuário.');

            return response()->json(['tipo' => 'erro', 'mensagem' => 'Este agendamento já tem um prontuário.'], 422);
        } catch (QueryException $e) {
            return $this->erroDeBanco($e);
        }

        $this->auditar(self::TOOL_ABRIR, 'criar', $prontuario->id, $this->parametros($dados), 'sucesso', 'Prontuário aberto como rascunho.');

        return response()->json(['tipo' => 'ok', 'id' => $prontuario->id, 'url' => '/prontuarios/'.$prontuario->id, 'mensagem' => 'Rascunho salvo.']);
    }

    public function atualizar(Request $request, int $id)
    {
        $this->exigirAtendimento(self::TOOL_ATUALIZAR, 'atualizar');
        $this->visivel($id, $this->contexto->tenantId()); // rascunho alheio e outro tenant: 404, sem confirmar que o id existe
        $dados = $this->validar($request, false);
        if ($dados instanceof \Illuminate\Http\JsonResponse) {
            return $dados;
        }

        try {
            $prontuario = $this->prontuarios->atualizar($id, $dados, $this->usuarioId(), $this->contexto->tenantId());
        } catch (RegraDeNegocioException $e) {
            $this->auditar(self::TOOL_ATUALIZAR, 'atualizar', $id, $this->parametros($dados), 'recusado', $e->getMessage());

            return response()->json(['tipo' => 'erro', 'mensagem' => $e->getMessage()], 422);
        } catch (ModelNotFoundException) {
            return response()->json(['tipo' => 'erro', 'mensagem' => 'Prontuário não encontrado.'], 404);
        } catch (QueryException $e) {
            return $this->erroDeBanco($e);
        }

        $this->auditar(self::TOOL_ATUALIZAR, 'atualizar', $prontuario->id, $this->parametros($dados), 'sucesso', 'Rascunho do prontuário salvo.');

        return response()->json(['tipo' => 'ok', 'id' => $prontuario->id, 'mensagem' => 'Rascunho salvo.']);
    }

    /** Assinar: irreversível. Pede CRMV e senha do próprio veterinário (a tela ainda exige segurar 2 s). */
    public function assinar(Request $request, int $id)
    {
        $this->exigirAtendimento(self::TOOL_ASSINAR, 'assinar');
        $this->visivel($id, $this->contexto->tenantId());
        if (($negado = $this->reautenticar($request, self::TOOL_ASSINAR, $id)) !== null) {
            return $negado;
        }

        try {
            $prontuario = $this->prontuarios->assinar($id, $this->usuarioId(), $this->contexto->tenantId());
        } catch (RegraDeNegocioException $e) {
            $this->auditar(self::TOOL_ASSINAR, 'assinar', $id, [], 'recusado', $e->getMessage());

            return response()->json(['tipo' => 'erro', 'mensagem' => $e->getMessage()], 422);
        } catch (ModelNotFoundException) {
            return response()->json(['tipo' => 'erro', 'mensagem' => 'Prontuário não encontrado.'], 404);
        }

        $baixas = $prontuario->baixadosNaAssinatura;
        $this->auditar(self::TOOL_ASSINAR, 'assinar', $prontuario->id, $baixas === [] ? [] : ['estoque_baixado' => $baixas], 'sucesso', 'Prontuário assinado.');

        $cobranca = $this->gerarCobranca($prontuario->id);

        return response()->json(['tipo' => 'ok', 'id' => $prontuario->id, 'mensagem' => 'Prontuário assinado.'.$cobranca.' Para corrigir, registre um adendo.']);
    }

    /** Adendo: correção de prontuário assinado. Nasce assinado e não muda. Mesma conferência (CRMV e senha). */
    public function adendar(Request $request, int $id)
    {
        $this->exigirAtendimento(self::TOOL_ADENDAR, 'adendar');
        $this->visivel($id, $this->contexto->tenantId());
        $validador = Validator::make($request->all(), ['texto' => 'required|string|max:5000']);
        if ($validador->fails()) {
            return response()->json(['tipo' => 'erro', 'mensagem' => 'Escreva o texto do adendo (até 5000 caracteres).'], 422);
        }
        if (($negado = $this->reautenticar($request, self::TOOL_ADENDAR, $id)) !== null) {
            return $negado;
        }

        try {
            $adendo = $this->prontuarios->adendar($id, $validador->validated()['texto'], $this->usuarioId(), $this->contexto->tenantId());
        } catch (RegraDeNegocioException $e) {
            $this->auditar(self::TOOL_ADENDAR, 'adendar', $id, [], 'recusado', $e->getMessage());

            return response()->json(['tipo' => 'erro', 'mensagem' => $e->getMessage()], 422);
        } catch (ModelNotFoundException) {
            return response()->json(['tipo' => 'erro', 'mensagem' => 'Prontuário não encontrado.'], 404);
        } catch (QueryException $e) {
            return $this->erroDeBanco($e);
        }

        $this->auditar(self::TOOL_ADENDAR, 'adendar', $id, ['adendo_id' => $adendo->id], 'sucesso', 'Adendo registrado.');

        return response()->json(['tipo' => 'ok', 'id' => $id, 'mensagem' => 'Adendo registrado.']);
    }

    /** Emergência sem agendamento (07/12): liga ao encaixe, uma única vez. Sem o vínculo, o atendimento não é cobrado. */
    public function vincular(Request $request, int $id)
    {
        $this->exigirAtendimento(self::TOOL_VINCULAR, 'atualizar');
        $this->visivel($id, $this->contexto->tenantId());
        $validador = Validator::make($request->all(), ['agendamento_id' => 'required|integer|min:1']);
        if ($validador->fails()) {
            return response()->json(['tipo' => 'erro', 'mensagem' => 'Escolha o encaixe de emergência.'], 422);
        }
        $dados = ['agendamento_id' => (int) $validador->validated()['agendamento_id']];

        try {
            $this->prontuarios->vincular($id, $dados['agendamento_id'], $this->usuarioId(), $this->contexto->tenantId());
        } catch (RegraDeNegocioException $e) {
            $this->auditar(self::TOOL_VINCULAR, 'atualizar', $id, $dados, 'recusado', $e->getMessage());

            return response()->json(['tipo' => 'erro', 'mensagem' => $e->getMessage()], 422);
        } catch (ModelNotFoundException) {
            return response()->json(['tipo' => 'erro', 'mensagem' => 'Prontuário ou encaixe não encontrado.'], 404);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['tipo' => 'erro', 'mensagem' => 'Este agendamento já tem um prontuário.'], 422);
        } catch (QueryException $e) {
            return $this->erroDeBanco($e);
        }

        $this->auditar(self::TOOL_VINCULAR, 'atualizar', $id, $dados, 'sucesso', 'Prontuário vinculado ao encaixe.');

        // Emergência assinada antes do vínculo: é agora que a cobrança nasce.
        return response()->json(['tipo' => 'ok', 'id' => $id, 'mensagem' => 'Vinculado ao encaixe de emergência.'.$this->gerarCobranca($id)]);
    }

    /**
     * 08/12 (Lucas): assinou, gerou a cobrança "a receber". Roda DEPOIS de a assinatura estar gravada: se a cobrança
     * falhar, o prontuário continua assinado e a frase diz o motivo. Devolve o complemento da mensagem da tela.
     */
    private function gerarCobranca(int $prontuarioId): string
    {
        $tenant = $this->contexto->tenantId();
        $prontuario = Prontuario::query()->where('tenant_id', $tenant)->find($prontuarioId);
        if ($prontuario === null || ! $prontuario->estaAssinado()) {
            return '';
        }
        if ($prontuario->agendamento_id === null) {
            return ' Sem agendamento: a cobrança nasce quando for vinculado ao encaixe.';
        }
        $agendamento = Agendamento::query()->where('tenant_id', $tenant)->find($prontuario->agendamento_id);
        if ($agendamento?->status !== 'realizado') {
            return '';
        }
        if ($prontuario->eCortesia()) {
            return ' Nada a cobrar neste atendimento.';
        }
        $existente = Cobranca::query()->where('tenant_id', $tenant)->where('agendamento_id', $agendamento->id)->where('status', '!=', 'cancelada')->value('id');
        if ($existente !== null) {
            return " Este atendimento já tem a cobrança nº {$existente}.";
        }

        $auditar = fn (?int $id, string $resultado, string $mensagem) => $this->detalhes->com(['origem' => 'manual'], fn () => $this->auditoria->registrar(
            tool: 'cobrar_atendimento', acao: 'cobrar', entidadeTipo: 'Cobranca', entidadeId: $id,
            parametros: ['id' => $agendamento->id, 'gerada_por' => 'prontuario'],
            resultado: $resultado, mensagem: $mensagem, papel: $this->contexto->papel(), permitido: true,
        ));

        try {
            $cobranca = $this->cobrancas->cobrarAtendimento($agendamento->id, $tenant);
        } catch (RegraDeNegocioException $e) {
            $auditar(null, 'recusado', $e->getMessage());

            return ' A cobrança NÃO foi gerada: '.$e->getMessage().' Gere pela tela de Cobranças.';
        } catch (\Throwable $e) {
            report($e);
            $auditar(null, 'erro', 'Não consegui gerar a cobrança.');

            return ' A cobrança NÃO foi gerada. Gere pela tela de Cobranças.';
        }
        $auditar($cobranca->id, 'sucesso', 'Cobrança gerada pela assinatura do prontuário.');

        return " Cobrança nº {$cobranca->id} a receber.";
    }

    // ------------------------------------------------------------------ emergência

    /** 08/12 (Lucas): "Atendimento de emergência": o pet (já cadastrado ou novo), o encaixe e o prontuário de uma vez. */
    public function emergencia()
    {
        $this->exigirAtendimento();
        $tenant = $this->contexto->tenantId();

        return Front::tela('clinica.agenda', 'Emergencia', [
            'pets' => Pet::query()->where('tenant_id', $tenant)->whereNull('inativado_em')->with(['tutor' => fn ($q) => $q->where('tenant_id', $tenant)])
                ->orderBy('nome')->limit(1000)->get()
                ->map(fn (Pet $p) => ['valor' => (string) $p->id, 'rotulo' => $p->nome.' · '.($p->tutor?->nome ?? 'sem tutor').' (nº '.$p->id.')'])->all(),
            'servicos' => CatalogoItem::query()->where('tenant_id', $tenant)->where('setor', 'clinica')->where('tipo', 'servico')
                ->where('categoria', 'consulta')->whereNull('inativado_em')->orderBy('nome_comercial')->get()
                ->map(fn (CatalogoItem $i) => ['id' => $i->id, 'nome' => $i->nome_comercial])->all(),
            'especies' => Pet::ESPECIES,
        ]);
    }

    /** Tudo numa transação: ou nasce o atendimento inteiro, ou nada. Quem atende é sempre o usuário logado. */
    public function abrirEmergencia(Request $request)
    {
        $this->exigirAtendimento();
        $tenant = $this->contexto->tenantId();
        $dados = Validator::make($request->all(), [
            'pet_id' => 'nullable|integer|min:1',
            'pet_nome' => 'required_without:pet_id|nullable|string|max:255',
            'especie' => 'required_without:pet_id|nullable|in:'.implode(',', Pet::ESPECIES),
            'tutor_nome' => 'nullable|string|max:255',
            'tutor_telefone' => 'nullable|string|max:20',
            'servico_id' => 'required|integer|min:1',
        ], ['required_without' => 'Informe o nome e a espécie do animal.', 'servico_id.required' => 'Escolha o tipo de consulta.'])->validate();

        try {
            [$prontuario, $criados] = DB::transaction(function () use ($dados, $tenant) {
                $criados = [];
                $petId = isset($dados['pet_id']) ? (int) $dados['pet_id'] : null;
                if ($petId === null) {
                    $semNome = trim((string) ($dados['tutor_nome'] ?? '')) === '';
                    $tutor = app(TutorService::class)->criar([
                        // Animal sem tutor identificado: um cadastro próprio por emergência, para a recepção corrigir depois.
                        'nome' => $semNome ? 'Tutor não identificado ('.now()->format('d/m H:i').')' : trim($dados['tutor_nome']),
                        'telefone' => $dados['tutor_telefone'] ?? null,
                    ], $tenant);
                    $pet = app(PetService::class)->criar(['tutor_id' => $tutor->id, 'nome' => trim($dados['pet_nome']), 'especie' => $dados['especie']], $tenant);
                    $criados = [['criar_tutor', 'Tutor', $tutor->id], ['criar_pet', 'Pet', $pet->id]];
                    $petId = $pet->id;
                }
                $agendamento = app(AgendaService::class)->agendar(['pet_id' => $petId, 'profissional_id' => $this->usuarioId(),
                    'catalogo_item_id' => (int) $dados['servico_id'], 'inicio' => now(), 'origem' => 'encaixe_emergencia'], $tenant);
                $criados[] = ['registrar_encaixe_emergencia', 'Agendamento', $agendamento->id];
                $prontuario = $this->prontuarios->abrir(['pet_id' => $petId, 'tipo' => 'emergencia', 'agendamento_id' => $agendamento->id],
                    $this->usuarioId(), $tenant);

                return [$prontuario, $criados];
            });
        } catch (RegraDeNegocioException $e) {
            $this->auditar(self::TOOL_ABRIR, 'criar', null, [], 'recusado', $e->getMessage());

            return back()->withErrors(['emergencia' => $e->getMessage()]);
        } catch (ModelNotFoundException) {
            return back()->withErrors(['emergencia' => 'Não encontrei o pet ou o serviço escolhido.']);
        }

        foreach ($criados as [$tool, $entidade, $id]) {
            $this->detalhes->com(['origem' => 'manual'], fn () => $this->auditoria->registrar(
                tool: $tool, acao: 'criar', entidadeTipo: $entidade, entidadeId: $id, parametros: ['origem_do_registro' => 'emergencia'],
                resultado: 'sucesso', mensagem: 'Criado pelo atendimento de emergência.', papel: $this->contexto->papel(), permitido: true,
            ));
        }
        $this->auditar(self::TOOL_ABRIR, 'criar', $prontuario->id, ['tipo' => 'emergencia'], 'sucesso', 'Prontuário de emergência aberto.');

        return redirect('/prontuarios/'.$prontuario->id);
    }

    // ------------------------------------------------------------------ regras de acesso

    /** Quem ESCREVE: veterinário, ou o dono quando é veterinário (CRMV cadastrado). Domínio da clínica. */
    public function podeAtender(): bool
    {
        return $this->contexto->dominio() === 'clinica'
            && in_array($this->contexto->papel(), ['veterinario', 'dono'], true)
            && filled($this->contexto->usuario()->crmv);
    }

    /** Quem LÊ o prontuário: veterinário e dono (os papéis clínicos). */
    private function podeLer(): bool
    {
        return $this->contexto->dominio() === 'clinica' && in_array($this->contexto->papel(), ['veterinario', 'dono'], true);
    }

    private function exigirAtendimento(string $tool = self::TOOL_ABRIR, string $acao = 'criar'): void
    {
        abort_unless($this->contexto->dominio() === 'clinica', 404);
        if (! $this->podeAtender()) {
            $this->auditar($tool, $acao, null, [], 'negado', 'Só veterinário (com CRMV) atende e preenche o prontuário.', false);
            abort(403, 'Só veterinário, com CRMV cadastrado, atende e preenche o prontuário.');
        }
    }

    /** Rascunho de outro veterinário só o dono vê; o veterinário vê os assinados e os próprios. Fora disso (ou outro tenant): 404. */
    private function visivel(int $id, int $tenant): Prontuario
    {
        // Mesma resposta (404 com a mesma mensagem) para inexistente, de outro tenant ou rascunho alheio: não revela qual.
        $p = Prontuario::query()->where('tenant_id', $tenant)->with(['veterinario:id,name', 'adendos' => fn ($q) => $q->orderBy('assinado_em')->orderBy('id')])->find($id);
        if ($p === null || ($this->contexto->papel() !== 'dono' && ! $p->estaAssinado() && $p->veterinario_id !== $this->usuarioId())) {
            abort(404, 'Prontuário não encontrado.');
        }

        return $p;
    }

    /** @return array{editar: bool, assinar: bool, adendar: bool} */
    private function permissoes(Prontuario $p): array
    {
        $atende = $this->podeAtender();
        $rascunhoMeu = $atende && ! $p->estaAssinado() && $p->veterinario_id === $this->usuarioId();

        return ['editar' => $rascunhoMeu, 'assinar' => $rascunhoMeu, 'adendar' => $atende && $p->estaAssinado()];
    }

    /** Falha de banco: só a classe e o código no log (a mensagem traz o SQL com o texto clínico); resposta fixa. */
    private function erroDeBanco(QueryException $e)
    {
        Log::warning('ProntuarioController: falha de banco', ['excecao' => $e::class, 'codigo' => $e->getCode()]);

        return response()->json(['tipo' => 'erro', 'mensagem' => 'Não consegui gravar agora. Nada foi alterado. Tente de novo.'], 500);
    }

    private function usuarioId(): int
    {
        return (int) $this->contexto->usuario()->getKey();
    }

    // ------------------------------------------------------------------ entrada e saída

    /** @return array<string, mixed>|\Illuminate\Http\JsonResponse */
    private function validar(Request $request, bool $novo)
    {
        $regras = [
            'tipo' => 'required|string|in:'.implode(',', Prontuario::TIPOS),
            'anamnese' => 'nullable|string|max:10000', 'exame_fisico' => 'nullable|string|max:10000',
            'diagnostico' => 'nullable|string|max:10000', 'conduta' => 'nullable|string|max:10000',
            'entrada_em' => 'nullable|string|max:25', 'alta_em' => 'nullable|string|max:25',
            'cobrar_servico' => 'sometimes|boolean',
            'itens' => 'sometimes|array|max:50',
            'itens.*' => 'array:catalogo_item_id,quantidade,cobrar',
            'itens.*.catalogo_item_id' => 'required|integer|min:1',
            'itens.*.quantidade' => 'required|integer|min:1|max:1000',
            'itens.*.cobrar' => 'required|boolean',
        ];
        if ($novo) {
            $regras += ['pet_id' => 'required|integer|min:1', 'agendamento_id' => 'nullable|integer|min:1'];
        }
        $validador = Validator::make($request->all(), $regras);
        if ($validador->fails()) {
            return response()->json(['tipo' => 'erro', 'mensagem' => $validador->errors()->first()], 422);
        }
        $dados = $validador->validated();
        // "2026-11-26T14:30" (campo datetime-local) vira "2026-11-26 14:30"; vazio vira nulo.
        foreach (['entrada_em', 'alta_em'] as $campo) {
            if (array_key_exists($campo, $dados)) {
                $dados[$campo] = ($dados[$campo] === null || trim((string) $dados[$campo]) === '') ? null : str_replace('T', ' ', trim((string) $dados[$campo]));
            }
        }

        return $dados;
    }

    /** CRMV e senha do próprio usuário. Devolve a resposta de recusa (e audita) ou null se conferiu. */
    private function reautenticar(Request $request, string $tool, int $id)
    {
        $resultado = $this->reautenticacao->autorizarComCrmv($request->input('crmv'), $request->input('senha'));
        if (isset($resultado['admin'])) {
            return null;
        }

        [$status, $mensagem] = match ($resultado['falha'] ?? 'invalido') {
            'limite' => [429, 'Muitas tentativas com o CRMV ou a senha errados. Aguarde um minuto. Nada foi gravado.'],
            'faltando' => [403, 'Informe o seu CRMV e a sua senha. Nada foi gravado.'],
            default => [403, 'CRMV ou senha inválidos. Nada foi gravado.'],
        };
        $this->auditar($tool, $tool === self::TOOL_ASSINAR ? 'assinar' : 'adendar', $id, [], 'negado', 'CRMV e senha não conferiram.', false);

        return response()->json(['tipo' => 'erro', 'mensagem' => $mensagem], $status);
    }

    /** A auditoria leva ids, o tipo e os NOMES dos campos clínicos mexidos; nunca o texto. */
    private function parametros(array $dados): array
    {
        return array_filter([
            'pet_id' => $dados['pet_id'] ?? null, 'agendamento_id' => $dados['agendamento_id'] ?? null, 'tipo' => $dados['tipo'] ?? null,
            'campos_preenchidos' => array_values(array_filter(self::CAMPOS_CLINICOS, fn ($c) => filled($dados[$c] ?? null))),
            // Só ids, quantidade e o sim/não (07/12): nunca nome nem texto.
            'cobrar_servico' => isset($dados['cobrar_servico']) ? ($dados['cobrar_servico'] ? 'sim' : 'nao') : null,
            'itens' => array_map(fn (array $i) => ['catalogo_item_id' => (int) $i['catalogo_item_id'], 'quantidade' => (int) $i['quantidade'], 'cobrar' => $i['cobrar'] ? 'sim' : 'nao'], $dados['itens'] ?? []),
        ], fn ($v) => $v !== null && $v !== []);
    }

    private function auditar(string $tool, string $acao, ?int $id, array $parametros, string $resultado, string $mensagem, bool $permitido = true): void
    {
        $this->detalhes->com(['origem' => 'manual'], fn () => $this->auditoria->registrar(
            tool: $tool, acao: $acao, entidadeTipo: 'Prontuario', entidadeId: $id, parametros: $parametros,
            resultado: $resultado, mensagem: $mensagem, papel: $this->contexto->papel(), permitido: $permitido,
        ));
    }

    /** @return array<string, mixed> */
    private function paraTela(Prontuario $p): array
    {
        $dt = fn ($v) => $v?->format('Y-m-d\TH:i');

        return [
            'id' => $p->id, 'tipo' => $p->tipo, 'data' => $p->created_at?->format('d/m/Y H:i'), 'veterinario' => $p->veterinario?->name,
            'assinado' => $p->estaAssinado(), 'assinado_em' => $p->assinado_em?->format('d/m/Y H:i'),
            'assinado_por' => $p->assinado_por_nome ? $p->assinado_por_nome.($p->assinado_por_crmv ? ' (CRMV '.$p->assinado_por_crmv.')' : '') : null,
            'entrada_em' => $dt($p->entrada_em), 'alta_em' => $dt($p->alta_em),
            'cobrar_servico' => $p->cobrar_servico !== false,
            // Sem preço (§7.1): só o que foi usado, a quantidade e se cobra.
            'itens' => $p->itens()->orderBy('id')->get()->map(fn ($i) => [
                'catalogo_item_id' => $i->catalogo_item_id, 'nome' => $i->nomeNoLancamento(), 'quantidade' => $i->quantidade, 'cobrar' => $i->cobrar !== false,
            ])->values()->all(),
            'anamnese' => $p->anamnese, 'exame_fisico' => $p->exame_fisico, 'diagnostico' => $p->diagnostico, 'conduta' => $p->conduta,
            'adendos' => $p->adendos->map(fn ($a) => [
                'autor' => $a->autor_nome ? $a->autor_nome.($a->autor_crmv ? ' (CRMV '.$a->autor_crmv.')' : '') : null,
                'texto' => $a->texto, 'em' => $a->assinado_em?->format('d/m/Y H:i'),
            ])->values()->all(),
        ];
    }

    /** Itens ativos da clínica para escolher, sem preço. */
    private function itensParaTela(int $tenant): array
    {
        return CatalogoItem::query()->where('tenant_id', $tenant)->where('setor', 'clinica')->whereNull('inativado_em')
            ->orderBy('nome_comercial')->get(['id', 'nome_comercial'])
            ->map(fn (CatalogoItem $i) => ['id' => $i->id, 'nome' => $i->nome_comercial])->all();
    }

    /** Encaixes de emergência do mesmo pet e veterinário ainda sem prontuário (só quando este não tem agendamento). */
    private function encaixesParaVincular(Prontuario $p, int $tenant): array
    {
        if ($p->agendamento_id !== null || ! $this->podeAtender()) {
            return [];
        }

        return Agendamento::query()->where('tenant_id', $tenant)->where('pet_id', $p->pet_id)->where('profissional_id', $p->veterinario_id)
            ->where('origem', 'encaixe_emergencia')->whereNotIn('status', Agendamento::STATUS_LIVRES)
            ->whereNotIn('id', Prontuario::query()->where('tenant_id', $tenant)->whereNotNull('agendamento_id')->select('agendamento_id'))
            ->with('servico')->orderByDesc('inicio')->limit(10)->get()
            ->map(fn (Agendamento $a) => $this->agendamentoParaTela($a))->all();
    }

    /** @return array<string, mixed> */
    private function petParaTela(Pet $pet): array
    {
        return ['id' => $pet->id, 'nome' => $pet->nome, 'especie' => $pet->especie, 'tutor' => $pet->tutor?->nome, 'arquivado' => $pet->inativado_em !== null];
    }

    /** @return array<string, mixed> */
    private function agendamentoParaTela(Agendamento $a): array
    {
        return ['id' => $a->id, 'horario' => $a->inicio->format('d/m/Y H:i'), 'servico' => $a->servico?->nome_comercial, 'status' => $a->status];
    }
}
