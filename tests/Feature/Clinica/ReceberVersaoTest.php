<?php

namespace Tests\Feature\Clinica;

use App\Exceptions\RegraDeNegocioException;
use App\Models\AuditLog;
use App\Models\Cobranca;
use App\Services\CobrancaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CenarioClinica;
use Tests\Concerns\SimulaAgente;
use Tests\TestCase;

/**
 * 29/11 (A): receber uma cobrança que mudou depois que o card abriu (editada em outra aba) não pode cobrar um valor que
 * ninguém viu. O card leva a versão financeira no rascunho (o navegador não a altera) e o pagamento a confere sob a trava.
 */
class ReceberVersaoTest extends TestCase
{
    use CenarioClinica, RefreshDatabase, SimulaAgente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararAgente();
        $this->logarComo('dono', self::T);
    }

    private function fechada(int $tenant = self::T): Cobranca
    {
        $agenda = $this->agendamentoDireto($this->pet(tenant: $tenant), $this->usuarioClinica('veterinario', $tenant), $this->item(tenant: $tenant));
        $this->liberado($agenda);

        return app(CobrancaService::class)->cobrarAtendimento($agenda->id, $tenant);
    }

    /** Simula a edição feita por outra pessoa: a quantidade da primeira linha dobra e o total acompanha. */
    private function editarEmOutraAba(Cobranca $cobranca): void
    {
        $linha = $cobranca->itens()->orderBy('id')->firstOrFail();
        $linha->update(['quantidade' => $linha->quantidade * 2, 'subtotal_centavos' => $linha->subtotal_centavos * 2]);
        $cobranca->update(['total_centavos' => $cobranca->total_centavos * 2]);
    }

    public function test_cobranca_editada_depois_do_card_nao_e_cobrada_e_o_card_novo_mostra_o_valor_atual(): void
    {
        $cobranca = $this->fechada();
        $this->assertSame(15000, $cobranca->total_centavos);
        $proposta = $this->comando('receber_cobranca', ['id' => $cobranca->id])->assertOk()->json('proposta');

        $this->editarEmOutraAba($cobranca);

        $this->assertContains($this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => ['forma_pagamento' => 'pix']])->status(), [409, 422]);
        $this->assertSame('fechada', $cobranca->fresh()->status);
        $this->assertNull($cobranca->fresh()->pago_em);
        $this->assertSame(0, AuditLog::where('tool', 'receber_cobranca')->where('resultado', 'sucesso')->count());

        // Abrir de novo: o card novo leva a versão atual e recebe o valor que a tela agora mostra.
        $novo = $this->comando('receber_cobranca', ['id' => $cobranca->id])->assertOk()->json('proposta');
        $this->postJson('/agente/confirmar', ['proposta' => $novo, 'valores' => ['forma_pagamento' => 'pix']])->assertOk();
        $this->assertSame('paga', $cobranca->fresh()->status);
        $this->assertSame(30000, $cobranca->fresh()->total_centavos);
    }

    public function test_o_navegador_nao_troca_a_versao_do_rascunho(): void
    {
        $cobranca = $this->fechada();
        $proposta = $this->comando('receber_cobranca', ['id' => $cobranca->id])->assertOk()->json('proposta');
        $this->editarEmOutraAba($cobranca);
        $atual = app(CobrancaService::class)->versaoFinanceira($cobranca->id, self::T);

        // Mandar a versão nova nos valores não adianta: a que vale é a do rascunho (a do card que abriu).
        $status = $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => ['forma_pagamento' => 'pix', 'versao' => $atual]])->status();
        $this->assertContains($status, [409, 422]);
        $this->assertSame('fechada', $cobranca->fresh()->status);
    }

    public function test_edicao_de_outra_cobranca_nao_atrapalha_o_recebimento(): void
    {
        $cobranca = $this->fechada();
        $outra = $this->fechada();
        $proposta = $this->comando('receber_cobranca', ['id' => $cobranca->id])->assertOk()->json('proposta');

        $this->editarEmOutraAba($outra);

        $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => ['forma_pagamento' => 'pix']])->assertOk();
        $this->assertSame('paga', $cobranca->fresh()->status);
        $this->assertSame('fechada', $outra->fresh()->status);
    }

    public function test_service_confere_a_versao_sob_a_trava(): void
    {
        $servico = app(CobrancaService::class);
        $cobranca = $this->fechada();
        $versao = $servico->versaoFinanceira($cobranca->id, self::T);
        $this->assertSame(64, strlen($versao));

        foreach (['', 'x', str_repeat('0', 64)] as $errada) {
            try {
                $servico->registrarPagamento($cobranca->id, 'pix', self::T, $errada);
                $this->fail('Versão errada não pode pagar.');
            } catch (RegraDeNegocioException $e) {
                $this->assertStringContainsString('A cobrança foi alterada', $e->getMessage());
            }
            $this->assertSame('fechada', $cobranca->fresh()->status);
        }

        $this->assertSame('paga', $servico->registrarPagamento($cobranca->id, 'pix', self::T, $versao)->status);
    }

    // 07/12 (merge com o malaman-react): sem versão, o recebimento é recusado também na chamada direta do service (falha fechada).
    public function test_versao_de_cobranca_de_outro_tenant_e_vazia_e_sem_versao_a_chamada_direta_e_recusada(): void
    {
        $servico = app(CobrancaService::class);
        $outra = $this->fechada(self::OUTRO_TENANT);
        $this->assertSame('', $servico->versaoFinanceira($outra->id, self::T));

        $propria = $this->fechada();
        $this->expectException(\App\Exceptions\RegraDeNegocioException::class);
        $servico->registrarPagamento($propria->id, 'dinheiro', self::T);
    }
}
