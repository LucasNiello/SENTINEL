<?php

namespace App\Http\Controllers;

use App\Models\CategoriaLancamento;
use App\Models\Lancamento;
use App\Services\AuditoriaService;
use App\Services\ContextoUsuario;
use App\Services\DetalhesAuditoria;
use App\Services\ResultadosClinica;
use App\Support\Front;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * 08/12 (Lucas): despesas do HarasVet, por setor. Só o dono e a Administração (que administra o dinheiro). Fora do motor
 * do agente, como o prontuário: a IA não lança despesa. Toda gravação e toda negação vão para a auditoria.
 * Excluir manda para a Lixeira (90 dias); ver, restaurar e apagar de vez lá é do dono, sem senha (decisão do Lucas, 08/12).
 */
class DespesaController extends Controller
{
    private const POR_PAGINA = 20;

    private const SETORES = ['clinica' => 'Clínica', 'petshop' => 'Petshop'];

    public function __construct(private ContextoUsuario $contexto, private AuditoriaService $auditoria, private DetalhesAuditoria $detalhes) {}

    public function mostrar(Request $request)
    {
        $this->exigirGestao('consultar_despesas', 'consultar');
        abort_unless(Front::react(), 404);
        $tenant = $this->contexto->tenantId();
        $texto = fn (string $chave) => is_string($request->query($chave)) ? trim($request->query($chave)) : '';
        $filtros = ['busca' => mb_substr($texto('busca'), 0, 100), 'setor' => array_key_exists($texto('setor'), self::SETORES) ? $texto('setor') : '',
            'de' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $texto('de')) === 1 ? $texto('de') : '', 'ate' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $texto('ate')) === 1 ? $texto('ate') : ''];

        $consulta = $this->despesas($tenant)
            ->when($filtros['busca'] !== '', fn ($q) => $q->whereRaw("descricao like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filtros['busca']).'%']))
            ->when($filtros['setor'] !== '', fn ($q) => $q->where('setor', $filtros['setor']))
            ->when($filtros['de'] !== '', fn ($q) => $q->whereDate('data', '>=', $filtros['de']))
            ->when($filtros['ate'] !== '', fn ($q) => $q->whereDate('data', '<=', $filtros['ate']));
        $soma = (int) round(((float) (clone $consulta)->sum('valor')) * 100);
        $pagina = (clone $consulta)->with('categoriaLancamento')->orderByDesc('data')->orderByDesc('id')
            ->paginate(self::POR_PAGINA, ['*'], 'pagina', max(1, (int) $texto('pagina')));

        $this->auditar('consultar_despesas', 'consultar', null, array_filter($filtros), 'sucesso', 'Despesas consultadas.');

        return Front::tela('clinica.resultados', 'Despesas', [
            'filtros' => $filtros,
            'total' => ResultadosClinica::reais($soma),
            'linhas' => $pagina->getCollection()->map(fn (Lancamento $l) => [
                'id' => $l->id, 'data' => $l->data?->format('d/m/Y'), 'descricao' => $l->descricao, 'categoria' => $l->categoriaLancamento?->nome,
                'setor' => self::SETORES[$l->getAttribute('setor')] ?? '—', 'valor' => ResultadosClinica::reais((int) round(((float) $l->valor) * 100)),
                // o que o botão Editar devolve ao formulário
                'form' => ['descricao' => $l->descricao, 'valor' => number_format((float) $l->valor, 2, ',', '.'), 'data' => $l->data?->toDateString(),
                    'categoria' => (string) $l->categoriaLancamento?->nome, 'setor' => (string) $l->getAttribute('setor')],
            ])->all(),
            'paginacao' => ['pagina' => $pagina->currentPage(), 'paginas' => $pagina->lastPage(), 'total' => $pagina->total(),
                'de' => $pagina->firstItem() ?? 0, 'ate' => $pagina->lastItem() ?? 0],
            'categorias' => CategoriaLancamento::query()->where('tenant_id', $tenant)->where('tipo', 'despesa')->orderBy('nome')->pluck('nome')->unique()->values()->all(),
            'setores' => self::SETORES,
            'hoje' => now()->toDateString(),
        ]);
    }

    public function criar(Request $request)
    {
        $this->exigirGestao('registrar_despesa', 'criar');
        $dados = $this->validar($request);
        // Gravação e auditoria juntas: sem a linha na auditoria, nada muda (vale para as demais abaixo).
        DB::transaction(function () use ($dados) {
            $dados = $this->comCategoria($dados);
            $despesa = Lancamento::create([...$dados, 'status' => 'conciliado', 'tenant_id' => $this->contexto->tenantId()]);
            $this->auditar('registrar_despesa', 'criar', $despesa->id, $this->retrato($despesa), 'sucesso', 'Despesa registrada.');
        });

        return redirect('/despesas')->with('ok', 'Despesa registrada.');
    }

    public function atualizar(Request $request, int $id)
    {
        $this->exigirGestao('atualizar_despesa', 'atualizar', $id);
        $despesa = $this->despesas($this->contexto->tenantId())->findOrFail($id);
        $dados = $this->validar($request);
        $antes = $this->retrato($despesa);
        DB::transaction(function () use ($despesa, $dados, $antes, $id) {
            $despesa->fill($this->comCategoria($dados))->save();
            $this->auditar('atualizar_despesa', 'atualizar', $id, ['antes' => $antes, 'depois' => $this->retrato($despesa->refresh())], 'sucesso', 'Despesa alterada.');
        });

        return redirect('/despesas')->with('ok', 'Despesa alterada.');
    }

    /** Segurar o botão já é a confirmação: vai para a Lixeira, de onde dá para restaurar. */
    public function excluir(int $id)
    {
        $this->exigirGestao('excluir_despesa', 'excluir', $id);
        $despesa = $this->despesas($this->contexto->tenantId())->findOrFail($id);
        $retrato = $this->retrato($despesa);
        DB::transaction(function () use ($despesa, $retrato, $id) {
            $despesa->delete();
            $this->auditar('excluir_despesa', 'excluir', $id, $retrato, 'sucesso', 'Despesa movida para a lixeira.');
        });

        return redirect('/despesas')->with('ok', 'Despesa movida para a lixeira. O dono pode restaurar por 90 dias.');
    }

    /** As despesas que a tela Lixeira mostra junto com os outros registros (mesmas colunas). */
    public function lixeira(Request $request)
    {
        $this->exigirDono('consultar_lixeira_despesas', 'consultar');
        $nome = is_string($request->query('nome')) ? mb_substr(trim($request->query('nome')), 0, 100) : '';
        $dias = (int) config('sentinel.retencao_lixeira_dias');

        $this->auditar('consultar_lixeira_despesas', 'consultar', null, [], 'sucesso', 'Despesas da lixeira consultadas.');

        return response()->json(['resultado' => $this->despesas($this->contexto->tenantId())->onlyTrashed()
            ->when($nome !== '', fn ($q) => $q->whereRaw("descricao like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $nome).'%']))
            ->orderByDesc('deleted_at')->limit(100)->get()
            ->map(fn (Lancamento $l) => [
                'tipo' => 'Despesa', 'id' => $l->id,
                'nome' => $l->descricao.' · '.ResultadosClinica::reais((int) round(((float) $l->valor) * 100)).' · '.$l->data?->format('d/m/Y'),
                'situacao' => 'Na lixeira', 'excluido_em' => $l->deleted_at?->format('Y-m-d'),
                'restaurar_ate' => $l->deleted_at?->copy()->addDays($dias)->format('Y-m-d'), 'despesa' => true,
            ])->all()]);
    }

    public function restaurar(int $id)
    {
        $this->exigirDono('restaurar_despesa', 'restaurar', $id);
        $despesa = $this->despesas($this->contexto->tenantId())->onlyTrashed()->findOrFail($id);
        DB::transaction(function () use ($despesa, $id) {
            $despesa->restore();
            $this->auditar('restaurar_despesa', 'restaurar', $id, $this->retrato($despesa), 'sucesso', 'Despesa restaurada.');
        });

        return response()->json(['mensagem' => 'Despesa restaurada.']);
    }

    public function excluirDefinitivo(int $id)
    {
        $this->exigirDono('excluir_definitivo_despesa', 'excluir_definitivo', $id);
        $despesa = $this->despesas($this->contexto->tenantId())->onlyTrashed()->findOrFail($id);
        $retrato = $this->retrato($despesa);
        DB::transaction(function () use ($despesa, $retrato, $id) {
            $despesa->forceDelete();
            $this->auditar('excluir_definitivo_despesa', 'excluir_definitivo', $id, $retrato, 'sucesso', 'Despesa apagada de vez.');
        });

        return response()->json(['mensagem' => 'Despesa apagada de vez.']);
    }

    /** @return array<string, mixed> os campos já prontos para gravar */
    private function validar(Request $request): array
    {
        $dados = Validator::make($request->all(), [
            'descricao' => 'required|string|max:255',
            'valor' => ['required', 'string', 'regex:/^\d{1,3}(\.?\d{3})*(,\d{1,2})?$/', 'max:14'],
            'data' => 'required|date_format:Y-m-d|before_or_equal:today',
            'categoria' => 'required|string|max:60',
            'setor' => 'required|in:'.implode(',', array_keys(self::SETORES)),
        ], [
            'valor.regex' => 'Informe o valor em reais, por exemplo 1.250,00.',
            'data.before_or_equal' => 'A despesa não pode ter data futura.',
            'required' => 'Preencha todos os campos.',
        ])->validate();

        $valor = (float) str_replace(',', '.', str_replace('.', '', $dados['valor']));
        if ($valor <= 0 || $valor > 1_000_000) {
            throw ValidationException::withMessages(['valor' => 'O valor deve ser maior que zero e até R$ 1.000.000,00.']);
        }
        return ['descricao' => trim($dados['descricao']), 'valor' => number_format($valor, 2, '.', ''), 'data' => $dados['data'],
            'setor' => $dados['setor'], 'categoria' => trim($dados['categoria'])];
    }

    /** Troca o nome da categoria pelo id, criando se não existir. Chamado dentro da transação da gravação. */
    private function comCategoria(array $dados): array
    {
        $tenant = $this->contexto->tenantId();
        $categoria = CategoriaLancamento::query()->where('tenant_id', $tenant)->where('tipo', 'despesa')->where('nome', $dados['categoria'])->first()
            ?? CategoriaLancamento::create(['nome' => $dados['categoria'], 'tipo' => 'despesa', 'tenant_id' => $tenant]);
        unset($dados['categoria']);

        return [...$dados, 'categoria_lancamento_id' => $categoria->id];
    }

    /** O que a auditoria guarda: dá para saber o que era mesmo depois de apagada de vez. */
    private function retrato(Lancamento $l): array
    {
        return ['descricao' => $l->descricao, 'valor' => $l->valor, 'data' => $l->data?->toDateString(), 'setor' => $l->getAttribute('setor'),
            'categoria' => $l->categoriaLancamento()->value('nome')];
    }

    private function exigirDono(string $tool, string $acao, ?int $id = null): void
    {
        abort_unless($this->contexto->dominio() === 'clinica', 404);
        if (! $this->contexto->ehDono()) {
            $this->auditar($tool, $acao, $id, [], 'negado', 'Só o dono cuida da lixeira das despesas.', false);
            abort(403);
        }
    }

    private function despesas(int $tenant)
    {
        return Lancamento::query()->where('tenant_id', $tenant)
            ->whereHas('categoriaLancamento', fn ($q) => $q->where('tipo', 'despesa')->where('tenant_id', $tenant));
    }

    private function exigirGestao(string $tool, string $acao, ?int $id = null): void
    {
        abort_unless($this->contexto->dominio() === 'clinica', 404);
        if (! $this->contexto->ehDono() && ! $this->contexto->ehAdminDaClinica()) {
            $this->auditar($tool, $acao, $id, [], 'negado', 'Só o dono e a Administração cuidam das despesas.', false);
            abort(403);
        }
    }

    private function auditar(string $tool, string $acao, ?int $id, array $parametros, string $resultado, string $mensagem, bool $permitido = true): void
    {
        $this->detalhes->com(['origem' => 'manual'], fn () => $this->auditoria->registrar(
            tool: $tool, acao: $acao, entidadeTipo: 'Lancamento', entidadeId: $id, parametros: $parametros,
            resultado: $resultado, mensagem: $mensagem, papel: $this->contexto->papel(), permitido: $permitido,
        ));
    }
}
