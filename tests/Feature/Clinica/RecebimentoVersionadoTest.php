<?php

namespace Tests\Feature\Clinica;

use App\Exceptions\RegraDeNegocioException;
use App\Models\AuditLog;
use App\Models\Cobranca;
use App\Services\CobrancaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CenarioClinica;
use Tests\Concerns\ProvaDeTravas;
use Tests\Concerns\SimulaAgente;
use Tests\TestCase;

class RecebimentoVersionadoTest extends TestCase
{
    use CenarioClinica, ProvaDeTravas, RefreshDatabase, SimulaAgente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararAgente();
        $this->logarComo('dono', self::T);
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    private function fechada(): Cobranca
    {
        return app(CobrancaService::class)->cobrarAtendimento($this->agendamentoDireto(
            $this->pet(), $this->usuarioClinica('veterinario'), $this->item(),
        )->id, self::T);
    }

    private function proposta(Cobranca $c): string
    {
        return $this->postJson('/agente/formulario', ['tool' => 'receber_cobranca', 'id' => $c->id])
            ->assertOk()->assertJsonPath('passo_unico', true)->json('proposta');
    }

    private function editar(Cobranca $c, string $mudanca): void
    {
        $service = app(CobrancaService::class);
        $dados = ['versao' => $service->editor($c->id, self::T)['versao'], 'linhas' => [], 'novos' => []];
        if ($mudanca === 'desconto') {
            $dados += ['desconto_tipo' => 'reais', 'desconto_valor' => '10', 'desconto_motivo' => 'Acordo'];
        } elseif ($mudanca === 'quantidade') {
            $dados['linhas'] = [['item_id' => $c->itens()->sole()->id, 'quantidade' => 2, 'remover' => false]];
        } else {
            // Troca por outro item de mesmo preço: total inalterado também deve invalidar a proposta.
            $dados['linhas'] = [['item_id' => $c->itens()->sole()->id, 'quantidade' => 1, 'remover' => true, 'motivo' => 'Troca']];
            $dados['novos'] = [['catalogo_item_id' => $this->item()->id, 'quantidade' => 1]];
        }
        $service->editarItens($c->id, $dados, self::T, autorizadorId: auth()->id());
    }

    public function test_card_antigo_recusa_desconto_quantidade_e_troca_de_item_e_nova_proposta_recebe(): void
    {
        $this->freezeTime(); // Não depender da resolução de updated_at.
        foreach (['desconto', 'quantidade', 'item'] as $mudanca) {
            $c = $this->fechada();
            $proposta = $this->proposta($c);
            $this->editar($c, $mudanca);
            $sucessos = AuditLog::where('tool', 'receber_cobranca')->where('resultado', 'sucesso')->count();
            // Nem a versão atual verdadeira enviada pelo navegador pode substituir a da sessão.
            $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => [
                'forma_pagamento' => 'pix', 'versao' => app(CobrancaService::class)->versaoParaRecebimento($c->id, self::T),
                'total_centavos' => 1, 'resumo_recebimento' => [],
            ]])->assertStatus(422)->assertJsonPath('codigo', 'AI_STATE_CHANGED');
            $this->assertSame('fechada', $c->fresh()->status);
            $this->assertNull($c->fresh()->pago_em);
            $this->assertNull($c->fresh()->forma_pagamento);
            $this->assertSame($sucessos, AuditLog::where('tool', 'receber_cobranca')->where('resultado', 'sucesso')->count());
            $this->assertNotNull(AuditLog::where('tool', 'receber_cobranca')->where('resultado', \App\Services\AuditoriaService::REVISAO_COM_ERRO)->latest('id')->first());
            $nova = $this->proposta($c);
            $body = ['proposta' => $nova, 'valores' => ['forma_pagamento' => 'pix']];
            $this->postJson('/agente/confirmar', $body)->assertOk();
            $this->assertSame('paga', $c->fresh()->status);
            $this->assertSame($sucessos + 1, AuditLog::where('tool', 'receber_cobranca')->where('resultado', 'sucesso')->count());
            $this->assertContains($this->postJson('/agente/confirmar', $body)->status(), [409, 422]);
        }
    }

    public function test_token_revisado_tambem_recusa_edicao_posterior(): void
    {
        $c = $this->fechada();
        $proposta = $this->proposta($c);
        $token = $this->postJson('/agente/revisar', ['proposta' => $proposta, 'valores' => ['forma_pagamento' => 'pix']])
            ->assertOk()->json('token');
        $this->editar($c, 'desconto');
        $this->postJson('/agente/confirmar', ['token' => $token])->assertStatus(422);
        $this->assertNull($c->fresh()->pago_em);
    }

    public function test_versao_ausente_ou_invalida_no_rascunho_nao_e_suprida_pelo_navegador(): void
    {
        foreach ([null, 'invalida'] as $incorreta) {
            $c = $this->fechada();
            $proposta = $this->proposta($c);
            $rascunho = $this->rascunhoGuardado($proposta);
            $versao = $rascunho['argumentos']['versao'];
            if ($incorreta === null) {
                unset($rascunho['argumentos']['versao']);
            } else {
                $rascunho['argumentos']['versao'] = $incorreta;
            }
            $this->substituirRascunho($proposta, $rascunho);
            $this->postJson('/agente/confirmar', ['proposta' => $proposta,
                'valores' => ['forma_pagamento' => 'pix', 'versao' => $versao]])->assertStatus(422);
            $this->assertNull($c->fresh()->pago_em);
        }
    }

    public function test_duas_propostas_do_mesmo_estado_nao_recebem_duas_vezes(): void
    {
        $c = $this->fechada();
        $primeira = $this->proposta($c);
        $segunda = $this->proposta($c);
        $this->postJson('/agente/confirmar', ['proposta' => $primeira, 'valores' => ['forma_pagamento' => 'pix']])->assertOk();
        $this->postJson('/agente/confirmar', ['proposta' => $segunda, 'valores' => ['forma_pagamento' => 'dinheiro']])->assertStatus(422);
        $this->assertSame('pix', $c->fresh()->forma_pagamento);
        $this->assertSame(1, AuditLog::where('tool', 'receber_cobranca')->where('resultado', 'sucesso')->count());
    }

    public function test_resumo_da_proposta_nao_e_renovado_apos_edicao(): void
    {
        $c = $this->fechada();
        $card = $this->postJson('/agente/formulario', ['tool' => 'receber_cobranca', 'id' => $c->id])->assertOk();
        $this->editar($c, 'desconto');
        $previa = $this->postJson('/agente/revisar?previa=1', ['proposta' => $card->json('proposta'), 'valores' => ['forma_pagamento' => 'pix']])->assertOk();
        $this->assertSame($card->json('formulario.resumo'), $previa->json('formulario.resumo'));
    }

    public function test_service_falha_sem_versao_e_trava_pai_e_itens_antes_do_pagamento(): void
    {
        $c = $this->fechada();
        $service = app(CobrancaService::class);
        try {
            $service->registrarPagamento($c->id, 'pix', self::T);
            $this->fail('Recebimento sem versão deve ser recusado.');
        } catch (RegraDeNegocioException $e) {
            $this->assertStringContainsString('nova proposta', $e->getMessage());
        }
        $this->assertNull($c->fresh()->pago_em);
        $versao = $service->versaoParaRecebimento($c->id, self::T);
        $this->mostrarTravas();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = [$query->sql, $query->connection->transactionLevel()];
        });
        $locks = $this->leiturasTravadas(fn () => $service->registrarPagamento($c->id, 'pix', self::T, $versao));
        $this->assertTravouLeitura($locks, 'cobrancas');
        $this->assertTravouLeitura($locks, 'cobranca_itens');
        // Estrutural: pai, itens e pagamento na mesma transação, nesta ordem. Não simula disputa MySQL.
        $this->assertStringContainsString('from "cobrancas"', $queries[0][0]);
        $this->assertStringContainsString('from "cobranca_itens"', $queries[1][0]);
        $this->assertTravouLeitura($locks, 'catalogo_itens');
        $this->assertStringContainsString('update "cobrancas"', $queries[3][0]);
        $this->assertSame($queries[0][1], $queries[3][1]);
        $this->assertGreaterThan(0, $queries[0][1]);
        $this->assertSame($queries[0][1], $queries[1][1]);
        $this->assertSame($queries[0][1], $queries[2][1]);
        $this->expectException(RegraDeNegocioException::class);
        $service->registrarPagamento($c->id, 'pix', self::T, $versao);
    }

    public function test_edicao_entre_revisao_e_execucao_e_recusada_pela_validacao_travada(): void
    {
        $c = $this->fechada();
        $service = app(CobrancaService::class);
        $versao = $service->versaoParaRecebimento($c->id, self::T);
        $this->editar($c, 'desconto');
        $this->mostrarTravas();
        $locks = $this->leiturasTravadas(function () use ($service, $c, $versao) {
            try {
                $service->registrarPagamento($c->id, 'pix', self::T, $versao);
                $this->fail('Versão antiga deve ser recusada sob trava.');
            } catch (RegraDeNegocioException $e) {
                $this->assertStringContainsString('A cobrança foi alterada', $e->getMessage());
            }
        });
        $this->assertTravouLeitura($locks, 'cobrancas');
        $this->assertTravouLeitura($locks, 'cobranca_itens');
        $this->assertNull($c->fresh()->pago_em);
    }
}
