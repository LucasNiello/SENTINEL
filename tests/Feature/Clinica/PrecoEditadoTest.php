<?php

namespace Tests\Feature\Clinica;

use App\Models\AuditLog;
use App\Models\Cobranca;
use App\Services\CobrancaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CenarioClinica;
use Tests\Concerns\SimulaAgente;
use Tests\TestCase;

/** 29/11 "Editar item": preço da linha para mais ou para menos, sempre com PIN e motivo; linha travada; desconto geral só nas linhas elegíveis. */
class PrecoEditadoTest extends TestCase
{
    use CenarioClinica, RefreshDatabase, SimulaAgente;

    private const PIN = '735190';

    private $servico;

    private $produto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararAgente();
        $this->comPin($this->logarComo('dono', self::T), self::PIN);
    }

    /** Cobrança aberta com a consulta (150,00) e um produto (100,00 x 1). */
    private function cobranca(array $produto = []): Cobranca
    {
        $this->servico = $this->item();
        $this->produto = $this->produto(['setor' => 'clinica', 'categoria' => 'farmacia', 'preco_centavos' => 10000, ...$produto]);
        $c = app(CobrancaService::class)->abrir($this->agendamentoDireto($this->pet(), $this->usuarioClinica('veterinario'), $this->servico)->id, self::T);

        return app(CobrancaService::class)->adicionarItem($c->id, $this->produto->id, 1, self::T);
    }

    private function card(Cobranca $c, array $linhas = [], array $extra = [], bool $comPin = true): array
    {
        $r = $this->postJson('/agente/formulario', ['tool' => 'editar_cobranca', 'id' => $c->id])->assertOk();
        $corpo = ['proposta' => $r->json('proposta'), 'valores' => ['versao' => $r->json('formulario.edicao_cobranca.versao'),
            'linhas' => $linhas, 'novos' => [], ...$extra]];

        return $comPin ? [...$corpo, 'senha_admin' => self::PIN] : $corpo;
    }

    private function linhaDoProduto(Cobranca $c)
    {
        return $c->itens()->where('catalogo_item_id', $this->produto->id)->sole();
    }

    public function test_preco_sobe_ou_desce_com_pin_e_motivo_e_a_linha_fica_travada_e_auditada(): void
    {
        $c = $this->cobranca();
        $linha = $this->linhaDoProduto($c);

        $this->postJson('/agente/confirmar', $this->card($c, [['item_id' => $linha->id, 'quantidade' => 1, 'remover' => false, 'preco' => '130,00', 'preco_motivo' => 'Item com valor de balcão']]))->assertOk();
        $linha = $linha->fresh();
        $this->assertSame([13000, 10000, 'preco', auth()->id(), 'Item com valor de balcão'],
            [$linha->preco_unitario_centavos, $linha->preco_original_centavos, $linha->ajuste, $linha->preco_autorizado_por, $linha->preco_motivo]);
        $this->assertSame(28000, $c->fresh()->total_centavos, 'subir o preço vale (sem banner nem bloqueio)');

        $this->postJson('/agente/confirmar', $this->card($c, [['item_id' => $linha->id, 'quantidade' => 1, 'remover' => false, 'preco' => '80,00', 'preco_motivo' => 'Promoção da semana']]))->assertOk();
        $this->assertSame(8000, $linha->fresh()->preco_unitario_centavos);
        $this->assertSame(10000, $linha->fresh()->preco_original_centavos, 'o original é sempre o do catálogo na época');
        $this->assertSame(23000, $c->fresh()->total_centavos);
        $this->assertSame(2, AuditLog::where('tool', 'editar_cobranca')->where('resultado', 'sucesso')->count());

        // Voltar ao original desfaz o ajuste.
        $this->postJson('/agente/confirmar', $this->card($c, [['item_id' => $linha->id, 'quantidade' => 1, 'remover' => false, 'preco' => '100,00', 'preco_motivo' => 'Voltou']]))->assertOk();
        $this->assertSame(['nenhum', null], [$linha->fresh()->ajuste, $linha->fresh()->preco_original_centavos]);
    }

    public function test_sem_pin_ou_sem_motivo_nada_muda(): void
    {
        $c = $this->cobranca();
        $linha = $this->linhaDoProduto($c);
        $pedido = [['item_id' => $linha->id, 'quantidade' => 1, 'remover' => false, 'preco' => '50,00', 'preco_motivo' => 'Teste']];

        $this->postJson('/agente/confirmar', $this->card($c, $pedido, comPin: false))->assertStatus(403);
        $this->assertSame(10000, $linha->fresh()->preco_unitario_centavos);

        $errado = $this->card($c, $pedido);
        $errado['senha_admin'] = '000000';
        $this->postJson('/agente/confirmar', $errado)->assertStatus(403);
        $this->assertSame(10000, $linha->fresh()->preco_unitario_centavos);

        $semMotivo = [['item_id' => $linha->id, 'quantidade' => 1, 'remover' => false, 'preco' => '50,00', 'preco_motivo' => '  ']];
        $this->postJson('/agente/confirmar', $this->card($c, $semMotivo))->assertStatus(422);
        $this->assertSame(10000, $linha->fresh()->preco_unitario_centavos);

        foreach (['0', '-5', 'abc', '1.234,56', '10000000,00'] as $ruim) {
            $pedidoRuim = [['item_id' => $linha->id, 'quantidade' => 1, 'remover' => false, 'preco' => $ruim, 'preco_motivo' => 'Teste']];
            $this->assertContains($this->postJson('/agente/confirmar', $this->card($c, $pedidoRuim))->status(), [422]);
            $this->assertSame(10000, $linha->fresh()->preco_unitario_centavos);
        }
    }

    public function test_preco_igual_ao_atual_nao_pede_pin_nem_muda_nada(): void
    {
        $c = $this->cobranca();
        $linha = $this->linhaDoProduto($c);
        $igual = [['item_id' => $linha->id, 'quantidade' => 1, 'remover' => false, 'preco' => '100,00']];
        $this->assertFalse(app(CobrancaService::class)->exigePinNaEdicao($c->id, ['linhas' => $igual], self::T));
        $this->postJson('/agente/confirmar', $this->card($c, $igual, comPin: false))->assertOk();
        $this->assertSame('nenhum', $linha->fresh()->ajuste);
    }

    public function test_linha_editada_nao_e_rebaixada_pelo_menor_preco_e_o_recibo_e_o_pago(): void
    {
        $c = $this->cobranca();
        $linha = $this->linhaDoProduto($c);
        $this->postJson('/agente/confirmar', $this->card($c, [['item_id' => $linha->id, 'quantidade' => 1, 'remover' => false, 'preco' => '130,00', 'preco_motivo' => 'Teste']]))->assertOk();
        $this->produto->update(['preco_centavos' => 7000]); // catálogo cai abaixo do preço editado
        $this->servico->update(['preco_centavos' => 12000]); // a consulta (sem ajuste) é rebaixada

        $pago = app(CobrancaService::class)->fechar($c->id, self::T);
        $pago = $this->receberCobrancaAtual(app(CobrancaService::class), $c->id, 'pix', self::T);
        $this->assertSame(13000, $linha->fresh()->preco_unitario_centavos, 'preço editado por PIN não é rebaixado');
        $this->assertSame(12000, $c->itens()->where('catalogo_item_id', $this->servico->id)->sole()->preco_unitario_centavos);
        $this->assertSame(25000, $pago->total_centavos);
    }

    public function test_desconto_geral_so_incide_nas_linhas_sem_ajuste_e_que_aceitam_desconto(): void
    {
        $c = $this->cobranca();
        $linha = $this->linhaDoProduto($c);
        // Produto com preço editado: fora da base. Sobra só a consulta (150,00).
        $this->postJson('/agente/confirmar', $this->card($c, [['item_id' => $linha->id, 'quantidade' => 1, 'remover' => false, 'preco' => '100,50', 'preco_motivo' => 'Teste']]))->assertOk();
        $this->postJson('/agente/confirmar', $this->card($c, [], ['desconto_tipo' => 'percentual', 'desconto_valor' => '50', 'desconto_motivo' => 'Fidelidade']))->assertOk();
        $this->assertSame(7500, $c->fresh()->desconto_centavos, '50% de 150,00 (só a consulta)');
        $this->assertSame('percentual', $c->fresh()->desconto_tipo);
        $this->assertSame(5000, $c->fresh()->desconto_percentual_bp);

        // Acima da base elegível: recusa.
        $this->postJson('/agente/confirmar', $this->card($c, [], ['desconto_tipo' => 'reais', 'desconto_valor' => '150,01', 'desconto_motivo' => 'x']))->assertStatus(422);
        $this->assertSame(7500, $c->fresh()->desconto_centavos);
    }

    public function test_item_que_nao_aceita_desconto_fica_fora_da_base_e_o_estorno_fecha_no_total(): void
    {
        $c = $this->cobranca(['permite_desconto' => false]);
        $this->assertFalse((bool) $this->linhaDoProduto($c)->aceita_desconto_geral);
        $this->postJson('/agente/confirmar', $this->card($c, [], ['desconto_tipo' => 'reais', 'desconto_valor' => '150,00', 'desconto_motivo' => 'Cortesia']))->assertOk();
        $this->assertSame(10000, $c->fresh()->total_centavos, 'só a consulta recebeu o desconto: o produto continua inteiro');
        $this->postJson('/agente/confirmar', $this->card($c, [], ['desconto_tipo' => 'reais', 'desconto_valor' => '150,01', 'desconto_motivo' => 'x']))->assertStatus(422);

        app(CobrancaService::class)->fechar($c->id, self::T);
        $this->receberCobrancaAtual(app(CobrancaService::class), $c->id, 'pix', self::T);
        $plano = app(CobrancaService::class)->planoDoEstorno($c->id, 'tudo', [], self::T);
        $this->assertSame(10000, $plano['valor_centavos'], 'o rateio só considera as linhas elegíveis e fecha no total pago');
    }

    public function test_so_o_pin_do_tenant_vale_e_o_pin_de_outro_tenant_nao(): void
    {
        $c = $this->cobranca();
        $linha = $this->linhaDoProduto($c);
        $this->comPin($this->usuarioClinica('dono', self::OUTRO_TENANT), '135790');
        $corpo = $this->card($c, [['item_id' => $linha->id, 'quantidade' => 1, 'remover' => false, 'preco' => '50,00', 'preco_motivo' => 'Teste']]);
        $corpo['senha_admin'] = '135790';
        $this->postJson('/agente/confirmar', $corpo)->assertStatus(403);
        $this->assertSame(10000, $linha->fresh()->preco_unitario_centavos);
    }
}
