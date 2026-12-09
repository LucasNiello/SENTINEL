<?php

namespace Tests\Feature\Clinica;

use App\Exceptions\RegraDeNegocioException;
use App\Models\Cobranca;
use App\Models\Venda;
use App\Services\CobrancaService;
use App\Services\VendaService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CenarioClinica;
use Tests\TestCase;

/** 09/12 (Lucas): banho e tosa realizado é venda do petshop "a receber", não cobrança. */
class VendaDoAtendimentoTest extends TestCase
{
    use CenarioClinica;
    use RefreshDatabase;

    private function banhoRealizado()
    {
        $banho = $this->item(['setor' => 'petshop', 'categoria' => 'banho', 'nome_comercial' => 'Banho', 'preco_centavos' => 5000]);

        return $this->agendamentoDireto($this->pet(), $this->usuarioClinica('atendente'), $banho);
    }

    public function test_banho_realizado_vira_venda_aberta_sem_cobranca_e_nao_duplica(): void
    {
        $agendamento = $this->banhoRealizado();

        $venda = app(CobrancaService::class)->cobrarAtendimento($agendamento->id, self::T);

        $this->assertInstanceOf(Venda::class, $venda);
        $this->assertSame(['petshop', 'aberta', 5000], [$venda->setor, $venda->status, $venda->total_centavos]);
        $this->assertSame($agendamento->id, $venda->agendamento_id);
        $this->assertSame(0, Cobranca::where('agendamento_id', $agendamento->id)->count());

        $this->expectException(RegraDeNegocioException::class);
        app(VendaService::class)->registrarDoAtendimento($agendamento->id, self::T);
    }

    public function test_atendimento_da_clinica_nao_vira_venda(): void
    {
        $consulta = $this->item(['setor' => 'clinica', 'categoria' => 'consulta', 'nome_comercial' => 'Consulta', 'preco_centavos' => 15000]);
        $agendamento = $this->agendamentoDireto($this->pet(), $this->usuarioClinica('veterinario'), $consulta);

        $this->expectException(RegraDeNegocioException::class);
        app(VendaService::class)->registrarDoAtendimento($agendamento->id, self::T);
    }

    public function test_receber_e_cancelar_respeitam_o_setor_de_quem_pede(): void
    {
        $vendas = app(VendaService::class);
        $venda = $vendas->registrarDoAtendimento($this->banhoRealizado()->id, self::T);

        $this->assertTrue($vendas->localizar($venda->id, null, self::T, ['aberta'], ['clinica'])->isEmpty());
        $this->assertSame($venda->id, $vendas->localizar($venda->id, null, self::T, ['aberta'], ['petshop'])->first()->id);

        try {
            $vendas->registrarPagamento($venda->id, 'pix', self::T, ['clinica']);
            $this->fail('a recepção não recebe venda do petshop');
        } catch (ModelNotFoundException) {
            $this->assertSame('aberta', $venda->fresh()->status);
        }

        $this->assertSame('paga', $vendas->registrarPagamento($venda->id, 'pix', self::T, ['petshop'])->status);
    }

    public function test_cancelar_venda_aberta_do_atendimento(): void
    {
        $vendas = app(VendaService::class);
        $venda = $vendas->registrarDoAtendimento($this->banhoRealizado()->id, self::T);

        $this->assertSame('cancelada', $vendas->cancelar($venda->id, self::T, ['petshop'])->status);
    }
}
