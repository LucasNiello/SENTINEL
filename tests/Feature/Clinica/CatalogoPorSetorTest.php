<?php

namespace Tests\Feature\Clinica;

use App\Exceptions\RegraDeNegocioException;
use App\Models\AuditLog;
use App\Models\CatalogoItem;
use App\Models\User;
use App\Services\SupervisaoService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CenarioClinica;
use Tests\Concerns\SimulaAgente;
use Tests\TestCase;

/**
 * 01/12 (decisão do Lucas): dois estoques, um por setor. Cada funcionário cadastra, altera e dá entrada só no catálogo do
 * seu setor (recepção/veterinário: clínica; atendente/vendedor: petshop; dono: os dois). Excluir, arquivar e recontar
 * (ajustar_estoque) pedem o PIN do supervisor do setor DO ITEM ou do dono, digitado no card, na conta do funcionário.
 * Preço no cadastro não pede PIN.
 */
class CatalogoPorSetorTest extends TestCase
{
    use CenarioClinica, RefreshDatabase, SimulaAgente;

    private const PIN = '482915';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'America/Sao_Paulo'));
        $this->prepararAgente();
    }

    private function racao(array $extra = []): CatalogoItem
    {
        return $this->produto($extra); // petshop, controla estoque, 10 un.
    }

    private function remedio(array $extra = []): CatalogoItem
    {
        return $this->produto(['setor' => 'clinica', 'categoria' => 'farmacia', 'nome_comercial' => 'Antibiótico', ...$extra]);
    }

    /** O PIN identifica quem autoriza, então cada supervisor tem o seu (o servidor gera PIN único no tenant). */
    private function supervisorDe(string $setor, string $papel, string $pin = self::PIN): User
    {
        $usuario = $this->usuarioClinica($papel);
        app(SupervisaoService::class)->marcarSupervisor($usuario->id, $setor, $this->usuarioClinica('dono')->id, self::T);

        return $this->comPin($usuario->fresh(), $pin);
    }

    private function consultar(): array
    {
        return collect($this->postJson('/agente/consultar', ['tool' => 'consultar_catalogo', 'filtros' => []])->assertOk()->json('resultado'))->pluck('id')->all();
    }

    private function confirmarComPin(string $token, ?User $autoriza, string $pin = self::PIN)
    {
        $this->travel(2)->seconds();

        return $this->postJson('/agente/confirmar', ['token' => $token, ...($autoriza === null ? [] : ['email_admin' => $autoriza->email, 'senha_admin' => $pin])]);
    }

    public function test_cada_papel_so_consulta_o_catalogo_do_seu_setor(): void
    {
        $clinica = $this->remedio();
        $petshop = $this->racao();

        $this->logarComo('vendedor', self::T);
        $this->assertSame([$petshop->id], $this->consultar());

        $this->logarComo('atendente', self::T);
        $this->assertSame([$petshop->id], $this->consultar());

        $this->logarComo('recepcao', self::T);
        $this->assertSame([$clinica->id], $this->consultar());

        $this->logarComo('veterinario', self::T);
        $this->assertSame([$clinica->id], $this->consultar());

        $this->logarComo('dono', self::T);
        $this->assertEqualsCanonicalizing([$clinica->id, $petshop->id], $this->consultar());
    }

    public function test_funcionario_cadastra_so_no_proprio_setor_e_o_preco_nao_pede_pin(): void
    {
        $this->logarComo('vendedor', self::T);
        $campos = ['tipo' => 'produto', 'categoria' => 'racao', 'nome_comercial' => 'Petisco', 'preco_centavos' => 1500, 'cobranca_por' => 'unidade',
            'controla_estoque' => 'sim', 'exige_receita' => 'nao', 'estoque' => 5];

        $this->confirmar($this->propor([...$campos, 'setor' => 'petshop'], 'criar_item_catalogo'))->assertOk();
        $this->assertSame(1, CatalogoItem::where('nome_comercial', 'Petisco')->count());

        $recusada = $this->confirmar($this->propor([...$campos, 'nome_comercial' => 'Vacina', 'categoria' => 'vacina', 'setor' => 'clinica'], 'criar_item_catalogo'));
        $this->assertNotSame(200, $recusada->status());
        $this->assertSame(0, CatalogoItem::where('nome_comercial', 'Vacina')->count());

        // Mudar o preço também é do funcionário do setor, sem PIN.
        $item = CatalogoItem::where('nome_comercial', 'Petisco')->sole();
        $this->confirmar($this->propor(['id' => $item->id, 'categoria' => 'racao', 'nome_comercial' => 'Petisco', 'preco_centavos' => 1800], 'atualizar_item_catalogo'))->assertOk();
        $this->assertSame(1800, $item->fresh()->preco_centavos);
    }

    public function test_funcionario_nao_altera_nem_acha_item_do_outro_setor(): void
    {
        $remedio = $this->remedio();
        $this->logarComo('vendedor', self::T);

        $this->comando('atualizar_item_catalogo', ['id' => $remedio->id, 'preco_centavos' => 1])->assertJsonPath('tipo', fn ($t) => $t !== 'confirmacao_pendente');
        $this->comando('dar_entrada_estoque', ['id' => $remedio->id, 'quantidade' => 5])->assertJsonPath('tipo', fn ($t) => $t !== 'confirmacao_pendente');
        $this->assertSame(10, $remedio->fresh()->estoque);
    }

    public function test_entrada_de_estoque_da_equipe_no_proprio_setor(): void
    {
        $remedio = $this->remedio();
        $this->logarComo('recepcao', self::T);

        $this->confirmar($this->propor(['id' => $remedio->id, 'quantidade' => 5, 'motivo' => 'Compra'], 'dar_entrada_estoque'))->assertOk();

        $this->assertSame(15, $remedio->fresh()->estoque);
    }

    public function test_recontagem_so_com_pin_do_supervisor_do_setor_do_item_na_conta_do_funcionario(): void
    {
        $racao = $this->racao();
        $vendedor = $this->logarComo('vendedor', self::T);
        $supPetshop = $this->supervisorDe('petshop', 'atendente');
        $supClinica = $this->supervisorDe('clinica', 'veterinario', '135790');
        $this->actingAs($vendedor);
        $dados = ['id' => $racao->id, 'novo_saldo' => 7, 'motivo' => 'Contagem da prateleira'];

        // Sem PIN, PIN de outro setor e senha de login: nada muda.
        $this->confirmarComPin($this->propor($dados, 'ajustar_estoque'), null)->assertStatus(403);
        $this->confirmarComPin($this->propor($dados, 'ajustar_estoque'), $supClinica, '135790')->assertStatus(403);
        $this->confirmarComPin($this->propor($dados, 'ajustar_estoque'), $supPetshop, 'password')->assertStatus(403);
        $this->assertSame(10, $racao->fresh()->estoque);

        $this->confirmarComPin($this->propor($dados, 'ajustar_estoque'), $supPetshop)->assertOk();

        $this->assertSame(7, $racao->fresh()->estoque);
        $log = AuditLog::query()->where('tool', 'ajustar_estoque')->where('resultado', 'sucesso')->sole();
        $this->assertSame([$vendedor->id, $supPetshop->id], [$log->user_id, $log->autorizado_por]);
        $this->assertSame(10, $log->valores_anteriores['estoque']);
        $this->assertStringNotContainsString(self::PIN, (string) json_encode(AuditLog::all()->toArray()));
    }

    public function test_pin_do_dono_vale_para_recontar_e_o_saldo_igual_e_recusado(): void
    {
        $racao = $this->racao();
        $this->logarComo('vendedor', self::T);
        $dono = $this->comPin($this->usuarioClinica('dono'), self::PIN);

        $this->confirmarComPin($this->propor(['id' => $racao->id, 'novo_saldo' => 3, 'motivo' => 'Perda por vencimento'], 'ajustar_estoque'), $dono)->assertOk();
        $this->assertSame(3, $racao->fresh()->estoque);

        $this->confirmarComPin($this->propor(['id' => $racao->id, 'novo_saldo' => 3, 'motivo' => 'De novo'], 'ajustar_estoque'), $dono)->assertStatus(422);
    }

    public function test_excluir_item_pede_pin_e_so_o_supervisor_do_setor_do_item_autoriza(): void
    {
        $racao = $this->racao();
        $vendedor = $this->logarComo('vendedor', self::T);
        $supPetshop = $this->supervisorDe('petshop', 'atendente');
        $supClinica = $this->supervisorDe('clinica', 'veterinario', '135790');
        $this->actingAs($vendedor);

        $this->confirmarComPin($this->propor(['id' => $racao->id], 'excluir_item_catalogo'), null)->assertStatus(403);
        $this->confirmarComPin($this->propor(['id' => $racao->id], 'excluir_item_catalogo'), $supClinica, '135790')->assertStatus(403);
        $this->assertNull($racao->fresh()->deleted_at);

        $this->confirmarComPin($this->propor(['id' => $racao->id], 'excluir_item_catalogo'), $supPetshop)->assertOk();
        $this->assertNotNull(CatalogoItem::withTrashed()->find($racao->id)->deleted_at);
    }

    public function test_arquivar_esconde_da_lista_e_da_venda_e_reativar_traz_de_volta(): void
    {
        $racao = $this->racao();
        $vendedor = $this->logarComo('vendedor', self::T);
        $supPetshop = $this->supervisorDe('petshop', 'atendente');
        $this->actingAs($vendedor);

        $this->confirmarComPin($this->propor(['id' => $racao->id], 'arquivar_item_catalogo'), null)->assertStatus(403);
        $this->confirmarComPin($this->propor(['id' => $racao->id], 'arquivar_item_catalogo'), $supPetshop)->assertOk();

        $this->assertNotNull($racao->fresh()->inativado_em);
        $this->assertNotContains($racao->id, $this->consultar());
        $arquivados = collect($this->postJson('/agente/consultar', ['tool' => 'consultar_catalogo', 'filtros' => ['situacao' => 'arquivado']])->json('resultado'))->pluck('id')->all();
        $this->assertSame([$racao->id], $arquivados);

        try {
            app(VendaService::class)->registrar([['catalogo_item_id' => $racao->id, 'quantidade' => 1]], $vendedor->id, null, null, self::T);
            $this->fail('item arquivado não pode ser vendido');
        } catch (RegraDeNegocioException $e) {
            $this->assertStringContainsString('arquivado', $e->getMessage());
        }

        $this->confirmarComPin($this->propor(['id' => $racao->id], 'reativar_item_catalogo'), $supPetshop)->assertOk();
        $this->assertNull($racao->fresh()->inativado_em);
        $this->assertContains($racao->id, $this->consultar());
    }

    public function test_venda_depois_da_proposta_faz_o_confirmar_da_recontagem_recusar(): void
    {
        $racao = $this->racao();
        $vendedor = $this->logarComo('vendedor', self::T);
        $sup = $this->supervisorDe('petshop', 'atendente');
        $this->actingAs($vendedor);

        $token = $this->propor(['id' => $racao->id, 'novo_saldo' => 8, 'motivo' => 'Contagem'], 'ajustar_estoque');
        // Uma venda baixa 3 unidades depois do card (10 -> 7): o número contado antes dela não vale mais.
        $racao->forceFill(['estoque' => 7])->save();

        $this->confirmarComPin($token, $sup)->assertStatus(422)->assertJsonPath('codigo', 'AI_STATE_CHANGED');
        $this->assertSame(7, $racao->fresh()->estoque);
    }

    public function test_administrador_continua_fora_do_catalogo_e_do_estoque(): void
    {
        $this->logarComo('admin', self::T);

        foreach (['dar_entrada_estoque', 'ajustar_estoque', 'arquivar_item_catalogo', 'criar_item_catalogo'] as $tool) {
            $this->comando($tool, ['id' => 1])->assertStatus(403);
        }
    }
}
