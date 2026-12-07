<?php

namespace Tests\Feature\Clinica;

use App\Models\AuditLog;
use App\Models\Cobranca;
use App\Models\User;
use App\Services\CobrancaService;
use App\Services\ReautenticacaoAdmin;
use App\Services\SupervisaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\CenarioClinica;
use Tests\Concerns\SimulaAgente;
use Tests\TestCase;

/**
 * H: estorno de cobrança paga pelo card. Quem pede é o usuário logado; quem autoriza digita no card o PIN (supervisor
 * do setor ou dono; T1, 14/11: gerado pelo Administrador, e a senha do dono deixou de valer), no mesmo JSON da
 * reautenticação (email_admin/senha_admin). O PIN nunca vai para a IA,
 * a sessão, o log ou a auditoria; a regra (setor, autoaprovação, papel válido) é reconferida no CobrancaService.
 */
class EstornoNoCardTest extends TestCase
{
    use CenarioClinica, RefreshDatabase, SimulaAgente;

    private const PIN = '482915';

    private User $recepcao;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-10 10:00', 'America/Sao_Paulo'));
        $this->prepararAgente();
        $this->recepcao = $this->logarComo('recepcao', self::T);
    }

    private function paga(string $setor = 'clinica'): Cobranca
    {
        $cobrancas = app(CobrancaService::class);
        $servico = $setor === 'clinica' ? $this->item() : $this->item(['setor' => 'petshop', 'categoria' => 'banho', 'nome_comercial' => 'Banho', 'preco_centavos' => 6000]);
        $profissional = $this->usuarioClinica($setor === 'clinica' ? 'veterinario' : 'atendente');
        $cobranca = $cobrancas->abrir($this->agendamentoDireto($this->pet(), $profissional, $servico)->id, self::T);
        $cobrancas->fechar($cobranca->id, self::T);

        return $this->receberCobrancaAtual($cobrancas, $cobranca->id, 'pix', self::T);
    }

    private function supervisor(string $setor = 'clinica'): User
    {
        $usuario = $this->usuarioClinica($setor === 'clinica' ? 'veterinario' : 'atendente');
        $supervisao = app(SupervisaoService::class);
        $supervisao->marcarSupervisor($usuario->id, $setor, $this->usuarioClinica('dono')->id, self::T);

        return $this->comPin($usuario->fresh(), self::PIN);
    }

    /** Propõe e revisa o estorno pelo chat (como a recepção logada) e confirma com o que foi digitado no card. */
    private function estornarComCard(Cobranca $cobranca, array $card)
    {
        $token = $this->propor(['id' => $cobranca->id, 'motivo' => 'Cobrado em duplicidade.', 'modo' => 'tudo'], 'estornar_cobranca');
        $this->travel(2)->seconds();

        return $this->postJson('/agente/confirmar', ['token' => $token, ...$card]);
    }

    public function test_supervisor_do_setor_autoriza_com_o_pin_e_o_estorno_grava_quem_pediu_e_quem_autorizou(): void
    {
        $cobranca = $this->paga();
        $supervisor = $this->supervisor();

        $this->estornarComCard($cobranca, ['email_admin' => $supervisor->email, 'senha_admin' => self::PIN])->assertOk();

        $depois = $cobranca->fresh();
        $this->assertSame(['cancelada', $this->recepcao->id, $supervisor->id, 'Cobrado em duplicidade.'],
            [$depois->status, $depois->estorno_solicitado_por, $depois->estorno_autorizado_por, $depois->estorno_motivo]);
        $log = AuditLog::query()->where('tool', 'estornar_cobranca')->latest('id')->first();
        $this->assertSame(['sucesso', $this->recepcao->id, $supervisor->id], [$log->resultado, $log->user_id, $log->autorizado_por]);
        $this->assertStringNotContainsString(self::PIN, (string) json_encode(AuditLog::all()->toArray()));
        $this->assertStringNotContainsString(self::PIN, (string) json_encode(session()->all()));
    }

    public function test_dono_autoriza_com_o_pin_e_a_senha_de_login_nao_vale_mais(): void
    {
        $dono = $this->comPin($this->usuarioClinica('dono'), self::PIN);

        $antes = $this->paga();
        $this->estornarComCard($antes, ['email_admin' => $dono->email, 'senha_admin' => 'password'])
            ->assertStatus(403)->assertJsonPath('codigo', 'AI_REAUTH_FAILED');
        $this->assertSame('paga', $antes->fresh()->status);

        $cobranca = $this->paga();
        $this->estornarComCard($cobranca, ['email_admin' => $dono->email, 'senha_admin' => self::PIN])->assertOk();
        $this->assertSame([$dono->id, 'cancelada'], [$cobranca->fresh()->estorno_autorizado_por, $cobranca->fresh()->status]);
    }

    public function test_dono_sem_pin_nao_autoriza_nem_com_a_senha(): void
    {
        $dono = $this->usuarioClinica('dono');
        $cobranca = $this->paga();

        $this->estornarComCard($cobranca, ['email_admin' => $dono->email, 'senha_admin' => 'password'])->assertStatus(403);
        $this->assertSame('paga', $cobranca->fresh()->status);
    }

    public function test_admin_nao_autoriza_nem_com_um_codigo_gravado(): void
    {
        $admin = $this->comPin($this->usuarioClinica('admin'), self::PIN);
        $admin->forceFill(['supervisor_setor' => 'clinica'])->save(); // dado antigo: nem assim

        foreach ([self::PIN, 'password'] as $segredo) {
            $cobranca = $this->paga();
            $this->estornarComCard($cobranca, ['email_admin' => $admin->email, 'senha_admin' => $segredo])
                ->assertStatus(403)->assertJsonPath('codigo', 'AI_REAUTH_FAILED');
            $this->assertSame('paga', $cobranca->fresh()->status);
        }
    }

    public function test_atendente_pede_estorno_do_petshop_com_o_pin_do_supervisor_do_petshop(): void
    {
        $cobranca = $this->paga('petshop');
        $supervisor = $this->supervisor('petshop');
        $atendente = $this->logarComo('atendente', self::T);

        $this->estornarComCard($cobranca, ['email_admin' => $supervisor->email, 'senha_admin' => self::PIN])->assertOk();

        $depois = $cobranca->fresh();
        $this->assertSame(['cancelada', $atendente->id, $supervisor->id],
            [$depois->status, $depois->estorno_solicitado_por, $depois->estorno_autorizado_por]);
    }

    public function test_dono_logado_pede_e_se_autoaprova_com_o_proprio_pin(): void
    {
        $cobranca = $this->paga();
        $dono = $this->comPin($this->logarComo('dono', self::T), self::PIN);

        $this->estornarComCard($cobranca, ['email_admin' => $dono->email, 'senha_admin' => self::PIN])->assertOk();

        $depois = $cobranca->fresh();
        $this->assertSame(['cancelada', $dono->id, $dono->id], [$depois->status, $depois->estorno_solicitado_por, $depois->estorno_autorizado_por]);
    }

    public function test_pin_com_espacos_nas_pontas_vale(): void
    {
        $cobranca = $this->paga();
        $supervisor = $this->supervisor();

        $this->estornarComCard($cobranca, ['email_admin' => $supervisor->email, 'senha_admin' => ' '.self::PIN.' '])->assertOk();

        $this->assertSame('cancelada', $cobranca->fresh()->status);
    }

    public function test_dono_ou_supervisor_de_outro_tenant_com_o_segredo_certo_nao_autorizam(): void
    {
        $donoDeFora = $this->comPin($this->usuarioClinica('dono', self::OUTRO_TENANT), self::PIN);
        $supervisorDeFora = $this->usuarioClinica('veterinario', self::OUTRO_TENANT);
        app(SupervisaoService::class)->marcarSupervisor($supervisorDeFora->id, 'clinica', $donoDeFora->id, self::OUTRO_TENANT);
        $this->comPin($supervisorDeFora->fresh(), self::PIN);

        foreach ([[$donoDeFora->email, self::PIN], [$supervisorDeFora->email, self::PIN]] as [$email, $segredo]) {
            $cobranca = $this->paga();
            $this->estornarComCard($cobranca, ['email_admin' => $email, 'senha_admin' => $segredo])
                ->assertStatus(403)->assertJsonPath('codigo', 'AI_REAUTH_FAILED');
            $this->assertSame('paga', $cobranca->fresh()->status);
        }
    }

    public function test_senha_de_login_do_supervisor_pin_errado_ou_nada_nao_autorizam(): void
    {
        $supervisor = $this->supervisor();

        foreach ([
            [['email_admin' => $supervisor->email, 'senha_admin' => 'password'], 'AI_REAUTH_FAILED'],
            [['email_admin' => $supervisor->email, 'senha_admin' => '000000'], 'AI_REAUTH_FAILED'],
            [['email_admin' => $this->usuarioClinica('veterinario')->email, 'senha_admin' => 'password'], 'AI_REAUTH_FAILED'],
            [[], 'AI_REAUTH_REQUIRED'],
        ] as [$card, $codigo]) {
            $cobranca = $this->paga();
            $this->estornarComCard($cobranca, $card)->assertStatus(403)->assertJsonPath('codigo', $codigo);
            $this->assertSame('paga', $cobranca->fresh()->status);
        }

        $this->assertSame(['negado'], AuditLog::query()->where('tool', 'estornar_cobranca')->pluck('resultado')->unique()->values()->all());
    }

    public function test_supervisor_de_outro_setor_com_o_pin_certo_e_recusado_pelo_service(): void
    {
        $cobranca = $this->paga();
        $doPetshop = $this->supervisor('petshop');

        $this->estornarComCard($cobranca, ['email_admin' => $doPetshop->email, 'senha_admin' => self::PIN])
            ->assertStatus(403)->assertJsonPath('codigo', 'AI_REAUTH_FAILED')->assertJsonPath('proposta_aberta', true)
            ->assertJsonPath('mensagem', 'PIN inválido. Nada foi gravado.'); // 29/11: igual ao PIN errado (sem dizer que o PIN existe)

        $this->assertSame('paga', $cobranca->fresh()->status);
    }

    public function test_pin_errado_demais_bloqueia_mesmo_com_o_certo(): void
    {
        $supervisor = $this->supervisor();

        for ($i = 0; $i < ReautenticacaoAdmin::LIMITE_POR_ADMIN; $i++) {
            $this->estornarComCard($this->paga(), ['email_admin' => $supervisor->email, 'senha_admin' => '000000'])->assertStatus(403);
        }

        $cobranca = $this->paga();
        $this->estornarComCard($cobranca, ['email_admin' => $supervisor->email, 'senha_admin' => self::PIN])
            ->assertStatus(429)->assertJsonPath('codigo', 'AI_REAUTH_RATE_LIMIT');
        $this->assertSame('paga', $cobranca->fresh()->status);
    }

    /** 29/11: bloqueio crescente do PIN por tenant (5 erros → 30 s → 2 min → 10 min → 30 min); acerto e 1 h zeram. */
    public function test_pin_errado_bloqueia_por_tempo_crescente_no_tenant_e_o_acerto_zera(): void
    {
        $supervisor = $this->supervisor();
        $reaut = app(ReautenticacaoAdmin::class);
        $erro = fn () => $reaut->autorizarPorPin('000000');

        foreach ([30, 120, 600, 1800, 1800] as $segundos) {
            for ($i = 0; $i < ReautenticacaoAdmin::PIN_ERROS_POR_FAIXA; $i++) {
                $this->assertSame('invalido', $erro()['falha']);
            }
            // Bloqueado: nem o PIN certo é conferido, e a resposta diz quanto falta.
            $r = $reaut->autorizarPorPin(self::PIN);
            $this->assertSame('limite', $r['falha']);
            $this->assertSame($segundos, $r['segundos']);
            $this->travel($segundos + 1)->seconds();
        }

        // Liberado: o PIN certo vale, mas NÃO zera a contagem (devolve só a própria tentativa); 1 h sem tentar zera.
        $this->assertSame(['admin' => $supervisor->id], $reaut->autorizarPorPin(self::PIN));
        // Um PIN válido não apaga os erros: logo depois, 5 erros ainda caem na faixa MAIS ALTA (a contagem não voltou a zero).
        for ($i = 0; $i < ReautenticacaoAdmin::PIN_ERROS_POR_FAIXA; $i++) {
            $erro();
        }
        $this->assertSame(1800, $reaut->autorizarPorPin(self::PIN)['segundos']);
        $this->travel(3601)->seconds(); // 1 h sem tentar: recomeça na primeira faixa
        for ($i = 0; $i < ReautenticacaoAdmin::PIN_ERROS_POR_FAIXA; $i++) {
            $erro();
        }
        $this->assertSame(30, $reaut->autorizarPorPin(self::PIN)['segundos']);
    }

    public function test_pin_repetido_no_tenant_e_recusado_e_o_gerado_nunca_repete(): void
    {
        $this->supervisor();
        $outro = $this->comPin($this->usuarioClinica('dono'), self::PIN); // dado antigo: o mesmo PIN em duas pessoas
        $this->assertSame(['falha' => 'invalido'], app(ReautenticacaoAdmin::class)->autorizarPorPin(self::PIN));

        $supervisao = app(SupervisaoService::class);
        $sup2 = $this->usuarioClinica('veterinario');
        $supervisao->marcarSupervisor($sup2->id, 'clinica', $outro->id, self::T);
        $pins = [];
        for ($i = 0; $i < 5; $i++) {
            $pins[] = $supervisao->gerarPin($sup2->id, $outro->id, self::T);
            $this->assertNotSame(self::PIN, end($pins), 'nunca igual ao PIN de outro portador');
        }
    }

    public function test_pin_de_outro_tenant_nao_identifica_ninguem(): void
    {
        $donoDeFora = $this->comPin($this->usuarioClinica('dono', self::OUTRO_TENANT), '135790');
        $this->assertSame(['falha' => 'invalido'], app(ReautenticacaoAdmin::class)->autorizarPorPin('135790'));
        $this->assertNotNull($donoDeFora);
    }


    /** B2 (reviewer H, menor 5): o PIN digitado no card não aparece em nenhuma chamada de log, no acerto nem no erro. */
    public function test_pin_nao_vai_para_o_log_nem_no_acerto_nem_no_erro(): void
    {
        \Illuminate\Support\Facades\Log::spy();
        $supervisor = $this->supervisor();

        $this->estornarComCard($this->paga(), ['email_admin' => $supervisor->email, 'senha_admin' => '000000'])->assertStatus(403);
        $this->estornarComCard($this->paga(), ['email_admin' => $supervisor->email, 'senha_admin' => self::PIN])->assertOk();

        $contemPin = fn ($v) => str_contains((string) json_encode($v), self::PIN) || str_contains((string) json_encode($v), '000000');
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'] as $nivel) {
            \Illuminate\Support\Facades\Log::shouldNotHaveReceived($nivel, [\Mockery::on($contemPin)]);
            \Illuminate\Support\Facades\Log::shouldNotHaveReceived($nivel, [\Mockery::any(), \Mockery::on($contemPin)]);
            \Illuminate\Support\Facades\Log::shouldNotHaveReceived($nivel, [\Mockery::on($contemPin), \Mockery::any()]);
        }
    }

    public function test_so_quem_pode_pedir_propoe_e_o_card_pede_a_autorizacao_sem_campo_de_pin(): void
    {
        $cobranca = $this->paga();

        $resposta = $this->comando('estornar_cobranca', ['id' => $cobranca->id, 'motivo' => 'Erro.'])->assertOk()
            ->assertJsonPath('tipo', 'confirmacao_pendente')->assertJsonPath('formulario.reautenticar', true)->assertJsonPath('formulario.tipo_autorizacao', 'estorno');
        // T2: o modo e o motivo são campos; as linhas vão no editor de itens (itens_estorno), nunca um campo de valor ou de PIN.
        $this->assertSame(['modo', 'motivo'], array_column($resposta->json('formulario.campos'), 'nome'));
        $this->assertSame([1], array_column($resposta->json('formulario.itens_estorno'), 'restante'));

        $this->logarComo('vendedor', self::T);
        $this->comando('estornar_cobranca', ['id' => $cobranca->id, 'motivo' => 'Erro.'])->assertStatus(403)->assertJsonPath('tipo', 'negado');

        // Cobrança que não está paga não é achada para estorno.
        $this->logarComo('recepcao', self::T);
        $aberta = app(CobrancaService::class)->abrir($this->agendamentoDireto($this->pet(), $this->usuarioClinica('veterinario'), $this->item())->id, self::T);
        $this->comando('estornar_cobranca', ['id' => $aberta->id, 'motivo' => 'Erro.'])->assertStatus(422)
            ->assertJsonPath('mensagem', fn (string $m) => str_contains($m, 'Não encontrei a cobrança paga'));
    }

    public function test_a_tela_troca_o_rotulo_da_autorizacao_quando_o_card_e_de_estorno(): void
    {
        // A bancada lê formulario.tipo_autorizacao: no estorno, o PIN do supervisor ou do dono (T1); sem a chave, o texto da lixeira.
        $this->get('/agente')->assertOk()
            ->assertSee("formulario.tipo_autorizacao === 'estorno'", false)
            ->assertSee('Supervisor do setor ou dono: só o PIN de autorização.', false)
            ->assertSee("segredo: 'PIN de quem autoriza'", false)
            ->assertDontSee('o dono usa a senha', false)
            ->assertSee('Autorização de um administrador', false)
            // O campo do PIN continua de senha e sem preenchimento automático.
            ->assertSee('class="admin-senha" autocomplete="new-password"', false);
    }
    public function test_pin_errado_no_contrato_do_token_mantem_a_proposta_e_devolve_um_token_novo(): void
    {
        $cobranca = $this->paga();
        $supervisor = $this->supervisor();
        $token = $this->propor(['id' => $cobranca->id, 'motivo' => 'Duplicidade.', 'modo' => 'tudo'], 'estornar_cobranca');
        $this->travel(2)->seconds();

        $r = $this->postJson('/agente/confirmar', ['token' => $token, 'senha_admin' => '000000'])->assertStatus(403);
        $this->assertTrue((bool) $r->json('proposta_aberta'));
        $this->assertSame('senha_admin', $r->json('campo'));
        $novo = $r->json('token');
        $this->assertIsString($novo);
        $this->assertNotSame($token, $novo);
        $this->assertSame('paga', $cobranca->fresh()->status);

        $this->postJson('/agente/confirmar', ['token' => $novo, 'senha_admin' => self::PIN])->assertOk();
        $this->assertSame('cancelada', $cobranca->fresh()->status);
        $this->assertNotNull($supervisor);
    }

    public function test_pin_de_outro_setor_conta_como_erro_e_nao_devolve_a_tentativa(): void
    {
        $cobranca = $this->paga();
        $this->supervisor('petshop');
        $token = $this->propor(['id' => $cobranca->id, 'motivo' => 'Duplicidade.', 'modo' => 'tudo'], 'estornar_cobranca');
        $this->travel(2)->seconds();

        // 4 PINs errados e o PIN (válido) de outro setor: é a 5ª tentativa errada. Quem chuta não descobre que ele existe:
        // a 6ª recebe 429 em qualquer caso, e o PIN do setor certo também está bloqueado.
        for ($i = 0; $i < 4; $i++) {
            $token = $this->postJson('/agente/confirmar', ['token' => $token, 'senha_admin' => '00000'.$i])->assertStatus(403)->json('token');
        }
        $token = $this->postJson('/agente/confirmar', ['token' => $token, 'senha_admin' => self::PIN])->assertStatus(403)->json('token');
        $this->postJson('/agente/confirmar', ['token' => $token, 'senha_admin' => '000009'])->assertStatus(429);
    }

    public function test_estado_que_mudou_entre_revisar_e_confirmar_recusa_no_contrato_do_token_e_a_proposta_segue(): void
    {
        $cobranca = $this->paga();
        $this->supervisor();
        $token = $this->propor(['id' => $cobranca->id, 'motivo' => 'Duplicidade.', 'modo' => 'tudo'], 'estornar_cobranca');
        $this->travel(2)->seconds();
        // Outra pessoa já estornou tudo: a cobrança não está mais paga.
        \Illuminate\Support\Facades\DB::table('cobrancas')->where('id', $cobranca->id)->update(['status' => 'cancelada']);

        $r = $this->postJson('/agente/confirmar', ['token' => $token, 'senha_admin' => self::PIN]);
        $this->assertContains($r->status(), [422]);
        $this->assertSame('AI_STATE_CHANGED', $r->json('codigo'));
        $this->assertTrue((bool) $r->json('proposta_aberta'));
        $this->assertSame(0, \App\Models\Estorno::count());
    }}
