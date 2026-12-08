<?php

namespace Tests\Feature\Clinica;

use App\Models\AuditLog;
use App\Models\Cobranca;
use App\Models\PropostaAberta;
use App\Services\CobrancaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CenarioClinica;
use Tests\Concerns\SimulaAgente;
use Tests\TestCase;

/**
 * 29/11: a proposta fica no banco (tenant + usuário), não expira por tempo e não é perdida por PIN errado. No Confirmar, o estado
 * de que ela depende (preço, estoque, cobrança) é conferido e, se mudou, a proposta segue aberta com o card refeito.
 * 07/12 (decisão do Lucas): ela sobrevive ao F5 e termina junto com a conversa ("Nova conversa") ou a sessão (sair e entrar).
 */
class PropostaPersistenteTest extends TestCase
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

    private function cobranca(): Cobranca
    {
        $servico = $this->item();
        $this->produto = $this->produto(['setor' => 'clinica', 'categoria' => 'farmacia', 'preco_centavos' => 10000]);
        $c = app(CobrancaService::class)->abrir($this->agendamentoDireto($this->pet(), $this->usuarioClinica('veterinario'), $servico)->id, self::T);

        return app(CobrancaService::class)->adicionarItem($c->id, $this->produto->id, 1, self::T);
    }

    /** O card de "Editar cobrança" que muda o preço de uma linha (exige PIN). Devolve [proposta, valores]. */
    private function cardDePreco(Cobranca $c): array
    {
        $r = $this->postJson('/agente/formulario', ['tool' => 'editar_cobranca', 'id' => $c->id])->assertOk();
        $linha = $c->itens()->where('catalogo_item_id', $this->produto->id)->sole();

        return [$r->json('proposta'), ['versao' => $r->json('formulario.edicao_cobranca.versao'), 'novos' => [],
            'linhas' => [['item_id' => $linha->id, 'quantidade' => 1, 'remover' => false, 'preco' => '130,00', 'preco_motivo' => 'Valor de balcão']]]];
    }

    public function test_a_proposta_vai_para_o_banco_presa_ao_tenant_e_ao_usuario_e_o_conteudo_vai_criptografado(): void
    {
        $c = $this->cobranca();
        $this->postJson('/agente/formulario', ['tool' => 'editar_cobranca', 'id' => $c->id])->assertOk();

        $linha = PropostaAberta::sole();
        $this->assertSame([self::T, auth()->id(), 'editar_cobranca', 'formulario'], [$linha->tenant_id, $linha->user_id, $linha->tool, $linha->origem]);
        $this->assertSame([], (array) session('confirmacoes', []), 'o rascunho não mora mais na sessão');
        $cru = (string) DB::table('propostas_abertas')->value('conteudo');
        $this->assertStringNotContainsString('editar_cobranca', $cru, 'o conteúdo grava criptografado');
    }

    public function test_a_proposta_nao_tem_prazo(): void
    {
        $c = $this->cobranca();
        [$proposta, $valores] = $this->cardDePreco($c);

        $this->travel(3)->hours(); // muito além dos antigos 5 min

        $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => $valores, 'senha_admin' => self::PIN])->assertOk();
        $this->assertSame(0, PropostaAberta::count(), 'confirmada: a linha sai');
        $this->assertSame(13000, $c->itens()->where('catalogo_item_id', $this->produto->id)->sole()->preco_unitario_centavos);
    }

    /** Card aberto por um botão dentro do chat: devolve o id da proposta. */
    private function cardNoChat(Cobranca $c): string
    {
        return $this->postJson('/agente/formulario', ['tool' => 'editar_cobranca', 'id' => $c->id, 'chat' => true])->assertOk()->json('proposta');
    }

    private function telaDoAgente(): \Illuminate\Testing\TestResponse
    {
        config(['sentinel.front' => 'react']);

        return $this->get('/agente')->assertOk();
    }

    public function test_card_aberto_pelo_chat_volta_no_f5_no_lugar_dele_e_sem_repetir(): void
    {
        $proposta = $this->cardNoChat($this->cobranca());

        $this->telaDoAgente()->assertInertia(fn ($p) => $p->where('historico.0.proposta.proposta', $proposta)->count('historico', 1)->count('propostas', 0));
        $this->telaDoAgente()->assertInertia(fn ($p) => $p->where('historico.0.proposta.proposta', $proposta));
        $this->assertSame(1, PropostaAberta::count());
    }

    public function test_card_do_chat_que_saiu_do_historico_volta_em_propostas(): void
    {
        $proposta = $this->cardNoChat($this->cobranca());
        $dados = session('agente_conversa');
        $dados['mensagens'] = [];
        session(['agente_conversa' => $dados]);

        $this->telaDoAgente()->assertInertia(fn ($p) => $p->count('propostas', 1)->where('propostas.0.proposta', $proposta));
    }

    public function test_card_de_outra_tela_e_de_conversa_antiga_nao_aparecem_no_chat(): void
    {
        $c = $this->cobranca();
        $this->cardDePreco($c); // aberto por tela (sem "chat")
        $this->telaDoAgente()->assertInertia(fn ($p) => $p->count('historico', 0)->count('propostas', 0));

        $this->cardNoChat($c);
        $this->travel(121)->minutes(); // a conversa vence
        $this->telaDoAgente()->assertInertia(fn ($p) => $p->count('historico', 0)->count('propostas', 0));
        $this->assertSame(1, PropostaAberta::count(), 'a do chat vencido é cancelada; a da outra tela fica');
        $this->assertSame(1, AuditLog::where('resultado', 'cancelado')->count());
    }

    public function test_confirmar_depois_de_a_conversa_vencer_nao_grava(): void
    {
        $c = $this->cobranca();
        $proposta = $this->cardNoChat($c);
        $this->travel(121)->minutes();

        $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => [], 'senha_admin' => self::PIN])->assertStatus(422);

        $this->assertSame(0, PropostaAberta::count());
        $this->assertSame(1, AuditLog::where('resultado', 'cancelado')->count());
        $this->assertSame(10000, $c->itens()->where('catalogo_item_id', $this->produto->id)->sole()->preco_unitario_centavos);
    }

    public function test_nova_conversa_nao_cancela_o_card_do_chat_de_outro_aparelho(): void
    {
        $proposta = $this->cardNoChat($this->cobranca());
        session()->forget('agente_conversa'); // outro aparelho: mesma conta, outra conversa

        $this->postJson('/agente/nova')->assertOk();

        $this->assertSame([$proposta], PropostaAberta::pluck('proposta')->all());
    }

    public function test_nova_conversa_cancela_e_audita_as_do_chat_e_nao_mexe_no_card_de_outra_tela(): void
    {
        $c = $this->cobranca();
        [$daTela] = $this->cardDePreco($c);
        $this->cardNoChat($c);
        $this->comando('registrar_venda', ['itens' => [['catalogo_item_id' => $this->produto->id, 'quantidade' => 1]], 'forma_pagamento' => 'pix'])->assertOk();
        $this->assertSame(3, PropostaAberta::count());

        $this->postJson('/agente/nova')->assertOk();

        $this->assertSame([$daTela], PropostaAberta::pluck('proposta')->all());
        $this->assertSame(2, AuditLog::where('resultado', 'cancelado')->count());
        $this->telaDoAgente()->assertInertia(fn ($p) => $p->count('historico', 0)->count('propostas', 0));
    }

    public function test_salvar_e_nova_conversa_tem_um_unico_desfecho_em_ambas_as_ordens(): void
    {
        $this->cobranca();
        $abrir = fn () => $this->comando('registrar_venda', [
            'itens' => [['catalogo_item_id' => $this->produto->id, 'quantidade' => 1]],
            'forma_pagamento' => 'pix',
        ])->assertOk()->json('proposta');
        $cancelada = $abrir();
        $this->postJson('/agente/nova')->assertOk();
        $this->postJson('/agente/confirmar', ['proposta' => $cancelada])->assertUnprocessable();

        $concluida = $abrir();
        $this->postJson('/agente/confirmar', ['proposta' => $concluida, 'valores' => ['forma_pagamento' => 'pix']])->assertOk();
        $this->postJson('/agente/nova')->assertOk();

        $desfechos = AuditLog::where('tool', 'registrar_venda')->whereIn('resultado', ['cancelado', 'sucesso'])
            ->orderBy('id')->pluck('resultado')->all();
        $this->assertSame(['cancelado', 'sucesso'], $desfechos);
    }

    public function test_sair_cancela_e_audita_todas(): void
    {
        $c = $this->cobranca();
        $this->cardDePreco($c);
        $this->cardNoChat($c);

        $this->post('/logout')->assertRedirect('/login');

        $this->assertSame(0, PropostaAberta::count());
        $this->assertSame(2, AuditLog::where('tool', 'editar_cobranca')->where('resultado', 'cancelado')->count());
    }

    public function test_entrar_numa_sessao_nova_cancela_o_que_sobrou_e_so_do_proprio_usuario(): void
    {
        $c = $this->cobranca();
        $this->cardDePreco($c);
        $outro = $this->logarComo('recepcao', self::T);
        $this->postJson('/agente/formulario', ['tool' => 'criar_tutor'])->assertOk();
        $this->assertSame(2, PropostaAberta::count());
        $outro->forceFill(['password' => 'Senha-de-teste-123'])->save();
        \Illuminate\Support\Facades\Auth::logout();

        $this->post('/login', ['email' => $outro->email, 'password' => 'Senha-de-teste-123'])->assertRedirect();

        $this->assertSame(['editar_cobranca'], PropostaAberta::pluck('tool')->all(), 'a do outro usuário fica');
    }

    public function test_outro_usuario_nao_ve_confirma_nem_cancela_a_proposta(): void
    {
        $c = $this->cobranca();
        [$proposta, $valores] = $this->cardDePreco($c);

        $this->logarComo('recepcao', self::T);
        $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => $valores, 'senha_admin' => self::PIN])->assertStatus(422);
        $this->postJson('/agente/cancelar', ['proposta' => $proposta])->assertStatus(422);
        $this->assertSame(1, PropostaAberta::count());
    }

    public function test_cancelar_apaga_a_proposta_e_audita_cancelado(): void
    {
        $c = $this->cobranca();
        [$proposta] = $this->cardDePreco($c);

        $this->postJson('/agente/cancelar', ['proposta' => $proposta])->assertOk();
        $this->assertSame(0, PropostaAberta::count());
        $this->assertSame(1, AuditLog::where('tool', 'editar_cobranca')->where('resultado', 'cancelado')->count());
    }

    public function test_pin_errado_nao_encerra_a_proposta_audita_a_tentativa_e_o_pin_certo_depois_confirma(): void
    {
        $c = $this->cobranca();
        [$proposta, $valores] = $this->cardDePreco($c);

        $r = $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => $valores, 'senha_admin' => '000000'])->assertStatus(403);
        $this->assertTrue((bool) $r->json('proposta_aberta'));
        $this->assertSame('senha_admin', $r->json('campo'));
        $this->assertNotEmpty($r->json('erros.senha_admin'));
        $this->assertSame(1, PropostaAberta::count(), 'a proposta segue aberta');
        $this->assertSame(1, AuditLog::where('tool', 'editar_cobranca')->where('resultado', 'negado')->count(), 'cada tentativa negada é auditada');
        $this->assertSame(10000, $c->itens()->where('catalogo_item_id', $this->produto->id)->sole()->preco_unitario_centavos);

        $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => $valores, 'senha_admin' => self::PIN])->assertOk();
        $this->assertSame(13000, $c->itens()->where('catalogo_item_id', $this->produto->id)->sole()->preco_unitario_centavos);
    }

    public function test_pin_de_supervisor_de_outro_setor_tem_a_mesma_resposta_do_pin_errado_e_a_proposta_segue_aberta(): void
    {
        $c = $this->cobranca();
        [$proposta, $valores] = $this->cardDePreco($c);
        $petshop = $this->comPin($this->usuarioClinica('atendente', self::T), '246810');
        $petshop->forceFill(['supervisor_setor' => 'petshop'])->save();

        $errado = $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => $valores, 'senha_admin' => '000000']);
        $outroSetor = $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => $valores, 'senha_admin' => '246810']);

        $this->assertSame([403, $errado->json('codigo'), $errado->json('mensagem')], [$outroSetor->status(), $outroSetor->json('codigo'), $outroSetor->json('mensagem')]);
        $this->assertTrue((bool) $outroSetor->json('proposta_aberta'));
        $this->assertSame(1, PropostaAberta::count());
        $this->assertSame(10000, $c->itens()->where('catalogo_item_id', $this->produto->id)->sole()->preco_unitario_centavos);
    }

    public function test_bloqueio_do_pin_devolve_429_com_o_tempo_e_a_proposta_segue_aberta(): void
    {
        $c = $this->cobranca();
        [$proposta, $valores] = $this->cardDePreco($c);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => $valores, 'senha_admin' => '00000'.$i])->assertStatus(403);
        }
        $r = $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => $valores, 'senha_admin' => self::PIN])->assertStatus(429);
        $this->assertTrue((bool) $r->json('proposta_aberta'));
        $this->assertGreaterThan(0, (int) $r->json('segundos'));
        $this->assertSame('senha_admin', $r->json('campo'));
        $this->assertSame(1, PropostaAberta::count());
    }

    public function test_estado_que_mudou_recusa_o_confirmar_mantem_a_proposta_e_o_segundo_confirmar_vale_o_estado_novo(): void
    {
        $agenda = $this->agendamentoDireto($this->pet(), $this->usuarioClinica('veterinario'), $this->item());
        $this->liberado($agenda);
        $c = app(CobrancaService::class)->cobrarAtendimento($agenda->id, self::T);
        $servico = $c->itens()->orderBy('id')->firstOrFail();
        $proposta = $this->comando('receber_cobranca', ['id' => $c->id])->assertOk()->json('proposta');
        $this->assertNotNull(PropostaAberta::sole()->referencia);

        $servico->update(['quantidade' => 2, 'subtotal_centavos' => $servico->subtotal_centavos * 2]);
        $c->update(['total_centavos' => $c->total_centavos + $servico->preco_unitario_centavos]);

        $r = $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => ['forma_pagamento' => 'pix']])->assertStatus(422);
        $this->assertSame('AI_STATE_CHANGED', $r->json('codigo'));
        $this->assertTrue((bool) $r->json('proposta_aberta'));
        $this->assertSame('fechada', $c->fresh()->status);
        $this->assertSame(1, PropostaAberta::count());

        $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'revisao_financeira' => $r->json('formulario.revisao_financeira'), 'valores' => ['forma_pagamento' => 'pix']])->assertOk();
        $this->assertSame('paga', $c->fresh()->status);
    }

    public function test_preco_do_catalogo_que_mudou_recusa_a_venda_e_a_proposta_segue_aberta(): void
    {
        $item = $this->produto(['preco_centavos' => 5000]);
        $proposta = $this->comando('registrar_venda', ['itens' => [['catalogo_item_id' => $item->id, 'quantidade' => 1]], 'forma_pagamento' => 'pix'])->assertOk()->json('proposta');

        $item->update(['preco_centavos' => 6000]);

        $r = $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => []])->assertStatus(422);
        $this->assertSame('AI_STATE_CHANGED', $r->json('codigo'));
        $this->assertSame(1, PropostaAberta::count());
        $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => []])->assertOk();
        $this->assertSame(0, PropostaAberta::count());
    }
    public function test_usuario_de_outro_tenant_nao_ve_confirma_nem_cancela_a_proposta(): void
    {
        $c = $this->cobranca();
        [$proposta, $valores] = $this->cardDePreco($c);

        $this->logarComo('dono', self::OUTRO_TENANT);
        config(['sentinel.tenants_clinica' => [self::T, self::OUTRO_TENANT]]);
        $mesmaResposta = $this->postJson('/agente/cancelar', ['proposta' => (string) \Illuminate\Support\Str::uuid()]);
        $r = $this->postJson('/agente/cancelar', ['proposta' => $proposta]);
        $this->assertSame([$mesmaResposta->status(), $mesmaResposta->json()], [$r->status(), $r->json()], 'igual a uma proposta que nunca existiu');
        $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => $valores, 'senha_admin' => self::PIN])->assertStatus(422);
        $this->assertSame(1, PropostaAberta::count());
    }

    public function test_proposta_que_nao_decifra_nao_derruba_a_lista_nem_a_tela(): void
    {
        $c = $this->cobranca();
        $this->cardDePreco($c);
        DB::table('propostas_abertas')->update(['conteudo' => 'lixo-que-nao-e-um-payload-valido']); // como se a APP_KEY tivesse mudado

        $this->assertSame([], app(\App\Services\ConfirmacoesPendentes::class)->abertas());
    }    public function test_pin_de_outro_setor_nao_devolve_a_tentativa_e_a_sexta_recebe_429_como_se_fosse_erro(): void
    {
        $c = $this->cobranca();
        [$proposta, $valores] = $this->cardDePreco($c);
        $petshop = $this->comPin($this->usuarioClinica('atendente', self::T), '246810');
        $petshop->forceFill(['supervisor_setor' => 'petshop'])->save();

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => $valores, 'senha_admin' => '00000'.$i])->assertStatus(403);
        }
        $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => $valores, 'senha_admin' => '246810'])->assertStatus(403); // 5ª: conta como erro
        $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => $valores, 'senha_admin' => self::PIN])->assertStatus(429); // até o PIN certo espera
    }}
