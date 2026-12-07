<?php

namespace Tests\Feature\Clinica;

use App\Exceptions\RegraDeNegocioException;
use App\Models\Tutor;
use App\Services\TutorService;
use App\Support\Mascara;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CenarioClinica;
use Tests\Concerns\SimulaAgente;
use Tests\TestCase;

/** 29/11: tutor pessoa física ou jurídica (fazendas, haras): CPF/CNPJ validados pelos dígitos quando o tipo é informado. */
class TutorPessoaJuridicaTest extends TestCase
{
    use CenarioClinica, RefreshDatabase, SimulaAgente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararAgente();
        $this->logarComo('recepcao', self::T);
    }

    private function recusa(callable $acao, string $frase): void
    {
        try {
            $acao();
            $this->fail("Esperava a recusa: {$frase}");
        } catch (RegraDeNegocioException $e) {
            $this->assertStringContainsString($frase, $e->getMessage());
        }
    }

    public function test_juridica_exige_cnpj_valido_e_grava_formatado_fisica_exige_cpf(): void
    {
        $svc = app(TutorService::class);
        $fazenda = $svc->criar(['nome' => 'Fazenda Boa Vista', 'tipo_pessoa' => 'juridica', 'documento' => '11222333000181'], self::T);
        $this->assertSame(['juridica', '11.222.333/0001-81'], [$fazenda->fresh()->tipo_pessoa, $fazenda->fresh()->documento]);

        $this->recusa(fn () => $svc->criar(['nome' => 'Haras X', 'tipo_pessoa' => 'juridica', 'documento' => '52998224725'], self::T), 'CNPJ válido');
        $this->recusa(fn () => $svc->criar(['nome' => 'Haras X', 'tipo_pessoa' => 'juridica', 'documento' => '11222333000182'], self::T), 'CNPJ válido');
        $this->recusa(fn () => $svc->criar(['nome' => 'Ana', 'tipo_pessoa' => 'fisica', 'documento' => '11222333000181'], self::T), 'CPF válido');
        $this->recusa(fn () => $svc->criar(['nome' => 'Ana', 'tipo_pessoa' => 'qualquer'], self::T), 'física ou jurídica');

        $ana = $svc->criar(['nome' => 'Ana', 'tipo_pessoa' => 'fisica', 'documento' => '52998224725'], self::T);
        $this->assertSame('529.982.247-25', $ana->fresh()->documento);
        $this->assertSame(2, Tutor::where('tenant_id', self::T)->count());
    }

    public function test_sem_tipo_informado_nada_e_conferido_cadastro_antigo_continua_e_o_padrao_e_fisica(): void
    {
        $svc = app(TutorService::class);
        $antigo = $svc->criar(['nome' => 'Cadastro antigo', 'documento' => '123.456.789-00'], self::T);
        $this->assertSame(['fisica', '123.456.789-00'], [$antigo->fresh()->tipo_pessoa, $antigo->fresh()->documento]);

        $svc->atualizar($antigo->id, ['telefone' => '(19) 99999-0000'], self::T);
        $this->assertSame('123.456.789-00', $antigo->fresh()->documento);
    }

    public function test_atualizar_pessoa_juridica_mantem_a_conferencia_e_documento_mascarado_nao_e_gravado(): void
    {
        $svc = app(TutorService::class);
        $f = $svc->criar(['nome' => 'Fazenda', 'tipo_pessoa' => 'juridica', 'documento' => '11222333000181'], self::T);

        $this->recusa(fn () => $svc->atualizar($f->id, ['documento' => '52998224725'], self::T), 'CNPJ válido');
        $svc->atualizar($f->id, ['documento' => '112***********81', 'nome' => 'Fazenda Nova'], self::T);
        $this->assertSame('11.222.333/0001-81', $f->fresh()->documento, 'valor mascarado nunca é gravado como novo (mantém o atual)');
        $this->assertStringContainsString('112', (string) Mascara::cpf($f->fresh()->documento));
        $this->assertStringNotContainsString('222.333', (string) Mascara::cpf($f->fresh()->documento), 'o CNPJ sai mascarado nas listas');
    }

    public function test_cadastro_pelo_card_com_tipo_pessoa_e_cnpj(): void
    {
        $r = $this->comando('criar_tutor', ['nome' => 'Haras Sol', 'tipo_pessoa' => 'juridica', 'documento' => '45.723.174/0001-10'])->assertOk();
        $this->postJson('/agente/confirmar', ['proposta' => $r->json('proposta'), 'valores' => []])->assertOk();
        $t = Tutor::where('nome', 'Haras Sol')->sole();
        $this->assertSame(['juridica', '45.723.174/0001-10'], [$t->tipo_pessoa, $t->documento]);

        $ruim = $this->comando('criar_tutor', ['nome' => 'Haras Lua', 'tipo_pessoa' => 'juridica', 'documento' => '123'])->assertOk();
        $this->postJson('/agente/confirmar', ['proposta' => $ruim->json('proposta'), 'valores' => []])->assertStatus(422);
        $this->assertSame(0, Tutor::where('nome', 'Haras Lua')->count());
    }
    public function test_editar_campo_de_cadastro_antigo_com_cpf_ficticio_nao_trava_e_cnpj_sem_tipo_vira_juridica(): void
    {
        $svc = app(TutorService::class);
        $antigo = Tutor::create(['nome' => 'Antigo', 'documento' => '123.456.789-00', 'tenant_id' => self::T]);
        $svc->atualizar($antigo->id, ['telefone' => '(19) 98888-7777', 'tipo_pessoa' => 'fisica', 'documento' => '123.456.789-00'], self::T);
        $this->assertSame('(19) 98888-7777', $antigo->fresh()->telefone, 'o documento não mudou: nada é conferido de novo');

        // Mudar o documento para algo inválido, com tipo fisica informado, continua recusado.
        $this->recusa(fn () => $svc->atualizar($antigo->id, ['tipo_pessoa' => 'fisica', 'documento' => '111.111.111-11'], self::T), 'CPF válido');

        // A IA cria com CNPJ válido sem mandar o tipo: o tipo é deduzido pelo documento.
        $haras = $svc->criar(['nome' => 'Haras Sem Tipo', 'documento' => '45723174000110'], self::T);
        $this->assertSame(['juridica', '45.723.174/0001-10'], [$haras->fresh()->tipo_pessoa, $haras->fresh()->documento]);
        $svc->atualizar($haras->id, ['telefone' => '(19) 3000-1111', 'tipo_pessoa' => 'juridica', 'documento' => '45.723.174/0001-10'], self::T);
        $this->assertSame('(19) 3000-1111', $haras->fresh()->telefone);
    }
    public function test_mudar_so_o_tipo_confere_o_documento_gravado_e_documento_invalido_em_cadastro_fisico_e_recusado(): void
    {
        $svc = app(TutorService::class);
        $pf = $svc->criar(['nome' => 'Maria', 'tipo_pessoa' => 'fisica', 'documento' => '52998224725'], self::T);
        $this->recusa(fn () => $svc->atualizar($pf->id, ['tipo_pessoa' => 'juridica'], self::T), 'CNPJ válido');
        $this->recusa(fn () => $svc->atualizar($pf->id, ['tipo_pessoa' => 'juridica', 'documento' => '529.***.**7-25'], self::T), 'CNPJ válido');
        $this->assertSame('fisica', $pf->fresh()->tipo_pessoa);

        $pj = $svc->criar(['nome' => 'Fazenda', 'tipo_pessoa' => 'juridica', 'documento' => '11222333000181'], self::T);
        $this->recusa(fn () => $svc->atualizar($pj->id, ['tipo_pessoa' => 'fisica'], self::T), 'CPF válido');

        // Cadastro físico: trocar o documento por algo inválido, mesmo sem mandar o tipo, é recusado.
        $this->recusa(fn () => $svc->atualizar($pf->id, ['documento' => '123'], self::T), 'CPF válido');
        $this->assertSame('529.982.247-25', $pf->fresh()->documento);
    }

    public function test_no_modo_do_tcc_cpf_e_cnpj_fakes_so_precisam_do_formato(): void
    {
        // 29/11: seeders são fakes; a conferência dos dígitos é de produção (SENTINEL_VALIDAR_DOCUMENTO).
        config(['sentinel.validar_digitos_documento' => false]);
        $this->assertSame('cpf', \App\Support\Documento::tipo('343 358 38197'));
        $this->assertSame('cnpj', \App\Support\Documento::tipo('12.345.678/0001-00'));
        $this->assertNull(\App\Support\Documento::tipo('1234'));

        config(['sentinel.validar_digitos_documento' => true]);
        $this->assertNull(\App\Support\Documento::tipo('343 358 38197'), 'em produção, dígitos verificadores errados são recusados');
    }
}
