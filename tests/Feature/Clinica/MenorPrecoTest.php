<?php

namespace Tests\Feature\Clinica;

use App\Models\AuditLog;
use App\Models\Cobranca;
use App\Models\CatalogoItem;
use App\Services\CobrancaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CenarioClinica;
use Tests\Concerns\SimulaAgente;
use Tests\TestCase;

/** 29/11 (C): vale o menor preço entre a linha e o catálogo, aplicado ao receber; o card mostra o que será pago. */
class MenorPrecoTest extends TestCase
{
    use CenarioClinica, RefreshDatabase, SimulaAgente;

    private CatalogoItem $servico;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararAgente();
        $this->logarComo('dono', self::T);
    }

    private function fechada(): Cobranca
    {
        $this->servico = $this->item();
        $agenda = $this->agendamentoDireto($this->pet(), $this->usuarioClinica('veterinario'), $this->servico);
        $this->liberado($agenda);

        return app(CobrancaService::class)->cobrarAtendimento($agenda->id, self::T);
    }

    public function test_catalogo_mais_barato_antes_do_card_o_card_ja_mostra_e_recibo_e_pago_ao_centavo(): void
    {
        $c = $this->fechada();
        $this->assertSame(15000, $c->total_centavos);
        $this->servico->update(['preco_centavos' => 12000]);

        $r = $this->comando('receber_cobranca', ['id' => $c->id])->assertOk();
        $valores = collect($r->json('formulario.resumo') ?? $r->json('resumo') ?? [])->map(fn ($l) => ($l['rotulo'] ?? '').' '.($l['valor'] ?? ''))->implode('|');
        $this->assertStringContainsString('120,00', $valores);
        $this->assertStringContainsString('menor preço', $valores);

        $res = $this->postJson('/agente/confirmar', ['proposta' => $r->json('proposta'), 'valores' => ['forma_pagamento' => 'pix']])->assertOk();
        $this->assertStringContainsString('Menor preço aplicado', (string) $res->json('mensagem'));
        $c = $c->fresh();
        $this->assertSame('paga', $c->status);
        $this->assertSame(12000, $c->total_centavos);
        $this->assertSame(12000, $c->itens()->sole()->subtotal_centavos);
        $this->assertSame(12000, $c->itens()->sole()->preco_unitario_centavos);

        $log = AuditLog::where('tool', 'receber_cobranca')->where('resultado', 'sucesso')->sole();
        $this->assertSame(15000, $log->valores_anteriores['total_centavos']);
        $this->assertSame(12000, $log->valores_anteriores['menor_preco'][0]['para_centavos']);
    }

    public function test_catalogo_cai_entre_o_card_e_o_confirmar_nada_e_pago(): void
    {
        $c = $this->fechada();
        $proposta = $this->comando('receber_cobranca', ['id' => $c->id])->assertOk()->json('proposta');
        $this->servico->update(['preco_centavos' => 9000]);

        $this->assertContains($this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => ['forma_pagamento' => 'pix']])->status(), [409, 422]);
        $this->assertSame('fechada', $c->fresh()->status);
        $this->assertSame(15000, $c->fresh()->total_centavos);

        $novo = $this->comando('receber_cobranca', ['id' => $c->id])->assertOk()->json('proposta');
        $this->postJson('/agente/confirmar', ['proposta' => $novo, 'valores' => ['forma_pagamento' => 'pix']])->assertOk();
        $this->assertSame(9000, $c->fresh()->total_centavos);
    }

    public function test_catalogo_mais_caro_nunca_sobe_a_linha(): void
    {
        $c = $this->fechada();
        $this->servico->update(['preco_centavos' => 30000]);
        $pago = $this->receberCobrancaAtual(app(CobrancaService::class), $c->id, 'pix', self::T);
        $this->assertSame(15000, $pago->total_centavos);
        $this->assertSame([], $pago->getAttribute('menor_preco'));
    }

    public function test_desconto_geral_acompanha_o_rebaixamento(): void
    {
        $c = $this->fechada();
        $c->forceFill(['desconto_centavos' => 1000, 'desconto_motivo' => 'x', 'total_centavos' => 14000])->save();
        $this->servico->update(['preco_centavos' => 12000]);

        $pago = $this->receberCobrancaAtual(app(CobrancaService::class), $c->id, 'dinheiro', self::T);
        $this->assertSame(11200, $pago->total_centavos, 'desconto de 1000 sobre 15000 vira 800 sobre 12000 (mesma proporção)');
    }

    public function test_desconto_no_teto_de_10_por_cento_acompanha_a_proporcao_e_a_cobranca_continua_recebivel(): void
    {
        $c = $this->fechada();
        $c->forceFill(['desconto_centavos' => 1500, 'desconto_motivo' => 'x', 'total_centavos' => 13500])->save();
        $this->servico->update(['preco_centavos' => 12000]);

        $projecao = app(CobrancaService::class)->projecaoDoCard($c->id, self::T);
        $this->assertSame(10800, $projecao['total_centavos'], 'o card mostra o desconto proporcional (10% de 120,00)');
        $this->assertSame(1200, $projecao['desconto_centavos']);

        $pago = $this->receberCobrancaAtual(app(CobrancaService::class), $c->id, 'pix', self::T);
        $this->assertSame(10800, $pago->total_centavos);
        $this->assertSame(1200, (int) $pago->desconto_centavos);
        $log = null; // a auditoria do desconto anterior é anotada em valores_anteriores (ver registrarPagamento)
    }
}
