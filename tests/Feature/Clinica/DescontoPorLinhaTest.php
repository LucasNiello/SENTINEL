<?php

namespace Tests\Feature\Clinica;

use App\Models\Cobranca;
use App\Services\CobrancaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CenarioClinica;
use Tests\Concerns\SimulaAgente;
use Tests\TestCase;

/** 29/11: desconto individual por linha: até 10% sem PIN, acima com PIN; um ajuste por linha; só em item que aceita desconto. */
class DescontoPorLinhaTest extends TestCase
{
    use CenarioClinica, RefreshDatabase, SimulaAgente;

    private const PIN = '735190';

    private $produto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararAgente();
        $this->comPin($this->logarComo('dono', self::T), self::PIN);
    }

    /** Consulta (150,00) + produto (100,00 x 1). */
    private function cobranca(array $produto = []): Cobranca
    {
        $this->produto = $this->produto(['setor' => 'clinica', 'categoria' => 'farmacia', 'preco_centavos' => 10000, ...$produto]);
        $c = app(CobrancaService::class)->abrir($this->agendamentoDireto($this->pet(), $this->usuarioClinica('veterinario'), $this->item())->id, self::T);

        return app(CobrancaService::class)->adicionarItem($c->id, $this->produto->id, 1, self::T);
    }

    private function linha(Cobranca $c)
    {
        return $c->itens()->where('catalogo_item_id', $this->produto->id)->sole();
    }

    private function enviar(Cobranca $c, array $linha, array $extra = [], bool $comPin = false)
    {
        $r = $this->postJson('/agente/formulario', ['tool' => 'editar_cobranca', 'id' => $c->id])->assertOk();
        $corpo = ['proposta' => $r->json('proposta'), 'valores' => ['versao' => $r->json('formulario.edicao_cobranca.versao'),
            'linhas' => [['item_id' => $this->linha($c)->id, 'quantidade' => 1, 'remover' => false, ...$linha]], 'novos' => [], ...$extra]];

        return $this->postJson('/agente/confirmar', $comPin ? [...$corpo, 'senha_admin' => self::PIN] : $corpo);
    }

    public function test_ate_10_por_cento_passa_sem_pin_e_guarda_como_digitado(): void
    {
        $c = $this->cobranca();
        $this->enviar($c, ['desc_tipo' => 'percentual', 'desc_valor' => '10', 'desc_motivo' => 'Cliente antigo'])->assertOk();
        $l = $this->linha($c)->fresh();
        $this->assertSame(['desconto', 'percentual', 1000, 1000, 9000, null], [$l->ajuste, $l->desconto_tipo, $l->desconto_percentual_bp, $l->desconto_centavos, $l->subtotal_centavos, $l->desconto_autorizado_por]);
        $this->assertSame(24000, $c->fresh()->total_centavos);

        // R$ 10,00 de 100,00 também é exatamente 10%.
        $this->enviar($c, ['desc_tipo' => 'reais', 'desc_valor' => '10,00', 'desc_motivo' => 'Cortesia'])->assertOk();
        $this->assertSame(['reais', 1000, null], [$this->linha($c)->fresh()->desconto_tipo, $this->linha($c)->fresh()->desconto_centavos, $this->linha($c)->fresh()->desconto_percentual_bp]);
    }

    public function test_acima_de_10_por_cento_exige_pin_e_grava_quem_autorizou(): void
    {
        $c = $this->cobranca();
        $this->enviar($c, ['desc_tipo' => 'reais', 'desc_valor' => '10,01', 'desc_motivo' => 'Negociado'])->assertStatus(403);
        $this->assertSame('nenhum', $this->linha($c)->fresh()->ajuste);

        $this->enviar($c, ['desc_tipo' => 'percentual', 'desc_valor' => '30', 'desc_motivo' => 'Negociado'], comPin: true)->assertOk();
        $l = $this->linha($c)->fresh();
        $this->assertSame([7000, auth()->id()], [$l->subtotal_centavos, $l->desconto_autorizado_por]);
        $this->assertSame(22000, $c->fresh()->total_centavos);

        // Repetir o mesmo desconto (sem mudar nada) não pede o PIN de novo.
        $this->enviar($c, ['desc_tipo' => 'percentual', 'desc_valor' => '30', 'desc_motivo' => 'Negociado'])->assertOk();
        $this->assertSame(auth()->id(), $this->linha($c)->fresh()->desconto_autorizado_por);

        // Zero tira o desconto.
        $this->enviar($c, ['desc_tipo' => 'reais', 'desc_valor' => '0'])->assertOk();
        $l = $this->linha($c)->fresh();
        $this->assertSame(['nenhum', 0, 10000, null], [$l->ajuste, $l->desconto_centavos, $l->subtotal_centavos, $l->desconto_autorizado_por]);
    }

    public function test_motivo_obrigatorio_valor_invalido_e_item_que_nao_aceita_desconto(): void
    {
        $c = $this->cobranca();
        $this->enviar($c, ['desc_tipo' => 'percentual', 'desc_valor' => '5', 'desc_motivo' => '  '])->assertStatus(422);
        foreach (['abc', '-3', '101'] as $ruim) {
            $this->enviar($c, ['desc_tipo' => 'percentual', 'desc_valor' => $ruim, 'desc_motivo' => 'x'], comPin: true)->assertStatus(422);
        }
        $this->enviar($c, ['desc_tipo' => 'reais', 'desc_valor' => '100,01', 'desc_motivo' => 'x'], comPin: true)->assertStatus(422);
        $this->assertSame('nenhum', $this->linha($c)->fresh()->ajuste);

        $c2 = $this->cobranca(['permite_desconto' => false]);
        $this->enviar($c2, ['desc_tipo' => 'percentual', 'desc_valor' => '5', 'desc_motivo' => 'x'], comPin: true)->assertStatus(422);
        $this->assertSame('nenhum', $this->linha($c2)->fresh()->ajuste);
    }

    public function test_um_ajuste_por_linha_preco_e_desconto_nao_convivem(): void
    {
        $c = $this->cobranca();
        $this->enviar($c, ['preco' => '90,00', 'preco_motivo' => 'Ajuste'], comPin: true)->assertOk();
        $this->enviar($c, ['preco' => '90,00', 'desc_tipo' => 'percentual', 'desc_valor' => '5', 'desc_motivo' => 'x'], comPin: true)->assertStatus(422);
        $this->assertSame('preco', $this->linha($c)->fresh()->ajuste);

        $c2 = $this->cobranca();
        $this->enviar($c2, ['desc_tipo' => 'percentual', 'desc_valor' => '5', 'desc_motivo' => 'x'])->assertOk();
        $this->enviar($c2, ['preco' => '90,00', 'preco_motivo' => 'Ajuste', 'desc_tipo' => 'percentual', 'desc_valor' => '5', 'desc_motivo' => 'x'], comPin: true)->assertStatus(422);
        $this->assertSame('desconto', $this->linha($c2)->fresh()->ajuste);
    }

    public function test_quantidade_acompanha_o_percentual_e_o_geral_nao_incide_na_linha_com_desconto_e_o_estorno_fecha(): void
    {
        $c = $this->cobranca();
        $this->enviar($c, ['desc_tipo' => 'percentual', 'desc_valor' => '10', 'desc_motivo' => 'x'])->assertOk();
        $this->enviar($c, ['quantidade' => 2, 'desc_tipo' => 'percentual', 'desc_valor' => '10', 'desc_motivo' => 'x'])->assertOk();
        $l = $this->linha($c)->fresh();
        $this->assertSame([2, 2000, 18000], [$l->quantidade, $l->desconto_centavos, $l->subtotal_centavos]);

        // Geral de 10% só na consulta (150,00): 15,00.
        $this->enviar($c, ['quantidade' => 2, 'desc_tipo' => 'percentual', 'desc_valor' => '10', 'desc_motivo' => 'x'],
            ['desconto_tipo' => 'percentual', 'desconto_valor' => '10', 'desconto_motivo' => 'Geral'], comPin: true)->assertOk();
        $this->assertSame(1500, (int) $c->fresh()->desconto_centavos);
        $this->assertSame(15000 + 18000 - 1500, $c->fresh()->total_centavos);

        $svc = app(CobrancaService::class);
        $svc->fechar($c->id, self::T);
        $pago = $this->receberCobrancaAtual($svc, $c->id, 'pix', self::T);
        $plano = $svc->planoDoEstorno($c->id, 'tudo', [], self::T);
        $this->assertSame($pago->total_centavos, $plano['valor_centavos'], 'o rateio fecha no total pago, ao centavo');

        // Estorno de 1 das 2 unidades da linha com desconto: metade do líquido da linha (180,00 / 2).
        $linha = $this->linha($c);
        $parcial = $svc->planoDoEstorno($c->id, 'itens', [['item_id' => $linha->id, 'quantidade' => 1]], self::T);
        $this->assertSame(9000, $parcial['valor_centavos']);
    }

    public function test_a_prévia_nao_grava_e_o_receber_nao_rebaixa_a_linha_com_desconto(): void
    {
        $c = $this->cobranca();
        $this->enviar($c, ['desc_tipo' => 'percentual', 'desc_valor' => '10', 'desc_motivo' => 'x'])->assertOk();
        $this->produto->update(['preco_centavos' => 5000]); // catálogo cai: a linha com desconto não é mexida
        $svc = app(CobrancaService::class);
        $svc->fechar($c->id, self::T);
        $pago = $this->receberCobrancaAtual($svc, $c->id, 'pix', self::T);
        $this->assertSame(15000 + 9000, $pago->total_centavos);
        $this->assertSame(10000, $this->linha($c)->fresh()->preco_unitario_centavos);
    }
    public function test_supervisor_de_outro_setor_nao_autoriza_nem_preco_nem_desconto(): void
    {
        $c = $this->cobranca();
        $petshop = $this->usuarioClinica('atendente');
        app(\App\Services\SupervisaoService::class)->marcarSupervisor($petshop->id, 'petshop', $this->usuarioClinica('dono')->id, self::T);
        $this->comPin($petshop->fresh(), '482915');

        $corpo = fn (array $linha, array $extra = []) => (function () use ($c, $linha, $extra) {
            $r = $this->postJson('/agente/formulario', ['tool' => 'editar_cobranca', 'id' => $c->id])->assertOk();

            return ['proposta' => $r->json('proposta'), 'senha_admin' => '482915', 'valores' => ['versao' => $r->json('formulario.edicao_cobranca.versao'),
                'linhas' => [['item_id' => $this->linha($c)->id, 'quantidade' => 1, 'remover' => false, ...$linha]], 'novos' => [], ...$extra]];
        })();

        // 29/11: o PIN de outro setor tem a MESMA resposta do PIN errado (403) e a proposta segue aberta.
        $this->postJson('/agente/confirmar', $corpo(['preco' => '50,00', 'preco_motivo' => 'x']))->assertStatus(403)->assertJsonPath('proposta_aberta', true);
        $this->postJson('/agente/confirmar', $corpo(['desc_tipo' => 'percentual', 'desc_valor' => '30', 'desc_motivo' => 'x']))->assertStatus(403);
        $this->postJson('/agente/confirmar', $corpo([], ['desconto_tipo' => 'reais', 'desconto_valor' => '20', 'desconto_motivo' => 'x']))->assertStatus(403);
        $linha = $this->linha($c)->fresh();
        $this->assertSame(['nenhum', 10000], [$linha->ajuste, $linha->subtotal_centavos]);
        $this->assertSame(0, (int) $c->fresh()->desconto_centavos);
    }

    public function test_quantidade_menor_nao_leva_o_desconto_em_reais_acima_de_10_por_cento_sem_pin(): void
    {
        $c = $this->cobranca(['preco_centavos' => 1000]);
        $svc = app(CobrancaService::class);
        $svc->adicionarItem($c->id, $this->produto->id, 9, self::T); // 10 x R$ 10,00 numa linha só? cada adicionarItem cria linha: usa a soma
        $linhas = $c->itens()->where('catalogo_item_id', $this->produto->id)->get();
        $this->assertGreaterThanOrEqual(1, $linhas->count());

        $linha = $linhas->first();
        $linha->update(['quantidade' => 10, 'subtotal_centavos' => 10000]);
        $svc->editarItens($c->id, ['versao' => $this->versao($c), 'linhas' => [['item_id' => $linha->id, 'quantidade' => 10, 'remover' => false,
            'desc_tipo' => 'reais', 'desc_valor' => '10,00', 'desc_motivo' => 'x']], 'novos' => []], self::T);
        $this->assertSame(1000, $linha->fresh()->desconto_centavos); // exatamente 10% de 100,00, sem PIN

        $this->expectException(\App\Exceptions\RegraDeNegocioException::class);
        $this->expectExceptionMessage('exige o PIN');
        $svc->editarItens($c->id, ['versao' => $this->versao($c), 'linhas' => [['item_id' => $linha->id, 'quantidade' => 1, 'remover' => false,
            'desc_tipo' => 'reais', 'desc_valor' => '10,00', 'desc_motivo' => 'x']], 'novos' => []], self::T);
    }

    private function versao(Cobranca $c): string
    {
        return app(CobrancaService::class)->editor($c->id, self::T)['versao'];
    }

    public function test_desconto_ja_gravado_nao_tem_o_motivo_reescrito_sem_pin(): void
    {
        $c = $this->cobranca();
        $this->enviar($c, ['desc_tipo' => 'percentual', 'desc_valor' => '30', 'desc_motivo' => 'Motivo autorizado'], comPin: true)->assertOk();
        // Reenvia o mesmo desconto com motivo vazio e depois com outro motivo: nada muda, nem pede PIN.
        $this->enviar($c, ['desc_tipo' => 'percentual', 'desc_valor' => '30', 'desc_motivo' => ''])->assertOk();
        $this->enviar($c, ['desc_tipo' => 'percentual', 'desc_valor' => '30', 'desc_motivo' => 'Reescrito'])->assertOk();
        $this->assertSame('Motivo autorizado', $this->linha($c)->fresh()->desconto_motivo);
        $this->assertSame(auth()->id(), $this->linha($c)->fresh()->desconto_autorizado_por);
    }
    public function test_quantidade_sem_o_campo_do_desconto_tambem_nao_estoura_o_teto_sem_pin(): void
    {
        $c = $this->cobranca(['preco_centavos' => 1000]);
        $linha = $c->itens()->where('catalogo_item_id', $this->produto->id)->sole();
        $linha->update(['quantidade' => 10, 'subtotal_centavos' => 10000]);
        $svc = app(CobrancaService::class);
        $svc->editarItens($c->id, ['versao' => $this->versao($c), 'linhas' => [['item_id' => $linha->id, 'quantidade' => 10, 'remover' => false,
            'desc_tipo' => 'reais', 'desc_valor' => '10,00', 'desc_motivo' => 'x']], 'novos' => []], self::T);

        // Sem desc_valor na requisição: só a quantidade desce (10 -> 1) e o desconto de R$ 10,00 viraria 100%.
        $pedido = ['linhas' => [['item_id' => $linha->id, 'quantidade' => 1, 'remover' => false]], 'novos' => []];
        $this->assertTrue($svc->exigePinNaEdicao($c->id, $pedido, self::T), 'a pré-checagem pede o PIN');
        try {
            $svc->editarItens($c->id, ['versao' => $this->versao($c), ...$pedido], self::T);
            $this->fail('Não pode gravar 100% de desconto sem PIN.');
        } catch (\App\Exceptions\RegraDeNegocioException $e) {
            $this->assertStringContainsString('exige o PIN', $e->getMessage());
        }
        $this->assertSame([10, 1000], [$linha->fresh()->quantidade, $linha->fresh()->desconto_centavos]);
    }

    public function test_motivo_do_desconto_geral_ja_autorizado_nao_e_reescrito_sem_pin(): void
    {
        $c = $this->cobranca();
        $geral = fn (string $motivo) => ['desconto_tipo' => 'reais', 'desconto_valor' => '50,00', 'desconto_motivo' => $motivo];
        $this->enviar($c, [], $geral('Cliente fiel'), comPin: true)->assertOk();
        $this->enviar($c, [], $geral('Reescrito sem PIN'))->assertOk();
        $this->assertSame('Cliente fiel', $c->fresh()->desconto_motivo);
        $this->assertSame(auth()->id(), $c->fresh()->desconto_autorizado_por);
    }

    public function test_documento_do_recibo_nunca_sai_no_json_do_registro(): void
    {
        $c = $this->cobranca();
        $c->forceFill(['documento_recibo' => '529.982.247-25'])->save();
        $this->assertArrayNotHasKey('documento_recibo', $c->fresh()->toArray());
        $this->assertStringNotContainsString('529.982', $c->fresh()->toJson());
    }
}
