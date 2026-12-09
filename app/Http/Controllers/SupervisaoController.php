<?php

namespace App\Http\Controllers;

use App\Exceptions\RegraDeNegocioException;
use App\Models\User;
use App\Services\AuditoriaService;
use App\Services\ContextoUsuario;
use App\Services\DetalhesAuditoria;
use App\Services\EquipeService;
use App\Services\SupervisaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

/**
 * Item I (clínica vet), em JSON; a tela /supervisao (TelasController::supervisao) chama estas rotas. T1 (14/11): o dono
 * lista, marca e desmarca os supervisores de setor; o Administrador (papel 'admin' do tenant da clínica) lista o dono e
 * os supervisores. O Administrador e o dono (Bloco B de 15/11) geram o PIN (confirmando a própria senha de login) e o
 * revogam. Papel, tenant e "quem" vêm sempre do
 * ContextoUsuario, nunca do corpo. O código gerado sai UMA vez, na resposta do "gerar" (sem cache), e nunca vai para
 * a sessão, o log, a auditoria nem outra resposta; a senha também não. A escrita e a auditoria do sucesso ficam na
 * mesma transação; a negação e a recusa também são auditadas (a listagem só audita a negação). O SupervisaoService
 * reconfere o dono, o Administrador e o tenant.
 */
class SupervisaoController extends Controller
{
    /** Tentativas de conferir a senha de login de quem gera um PIN (Administrador ou dono), por pessoa, a cada JANELA_PIN_S. */
    private const LIMITE_PIN = 5;

    private const JANELA_PIN_S = 600;

    private const SO_QUEM_GERE_PIN = 'Só o dono e o Administrador geram e revogam PIN.';

    private const SO_QUEM_GERE_PIN_E_CONTAS = 'Só o dono e o Administrador ligam e desligam contas.';

    private const SO_QUEM_CUIDA_DA_EQUIPE = 'Só o dono e o Administrador cuidam da equipe.';

    public function __construct(
        private ContextoUsuario $contexto,
        private SupervisaoService $supervisao,
        private AuditoriaService $auditoria,
        private EquipeService $equipe,
    ) {
    }

    /**
     * GET /supervisao/supervisores: para o dono, os usuários do tenant (para marcar o setor); para o Administrador, só
     * quem pode ter PIN (o dono e os supervisores). Nunca o hash nem o e-mail; só se tem PIN.
     */
    public function listar(Request $request): JsonResponse
    {
        if ($resposta = $this->barrar('listar_supervisores', 'consultar', null, ['dono', 'admin'])) {
            return $resposta;
        }

        // 01/12: a lista tem três situações (ativos, arquivados, excluídos = lixeira); fora delas vale "ativos".
        $situacao = in_array($request->query('situacao'), EquipeService::SITUACOES, true) ? (string) $request->query('situacao') : 'ativos';

        // 26/11: o Administrador/RH vê a equipe toda (para ligar e desligar contas); o PIN continua só de quem pode
        // ter ("pode_pin"). "ativo" e "pode_ativar" dizem o estado da conta e se este usuário pode ser ligado/desligado.
        // 01/12: "pode_gerir" diz se o gestor pode editar, arquivar e excluir a pessoa (nunca a si, nem o dono; admin só o dono).
        $eu = $this->contexto->usuario();
        $usuarios = $this->equipe->listar($situacao, $this->contexto->tenantId())
            ->map(fn (User $u) => [...($situacao === 'excluidos' ? ['impedimento_apagar' => EquipeService::motivoParaNaoApagar($u)] : []), 'id' => $u->id, 'nome' => $u->name, 'email' => $u->email, 'crmv' => $u->crmv, 'telefone' => (string) $u->telefone, 'papel' => $u->papel,
                'supervisor_setor' => $u->supervisor_setor, 'tem_pin' => $u->pin_autorizacao !== null,
                'pode_pin' => SupervisaoService::podeTerPin($u), 'ativo' => $u->ativo !== false,
                'arquivado' => $u->arquivado_em !== null, 'excluido_em' => $u->deleted_at?->format('Y-m-d'),
                'restaurar_ate' => $u->deleted_at?->copy()->addDays((int) config('sentinel.retencao_lixeira_dias'))->format('Y-m-d'),
                'pode_ativar' => $u->papel !== 'dono' && (int) $u->id !== (int) $eu->id && ($u->papel !== 'admin' || $eu->papel === 'dono'),
                'pode_gerir' => $u->papel !== 'dono' && (int) $u->id !== (int) $eu->id && ($u->papel !== 'admin' || $eu->papel === 'dono')])
            ->values()->all();

        return response()->json(['tipo' => 'lista', 'situacao' => $situacao, 'usuarios' => $usuarios,
            'papeis_cadastraveis' => $this->equipe->papeisDoGestor($eu)]);
    }

    /**
     * POST /supervisao/usuarios {name, email, papel, crmv?, senha_atual}: cadastra um funcionário. A senha provisória sai UMA
     * vez na resposta (no-store); o tenant e quem cadastra vêm do servidor. Só o dono cria Administrador.
     */
    public function criarUsuario(Request $request): JsonResponse
    {
        if ($resposta = $this->barrar('criar_usuario', 'criar', null, ['dono', 'admin'], self::SO_QUEM_CUIDA_DA_EQUIPE)) {
            return $resposta;
        }
        $validador = Validator::make($request->all(), [
            'name' => 'required|string|max:120', 'email' => 'required|string|max:190', 'papel' => 'required|string|max:20',
            'crmv' => 'nullable|string|max:20', 'senha_atual' => 'required|string|max:255',
        ], ['*' => 'Preencha nome, e-mail e papel, e informe a sua senha de login.']);
        if ($validador->fails()) {
            return $this->erro(422, 'AI_VALIDATION_ERROR', 'validation_error', $validador->errors()->first());
        }
        $dados = $validador->validated();
        if ($resposta = $this->conferirSenhaDoGestor('criar_usuario', null, $dados['senha_atual'])) {
            return $resposta;
        }

        $gestor = $this->contexto->usuario();
        $criado = null;
        $resposta = $this->executar('criar_usuario', null, ['papel' => $dados['papel']], function () use (&$criado) {
            return 'Funcionário '.$criado['usuario']->name.' cadastrado.';
        }, function () use ($dados, $gestor, &$criado) {
            $criado = $this->equipe->criar($dados, $gestor->id, $this->contexto->tenantId());

            return (int) $criado['usuario']->id;
        });

        return $this->comSenhaProvisoria($resposta, $criado);
    }

    /**
     * POST /supervisao/usuarios/{id} {name, email, papel, crmv?, senha_atual}: altera nome, e-mail (o login), papel e CRMV. Pede a senha
     * de login de quem age (trocar o e-mail muda quem entra na conta). Trocar o papel zera o setor e o PIN. A auditoria guarda o antes.
     */
    public function editarUsuario(Request $request, int $id): JsonResponse
    {
        if ($resposta = $this->barrar('editar_usuario', 'atualizar', $id, ['dono', 'admin'], self::SO_QUEM_CUIDA_DA_EQUIPE)) {
            return $resposta;
        }
        $validador = Validator::make($request->all(), [
            'name' => 'required|string|max:120', 'email' => 'required|string|max:190', 'papel' => 'required|string|max:20', 'crmv' => 'nullable|string|max:20',
            'telefone' => 'nullable|string|max:20',
        ], ['*' => 'Preencha o nome, o e-mail e o papel.']);
        if ($validador->fails()) {
            return $this->erro(422, 'AI_VALIDATION_ERROR', 'validation_error', $validador->errors()->first());
        }
        $dados = $validador->validated();
        // 07/12 (decisão do Lucas): editar o cadastro não pede mais a senha de login; só dono e Administração chegam aqui (barrar acima).
        $gestor = $this->contexto->usuario();
        $antes = User::query()->where('tenant_id', $this->contexto->tenantId())->whereKey($id)->first(['name', 'email', 'papel', 'crmv']);

        return $this->executar('editar_usuario', $id,
            ['papel' => $dados['papel'], 'papel_anterior' => $antes?->papel, 'nome_anterior' => $antes?->name, 'email_anterior' => $antes?->email, 'crmv_anterior' => $antes?->crmv],
            fn () => $this->nome($id).': cadastro atualizado.',
            fn () => $this->equipe->editar($id, $dados, $gestor->id, $this->contexto->tenantId()));
    }

    /** POST /supervisao/usuarios/{id}/senha {senha_atual}: senha provisória nova (uma vez) e derruba as sessões da pessoa. */
    public function redefinirSenha(Request $request, int $id): JsonResponse
    {
        if ($resposta = $this->barrar('redefinir_senha_usuario', 'atualizar', $id, ['dono', 'admin'], self::SO_QUEM_CUIDA_DA_EQUIPE)) {
            return $resposta;
        }
        if ($resposta = $this->exigirSenha($request, 'redefinir_senha_usuario', $id)) {
            return $resposta;
        }

        $gestor = $this->contexto->usuario();
        $criado = null;
        $resposta = $this->executar('redefinir_senha_usuario', $id, [], fn () => 'Senha provisória gerada para '.$this->nome($id).'.',
            function () use ($id, $gestor, &$criado) {
                $criado = $this->equipe->redefinirSenha($id, $gestor->id, $this->contexto->tenantId());
            });

        return $this->comSenhaProvisoria($resposta, $criado);
    }

    public function arquivarUsuario(int $id): JsonResponse
    {
        return $this->acaoNaEquipe('arquivar_usuario', 'arquivar', $id, null, 'foi arquivado e perdeu o acesso.',
            fn (int $gestorId, int $tenant) => $this->equipe->arquivar($id, $gestorId, $tenant));
    }

    public function desarquivarUsuario(int $id): JsonResponse
    {
        return $this->acaoNaEquipe('desarquivar_usuario', 'atualizar', $id, null, 'voltou à lista com a conta desligada; ligue a conta quando for o caso.',
            fn (int $gestorId, int $tenant) => $this->equipe->desarquivar($id, $gestorId, $tenant));
    }

    /** POST /supervisao/usuarios/{id}/excluir: vai para a lixeira (90 dias). 07/12 (Lucas): sem senha; a tela exige segurar 2 s. */
    public function excluirUsuario(Request $request, int $id): JsonResponse
    {
        return $this->acaoNaEquipe('excluir_usuario', 'excluir', $id, null, 'foi para a lixeira e perdeu o acesso (dá para restaurar em 90 dias).',
            fn (int $gestorId, int $tenant) => $this->equipe->excluir($id, $gestorId, $tenant));
    }

    public function restaurarUsuario(Request $request, int $id): JsonResponse
    {
        return $this->acaoNaEquipe('restaurar_usuario', 'restaurar', $id, null, 'foi restaurado com a conta desligada.',
            fn (int $gestorId, int $tenant) => $this->equipe->restaurar($id, $gestorId, $tenant), true);
    }

    public function excluirUsuarioDeVez(Request $request, int $id): JsonResponse
    {
        $nome = User::onlyTrashed()->where('tenant_id', $this->contexto->tenantId())->whereKey($id)->value('name');

        return $this->acaoNaEquipe('excluir_definitivo_usuario', 'excluir_definitivo', $id, null, 'foi apagado de vez.',
            fn (int $gestorId, int $tenant) => $this->equipe->excluirDeVez($id, $gestorId, $tenant), true, $nome);
    }

    /**
     * Ações sobre uma pessoa da equipe: barra quem não é dono/Administrador, pede a senha de login de quem age (só quando $request
     * vem; desde 07/12 nenhuma das chamadas atuais manda: excluir, restaurar e apagar de vez confiam no segurar 2 s da tela), executa e audita na mesma transação. $naLixeira: o nome vem da lixeira (excluir de vez, restaurar).
     */
    private function acaoNaEquipe(string $tool, string $acao, int $id, ?Request $request, string $fim, callable $operacao, bool $naLixeira = false, ?string $nomeFixo = null): JsonResponse
    {
        if ($resposta = $this->barrar($tool, $acao, $id, ['dono', 'admin'], self::SO_QUEM_CUIDA_DA_EQUIPE)) {
            return $resposta;
        }
        if ($request !== null && ($resposta = $this->exigirSenha($request, $tool, $id))) {
            return $resposta;
        }
        $gestor = $this->contexto->usuario();
        $nome = $nomeFixo ?? $this->nome($id, $naLixeira);

        return $this->executar($tool, $id, [], fn () => $nome.' '.$fim, fn () => $operacao($gestor->id, $this->contexto->tenantId()));
    }

    /** Valida o campo "senha_atual" do corpo e confere com a senha de login de quem age (com o mesmo teto de tentativas do PIN). */
    private function exigirSenha(Request $request, string $tool, ?int $id): ?JsonResponse
    {
        $validador = Validator::make($request->all(), ['senha_atual' => 'required|string|max:255'], ['senha_atual.*' => 'Informe a sua senha de login.']);
        if ($validador->fails()) {
            return $this->erro(422, 'AI_VALIDATION_ERROR', 'validation_error', $validador->errors()->first());
        }

        return $this->conferirSenhaDoGestor($tool, $id, $validador->validated()['senha_atual']);
    }

    /**
     * Quem pegou a sessão aberta não faz nada sensível sem a senha. A tentativa conta ANTES de conferir (incremento atômico, como
     * no ReautenticacaoAdmin): rajadas em paralelo não passam do teto. Barrada ou acertada, devolve. A chave mantém o nome antigo
     * ("pin-admin"), mas o contador é por pessoa: vale para o Administrador e para o dono, em todas as ações que pedem a senha.
     */
    private function conferirSenhaDoGestor(string $tool, ?int $id, string $senha): ?JsonResponse
    {
        $gestor = $this->contexto->usuario();
        $chave = 'pin-admin:'.$gestor->id;
        if (RateLimiter::hit($chave, self::JANELA_PIN_S) > self::LIMITE_PIN) {
            $this->devolverTentativa($chave);
            $this->auditar($tool, $id, [], 'negado', 'Muitas tentativas de senha: ação bloqueada por alguns minutos.', false);

            return $this->erro(429, 'AI_RATE_LIMIT', 'rate_limit', 'Muitas tentativas. Aguarde alguns minutos.');
        }

        if (! Hash::check($senha, (string) $gestor->password)) {
            $this->auditar($tool, $id, [], 'negado', 'Senha de login de quem age não confere.', false);

            return $this->erro(403, 'AI_REAUTH_FAILED', 'authorization_error', 'A senha de login não confere.');
        }
        $this->devolverTentativa($chave);

        return null;
    }

    /** Entrega a senha provisória só se a gravação e a auditoria foram confirmadas; nunca em log, auditoria ou outra resposta. */
    private function comSenhaProvisoria(JsonResponse $resposta, ?array $criado): JsonResponse
    {
        if ($criado === null || $resposta->getStatusCode() !== 200) {
            return $resposta;
        }

        return response()->json(['tipo' => 'sucesso', 'mensagem' => $resposta->getData(true)['mensagem'], 'senha_provisoria' => $criado['senha'], 'para' => $criado['usuario']->name])
            ->header('Cache-Control', 'no-store');
    }

    /** POST /supervisao/supervisores/{id} {setor: clinica|petshop|null}: null desmarca (e zera o PIN, no service). Só o dono. */
    public function marcar(Request $request, int $id): JsonResponse
    {
        if ($resposta = $this->barrar('marcar_supervisor', 'atualizar', $id, ['dono', 'admin'])) {
            return $resposta;
        }

        $validador = Validator::make($request->all(), ['setor' => 'present|nullable|string|in:clinica,petshop'],
            ['setor.*' => 'Informe o setor "clinica" ou "petshop", ou vazio (null) para desmarcar.']);
        if ($validador->fails()) {
            return $this->erro(422, 'AI_VALIDATION_ERROR', 'validation_error', $validador->errors()->first());
        }
        $setor = $validador->validated()['setor'];

        // nº 6-4: a auditoria diz de qual setor a pessoa saiu (desmarcar gravava só "setor: null"), e remarcar no
        // mesmo setor diz que nada mudou. Leitura só do tenant: usuário de fora continua "não encontrado" no service.
        $anterior = User::query()->where('tenant_id', $this->contexto->tenantId())->whereKey($id)->value('supervisor_setor');
        $semMudanca = $anterior === $setor;

        return $this->executar('marcar_supervisor', $id, ['setor' => $setor, 'setor_anterior' => $anterior],
            $semMudanca ? 'Sem mudança: o usuário já estava nesse setor.' : 'Supervisor atualizado.',
            fn () => $this->supervisao->marcarSupervisor($id, $setor, $this->contexto->usuario()->id, $this->contexto->tenantId()));
    }

    /**
     * POST /supervisao/pins/{id}/gerar {senha_atual}: o Administrador ou o dono, confirmando a própria senha de login. Devolve o
     * código UMA vez ("pin"), com Cache-Control: no-store; a auditoria diz para quem e por quem, nunca o código.
     */
    public function gerarPin(Request $request, int $id): JsonResponse
    {
        if ($resposta = $this->barrar('gerar_pin', 'atualizar', $id, ['dono', 'admin'], self::SO_QUEM_GERE_PIN)) {
            return $resposta;
        }
        $gestor = $this->contexto->usuario();

        $validador = Validator::make($request->all(), ['senha_atual' => 'required|string|max:255'],
            ['senha_atual.*' => 'Informe a sua senha de login para gerar o PIN.']);
        if ($validador->fails()) {
            return $this->erro(422, 'AI_VALIDATION_ERROR', 'validation_error', $validador->errors()->first());
        }

        if ($resposta = $this->conferirSenhaDoGestor('gerar_pin', $id, $validador->validated()['senha_atual'])) {
            return $resposta;
        }

        $codigo = null;
        $resposta = $this->executar('gerar_pin', $id, [], fn () => 'PIN gerado para '.$this->nome($id).' por '.$gestor->name.'.',
            function () use ($id, $gestor, &$codigo) {
                $codigo = $this->supervisao->gerarPin($id, $gestor->id, $this->contexto->tenantId());
            });

        // Só entrega o código se a gravação e a auditoria foram confirmadas (cosmético 2 da 1ª passada).
        if ($codigo === null || $resposta->getStatusCode() !== 200) {
            return $resposta;
        }

        return response()->json(['tipo' => 'sucesso', 'mensagem' => $resposta->getData(true)['mensagem'], 'pin' => $codigo])
            ->header('Cache-Control', 'no-store');
    }

    /** POST /supervisao/pins/{id}/revogar: o Administrador ou o dono; zera o PIN (a pessoa deixa de autorizar até ganhar outro). */
    public function revogarPin(int $id): JsonResponse
    {
        if ($resposta = $this->barrar('revogar_pin', 'atualizar', $id, ['dono', 'admin'], self::SO_QUEM_GERE_PIN)) {
            return $resposta;
        }
        $gestor = $this->contexto->usuario();

        return $this->executar('revogar_pin', $id, [], fn () => 'PIN revogado para '.$this->nome($id).' por '.$gestor->name.'.',
            fn () => $this->supervisao->revogarPin($id, $gestor->id, $this->contexto->tenantId()));
    }

    /**
     * POST /supervisao/usuarios/{id}/ativo {ativo: true|false}: liga ou desliga a conta de um funcionário. Função
     * administrativa (26/11): só o Administrador/RH; o dono dá a ordem. Auditado em todo desfecho.
     */
    public function definirAtivo(Request $request, int $id): JsonResponse
    {
        if ($resposta = $this->barrar('alterar_ativo_usuario', 'atualizar', $id, ['dono', 'admin'], self::SO_QUEM_GERE_PIN_E_CONTAS)) {
            return $resposta;
        }

        $validador = Validator::make($request->all(), ['ativo' => 'required|boolean'],
            ['ativo.*' => 'Informe se a conta fica ativa (true) ou inativa (false).']);
        if ($validador->fails()) {
            return $this->erro(422, 'AI_VALIDATION_ERROR', 'validation_error', $validador->errors()->first());
        }
        $ativo = $request->boolean('ativo');
        $gestor = $this->contexto->usuario();

        // Como no marcar (nº 6-4): a auditoria guarda o estado de ANTES (inclusive o setor e o PIN que desligar zera) e diz
        // "Sem mudança" quando a conta já estava assim (ex.: desligada em outra aba). Leitura só do tenant.
        $antes = User::query()->where('tenant_id', $this->contexto->tenantId())->whereKey($id)->first(['ativo', 'supervisor_setor', 'pin_autorizacao']);
        $anterior = $antes === null ? null : $antes->ativo !== false;
        $parametros = ['ativo' => $ativo, 'ativo_anterior' => $anterior]
            + ($antes === null ? [] : ['setor_anterior' => $antes->supervisor_setor, 'tinha_pin' => $antes->pin_autorizacao !== null]);
        $semMudanca = $anterior === $ativo;

        return $this->executar('alterar_ativo_usuario', $id, $parametros,
            fn () => $semMudanca ? 'Sem mudança: '.$this->nome($id).' já estava '.($ativo ? 'ativa.' : 'inativa.')
                : $this->nome($id).($ativo ? ' foi ativada.' : ' foi desativada. A pessoa perde o acesso agora.'),
            fn () => $this->supervisao->definirAtivo($id, $ativo, $gestor->id, $this->contexto->tenantId()));
    }

    /** Nome de um usuário do tenant, para a frase da auditoria (fora do tenant: só o número). */
    private function nome(int $id, bool $naLixeira = false): string
    {
        $consulta = $naLixeira ? User::onlyTrashed() : User::query();

        return (string) ($consulta->where('tenant_id', $this->contexto->tenantId())->whereKey($id)->value('name') ?? '#'.$id);
    }

    private function devolverTentativa(string $chave): void
    {
        if (RateLimiter::attempts($chave) > 0) {
            RateLimiter::decrement($chave, self::JANELA_PIN_S);
        }
    }

    /**
     * Só na clínica (fora dela, 404) e só para quem a rota admite: o dono ('dono') e/ou o Administrador ('admin');
     * qualquer outro papel recebe 403, auditado.
     *
     * @param  string[]  $quem
     */
    private function barrar(string $tool, string $acao, ?int $id, array $quem, ?string $recusa = null): ?JsonResponse
    {
        if ($this->contexto->dominio() !== 'clinica') {
            return $this->erro(404, 'AI_NOT_FOUND', 'not_found', 'Recurso não encontrado.');
        }

        $pode = (in_array('dono', $quem, true) && $this->contexto->ehDono())
            || (in_array('admin', $quem, true) && $this->contexto->ehAdminDaClinica());

        if (! $pode) {
            $mensagem = $recusa ?? match (true) {
                $quem === ['admin'] => 'Só o Administrador gera e revoga PIN.',
                $quem === ['dono'] => 'Só o dono marca supervisores.',
                default => 'Só o dono e o Administrador gerenciam a supervisão.',
            };
            $this->auditar($tool, $id, [], 'negado', $mensagem, false, $acao);

            return $this->erro(403, 'AI_FORBIDDEN', 'authorization_error', $mensagem);
        }

        return null;
    }

    /** @param  string|\Closure(): string  $sucesso  a frase do sucesso (calculada depois da ação, dentro da transação) */
    private function executar(string $tool, ?int $id, array $parametros, string|\Closure $sucesso, callable $acao): JsonResponse
    {
        try {
            $mensagem = DB::transaction(function () use ($tool, $id, $parametros, $sucesso, $acao) {
                // A ação pode devolver o id do registro criado (cadastro): é o que a auditoria grava como entidade.
                $retorno = $acao();
                $mensagem = is_string($sucesso) ? $sucesso : $sucesso();
                $this->auditar($tool, is_int($retorno) ? $retorno : $id, $parametros, 'sucesso', $mensagem, true);

                return $mensagem;
            });
        } catch (RegraDeNegocioException $e) {
            $this->auditar($tool, $id, $parametros, 'recusado', $e->getMessage(), true);

            return $this->erro(422, 'AI_BUSINESS_RULE', 'business_rule', $e->getMessage());
        } catch (\Illuminate\Database\QueryException $e) {
            // Só o cadastro e a edição têm índice único em jogo (e-mail e CRMV): a corrida de dois cadastros iguais vira recusa
            // auditada, sem 500 nem corpo da requisição. Qualquer outro erro do banco (deadlock, coluna faltando) é reportado
            // e não ganha uma explicação falsa.
            $duplicidade = in_array($tool, ['criar_usuario', 'editar_usuario'], true)
                && (str_contains($e->getMessage(), 'Duplicate entry') || str_contains($e->getMessage(), 'UNIQUE constraint failed'));
            if ($duplicidade) {
                $mensagem = 'Não consegui gravar: já existe uma conta com este e-mail ou CRMV. Nada foi gravado.';
                $this->auditar($tool, $id, $parametros, 'recusado', $mensagem, true);

                return $this->erro(422, 'AI_BUSINESS_RULE', 'business_rule', $mensagem);
            }
            report($e);
            $mensagem = 'Não consegui gravar. Nada foi gravado.';
            $this->auditar($tool, $id, $parametros, 'erro', $mensagem, true);

            return $this->erro(500, 'AI_INTERNAL_ERROR', 'internal_error', $mensagem);
        }

        return response()->json(['tipo' => 'sucesso', 'mensagem' => $mensagem]);
    }

    private function auditar(string $tool, ?int $id, array $parametros, string $resultado, string $mensagem, bool $permitido, string $acao = 'atualizar'): void
    {
        // Ação de tela, fora do agente: origem "manual", como na auditoria (ConsultaAuditoria).
        app(DetalhesAuditoria::class)->com(['origem' => 'manual'], fn () => $this->auditoria->registrar(
            $tool, $acao, 'User', $id, $parametros, $resultado, $mensagem, $this->contexto->papel(), $permitido,
        ));
    }

    private function erro(int $status, string $codigo, string $categoria, string $mensagem): JsonResponse
    {
        return response()->json(['tipo' => $status === 403 ? 'negado' : 'erro', 'categoria' => $categoria, 'codigo' => $codigo,
            'http_status' => $status, 'mensagem' => $mensagem], $status);
    }
}
