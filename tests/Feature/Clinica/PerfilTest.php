<?php

namespace Tests\Feature\Clinica;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PerfilTest extends TestCase
{
    use RefreshDatabase;

    public function test_perfil_altera_apenas_o_proprio_nome_telefone_e_foto(): void
    {
        Storage::fake('local');
        $outro = User::factory()->doTenant(4)->create();
        $antes = $outro->fresh()->getAttributes();
        $eu = $this->logarComo('recepcao', 3);
        $this->get('/perfil')->assertOk();
        $this->postJson('/perfil', ['id' => $outro->id, 'tenant_id' => 4, 'papel' => 'admin',
            'name' => 'Pessoa de teste', 'telefone' => '(19) 99999-0000'])->assertOk();
        $eu->refresh();
        $this->assertSame(['Pessoa de teste', '(19) 99999-0000', 'recepcao', 3], [$eu->name, $eu->telefone, $eu->papel, (int) $eu->tenant_id]);
        $this->post('/perfil/foto', ['foto' => UploadedFile::fake()->image('foto.png', 60, 40)])->assertOk();
        $foto = $this->get('/perfil/foto')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame([256, 256], array_slice(getimagesizefromstring($foto->getContent()), 0, 2));
        $this->actingAs($outro);
        $this->get('/perfil/foto?id='.$eu->id)->assertNotFound();
        $this->actingAs($eu);
        $this->postJson('/perfil/foto/remover')->assertOk();
        $this->get('/perfil/foto')->assertNotFound();
        $this->assertSame($antes, $outro->fresh()->getAttributes());
    }

    public function test_senha_temporaria_bloqueia_operacoes_ate_a_troca_pelo_titular(): void
    {
        $eu = $this->logarComo('recepcao', 3);
        $temporaria = bin2hex(random_bytes(12));
        $nova = bin2hex(random_bytes(12));
        $eu->forceFill(['password' => $temporaria, 'trocar_senha' => true])->save();
        $this->get('/cadastros')->assertRedirect('/perfil');
        $this->postJson('/perfil', ['name' => 'Nome bloqueado'])->assertForbidden()->assertJsonPath('codigo', 'AI_PASSWORD_CHANGE_REQUIRED');
        $body = ['senha_nova' => $nova, 'senha_nova_confirmation' => $nova];
        $this->postJson('/perfil/senha', ['senha_atual' => 'incorreta', ...$body])->assertForbidden();
        $this->assertTrue($eu->fresh()->trocar_senha);
        $this->postJson('/perfil/senha', ['senha_atual' => $temporaria, ...$body])->assertOk();
        $eu->refresh();
        $this->assertFalse($eu->trocar_senha);
        $this->assertTrue(Hash::check($nova, $eu->password));
        $this->postJson('/perfil', ['name' => 'Pessoa de teste'])->assertOk();
        $logs = AuditLog::where('tool', 'trocar_minha_senha')->get();
        $this->assertEqualsCanonicalizing(['negado', 'sucesso'], $logs->pluck('resultado')->all());
        $this->assertStringNotContainsString($temporaria, $logs->toJson());
        $this->assertStringNotContainsString($nova, $logs->toJson());
    }
}
