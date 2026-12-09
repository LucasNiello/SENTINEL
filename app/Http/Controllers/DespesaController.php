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
use Illuminate\Support\Facades\Validator;

/**
 * 08/12 (Lucas): despesas do HarasVet, por setor. Só o dono e a Administração (que administra o dinheiro). Fora do motor
 * do agente, como o prontuário: a IA não lança despesa. Toda gravação e toda negação vão para a auditoria.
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

        return Front::tela('clinica.resultados', 'Despesas', [
            'filtros' => $filtros,
            'total' => ResultadosClinica::reais($soma),
            'linhas' => $pagina->getCollection()->map(fn (Lancamento $l) => [
                'id' => $l->id, 'data' => $l->data?->format('d/m/Y'), 'descricao' => $l->descricao, 'categoria' => $l->categoriaLancamento?->nome,
                'setor' => self::SETORES[$l->getAttribute('setor')] ?? '—', 'valor' => ResultadosClinica::reais((int) round(((float) $l->valor) * 100)),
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
        $tenant = $this->contexto->tenantId();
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
            return back()->withErrors(['valor' => 'O valor deve ser maior que zero e até R$ 1.000.000,00.']);
        }
        $categoria = CategoriaLancamento::query()->where('tenant_id', $tenant)->where('tipo', 'despesa')->where('nome', trim($dados['categoria']))->first()
            ?? CategoriaLancamento::create(['nome' => trim($dados['categoria']), 'tipo' => 'despesa', 'tenant_id' => $tenant]);
        $despesa = Lancamento::create(['descricao' => trim($dados['descricao']), 'valor' => number_format($valor, 2, '.', ''), 'data' => $dados['data'],
            'setor' => $dados['setor'], 'status' => 'conciliado', 'categoria_lancamento_id' => $categoria->id, 'tenant_id' => $tenant]);
        $this->auditar('registrar_despesa', 'criar', $despesa->id, ['setor' => $dados['setor'], 'data' => $dados['data'], 'valor' => $despesa->valor], 'sucesso', 'Despesa registrada.');

        return redirect('/despesas')->with('ok', 'Despesa registrada.');
    }

    public function excluir(int $id)
    {
        $this->exigirGestao('excluir_despesa', 'excluir');
        $despesa = $this->despesas($this->contexto->tenantId())->findOrFail($id);
        $despesa->delete();
        $this->auditar('excluir_despesa', 'excluir', $id, [], 'sucesso', 'Despesa excluída.');

        return redirect('/despesas')->with('ok', 'Despesa excluída.');
    }

    private function despesas(int $tenant)
    {
        return Lancamento::query()->where('tenant_id', $tenant)
            ->whereHas('categoriaLancamento', fn ($q) => $q->where('tipo', 'despesa')->where('tenant_id', $tenant));
    }

    private function exigirGestao(string $tool, string $acao): void
    {
        abort_unless($this->contexto->dominio() === 'clinica', 404);
        if (! $this->contexto->ehDono() && ! $this->contexto->ehAdminDaClinica()) {
            $this->auditar($tool, $acao, null, [], 'negado', 'Só o dono e a Administração cuidam das despesas.', false);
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
