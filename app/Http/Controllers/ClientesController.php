<?php

namespace App\Http\Controllers;

use App\Models\Pet;
use App\Models\Tutor;
use App\Services\AiAgentService;
use App\Services\AuditoriaService;
use App\Services\ContextoUsuario;
use App\Services\DetalhesAuditoria;
use App\Support\Front;
use App\Support\Mascara;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 27/11: página "Clientes" (React): o tutor com os pets dele empilhados, a busca por tutor OU por pet e o arquivo de pets.
 * Só LEITURA. Toda escrita abre o card de sempre (/agente/formulario → Revisar → Confirmar). RBAC: o das tools de leitura
 * (consultar_tutores e consultar_pets); tenant sempre o do ContextoUsuario; cada leitura grava uma linha de auditoria "manual".
 * Com o front Blade, a rota leva ao /cadastros (o plano B).
 */
class ClientesController extends Controller
{
    private const LIMITE = 30;

    public function __construct(private AiAgentService $agente, private ContextoUsuario $contexto, private AuditoriaService $auditoria, private DetalhesAuditoria $detalhes)
    {
    }

    public function index(Request $request)
    {
        abort_unless($this->contexto->dominio() === 'clinica', 404);
        if ($this->contexto->ehAdminDaClinica()) {
            return redirect('/supervisao');
        }
        abort_unless($this->agente->podeExecutar('consultar_tutores') && $this->agente->podeExecutar('consultar_pets'), 403);
        if (! Front::react()) {
            return redirect('/cadastros');
        }

        $cliente = $request->query('cliente');
        $pet = $request->query('pet');
        // 29/11: o chat abre o cadastro só pelo pet (?pet=ID): o servidor acha o cliente dele, dentro do tenant (outro tenant = sem cliente).
        if (! (is_string($cliente) && ctype_digit($cliente)) && is_string($pet) && ctype_digit($pet) && strlen($pet) < 18) {
            $cliente = (string) (\App\Models\Pet::query()->where('tenant_id', $this->contexto->tenantId())->whereKey((int) $pet)->value('tutor_id') ?? '');
        }

        return Front::tela('telas.consulta', 'Clientes', [
            'clienteInicial' => is_string($cliente) && ctype_digit($cliente) && strlen($cliente) < 18 ? (int) $cliente : null,
            'petInicial' => is_string($pet) && ctype_digit($pet) && strlen($pet) < 18 ? (int) $pet : null,
            'pode' => collect(['cadastrar_cliente_com_pets', 'atualizar_tutor', 'criar_pet', 'atualizar_pet', 'arquivar_pet', 'reativar_pet', 'excluir_tutor', 'excluir_pet'])
                ->mapWithKeys(fn (string $tool) => [$tool => $this->agente->podeExecutar($tool)])->all(),
        ]);
    }

    /** GET /clientes/dados?busca=  (lista)  ou  ?cliente=ID (detalhe com todos os pets, ativos e arquivados). */
    public function dados(Request $request): JsonResponse
    {
        abort_unless($this->contexto->dominio() === 'clinica', 404);
        abort_unless($this->agente->podeExecutar('consultar_tutores') && $this->agente->podeExecutar('consultar_pets'), 403);
        $tenantId = $this->contexto->tenantId();

        $cliente = $request->query('cliente');
        if (is_string($cliente) && ctype_digit($cliente) && strlen($cliente) < 18) {
            return $this->detalhe((int) $cliente, $tenantId);
        }

        $busca = is_string($request->query('busca')) ? mb_substr(trim($request->query('busca')), 0, 60) : '';
        $termo = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $busca).'%';

        $consulta = Tutor::query()->where('tenant_id', $tenantId)->orderBy('nome')->orderBy('id')->limit(self::LIMITE);
        if ($busca !== '') {
            $digitos = preg_replace('/\D/', '', $busca);
            $consulta->where(fn ($w) => $w->whereRaw("nome like ? escape '!'", [$termo])
                // 01/12: CPF/CNPJ (só dígitos, 3 ou mais) e telefone também acham o cliente (tela de venda).
                ->when(strlen($digitos) >= 3, fn ($d) => $d->orWhereRaw("replace(replace(replace(documento, '.', ''), '-', ''), '/', '') like ?", ['%'.$digitos.'%'])
                    ->orWhereRaw("replace(replace(replace(replace(telefone, '(', ''), ')', ''), '-', ''), ' ', '') like ?", ['%'.$digitos.'%']))
                ->orWhereHas('pets', fn ($p) => $p->where('tenant_id', $tenantId)->where(fn ($q) => $q->whereRaw("nome like ? escape '!'", [$termo])
                    ->orWhereRaw("microchip like ? escape '!'", [$termo]))));
        }
        $tutores = $consulta->get(['id', 'nome', 'telefone', 'documento']);
        $pets = Pet::query()->where('tenant_id', $tenantId)->whereIn('tutor_id', $tutores->pluck('id'))->orderBy('nome')
            ->get(['id', 'tutor_id', 'nome', 'especie', 'inativado_em'])->groupBy('tutor_id');

        $this->auditarLeitura(null, ['busca' => $busca], 'Lista de clientes consultada.');

        return response()->json(['tipo' => 'clientes', 'busca' => $busca, 'clientes' => $tutores->map(fn (Tutor $t) => [
            'id' => $t->id,
            'nome' => $t->nome,
            'telefone' => $t->telefone,
            'documento' => $t->documento,
            'pets' => ($pets[$t->id] ?? collect())->map(fn (Pet $p) => [
                'id' => $p->id, 'nome' => $p->nome, 'especie' => $p->especie, 'arquivado' => $p->inativado_em !== null,
                // Quando se busca por pet, a lista mostra qual deles bateu.
                'achado' => $busca !== '' && mb_stripos($p->nome, $busca) !== false,
            ])->values()->all(),
        ])->values()->all()]);
    }

    /** O motivo que impede excluir um pet ou cliente (ou null). Só para quem pode excluir; não devolve dado do cadastro. */
    public function impedimento(string $tipo, int $id): JsonResponse
    {
        $contexto = app(\App\Services\ContextoUsuario::class);
        abort_unless($contexto->dominio() === 'clinica', 404);
        abort_unless(app(\App\Services\AiAgentService::class)->podeExecutar("excluir_{$tipo}"), 403);
        $modelo = $tipo === 'pet' ? \App\Models\Pet::class : \App\Models\Tutor::class;
        $registro = $modelo::query()->where('tenant_id', $contexto->tenantId())->find($id);
        abort_if($registro === null, 404, 'Cadastro não encontrado.');
        $service = $tipo === 'pet' ? \App\Services\PetService::class : \App\Services\TutorService::class;

        return response()->json(['impedimento' => app($service)->motivoParaNaoExcluir($registro)]);
    }

    private function detalhe(int $id, int $tenantId): JsonResponse
    {
        // Outro tenant, lixeira ou inexistente: 404, sem dizer qual dos três.
        $tutor = Tutor::query()->where('tenant_id', $tenantId)->find($id);
        if ($tutor === null) {
            return response()->json(['tipo' => 'erro', 'mensagem' => 'Cliente não encontrado.'], 404);
        }
        $pets = Pet::query()->where('tenant_id', $tenantId)->where('tutor_id', $tutor->id)->orderBy('nome')->orderBy('id')->get();
        $this->auditarLeitura($tutor->id, [], 'Cadastro do cliente aberto.');
        // 08/12: o botão de excluir já nasce apagado, com o motivo; é a mesma regra que o servidor confere de novo ao gravar.
        $podeExcluirTutor = $this->agente->podeExecutar('excluir_tutor');
        $podeExcluirPet = $this->agente->podeExecutar('excluir_pet');

        return response()->json(['tipo' => 'cliente',
            // 29/11: o card do cadastro no chat mostra só os botões que o papel pode usar (o servidor confere de novo ao abrir o card).
            'pode' => collect(['atualizar_tutor', 'criar_pet', 'excluir_tutor'])->mapWithKeys(fn (string $tool) => [$tool => $this->agente->podeExecutar($tool)])->all(),
            'cliente' => [
            'id' => $tutor->id,
            'nome' => $tutor->nome,
            'documento' => $tutor->documento,
            'tipo_pessoa' => $tutor->tipo_pessoa,
            'email' => $tutor->email,
            'telefone' => $tutor->telefone,
            'endereco' => $tutor->endereco,
            'impedimento_excluir' => $podeExcluirTutor ? app(\App\Services\TutorService::class)->motivoParaNaoExcluir($tutor) : null,
            'pets' => $pets->map(fn (Pet $p) => [
                'id' => $p->id, 'nome' => $p->nome, 'especie' => $p->especie, 'raca' => $p->raca, 'sexo' => $p->sexo,
                'data_nascimento' => $p->data_nascimento?->format('Y-m-d'), 'peso_gramas' => $p->peso_gramas, 'microchip' => $p->microchip,
                'alertas' => $p->alertas, 'observacoes' => $p->observacoes, 'arquivado' => $p->inativado_em !== null,
                'arquivado_em' => $p->inativado_em?->format('Y-m-d'),
                'impedimento_excluir' => $podeExcluirPet ? app(\App\Services\PetService::class)->motivoParaNaoExcluir($p) : null,
            ])->values()->all(),
        ]]);
    }

    private function auditarLeitura(?int $tutorId, array $parametros, string $mensagem): void
    {
        $this->detalhes->com(['origem' => 'manual'], fn () => $this->auditoria->registrar(
            tool: 'consultar_tutores', acao: 'consultar', entidadeTipo: 'Tutor', entidadeId: $tutorId, parametros: $parametros,
            resultado: 'sucesso', mensagem: $mensagem, papel: $this->contexto->papel(), permitido: true,
        ));
    }
}
