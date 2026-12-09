<?php

namespace Tests\Feature\Clinica;

use App\Models\Agendamento;
use App\Models\AuditLog;
use App\Models\Lancamento;
use App\Models\Pet;
use App\Models\Prontuario;
use App\Models\Tutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CenarioClinica;
use Tests\Concerns\SimulaAgente;
use Tests\TestCase;

/** 08/12: despesas por setor (dono e Administração), atendimento de emergência (veterinário) e o painel com o financeiro. */
class DespesasEEmergenciaTest extends TestCase
{
    use CenarioClinica, RefreshDatabase, SimulaAgente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararAgente();
        config(['sentinel.front' => 'react']);
    }

    private function despesa(array $troca = []): array
    {
        return ['descricao' => 'Reposição de ração', 'valor' => '1.250,50', 'data' => now()->toDateString(), 'categoria' => 'Compras de estoque',
            'setor' => 'petshop', ...$troca];
    }

    public function test_dono_e_administracao_lancam_e_excluem_despesa_por_setor_com_auditoria(): void
    {
        foreach (['dono', 'admin'] as $papel) {
            $this->logarComo($papel, self::T);
            $this->post('/despesas', $this->despesa())->assertRedirect('/despesas');
            $criada = Lancamento::where('tenant_id', self::T)->latest('id')->firstOrFail();
            $this->assertSame(['petshop', 1250.5], [$criada->getAttribute('setor'), (float) $criada->valor]);
            $this->get('/despesas')->assertOk();
            $this->post("/despesas/{$criada->id}/excluir")->assertRedirect('/despesas');
            $this->assertSoftDeleted($criada);
        }
        $this->assertSame(2, AuditLog::where('tool', 'registrar_despesa')->where('resultado', 'sucesso')->count());
        $this->assertSame(2, AuditLog::where('tool', 'excluir_despesa')->where('resultado', 'sucesso')->count());
    }

    public function test_demais_papeis_nao_veem_nem_lancam_despesa(): void
    {
        foreach (['veterinario', 'recepcao', 'atendente', 'vendedor'] as $papel) {
            $this->logarComo($papel, self::T);
            $this->get('/despesas')->assertForbidden();
            $this->post('/despesas', $this->despesa())->assertForbidden();
        }
        $this->assertSame(0, Lancamento::count());
        $this->assertSame(8, AuditLog::where('resultado', 'negado')->count());
    }

    public function test_despesa_com_data_futura_ou_sem_setor_e_recusada_e_a_de_outro_tenant_nao_existe(): void
    {
        $this->logarComo('dono', self::T);
        $this->post('/despesas', $this->despesa(['data' => now()->addDay()->toDateString()]))->assertSessionHasErrors('data');
        $this->post('/despesas', $this->despesa(['setor' => 'outro']))->assertSessionHasErrors('setor');
        $this->assertSame(0, Lancamento::count());

        $this->post('/despesas', $this->despesa())->assertRedirect();
        $id = Lancamento::firstOrFail()->id;
        config(['sentinel.tenants_clinica' => [self::T, self::OUTRO_TENANT]]);
        $this->logarComo('dono', self::OUTRO_TENANT);
        $this->post("/despesas/{$id}/excluir")->assertNotFound();
        $this->assertNull(Lancamento::findOrFail($id)->deleted_at);
    }

    private function lancada(array $troca = []): Lancamento
    {
        $this->logarComo('dono', self::T);
        $this->post('/despesas', $this->despesa($troca))->assertRedirect();

        return Lancamento::latest('id')->firstOrFail();
    }

    public function test_editar_despesa_guarda_na_auditoria_o_antes_e_o_depois(): void
    {
        $despesa = $this->lancada();
        $this->logarComo('admin', self::T);
        $this->post("/despesas/{$despesa->id}", $this->despesa(['valor' => '900,00', 'setor' => 'clinica']))->assertRedirect('/despesas');

        $despesa->refresh();
        $this->assertSame([900.0, 'clinica'], [(float) $despesa->valor, $despesa->getAttribute('setor')]);
        $log = json_encode(AuditLog::where('tool', 'atualizar_despesa')->sole()->toArray());
        $this->assertStringContainsString('1250.50', $log);
        $this->assertStringContainsString('900.00', $log);
        $this->assertSame(1, Lancamento::count());
    }

    public function test_despesa_excluida_aparece_na_lixeira_e_o_dono_restaura_ou_apaga_de_vez(): void
    {
        $despesa = $this->lancada();
        $this->post("/despesas/{$despesa->id}/excluir")->assertRedirect();

        $this->getJson('/lixeira/despesas')->assertOk()->assertJsonPath('resultado.0.id', $despesa->id)->assertJsonPath('resultado.0.tipo', 'Despesa');
        $this->get('/lixeira')->assertOk()->assertInertia(fn ($p) => $p->where('comDespesas', true));
        $this->postJson("/despesas/{$despesa->id}/restaurar")->assertOk();
        $this->assertNull($despesa->fresh()->deleted_at);
        $this->postJson("/despesas/{$despesa->id}/excluir-definitivo")->assertNotFound(); // só o que está na lixeira

        $this->post("/despesas/{$despesa->id}/excluir");
        $this->postJson("/despesas/{$despesa->id}/excluir-definitivo")->assertOk();
        $this->assertNull(Lancamento::withTrashed()->find($despesa->id));
        $this->assertStringContainsString('Reposi', json_encode(AuditLog::where('tool', 'excluir_definitivo_despesa')->sole()->toArray(), JSON_UNESCAPED_UNICODE));
    }

    public function test_lixeira_das_despesas_e_so_do_dono_e_nao_alcanca_outro_tenant(): void
    {
        $despesa = $this->lancada();
        $this->post("/despesas/{$despesa->id}/excluir");

        foreach (['admin', 'recepcao', 'veterinario', 'vendedor'] as $papel) {
            $this->logarComo($papel, self::T);
            $this->getJson('/lixeira/despesas')->assertForbidden();
            $this->postJson("/despesas/{$despesa->id}/restaurar")->assertForbidden();
            $this->postJson("/despesas/{$despesa->id}/excluir-definitivo")->assertForbidden();
        }
        config(['sentinel.tenants_clinica' => [self::T, self::OUTRO_TENANT]]);
        $this->logarComo('dono', self::OUTRO_TENANT);
        $this->getJson('/lixeira/despesas')->assertOk()->assertJsonCount(0, 'resultado');
        $this->postJson("/despesas/{$despesa->id}/restaurar")->assertNotFound();
        $this->postJson("/despesas/{$despesa->id}/excluir-definitivo")->assertNotFound();
        $this->assertNotNull(Lancamento::withTrashed()->findOrFail($despesa->id)->deleted_at);
    }

    public function test_despesa_vencida_na_lixeira_e_apagada_so_nos_tenants_da_clinica(): void
    {
        $vencida = $this->lancada();
        $noPrazo = $this->lancada();
        $deFora = $this->lancada();
        $deFora->forceFill(['tenant_id' => self::OUTRO_TENANT])->save();
        foreach ([[$vencida, 91], [$noPrazo, 89], [$deFora, 91]] as [$d, $dias]) {
            $d->delete();
            Lancamento::onlyTrashed()->whereKey($d->id)->update(['deleted_at' => now()->subDays($dias)]);
        }
        config(['sentinel.tenants_clinica' => [self::T]]);

        $this->artisan('sentinel:apagar-lixeira-expirada')->assertSuccessful();

        $this->assertNull(Lancamento::withTrashed()->find($vencida->id));
        $this->assertNotNull(Lancamento::onlyTrashed()->find($noPrazo->id));
        $this->assertNotNull(Lancamento::onlyTrashed()->find($deFora->id));
    }

    public function test_veterinario_abre_emergencia_de_animal_sem_cadastro(): void
    {
        $servico = $this->item();
        $vet = $this->usuarioClinica('veterinario');
        $this->actingAs($vet);

        $this->get('/emergencia')->assertOk();
        $resposta = $this->post('/emergencia', ['pet_nome' => 'Sem Nome', 'especie' => 'cao', 'servico_id' => $servico->id]);

        $prontuario = Prontuario::sole();
        $resposta->assertRedirect('/prontuarios/'.$prontuario->id);
        $this->assertSame(['emergencia', $vet->id], [$prontuario->tipo, $prontuario->veterinario_id]);
        $this->assertStringStartsWith('Tutor não identificado', Tutor::sole()->nome);
        $this->assertSame('Sem Nome', Pet::sole()->nome);
        $this->assertSame(['encaixe_emergencia', $prontuario->agendamento_id], [Agendamento::sole()->origem, Agendamento::sole()->id]);
        $this->assertSame(1, AuditLog::where('tool', 'registrar_encaixe_emergencia')->count());
    }

    public function test_quem_nao_e_veterinario_nao_abre_emergencia_e_pet_de_outro_tenant_nao_grava_nada(): void
    {
        $servico = $this->item();
        $this->logarComo('recepcao', self::T);
        $this->post('/emergencia', ['pet_nome' => 'X', 'especie' => 'cao', 'servico_id' => $servico->id])->assertForbidden();

        $deFora = $this->pet($this->tutor(self::OUTRO_TENANT, 'De Fora'), self::OUTRO_TENANT);
        $this->actingAs($this->usuarioClinica('veterinario'));
        $this->post('/emergencia', ['pet_id' => $deFora->id, 'servico_id' => $servico->id])->assertSessionHasErrors('emergencia');

        $this->assertSame([0, 0], [Agendamento::count(), Prontuario::count()]);
    }

    public function test_painel_do_dono_e_do_administrador_abrem_com_o_financeiro(): void
    {
        $this->logarComo('dono', self::T);
        $this->get('/painel')->assertOk()->assertSee('financeiro');

        $this->logarComo('admin', self::T);
        $this->get('/agente')->assertOk()->assertSee('InicioAdministrador')->assertSee('financeiro');
    }
}
