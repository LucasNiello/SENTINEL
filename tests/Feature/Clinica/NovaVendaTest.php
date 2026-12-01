<?php

namespace Tests\Feature\Clinica;

use App\Models\Venda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CenarioClinica;
use Tests\Concerns\SimulaAgente;
use Tests\TestCase;

/**
 * 01/12: tela "Nova venda" em /vendas. A equipe monta o carrinho SEM o agente; o /agente/formulario abre o card já com os
 * itens (só id e quantidade, nunca preço) e o servidor decide preço, setor, estoque e PIN no Revisar/Confirmar.
 */
class NovaVendaTest extends TestCase
{
    use CenarioClinica, RefreshDatabase, SimulaAgente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'America/Sao_Paulo'));
        $this->prepararAgente();
    }

    public function test_a_tela_de_vendas_oferece_nova_venda_a_quem_pode_vender(): void
    {
        config(['sentinel.front' => 'react']);
        $this->logarComo('vendedor', self::T);

        $this->get('/vendas')->assertOk()->assertInertia(fn ($p) => $p->component('Financeiro', false)->where('podeNovaVenda', true));
    }

    public function test_formulario_abre_o_card_com_o_carrinho_e_o_servidor_confere_o_preco(): void
    {
        $racao = $this->produto();
        $this->logarComo('vendedor', self::T);

        $card = $this->postJson('/agente/formulario', ['tool' => 'registrar_venda', 'itens' => [['catalogo_item_id' => $racao->id, 'quantidade' => 2]]])
            ->assertOk()->assertJsonPath('tipo', 'confirmacao_pendente')->assertJsonPath('tool', 'registrar_venda');
        $this->assertSame([['catalogo_item_id' => $racao->id, 'quantidade' => 2]], $card->json('argumentos.itens'));

        // Revisar → Confirmar: a venda grava com o preço do catálogo (21000 x 2), quem vende é quem está logado.
        $token = (string) $this->postJson('/agente/revisar', ['proposta' => $card->json('proposta'), 'valores' => ['forma_pagamento' => 'pix']])->assertOk()->json('token');
        $this->confirmar($token)->assertOk();

        $venda = Venda::query()->sole();
        $this->assertSame(42000, (int) $venda->total_centavos);
        $this->assertSame(8, $racao->fresh()->estoque);
    }

    public function test_sem_itens_ou_com_preco_no_carrinho_o_formulario_recusa(): void
    {
        $racao = $this->produto();
        $this->logarComo('vendedor', self::T);

        $this->postJson('/agente/formulario', ['tool' => 'registrar_venda'])->assertStatus(422);
        $this->postJson('/agente/formulario', ['tool' => 'registrar_venda', 'itens' => []])->assertStatus(422);
        $this->postJson('/agente/formulario', ['tool' => 'registrar_venda', 'itens' => [['catalogo_item_id' => $racao->id, 'quantidade' => 1, 'preco_centavos' => 1]]])->assertStatus(422);
        $this->assertSame(0, Venda::query()->count());
    }

    public function test_item_de_outro_setor_nao_vira_venda_para_o_papel(): void
    {
        $remedio = $this->produto(['setor' => 'clinica', 'categoria' => 'farmacia']);
        $this->logarComo('vendedor', self::T);

        $card = $this->postJson('/agente/formulario', ['tool' => 'registrar_venda', 'itens' => [['catalogo_item_id' => $remedio->id, 'quantidade' => 1]]])->assertOk();
        $revisao = $this->postJson('/agente/revisar', ['proposta' => $card->json('proposta'), 'valores' => []]);

        $this->assertNotSame(200, $revisao->status());
        $this->assertSame(0, Venda::query()->count());
    }
}
