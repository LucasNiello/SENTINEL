<?php

namespace Tests\Feature\Clinica;

use App\Exceptions\RegraDeNegocioException;
use App\Models\AuditLog;
use App\Models\Cobranca;
use App\Models\Estorno;
use App\Models\EstornoItem;
use App\Services\CobrancaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CenarioClinica;
use Tests\Concerns\ProvaDeTravas;
use Tests\Concerns\SimulaAgente;
use Tests\TestCase;

class EstornoVersionadoTest extends TestCase
{
    use CenarioClinica, ProvaDeTravas, RefreshDatabase, SimulaAgente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararAgente();
        $this->logarComo('dono', self::T);
        $this->comPin(auth()->user(), '482915');
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    private function paga(): Cobranca
    {
        $s = app(CobrancaService::class);
        $c = $s->abrir($this->agendamentoDireto($this->pet(), $this->usuarioClinica('veterinario'), $this->item(['preco_centavos' => 101]))->id, self::T);
        $s->adicionarItem($c->id, $this->produto(['setor' => 'clinica', 'categoria' => 'farmacia', 'preco_centavos' => 103])->id, 3, self::T);
        $s->editarItens($c->id, ['versao' => $s->editor($c->id, self::T)['versao'], 'linhas' => [], 'novos' => [],
            'desconto_tipo' => 'percentual', 'desconto_valor' => '10', 'desconto_motivo' => 'Teste'], self::T, null, auth()->id());
        $s->fechar($c->id, self::T);

        return $this->receberCobrancaAtual($s, $c->id, 'pix', self::T);
    }

    private function revisada(Cobranca $c, string $caminho, string $esperado = 'R$ 0,92'): array
    {
        $p = $this->postJson('/agente/formulario', ['tool' => 'estornar_cobranca', 'id' => $c->id])->assertOk()->json('proposta');
        $valores = ['modo' => 'itens', 'motivo' => 'Revisão F4', 'linhas' => [['item_id' => $c->itens()->orderByDesc('id')->first()->id, 'quantidade' => 1]]];
        $r = $this->postJson('/agente/revisar'.($caminho === 'proposta' ? '?previa=1' : ''), ['proposta' => $p, 'valores' => $valores])->assertOk();
        $this->assertSame($esperado, array_column($r->json('formulario.resumo'), 'valor', 'rotulo')['Valor do estorno']);

        return [$caminho => $caminho === 'token' ? $r->json('token') : $p,
            'valores' => $valores, 'email_admin' => auth()->user()->email, 'senha_admin' => '482915'];
    }

    public static function caminhos(): array
    {
        return [['token', false], ['proposta', false], ['proposta', true]];
    }

    #[DataProvider('caminhos')]
    public function test_segundo_plano_de_92_recusa_sem_movimentar_e_nova_revisao_permite_93(string $caminho, bool $forjarReferencia): void
    {
        $c = $this->paga();
        $primeiro = $this->revisada($c, $caminho);
        $segundo = $this->revisada($c, $caminho);
        $this->postJson('/agente/confirmar', $primeiro)->assertOk();
        $this->assertSame(92, Estorno::sole()->valor_centavos);
        $antes = [$c->fresh()->toArray(), $c->itens()->get()->toArray(), Estorno::all()->toArray(), EstornoItem::all()->toArray(),
            DB::table('catalogo_itens')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), AuditLog::where('resultado', 'sucesso')->get()->toArray()];
        // Metadados atuais forjados não substituem o que a proposta guardou no servidor.
        $atual = app(CobrancaService::class)->planoDoEstorno($c->id, 'itens', $segundo['valores']['linhas'], self::T);
        $segundo['valores']['plano_estorno'] = $atual;
        $segundo['valores']['versao_estorno'] = \App\Support\PlanoEstorno::versao($atual);
        $segundo['plano_ref'] = $forjarReferencia
            ? app(\App\Services\AiAgentService::class)->referenciaDoPlano('estornar_cobranca', ['id' => $c->id, ...$segundo['valores']])
            : null;
        // 07/12: o estado que mudou entre as duas propostas é pego primeiro pela conferência do Confirmar (AI_STATE_CHANGED); a comparação
        // do plano sob trava no service (PlanoEstorno::conferir) é a segunda barreira e tem teste próprio abaixo.
        $this->postJson('/agente/confirmar', $segundo)->assertStatus(422)->assertJsonPath('codigo', 'AI_STATE_CHANGED');
        $this->assertSame($antes, [$c->fresh()->toArray(), $c->itens()->get()->toArray(), Estorno::all()->toArray(), EstornoItem::all()->toArray(),
            DB::table('catalogo_itens')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), AuditLog::where('resultado', 'sucesso')->get()->toArray()]);
        $this->assertSame(1, AuditLog::where('tool', 'estornar_cobranca')->whereIn('resultado', ['recusado', 'revisao_com_erro'])->count());
        $novo = $this->revisada($c, $caminho, 'R$ 0,93');
        $this->postJson('/agente/confirmar', $novo)->assertOk();
        $this->assertSame([92, 93], Estorno::orderBy('id')->pluck('valor_centavos')->all());
        $this->assertContains($this->postJson('/agente/confirmar', $novo)->status(), [409, 422]);
        $this->assertSame(2, Estorno::count());
    }

    public function test_falha_da_auditoria_desfaz_estorno_itens_e_estoque(): void
    {
        $c = $this->paga();
        $body = $this->revisada($c, 'token');
        $estoque = DB::table('catalogo_itens')->orderBy('id')->pluck('estoque')->all();
        AuditLog::creating(function (AuditLog $log) {
            if ($log->tool === 'estornar_cobranca' && $log->resultado === 'sucesso') {
                throw new \RuntimeException('Falha de auditoria simulada');
            }
        });
        $this->postJson('/agente/confirmar', $body)->assertJsonPath('tipo', 'erro');
        $this->assertSame(0, Estorno::count());
        $this->assertSame(0, EstornoItem::count());
        $this->assertSame('paga', $c->fresh()->status);
        $this->assertSame($estoque, DB::table('catalogo_itens')->orderBy('id')->pluck('estoque')->all());
        $this->assertSame(0, AuditLog::where('tool', 'estornar_cobranca')->where('resultado', 'sucesso')->count());
    }

    public function test_plano_e_comparado_sob_travas_e_sem_plano_falha_fechado(): void
    {
        $c = $this->paga();
        $s = app(CobrancaService::class);
        $itens = [['item_id' => $c->itens()->orderByDesc('id')->first()->id, 'quantidade' => 1]];
        $plano = $s->planoDoEstorno($c->id, 'itens', $itens, self::T);
        $s->estornar($c->id, 'Primeiro', auth()->id(), auth()->id(), self::T, true, 'itens', $itens, $plano);
        $this->mostrarTravas();
        foreach ([$plano, null] as $antigo) {
            $locks = $this->leiturasTravadas(function () use ($s, $c, $itens, $antigo) {
                try {
                    $s->estornar($c->id, 'Antigo', auth()->id(), auth()->id(), self::T, true, 'itens', $itens, $antigo);
                    $this->fail('Deveria recusar o plano.');
                } catch (RegraDeNegocioException $e) {
                    $this->assertStringContainsString('nova revisão', $e->getMessage());
                }
            });
            $this->assertTravouLeitura($locks, 'cobrancas');
            $this->assertTravouLeitura($locks, 'cobranca_itens');
            $this->assertTravouLeitura($locks, 'estorno_itens');
            $this->assertSame(1, Estorno::count());
        }
    }
}
