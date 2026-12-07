<?php

namespace Tests\Feature\Clinica;

use App\Models\Cobranca;
use App\Services\CobrancaService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CenarioClinica;
use Tests\Concerns\SimulaAgente;
use Tests\TestCase;

/** 29/11 (B): quem edita a cobrança é quem a registra no setor; o service impõe, o dono edita os dois. */
class SetorDaEdicaoTest extends TestCase
{
    use CenarioClinica, RefreshDatabase, SimulaAgente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararAgente();
        $this->logarComo('dono', self::T);
    }

    private function cobranca(string $setor): Cobranca
    {
        $item = $this->item(['setor' => $setor, 'categoria' => $setor === 'clinica' ? 'consulta' : 'banho']);

        return app(CobrancaService::class)->abrir($this->agendamentoDireto($this->pet(), $this->usuarioClinica('veterinario'), $item)->id, self::T);
    }

    public function test_service_recusa_fora_do_setor_como_nao_encontrada(): void
    {
        $servico = app(CobrancaService::class);
        $clinica = $this->cobranca('clinica');
        $petshop = $this->cobranca('petshop');

        foreach ([[$clinica, ['petshop']], [$petshop, ['clinica']], [$clinica, []]] as [$cobranca, $setores]) {
            try {
                $servico->editor($cobranca->id, self::T, $setores);
                $this->fail('Editor fora do setor tem de falhar.');
            } catch (ModelNotFoundException) {
                $this->assertTrue(true);
            }
            try {
                $servico->previaEdicao($cobranca->id, ['versao' => str_repeat('0', 64), 'linhas' => [], 'novos' => []], self::T, $setores);
                $this->fail('Prévia fora do setor tem de falhar.');
            } catch (ModelNotFoundException) {
                $this->assertTrue(true);
            }
            try {
                $servico->editarItens($cobranca->id, ['versao' => str_repeat('0', 64), 'linhas' => [], 'novos' => []], self::T, $setores);
                $this->fail('Edição fora do setor tem de falhar.');
            } catch (ModelNotFoundException) {
                $this->assertTrue(true);
            }
        }

        $this->assertSame([], $servico->localizar($clinica->id, null, self::T, ['aberta', 'fechada'], ['petshop'])->all());
        $this->assertCount(1, $servico->localizar($clinica->id, null, self::T, ['aberta', 'fechada'], ['clinica']));
        $this->assertCount(1, $servico->localizar($clinica->id, null, self::T, ['aberta', 'fechada']));
        $this->assertSame('clinica', $servico->editor($clinica->id, self::T, ['clinica'])['financeiro'] !== null ? 'clinica' : '');
    }

    public function test_papeis_editam_so_o_proprio_setor_e_o_dono_os_dois(): void
    {
        $clinica = $this->cobranca('clinica');
        $petshop = $this->cobranca('petshop');

        $this->logarComo('recepcao', self::T);
        $this->postJson('/agente/formulario', ['tool' => 'editar_cobranca', 'id' => $clinica->id])->assertOk();
        $this->assertContains($this->postJson('/agente/formulario', ['tool' => 'editar_cobranca', 'id' => $petshop->id])->status(), [404, 422]);

        $this->logarComo('atendente', self::T);
        $this->postJson('/agente/formulario', ['tool' => 'editar_cobranca', 'id' => $petshop->id])->assertOk();
        $this->assertContains($this->postJson('/agente/formulario', ['tool' => 'editar_cobranca', 'id' => $clinica->id])->status(), [404, 422]);

        $this->logarComo('dono', self::T);
        $this->postJson('/agente/formulario', ['tool' => 'editar_cobranca', 'id' => $clinica->id])->assertOk();
        $this->postJson('/agente/formulario', ['tool' => 'editar_cobranca', 'id' => $petshop->id])->assertOk();
    }
}
