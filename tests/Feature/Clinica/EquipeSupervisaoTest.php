<?php

namespace Tests\Feature\Clinica;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\SupervisaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\CenarioClinica;
use Tests\TestCase;

/**
 * 01/12 (decisão do Lucas): na /supervisao o dono e o Administrador têm o mesmo poder (marcar setor, PIN, ligar conta) e
 * cuidam da equipe: cadastrar, editar, senha provisória, arquivar, excluir (lixeira de 90 dias), restaurar e apagar de vez.
 * Ninguém mexe na própria conta nem na do dono; a conta de um Administrador (e a criação de um) é só do dono.
 */
class EquipeSupervisaoTest extends TestCase
{
    use CenarioClinica, RefreshDatabase;

    private const SENHA = 'senha-de-quem-cadastra-2026';

    private function como(string $papel): User
    {
        $usuario = User::factory()->papel($papel)->doTenant(self::T)->create(['password' => Hash::make(self::SENHA)]);
        $this->actingAs($usuario);

        return $usuario;
    }

    private function novo(array $extra = []): array
    {
        return ['name' => 'Maria Souza', 'email' => 'maria@harasvet.test', 'papel' => 'recepcao', 'senha_atual' => self::SENHA, ...$extra];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('quemGere')]
    public function test_dono_e_administrador_tem_o_mesmo_poder_de_marcar_setor_e_ligar_conta(string $papel): void
    {
        $dono = $this->usuarioClinica('dono');
        $recepcao = $this->usuarioClinica('recepcao');
        $this->como($papel);

        $this->postJson("/supervisao/supervisores/{$recepcao->id}", ['setor' => 'clinica'])->assertOk();
        $this->assertSame('clinica', $recepcao->fresh()->supervisor_setor);

        $this->postJson("/supervisao/usuarios/{$recepcao->id}/ativo", ['ativo' => false])->assertOk();
        $this->assertFalse($recepcao->fresh()->ativo);
        $this->postJson("/supervisao/usuarios/{$dono->id}/ativo", ['ativo' => false])->assertStatus(422);
    }

    public static function quemGere(): array
    {
        return [['dono'], ['admin']];
    }

    public function test_outros_papeis_nao_cuidam_da_equipe_e_a_negacao_e_auditada(): void
    {
        $alvo = $this->usuarioClinica('recepcao');
        foreach (['veterinario', 'recepcao', 'vendedor', 'atendente'] as $papel) {
            $this->actingAs($this->usuarioClinica($papel));
            $this->postJson('/supervisao/usuarios', $this->novo(['email' => "{$papel}@x.test"]))->assertStatus(403);
            $this->postJson("/supervisao/usuarios/{$alvo->id}/arquivar")->assertStatus(403);
            $this->postJson("/supervisao/usuarios/{$alvo->id}/excluir", ['senha_atual' => 'x'])->assertStatus(403);
        }

        $this->assertSame(0, User::query()->where('email', 'like', '%@x.test')->count());
        $this->assertTrue(AuditLog::query()->where('tool', 'criar_usuario')->where('resultado', 'negado')->exists());
    }

    public function test_cadastro_gera_senha_provisoria_uma_vez_e_a_pessoa_consegue_entrar(): void
    {
        $this->como('admin');

        $resposta = $this->postJson('/supervisao/usuarios', $this->novo())->assertOk();
        $senha = $resposta->json('senha_provisoria');
        $this->assertIsString($senha);
        $this->assertSame(12, strlen($senha));
        $this->assertStringContainsString('no-store', (string) $resposta->headers->get('Cache-Control'));

        $criado = User::query()->where('email', 'maria@harasvet.test')->sole();
        $this->assertSame(['recepcao', self::T, true], [$criado->papel, $criado->tenant_id, $criado->ativo]);
        $this->assertTrue(Hash::check($senha, $criado->password));
        $this->assertNull($criado->pin_autorizacao);

        // O segredo nunca vai para a auditoria, nem a senha de quem cadastrou.
        $log = AuditLog::query()->where('tool', 'criar_usuario')->where('resultado', 'sucesso')->sole();
        $this->assertSame($criado->id, $log->entidade_id);
        $todas = (string) json_encode(AuditLog::all()->toArray());
        $this->assertStringNotContainsString($senha, $todas);
        $this->assertStringNotContainsString(self::SENHA, $todas);
    }

    public function test_cadastro_exige_a_senha_de_login_de_quem_cadastra(): void
    {
        $this->como('admin');

        $this->postJson('/supervisao/usuarios', $this->novo(['senha_atual' => 'errada']))->assertStatus(403);
        $this->postJson('/supervisao/usuarios', ['name' => 'Sem senha', 'email' => 's@x.test', 'papel' => 'recepcao'])->assertStatus(422);

        $this->assertSame(0, User::query()->where('email', 'like', '%@x.test')->count());
    }

    public function test_so_o_dono_cria_administrador_e_veterinario_precisa_de_crmv(): void
    {
        $this->como('admin');
        $this->postJson('/supervisao/usuarios', $this->novo(['papel' => 'admin', 'email' => 'adm2@x.test']))->assertStatus(422);
        $this->postJson('/supervisao/usuarios', $this->novo(['papel' => 'dono', 'email' => 'dono2@x.test']))->assertStatus(422);
        $this->postJson('/supervisao/usuarios', $this->novo(['papel' => 'operador', 'email' => 'op@x.test']))->assertStatus(422);
        $this->postJson('/supervisao/usuarios', $this->novo(['papel' => 'veterinario', 'email' => 'vet@x.test']))->assertStatus(422);
        $this->postJson('/supervisao/usuarios', $this->novo(['papel' => 'veterinario', 'email' => 'vet@x.test', 'crmv' => 'CRMV-SP 777']))->assertOk();

        $this->como('dono');
        $this->postJson('/supervisao/usuarios', $this->novo(['papel' => 'admin', 'email' => 'adm2@x.test']))->assertOk();
        $this->assertSame('admin', User::query()->where('email', 'adm2@x.test')->value('papel'));
    }

    public function test_email_repetido_e_recusado_inclusive_o_de_quem_esta_na_lixeira(): void
    {
        $this->como('dono');
        $this->postJson('/supervisao/usuarios', $this->novo())->assertOk();
        $this->postJson('/supervisao/usuarios', $this->novo(['name' => 'Outra Maria']))->assertStatus(422);

        $maria = User::query()->where('email', 'maria@harasvet.test')->sole();
        $this->postJson("/supervisao/usuarios/{$maria->id}/excluir", ['senha_atual' => self::SENHA])->assertOk();
        $this->postJson('/supervisao/usuarios', $this->novo(['name' => 'Outra Maria']))->assertStatus(422);
    }

    public function test_editar_troca_o_papel_e_zera_setor_e_pin(): void
    {
        $this->como('admin');
        $vet = $this->usuarioClinica('veterinario');
        app(SupervisaoService::class)->marcarSupervisor($vet->id, 'clinica', $this->usuarioClinica('dono')->id, self::T);
        $this->comPin($vet->fresh());

        $this->postJson("/supervisao/usuarios/{$vet->id}", ['name' => 'Dr. Novo', 'email' => 'novo@harasvet.test', 'papel' => 'recepcao', 'senha_atual' => self::SENHA])->assertOk();

        $vet = $vet->fresh();
        $this->assertSame(['Dr. Novo', 'recepcao', null, null, null], [$vet->name, $vet->papel, $vet->supervisor_setor, $vet->pin_autorizacao, $vet->crmv]);
    }

    public function test_ninguem_mexe_na_propria_conta_nem_na_do_dono_e_admin_so_com_o_dono(): void
    {
        $dono = $this->usuarioClinica('dono');
        $outroAdmin = $this->usuarioClinica('admin');
        $admin = $this->como('admin');

        foreach ([$admin, $dono, $outroAdmin] as $alvo) {
            $this->postJson("/supervisao/usuarios/{$alvo->id}", ['name' => 'Xx Xx', 'email' => 'q@x.test', 'papel' => 'recepcao', 'senha_atual' => self::SENHA])->assertStatus(422);
            $this->postJson("/supervisao/usuarios/{$alvo->id}/arquivar")->assertStatus(422);
            $this->postJson("/supervisao/usuarios/{$alvo->id}/excluir", ['senha_atual' => self::SENHA])->assertStatus(422);
            $this->postJson("/supervisao/usuarios/{$alvo->id}/senha", ['senha_atual' => self::SENHA])->assertStatus(422);
        }
        $this->assertSame(0, User::onlyTrashed()->count());

        $this->como('dono');
        $this->postJson("/supervisao/usuarios/{$outroAdmin->id}/arquivar")->assertOk();
        $this->assertNotNull($outroAdmin->fresh()->arquivado_em);
    }

    public function test_senha_provisoria_nova_troca_a_senha_e_derruba_as_sessoes(): void
    {
        $recepcao = $this->usuarioClinica('recepcao');
        DB::table('sessions')->insert(['id' => 'sessao-da-recepcao', 'user_id' => $recepcao->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'teste', 'payload' => '', 'last_activity' => time()]);
        $this->como('admin');

        $this->postJson("/supervisao/usuarios/{$recepcao->id}/senha", ['senha_atual' => 'errada'])->assertStatus(403);
        $senha = $this->postJson("/supervisao/usuarios/{$recepcao->id}/senha", ['senha_atual' => self::SENHA])->assertOk()->json('senha_provisoria');

        $this->assertTrue(Hash::check($senha, $recepcao->fresh()->password));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $recepcao->id)->count());
        $this->assertStringNotContainsString($senha, (string) json_encode(AuditLog::all()->toArray()));
    }

    public function test_arquivar_desliga_a_conta_esconde_da_lista_e_desarquivar_volta_desligada(): void
    {
        $vet = $this->usuarioClinica('veterinario');
        app(SupervisaoService::class)->marcarSupervisor($vet->id, 'clinica', $this->usuarioClinica('dono')->id, self::T);
        $this->como('admin');

        $this->postJson("/supervisao/usuarios/{$vet->id}/arquivar")->assertOk();
        $vet = $vet->fresh();
        $this->assertFalse($vet->ativo);
        $this->assertNotNull($vet->arquivado_em);
        $this->assertNull($vet->supervisor_setor);
        $this->postJson("/supervisao/usuarios/{$vet->id}/arquivar")->assertStatus(422);

        $ativos = collect($this->getJson('/supervisao/supervisores')->json('usuarios'))->pluck('id');
        $this->assertNotContains($vet->id, $ativos);
        $arquivados = collect($this->getJson('/supervisao/supervisores?situacao=arquivados')->json('usuarios'))->pluck('id');
        $this->assertContains($vet->id, $arquivados);

        $this->postJson("/supervisao/usuarios/{$vet->id}/ativo", ['ativo' => true])->assertStatus(422); // arquivado volta pelo desarquivar
        $this->postJson("/supervisao/usuarios/{$vet->id}/desarquivar")->assertOk();
        $this->assertNull($vet->fresh()->arquivado_em);
        $this->assertFalse($vet->fresh()->ativo, 'volta desligada: quem liga é o dono ou o Administrador');
    }

    public function test_excluido_perde_o_login_vai_para_a_lixeira_e_restaura_desligado(): void
    {
        $recepcao = $this->usuarioClinica('recepcao');
        $this->como('dono');

        $this->postJson("/supervisao/usuarios/{$recepcao->id}/excluir", ['senha_atual' => 'errada'])->assertStatus(403);
        $this->assertNull($recepcao->fresh()->deleted_at);

        $this->postJson("/supervisao/usuarios/{$recepcao->id}/excluir", ['senha_atual' => self::SENHA])->assertOk();
        $this->assertNull(User::query()->find($recepcao->id), 'sai das consultas e do login');
        $this->assertNotNull(User::onlyTrashed()->find($recepcao->id));
        $this->assertFalse(Auth::guard()->getProvider()->retrieveById($recepcao->id) instanceof User);

        $lixeira = collect($this->getJson('/supervisao/supervisores?situacao=excluidos')->json('usuarios'));
        $this->assertSame([$recepcao->id], $lixeira->pluck('id')->all());
        $this->assertNotNull($lixeira->first()['restaurar_ate']);

        $this->postJson("/supervisao/usuarios/{$recepcao->id}/restaurar", ['senha_atual' => 'errada'])->assertStatus(403);
        $this->postJson("/supervisao/usuarios/{$recepcao->id}/restaurar", ['senha_atual' => self::SENHA])->assertOk();
        $restaurado = User::query()->find($recepcao->id);
        $this->assertNotNull($restaurado);
        $this->assertFalse($restaurado->ativo);
    }

    public function test_apagar_de_vez_pede_senha_e_nao_apaga_quem_tem_historico(): void
    {
        $semHistorico = $this->usuarioClinica('recepcao');
        $comHistorico = $this->usuarioClinica('veterinario');
        $this->agendamentoDireto($this->pet(), $comHistorico, $this->item());
        $this->como('admin');
        foreach ([$semHistorico, $comHistorico] as $u) {
            $this->postJson("/supervisao/usuarios/{$u->id}/excluir", ['senha_atual' => self::SENHA])->assertOk();
        }

        $this->postJson("/supervisao/usuarios/{$semHistorico->id}/excluir-definitivo", ['senha_atual' => 'errada'])->assertStatus(403);
        $this->postJson("/supervisao/usuarios/{$semHistorico->id}/excluir-definitivo", ['senha_atual' => self::SENHA])->assertOk();
        $this->assertNull(User::withTrashed()->find($semHistorico->id));

        $this->postJson("/supervisao/usuarios/{$comHistorico->id}/excluir-definitivo", ['senha_atual' => self::SENHA])->assertStatus(422);
        $this->assertNotNull(User::onlyTrashed()->find($comHistorico->id), 'o histórico fica: o cadastro continua na lixeira');
    }

    public function test_historico_continua_mostrando_o_nome_de_quem_foi_excluido(): void
    {
        $vet = $this->usuarioClinica('veterinario');
        $agendamento = $this->agendamentoDireto($this->pet(), $vet, $this->item());
        $vet->delete();

        $this->assertSame($vet->name, $agendamento->fresh()->profissional->name);
    }

    public function test_usuario_de_outro_tenant_e_tratado_como_inexistente(): void
    {
        $deFora = User::factory()->papel('recepcao')->doTenant(self::OUTRO_TENANT)->create();
        $this->como('admin');

        foreach (['arquivar', 'desarquivar'] as $acao) {
            $this->postJson("/supervisao/usuarios/{$deFora->id}/{$acao}")->assertStatus(422);
        }
        $this->postJson("/supervisao/usuarios/{$deFora->id}/excluir", ['senha_atual' => self::SENHA])->assertStatus(422);
        $this->postJson("/supervisao/usuarios/{$deFora->id}/senha", ['senha_atual' => self::SENHA])->assertStatus(422);
        $this->assertNotNull(User::query()->find($deFora->id));
        $this->assertNull($deFora->fresh()->arquivado_em);
    }

    public function test_lixeira_vencida_apaga_o_funcionario_sem_historico_e_pula_o_que_tem(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'America/Sao_Paulo'));
        $livre = $this->usuarioClinica('recepcao');
        $preso = $this->usuarioClinica('veterinario');
        $this->agendamentoDireto($this->pet(), $preso, $this->item());
        $recente = $this->usuarioClinica('vendedor');
        $livre->delete();
        $preso->delete();
        $this->travel(95)->days();
        $recente->delete();

        $this->artisan('sentinel:apagar-lixeira-expirada')->assertSuccessful();

        $this->assertNull(User::withTrashed()->find($livre->id));
        $this->assertNotNull(User::onlyTrashed()->find($preso->id), 'tem agenda: fica na lixeira');
        $this->assertNotNull(User::onlyTrashed()->find($recente->id), 'ainda no prazo');
    }

    public function test_quem_aparece_na_auditoria_nao_e_apagado_de_vez_nem_pelo_comando(): void
    {
        // audit_logs.user_id é nullOnDelete: apagar quem aparece lá apagaria a prova de quem fez (RF06/RF07).
        $this->travelTo(Carbon::parse('2026-12-01 10:00', 'America/Sao_Paulo'));
        $recepcao = $this->usuarioClinica('recepcao');
        AuditLog::create(['tool' => 'criar_tutor', 'acao' => 'criar', 'entidade' => 'Tutor', 'entidade_id' => 1, 'parametros' => [], 'resultado' => 'sucesso',
            'mensagem' => 'x', 'papel' => 'recepcao', 'permitido' => true, 'user_id' => $recepcao->id, 'tenant_id' => self::T]);
        $recepcao->delete();
        $this->como('admin');

        $this->postJson("/supervisao/usuarios/{$recepcao->id}/excluir-definitivo", ['senha_atual' => self::SENHA])->assertStatus(422);
        $this->travel(95)->days();
        $this->artisan('sentinel:apagar-lixeira-expirada')->assertSuccessful();

        $this->assertNotNull(User::onlyTrashed()->find($recepcao->id));
        $this->assertSame($recepcao->id, AuditLog::query()->where('tool', 'criar_tutor')->value('user_id'));
    }

    public function test_editar_pede_a_senha_de_login_e_a_auditoria_guarda_o_antes(): void
    {
        $recepcao = $this->usuarioClinica('recepcao');
        $emailAntes = $recepcao->email;
        $this->como('admin');
        $corpo = ['name' => 'Nome Novo', 'email' => 'trocado@harasvet.test', 'papel' => 'recepcao'];

        $this->postJson("/supervisao/usuarios/{$recepcao->id}", $corpo)->assertStatus(422);
        $this->postJson("/supervisao/usuarios/{$recepcao->id}", [...$corpo, 'senha_atual' => 'errada'])->assertStatus(403);
        $this->assertSame($emailAntes, $recepcao->fresh()->email);

        $this->postJson("/supervisao/usuarios/{$recepcao->id}", [...$corpo, 'senha_atual' => self::SENHA])->assertOk();
        $this->assertSame('trocado@harasvet.test', $recepcao->fresh()->email);
        $log = AuditLog::query()->where('tool', 'editar_usuario')->where('resultado', 'sucesso')->sole();
        $this->assertArrayHasKey('email_anterior', (array) $log->parametros);
        $this->assertStringNotContainsString(self::SENHA, (string) json_encode(AuditLog::all()->toArray()));
    }

    public function test_corrida_no_email_vira_recusa_auditada_e_nao_erro_500(): void
    {
        $this->como('admin');
        $existente = $this->usuarioClinica('vendedor');
        // O e-mail livre na conferência mas já gravado no índice único: simula a corrida com a conferência desligada.
        $this->mock(\App\Services\EquipeService::class, function ($mock) {
            $mock->shouldReceive('papeisDoGestor')->andReturn(['recepcao']);
            $mock->shouldReceive('criar')->andThrow(new \Illuminate\Database\QueryException('mysql', 'insert', [], new \Exception('Duplicate entry')));
        });

        $this->postJson('/supervisao/usuarios', $this->novo(['email' => $existente->email]))->assertStatus(422)->assertJsonPath('codigo', 'AI_BUSINESS_RULE');
        $this->assertTrue(AuditLog::query()->where('tool', 'criar_usuario')->where('resultado', 'recusado')->exists());
    }
}
