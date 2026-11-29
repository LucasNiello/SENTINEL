<?php

namespace Tests\Feature\Clinica;

use App\Exceptions\RegraDeNegocioException;
use App\Models\Venda;
use App\Services\SupervisaoService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CenarioClinica;
use Tests\Concerns\SimulaAgente;
use Tests\TestCase;

/** 29/11: a venda ganha preço editado, desconto individual (até 10% sem PIN) e geral (com PIN), como a cobrança. */
class VendaAjustesTest extends TestCase
{
    use CenarioClinica, RefreshDatabase, SimulaAgente;

    private const PIN = '735190';

    private $racao;

    private $petisco;

    private $dono;

    private $vendedor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararAgente();
        $this->dono = $this->comPin($this->usuarioClinica('dono'), self::PIN);
        $this->vendedor = $this->logarComo('vendedor', self::T);
        $this->racao = $this->produto(); // R$ 210,00
        $this->petisco = $this->produto(['categoria' => 'petisco', 'nome_comercial' => 'Petisco', 'preco_centavos' => 1000, 'estoque' => 50]);
    }

    private function itens(int $qRacao = 1, int $qPetisco = 1): array
    {
        return [['catalogo_item_id' => $this->racao->id, 'quantidade' => $qRacao], ['catalogo_item_id' => $this->petisco->id, 'quantidade' => $qPetisco]];
    }

    private function registrar(array $ajustes = [], ?array $geral = null, ?int $autoriza = null, ?string $forma = 'pix'): Venda
    {
        return app(VendaService::class)->registrar($this->itens(), $this->vendedor->id, null, $forma, self::T, null, null, $ajustes, $geral, $autoriza);
    }

    private function recusa(callable $acao, string $frase): void
    {
        try {
            $acao();
            $this->fail("Esperava a recusa: {$frase}");
        } catch (RegraDeNegocioException $e) {
            $this->assertStringContainsString($frase, $e->getMessage());
        }
    }

    public function test_sem_ajuste_a_venda_e_igual_a_de_sempre(): void
    {
        $v = $this->registrar();
        $this->assertSame(22000, $v->total_centavos);
        $this->assertSame(0, (int) $v->desconto_centavos);
        $this->assertSame(['nenhum', 'nenhum'], $v->itens()->orderBy('id')->pluck('ajuste')->all());
    }

    public function test_preco_editado_sobe_ou_desce_com_pin_e_motivo_e_a_linha_fica_travada(): void
    {
        $this->recusa(fn () => $this->registrar([['catalogo_item_id' => $this->petisco->id, 'preco' => '15,00', 'preco_motivo' => 'x']]), 'PIN');
        $this->recusa(fn () => $this->registrar([['catalogo_item_id' => $this->petisco->id, 'preco' => '15,00', 'preco_motivo' => ' ']], null, $this->dono->id), 'motivo');
        $this->assertSame(0, Venda::count());

        $v = $this->registrar([['catalogo_item_id' => $this->petisco->id, 'preco' => '15,00', 'preco_motivo' => 'Etiqueta antiga']], null, $this->dono->id);
        $l = $v->itens()->where('catalogo_item_id', $this->petisco->id)->sole();
        $this->assertSame([1500, 1000, 'preco', $this->dono->id, 'Etiqueta antiga'], [$l->preco_unitario_centavos, $l->preco_original_centavos, $l->ajuste, $l->preco_autorizado_por, $l->preco_motivo]);
        $this->assertSame(21000 + 1500, $v->total_centavos);

        $v2 = $this->registrar([['catalogo_item_id' => $this->petisco->id, 'preco' => '8,00', 'preco_motivo' => 'Promoção']], null, $this->dono->id);
        $this->assertSame(21000 + 800, $v2->total_centavos);
    }

    public function test_desconto_individual_ate_10_por_cento_sem_pin_e_acima_com_pin(): void
    {
        $v = $this->registrar([['catalogo_item_id' => $this->racao->id, 'desc_tipo' => 'percentual', 'desc_valor' => '10', 'desc_motivo' => 'Cliente fiel']]);
        $l = $v->itens()->where('catalogo_item_id', $this->racao->id)->sole();
        $this->assertSame(['desconto', 2100, 18900, null], [$l->ajuste, $l->desconto_centavos, $l->subtotal_centavos, $l->desconto_autorizado_por]);
        $this->assertSame(18900 + 1000, $v->total_centavos);

        $acima = [['catalogo_item_id' => $this->racao->id, 'desc_tipo' => 'reais', 'desc_valor' => '21,01', 'desc_motivo' => 'Negociado']];
        $this->recusa(fn () => $this->registrar($acima), 'PIN');
        $v2 = $this->registrar($acima, null, $this->dono->id);
        $this->assertSame($this->dono->id, $v2->itens()->where('catalogo_item_id', $this->racao->id)->sole()->desconto_autorizado_por);

        $this->recusa(fn () => $this->registrar([['catalogo_item_id' => $this->racao->id, 'desc_tipo' => 'reais', 'desc_valor' => '210,01', 'desc_motivo' => 'x']], null, $this->dono->id), 'valor da linha');
        $this->recusa(fn () => $this->registrar([['catalogo_item_id' => $this->racao->id, 'desc_tipo' => 'percentual', 'desc_valor' => '5', 'desc_motivo' => '']]), 'motivo');
    }

    public function test_item_que_nao_aceita_desconto_e_um_ajuste_por_linha(): void
    {
        $this->petisco->update(['permite_desconto' => false]);
        $this->recusa(fn () => $this->registrar([['catalogo_item_id' => $this->petisco->id, 'desc_tipo' => 'percentual', 'desc_valor' => '5', 'desc_motivo' => 'x']]), 'não aceita desconto');
        $this->recusa(fn () => $this->registrar([['catalogo_item_id' => $this->racao->id, 'preco' => '200,00', 'preco_motivo' => 'x', 'desc_tipo' => 'percentual', 'desc_valor' => '5', 'desc_motivo' => 'x']], null, $this->dono->id), 'um ajuste por linha');
    }

    public function test_desconto_geral_sempre_com_pin_so_nas_linhas_elegiveis_e_o_estorno_fecha(): void
    {
        $this->petisco->update(['permite_desconto' => false]); // fora da base
        $geral = ['tipo' => 'percentual', 'valor' => '50', 'motivo' => 'Queima'];
        $this->recusa(fn () => $this->registrar([], $geral), 'PIN');
        $this->recusa(fn () => $this->registrar([], ['tipo' => 'reais', 'valor' => '210,01', 'motivo' => 'x'], $this->dono->id), 'entre zero');

        $v = $this->registrar([], $geral, $this->dono->id);
        $this->assertSame([10500, 'percentual', 5000, $this->dono->id], [(int) $v->desconto_centavos, $v->desconto_tipo, $v->desconto_percentual_bp, $v->desconto_autorizado_por]);
        $this->assertSame(21000 - 10500 + 1000, $v->total_centavos, 'só a ração recebeu o desconto geral');

        $svc = app(VendaService::class);
        $this->assertSame($v->total_centavos, $svc->planoDoEstorno($v->id, 'tudo', [], self::T)['valor_centavos'], 'o estorno total fecha no total pago');
        $racao = $v->itens()->where('catalogo_item_id', $this->racao->id)->sole();
        $this->assertSame(10500, $svc->planoDoEstorno($v->id, 'itens', [['item_id' => $racao->id, 'quantidade' => 1]], self::T)['valor_centavos']);
    }

    public function test_estorno_parcial_de_linha_com_desconto_individual(): void
    {
        $v = app(VendaService::class)->registrar([['catalogo_item_id' => $this->petisco->id, 'quantidade' => 4]], $this->vendedor->id, null, 'pix', self::T, null, null,
            [['catalogo_item_id' => $this->petisco->id, 'desc_tipo' => 'percentual', 'desc_valor' => '10', 'desc_motivo' => 'x']]);
        $this->assertSame(3600, $v->total_centavos); // 4 x 10,00 - 10%
        $l = $v->itens()->sole();
        $svc = app(VendaService::class);
        $this->assertSame(900, $svc->planoDoEstorno($v->id, 'itens', [['item_id' => $l->id, 'quantidade' => 1]], self::T)['valor_centavos']);
        $this->assertSame(3600, $svc->planoDoEstorno($v->id, 'tudo', [], self::T)['valor_centavos']);
    }

    public function test_pre_checagem_do_pin_na_venda(): void
    {
        $svc = app(VendaService::class);
        $itens = $this->itens();
        $this->assertFalse($svc->exigePinNaVenda($itens, [], null, self::T));
        $this->assertFalse($svc->exigePinNaVenda($itens, [['catalogo_item_id' => $this->racao->id, 'preco' => '210,00']], null, self::T), 'preço igual ao do catálogo');
        $this->assertTrue($svc->exigePinNaVenda($itens, [['catalogo_item_id' => $this->racao->id, 'preco' => '200,00']], null, self::T));
        $this->assertFalse($svc->exigePinNaVenda($itens, [['catalogo_item_id' => $this->racao->id, 'desc_tipo' => 'percentual', 'desc_valor' => '10']], null, self::T));
        $this->assertTrue($svc->exigePinNaVenda($itens, [['catalogo_item_id' => $this->racao->id, 'desc_tipo' => 'percentual', 'desc_valor' => '10,01']], null, self::T));
        $this->assertTrue($svc->exigePinNaVenda($itens, [], ['tipo' => 'reais', 'valor' => '1,00'], self::T));
        $this->assertFalse($svc->exigePinNaVenda($itens, [], ['tipo' => 'reais', 'valor' => '0'], self::T));
    }

    public function test_supervisor_de_outro_setor_nao_autoriza_a_venda(): void
    {
        $clinica = $this->usuarioClinica('veterinario');
        app(SupervisaoService::class)->marcarSupervisor($clinica->id, 'clinica', $this->dono->id, self::T);
        $this->comPin($clinica->fresh(), '482915');
        $this->recusa(fn () => $this->registrar([['catalogo_item_id' => $this->petisco->id, 'preco' => '15,00', 'preco_motivo' => 'x']], null, $clinica->id), 'autoriza esta alteração');
        $this->assertSame(0, Venda::count());
    }

    public function test_pelo_card_o_pin_so_vale_quando_a_regra_pede_e_a_ia_nao_define_preco(): void
    {
        $itens = [['catalogo_item_id' => $this->petisco->id, 'quantidade' => 2]];
        $abrir = fn (array $extra = []) => $this->comando('registrar_venda', ['itens' => $itens, 'forma_pagamento' => 'pix', ...$extra])->assertOk();

        // Sem ajuste: confirma sem PIN.
        $p = $abrir()->json('proposta');
        $this->postJson('/agente/confirmar', ['proposta' => $p, 'valores' => []])->assertOk();
        $this->assertSame(2000, Venda::latest('id')->first()->total_centavos);

        // Preço editado no card: sem PIN, recusa e nada grava; com o PIN do dono, grava.
        $ajustes = [['catalogo_item_id' => $this->petisco->id, 'preco' => '12,00', 'preco_motivo' => 'Etiqueta', 'desc_tipo' => 'reais', 'desc_valor' => '', 'desc_motivo' => '']];
        $p = $abrir()->json('proposta');
        $this->postJson('/agente/confirmar', ['proposta' => $p, 'valores' => ['ajustes' => $ajustes]])->assertStatus(403);
        $this->assertSame(1, Venda::count());
        $p = $abrir()->json('proposta');
        $this->postJson('/agente/confirmar', ['proposta' => $p, 'valores' => ['ajustes' => $ajustes], 'senha_admin' => self::PIN])->assertOk();
        $venda = Venda::latest('id')->first();
        $this->assertSame(2400, $venda->total_centavos);
        $this->assertSame($this->dono->id, $venda->itens()->sole()->preco_autorizado_por);

        // A IA mandando "ajustes" no comando não vale: o preço sai do catálogo.
        $r = $this->comando('registrar_venda', ['itens' => $itens, 'forma_pagamento' => 'pix', 'ajustes' => [['catalogo_item_id' => $this->petisco->id, 'preco' => '0,01', 'preco_motivo' => 'IA']]]);
        if ($r->status() === 200 && $r->json('proposta')) {
            $this->postJson('/agente/confirmar', ['proposta' => $r->json('proposta'), 'valores' => []]);
        }
        $this->assertSame(0, Venda::where('total_centavos', 2)->count(), 'a IA nunca define preço');
        $this->assertSame([], Venda::all()->filter(fn ($v) => $v->itens()->where('preco_unitario_centavos', 1)->exists())->all());
    }

    public function test_recibo_da_venda_mostra_bruto_desconto_e_liquido(): void
    {
        $v = $this->registrar([['catalogo_item_id' => $this->racao->id, 'desc_tipo' => 'percentual', 'desc_valor' => '10', 'desc_motivo' => 'x']]);
        $r = $this->get("/vendas/{$v->id}/recibo")->assertOk();
        $r->assertSee('R$ 210,00', false)->assertSee('R$ 21,00', false)->assertSee('10,00%', false)->assertSee('R$ 189,00', false)->assertSee('R$ 199,00', false);
        $this->assertStringNotContainsString('Cliente fiel', $r->getContent());
    }
    public function test_desconto_geral_sem_nenhuma_linha_elegivel_e_recusado(): void
    {
        $this->racao->update(['permite_desconto' => false]);
        $this->petisco->update(['permite_desconto' => false]);
        $this->recusa(fn () => $this->registrar([], ['tipo' => 'percentual', 'valor' => '10', 'motivo' => 'x'], $this->dono->id), 'Nenhuma linha');
        $this->assertSame(0, Venda::count());
    }

    public function test_ajustes_repetidos_do_mesmo_item_sao_recusados_no_card(): void
    {
        $itens = [['catalogo_item_id' => $this->petisco->id, 'quantidade' => 1]];
        $p = $this->comando('registrar_venda', ['itens' => $itens, 'forma_pagamento' => 'pix'])->assertOk()->json('proposta');
        $dup = [['catalogo_item_id' => $this->petisco->id, 'preco' => '9,00', 'preco_motivo' => 'a'], ['catalogo_item_id' => $this->petisco->id, 'preco' => '8,00', 'preco_motivo' => 'b']];
        $this->assertContains($this->postJson('/agente/confirmar', ['proposta' => $p, 'valores' => ['ajustes' => $dup], 'senha_admin' => self::PIN])->status(), [422]);
        $this->assertSame(0, Venda::count());
    }

    public function test_pin_ausente_nao_consome_a_proposta_e_o_card_pode_confirmar_de_novo_com_o_pin(): void
    {
        $itens = [['catalogo_item_id' => $this->petisco->id, 'quantidade' => 1]];
        $ajustes = [['catalogo_item_id' => $this->petisco->id, 'preco' => '12,00', 'preco_motivo' => 'Etiqueta']];
        $p = $this->comando('registrar_venda', ['itens' => $itens, 'forma_pagamento' => 'pix'])->assertOk()->json('proposta');

        $r = $this->postJson('/agente/confirmar', ['proposta' => $p, 'valores' => ['ajustes' => $ajustes]])->assertStatus(403);
        $this->assertTrue((bool) $r->json('proposta_aberta'));
        $this->assertSame(0, Venda::count());

        // A MESMA proposta, agora com o PIN, grava (antes o card morria: "proposta indisponível").
        $this->postJson('/agente/confirmar', ['proposta' => $p, 'valores' => ['ajustes' => $ajustes], 'senha_admin' => self::PIN])->assertOk();
        $this->assertSame(1200, Venda::sole()->total_centavos);
    }
}
