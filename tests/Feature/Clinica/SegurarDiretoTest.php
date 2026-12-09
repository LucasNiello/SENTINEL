<?php

namespace Tests\Feature\Clinica;

use App\Models\Cobranca;
use App\Services\CobrancaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CenarioClinica;
use Tests\TestCase;

/**
 * 08/12: excluir e cancelar direto na tela (segurar já confirma). A tela abre a proposta e confirma na mesma ação
 * (gravarCadastro); o botão apagado usa o motivo que o servidor manda.
 */
class SegurarDiretoTest extends TestCase
{
    use CenarioClinica, RefreshDatabase;

    private function direto(string $tool, int $id, array $valores = [])
    {
        $proposta = $this->postJson('/agente/formulario', ['tool' => $tool, 'id' => $id])->assertOk()->json('proposta');

        return $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => $valores]);
    }

    private function agendado(array $extra = [])
    {
        return $this->agendamentoDireto($this->pet(), $this->usuarioClinica('veterinario'), $this->item(),
            ['inicio' => now()->setTime(10, 0), 'fim' => now()->setTime(10, 30), 'status' => 'agendado', ...$extra]);
    }

    public function test_cancelar_cobranca_direto_sem_valores(): void
    {
        $this->logarComo('dono', self::T);
        $agenda = $this->liberado($this->agendado(['status' => 'realizado']));
        $cobranca = app(CobrancaService::class)->cobrarAtendimento($agenda->id, self::T);

        $this->direto('cancelar_cobranca', $cobranca->id)->assertOk()->assertJsonPath('tipo', 'resultado_escrita');
        $this->assertSame('cancelada', Cobranca::findOrFail($cobranca->id)->status);
    }

    public function test_agenda_manda_o_impedimento_e_cancela_direto(): void
    {
        config(['sentinel.front' => 'react']);
        $this->logarComo('dono', self::T);
        $livre = $this->agendado();
        $cobrado = $this->liberado($this->agendado(['inicio' => now()->setTime(11, 0), 'fim' => now()->setTime(11, 30), 'status' => 'realizado']));
        app(CobrancaService::class)->cobrarAtendimento($cobrado->id, self::T);
        $cobrado->forceFill(['status' => 'confirmado'])->save();

        $this->get('/agenda?escopo=geral')->assertOk()->assertInertia(fn ($p) => $p
            ->where("cancelamentos.{$livre->id}.impedimento", null)->where("cancelamentos.{$livre->id}.crmv", false)
            ->where("cancelamentos.{$cobrado->id}.impedimento", fn ($m) => str_contains((string) $m, 'cobrança')));

        $this->direto('alterar_status_agendamento', $livre->id, ['novo_status' => 'cancelado'])->assertOk()->assertJsonPath('tipo', 'resultado_escrita');
        $this->assertSame('cancelado', $livre->fresh()->status);
        $this->direto('alterar_status_agendamento', $cobrado->id, ['novo_status' => 'cancelado'])->assertStatus(422);
        $this->assertSame('confirmado', $cobrado->fresh()->status);
    }

    public function test_vendedor_nao_chega_a_agenda_nem_aos_cancelamentos(): void
    {
        config(['sentinel.front' => 'react']);
        $this->logarComo('vendedor', self::T);
        $this->agendado(['setor' => 'petshop']);

        $this->get('/agenda')->assertForbidden();
    }

    public function test_apagar_de_vez_vem_apagado_para_quem_tem_historico(): void
    {
        $semHistorico = $this->usuarioClinica('recepcao');
        $comHistorico = $this->usuarioClinica('atendente');
        $this->actingAs($comHistorico);
        $this->postJson('/agente/consultar', ['tool' => 'consultar_tutores', 'filtros' => []]);
        $this->logarComo('dono', self::T);
        foreach ([$semHistorico, $comHistorico] as $u) {
            $this->postJson("/supervisao/usuarios/{$u->id}/excluir")->assertOk();
        }

        $lista = collect($this->getJson('/supervisao/supervisores?situacao=excluidos')->assertOk()->json('usuarios'))->keyBy('id');
        $this->assertNull($lista[$semHistorico->id]['impedimento_apagar']);
        $this->assertStringContainsString('histórico', $lista[$comHistorico->id]['impedimento_apagar']);
        $this->assertArrayNotHasKey('impedimento_apagar', $this->getJson('/supervisao/supervisores')->json('usuarios.0'));
    }

    public function test_ficha_do_pet_no_chat_diz_o_impedimento_so_a_quem_pode_excluir(): void
    {
        config(['sentinel.front' => 'react']);
        $agenda = $this->agendado();

        $this->logarComo('dono', self::T);
        $this->assertNotEmpty($this->getJson("/pets/{$agenda->pet_id}/ficha")->assertOk()->json('impedimento_excluir'));

        $this->logarComo('recepcao', self::T);
        $this->getJson("/pets/{$agenda->pet_id}/ficha")->assertOk()->assertJsonPath('pode.excluir_pet', false)->assertJsonPath('impedimento_excluir', null);
    }

    public function test_horario_que_mudou_depois_da_tela_nao_e_cancelado(): void
    {
        $this->logarComo('dono', self::T);
        $agendamento = $this->agendado();
        $vista = (string) $agendamento->fresh()->getRawOriginal('updated_at');
        $this->travel(5)->seconds();
        $agendamento->forceFill(['inicio' => now()->setTime(15, 0), 'fim' => now()->setTime(15, 30)])->save();

        $this->postJson('/agente/formulario', ['tool' => 'alterar_status_agendamento', 'id' => $agendamento->id, 'versao_vista' => $vista])
            ->assertStatus(409)->assertJsonPath('codigo', 'AI_STATE_CHANGED');
        $this->assertSame('agendado', $agendamento->fresh()->status);
        $this->postJson('/agente/formulario', ['tool' => 'alterar_status_agendamento', 'id' => $agendamento->id,
            'versao_vista' => (string) $agendamento->fresh()->getRawOriginal('updated_at')])->assertOk();
    }

    public function test_motivo_de_exclusao_so_para_quem_pode_excluir_e_no_proprio_tenant(): void
    {
        $agenda = $this->agendado();
        $alheio = $this->pet($this->tutor(self::OUTRO_TENANT), self::OUTRO_TENANT);

        $this->logarComo('dono', self::T);
        $this->assertNotEmpty($this->getJson("/cadastros/impedimento/pet/{$agenda->pet_id}")->assertOk()->json('impedimento'));
        $this->getJson("/cadastros/impedimento/pet/{$alheio->id}")->assertNotFound();

        $this->logarComo('recepcao', self::T);
        $this->getJson("/cadastros/impedimento/pet/{$agenda->pet_id}")->assertForbidden();
    }

    public function test_painel_no_menu_so_do_dono(): void
    {
        config(['sentinel.front' => 'react']);

        $this->logarComo('dono', self::T);
        $this->get('/cadastros')->assertOk()->assertInertia(fn ($p) => $p->where('menu.0.caminho', 'painel')->etc());

        $this->logarComo('recepcao', self::T);
        $this->get('/cadastros')->assertOk()->assertInertia(fn ($p) => $p->where('menu.0.caminho', 'agente')->etc());
    }
}
