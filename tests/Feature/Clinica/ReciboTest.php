<?php

namespace Tests\Feature\Clinica;

use App\Models\AuditLog;
use App\Models\Cobranca;
use App\Models\EmpresaDoTenant;
use App\Services\CobrancaService;
use App\Services\EmpresasDoTenant;
use App\Support\Documento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CenarioClinica;
use Tests\Concerns\SimulaAgente;
use Tests\TestCase;

/** 29/11: recibo (sem valor fiscal) de cobrança PAGA, empresa do setor no cabeçalho, documento do cliente só se pedir, regra de setor. */
class ReciboTest extends TestCase
{
    use CenarioClinica, RefreshDatabase, SimulaAgente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararAgente();
        $this->logarComo('dono', self::T);
    }

    private function paga(string $setor = 'clinica', int $desconto = 0): Cobranca
    {
        $servico = $setor === 'clinica' ? $this->item() : $this->item(['setor' => 'petshop', 'categoria' => 'banho', 'nome_comercial' => 'Banho completo', 'preco_centavos' => 8000]);
        $vet = $this->usuarioClinica($setor === 'clinica' ? 'veterinario' : 'atendente');
        $tutor = $this->tutor(self::T, 'Maria Souza');
        $tutor->forceFill(['documento' => '529.982.247-25'])->save();
        $svc = app(CobrancaService::class);
        $c = $svc->abrir($this->agendamentoDireto($this->pet($tutor), $vet, $servico)->id, self::T);
        if ($desconto > 0) {
            $c->forceFill(['desconto_centavos' => $desconto, 'desconto_motivo' => 'x', 'desconto_tipo' => 'reais'])->save();
            $c->total_centavos -= $desconto;
            $c->save();
        }
        $svc->fechar($c->id, self::T);

        return $this->receberCobrancaAtual($svc, $c->id, 'pix', self::T);
    }

    private function empresas(): void
    {
        $e = app(EmpresasDoTenant::class);
        $e->salvar(self::T, 'clinica', ['nome_fantasia' => 'Clínica Vida Animal', 'razao_social' => 'Vida Animal Ltda', 'cnpj' => '11222333000181', 'endereco' => 'Rua A, 1', 'telefone' => '(19) 3000-0000']);
        $e->salvar(self::T, 'petshop', ['nome_fantasia' => 'Petshop Vida Animal', 'cnpj' => '45.723.174/0001-10']);
    }

    public function test_recibo_mostra_a_empresa_do_setor_bruto_desconto_liquido_e_nunca_o_sentinel(): void
    {
        $this->empresas();
        $c = $this->paga('clinica', 1500);

        $r = $this->get("/cobrancas/{$c->id}/recibo")->assertOk();
        $r->assertSee('COMPROVANTE SEM VALOR FISCAL')->assertSee('Clínica Vida Animal')->assertSee('CNPJ 11.222.333/0001-81', false)
            ->assertSee('Rua A, 1')->assertSee('Consulta clínica')->assertSee('R$ 150,00', false)->assertSee('R$ 15,00', false)
            ->assertSee('10,00%', false)->assertSee('R$ 135,00', false)->assertSee('pix');
        $this->assertStringNotContainsStringIgnoringCase('sentinel', $r->getContent());
        $this->assertStringNotContainsString('Petshop Vida Animal', $r->getContent(), 'cabeçalho é só da empresa do setor');
        $r->assertSee('CPF do cliente: 529.982.247-25', false); // 01/12: com cliente cadastrado, o CPF do cadastro já vem na nota
        $this->assertSame(1, AuditLog::where('tool', 'ver_recibo')->where('resultado', 'sucesso')->count());
    }

    public function test_so_cobranca_paga_tem_recibo_e_outro_tenant_nao_acha(): void
    {
        $this->empresas();
        $aberta = app(CobrancaService::class)->abrir($this->agendamentoDireto($this->pet(), $this->usuarioClinica('veterinario'), $this->item())->id, self::T);
        $this->get("/cobrancas/{$aberta->id}/recibo")->assertNotFound();

        $paga = $this->paga();
        $this->logarComo('dono', self::OUTRO_TENANT);
        config(['sentinel.tenants_clinica' => [self::T, self::OUTRO_TENANT]]);
        $this->get("/cobrancas/{$paga->id}/recibo")->assertNotFound();
        $this->assertSame(2, AuditLog::where('tool', 'ver_recibo')->where('resultado', 'negado')->count());
    }

    public function test_regra_de_setor_recepcao_clinica_atendente_petshop_dono_os_dois(): void
    {
        $this->empresas();
        $clinica = $this->paga('clinica');
        $petshop = $this->paga('petshop');

        $this->logarComo('recepcao', self::T);
        $this->get("/cobrancas/{$clinica->id}/recibo")->assertOk();
        $this->get("/cobrancas/{$petshop->id}/recibo")->assertNotFound();

        $this->logarComo('atendente', self::T);
        $this->get("/cobrancas/{$petshop->id}/recibo")->assertOk()->assertSee('Petshop Vida Animal');
        $this->get("/cobrancas/{$clinica->id}/recibo")->assertNotFound();

        $this->logarComo('veterinario', self::T);
        $this->get("/cobrancas/{$clinica->id}/recibo")->assertNotFound();

        $this->logarComo('dono', self::T);
        $this->get("/cobrancas/{$clinica->id}/recibo")->assertOk();
        $this->get("/cobrancas/{$petshop->id}/recibo")->assertOk();
    }

    public function test_documento_do_cliente_vem_do_cadastro_valida_pelos_digitos_e_a_auditoria_so_tem_a_mascara(): void
    {
        $this->empresas();
        $c = $this->paga();
        $url = "/cobrancas/{$c->id}/recibo/documento";

        $this->post($url, ['documento_de' => 'digitado', 'documento' => '123.456.789-00'])->assertSessionHasErrors('documento');
        $this->assertNull($c->fresh()->documento_recibo);
        $this->get("/cobrancas/{$c->id}/recibo")->assertSee('CPF do cliente: 529.982.247-25', false);

        $this->post($url, ['documento_de' => 'cadastro'])->assertRedirect("/cobrancas/{$c->id}/recibo");
        $this->assertSame('529.982.247-25', $c->fresh()->documento_recibo);
        $this->get("/cobrancas/{$c->id}/recibo")->assertSee('CPF do cliente: 529.982.247-25', false);

        $this->post($url, ['documento_de' => 'digitado', 'documento' => '11222333000181'])->assertRedirect();
        $this->assertSame('11.222.333/0001-81', $c->fresh()->documento_recibo);
        $this->get("/cobrancas/{$c->id}/recibo")->assertSee('CNPJ do cliente: 11.222.333/0001-81', false);

        $json = json_encode(AuditLog::where('tool', 'documento_do_recibo')->get()->toArray());
        $this->assertStringNotContainsString('529.982.247-25', $json);
        $this->assertStringNotContainsString('11.222.333/0001-81', $json);
        $this->assertStringNotContainsString('11222333000181', $json);

        $this->post($url, ['documento_de' => 'remover'])->assertRedirect();
        $this->assertSame('', $c->fresh()->documento_recibo, 'tirado de propósito: não volta sozinho');
        $this->get("/cobrancas/{$c->id}/recibo")->assertDontSee('CPF do cliente', false);
        $this->post($url, ['documento_de' => 'qualquer'])->assertStatus(422);
    }

    public function test_documento_fora_do_setor_e_negado_e_nao_grava(): void
    {
        $this->empresas();
        $petshop = $this->paga('petshop');
        $this->logarComo('recepcao', self::T);
        $this->post("/cobrancas/{$petshop->id}/recibo/documento", ['documento_de' => 'digitado', 'documento' => '52998224725'])->assertNotFound();
        $this->assertNull($petshop->fresh()->documento_recibo);
    }

    public function test_estorno_aparece_no_recibo_com_o_liquido_final(): void
    {
        $this->empresas();
        $c = $this->paga();
        $dono = $this->comPin($this->usuarioClinica('dono'));
        $this->estornarCobrancaAtual(app(CobrancaService::class), $c->id, 'Cobrado em duplicidade', auth()->id(), $dono->id, self::T, true, 'tudo');

        $r = $this->get("/cobrancas/{$c->id}/recibo")->assertOk();
        $r->assertSee('Valor estornado')->assertSee('Líquido final')->assertSee('R$ 0,00', false);
        $this->assertStringNotContainsString('duplicidade', $r->getContent(), 'o motivo do estorno não vai para o recibo do cliente');
    }

    public function test_empresa_valida_cnpj_e_o_dono_edita_pelo_painel_e_so_o_dono(): void
    {
        $this->post('/painel/empresa/clinica', ['nome_fantasia' => 'Clínica Nova', 'cnpj' => '11.111.111/1111-11'])->assertSessionHasErrors('empresa');
        $this->assertNull(EmpresaDoTenant::where('tenant_id', self::T)->first());

        $this->post('/painel/empresa/clinica', ['nome_fantasia' => 'Clínica Nova', 'cnpj' => '11222333000181', 'telefone' => '(19) 3000-0001'])->assertRedirect('/painel?aba=clinica');
        $this->assertSame('11.222.333/0001-81', EmpresaDoTenant::where('tenant_id', self::T)->where('setor', 'clinica')->sole()->cnpj);
        $this->post('/painel/empresa/outro', ['nome_fantasia' => 'X'])->assertNotFound();

        $this->logarComo('recepcao', self::T);
        $this->post('/painel/empresa/clinica', ['nome_fantasia' => 'Invasor'])->assertForbidden();
        $this->assertSame('Clínica Nova', EmpresaDoTenant::where('tenant_id', self::T)->where('setor', 'clinica')->sole()->nome_fantasia);
        $this->assertSame(1, AuditLog::where('tool', 'salvar_empresa')->where('resultado', 'negado')->count());
    }

    public function test_cpf_e_cnpj_validados_pelos_digitos(): void
    {
        $this->assertSame('cpf', Documento::tipo('529.982.247-25'));
        $this->assertSame('cnpj', Documento::tipo('11.222.333/0001-81'));
        foreach (['', '123', '11111111111', '12345678900', '11222333000182', '00000000000000'] as $ruim) {
            $this->assertNull(Documento::tipo($ruim), "'{$ruim}' não é documento válido");
        }
        $this->assertSame('529******25', Documento::mascarar('52998224725'));
    }
    public function test_recibo_da_venda_petshop_segue_a_regra_de_setor_e_o_estorno(): void
    {
        $this->empresas();
        $racao = $this->produto();
        $vendedor = $this->usuarioClinica('vendedor');
        $tutor = $this->tutor(self::T, 'Carlos Lima');
        $venda = app(\App\Services\VendaService::class)->registrar([['catalogo_item_id' => $racao->id, 'quantidade' => 2]], $vendedor->id, $tutor->id, 'pix', self::T);

        $this->logarComo('vendedor', self::T);
        $r = $this->get("/vendas/{$venda->id}/recibo")->assertOk();
        $r->assertSee('COMPROVANTE SEM VALOR FISCAL')->assertSee('Petshop Vida Animal')->assertSee('Ração 10 kg')->assertSee('R$ 420,00', false)->assertSee('Carlos Lima');
        $this->assertStringNotContainsStringIgnoringCase('sentinel', $r->getContent());
        $this->assertStringNotContainsString('Clínica Vida Animal', $r->getContent());

        $this->post("/vendas/{$venda->id}/recibo/documento", ['documento_de' => 'digitado', 'documento' => '52998224725'])->assertRedirect();
        $this->assertSame('529.982.247-25', $venda->fresh()->documento_recibo);

        $this->logarComo('recepcao', self::T);
        $this->get("/vendas/{$venda->id}/recibo")->assertNotFound();
        $this->logarComo('dono', self::T);
        $this->get("/vendas/{$venda->id}/recibo")->assertOk()->assertSee('CPF do cliente: 529.982.247-25', false);
    }

    public function test_venda_sem_cadastro_pergunta_o_documento_e_puxa_o_cliente_se_ele_existir(): void
    {
        $this->empresas();
        $racao = $this->produto();
        $vendedor = $this->usuarioClinica('vendedor');
        $maria = $this->tutor(self::T, 'Maria Cadastrada');
        $maria->forceFill(['documento' => '529.982.247-25'])->save();
        $venda = app(\App\Services\VendaService::class)->registrar([['catalogo_item_id' => $racao->id, 'quantidade' => 1]], $vendedor->id, null, 'pix', self::T);
        $this->assertNull($venda->tutor_id);

        $this->logarComo('vendedor', self::T);
        $this->get("/vendas/{$venda->id}/recibo")->assertOk()->assertSee('CPF/CNPJ na nota?')->assertDontSee('Maria Cadastrada');

        // Passo 1: digitado sem pontuação acha o cliente pelos dígitos, mas NÃO liga: mostra os dados para conferir.
        $this->post("/vendas/{$venda->id}/recibo/documento", ['documento_de' => 'digitado', 'documento' => '52998224725'])
            ->assertRedirect("/vendas/{$venda->id}/recibo")->assertSessionHas('candidato');
        $this->assertNull($venda->fresh()->tutor_id);
        $this->get("/vendas/{$venda->id}/recibo")->assertSee('Confira se é a pessoa certa')->assertSee('Maria Cadastrada')->assertSee('529.982.247-25', false);
        // Passo 2: confirmado, liga à venda.
        $this->post("/vendas/{$venda->id}/recibo/documento", ['documento_de' => 'vincular', 'documento' => '52998224725'])
            ->assertRedirect("/vendas/{$venda->id}/recibo")->assertSessionHas('aviso');
        $venda = $venda->fresh();
        $this->assertSame($maria->id, $venda->tutor_id);
        $this->assertSame('529.982.247-25', $venda->documento_recibo);
        $this->get("/vendas/{$venda->id}/recibo")->assertSee('Maria Cadastrada')->assertSee('CPF do cliente: 529.982.247-25', false);
        $this->assertStringNotContainsString('529.982.247-25', json_encode(AuditLog::where('tool', 'documento_do_recibo')->get()->toArray()));
    }

    public function test_cliente_achado_pode_ser_recusado_e_o_documento_entra_so_na_nota(): void
    {
        $this->empresas();
        $racao = $this->produto();
        $vendedor = $this->usuarioClinica('vendedor');
        $maria = $this->tutor(self::T, 'Maria Cadastrada');
        $maria->forceFill(['documento' => '529.982.247-25'])->save();
        $venda = app(\App\Services\VendaService::class)->registrar([['catalogo_item_id' => $racao->id, 'quantidade' => 1]], $vendedor->id, null, 'pix', self::T);

        $this->logarComo('vendedor', self::T);
        $this->post("/vendas/{$venda->id}/recibo/documento", ['documento_de' => 'so_documento', 'documento' => '52998224725'])->assertRedirect();
        $venda = $venda->fresh();
        $this->assertNull($venda->tutor_id);
        $this->assertSame('529.982.247-25', $venda->documento_recibo);
    }

    public function test_venda_sem_cadastro_com_documento_desconhecido_so_inclui_na_nota_e_nao_liga_cliente_de_outro_tenant(): void
    {
        $this->empresas();
        $racao = $this->produto();
        $vendedor = $this->usuarioClinica('vendedor');
        $venda = app(\App\Services\VendaService::class)->registrar([['catalogo_item_id' => $racao->id, 'quantidade' => 1]], $vendedor->id, null, 'pix', self::T);
        $deOutro = $this->tutor(self::OUTRO_TENANT, 'Cliente de Outro');
        $deOutro->forceFill(['documento' => '529.982.247-25'])->save();

        $this->logarComo('vendedor', self::T);
        $this->post("/vendas/{$venda->id}/recibo/documento", ['documento_de' => 'digitado', 'documento' => '529.982.247-25'])->assertRedirect();
        $venda = $venda->fresh();
        $this->assertNull($venda->tutor_id, 'só tutores do próprio tenant');
        $this->assertSame('529.982.247-25', $venda->documento_recibo);
        $this->get("/vendas/{$venda->id}/recibo")->assertDontSee('Cliente de Outro')->assertSee('CPF do cliente: 529.982.247-25', false);
    }

    public function test_tela_cheia_de_nova_venda_abre_para_quem_vende_e_a_venda_nao_exige_cliente(): void
    {
        $this->logarComo('vendedor', self::T);
        $this->get('/vendas/nova')->assertStatus(in_array(config('sentinel.front'), ['react'], true) ? 200 : 302);
        $racao = $this->produto();
        $this->assertSame(str_pad((string) $racao->id, 4, '0', STR_PAD_LEFT), $racao->fresh()->codigo);
        $this->assertSame('racao 10 kg', $racao->fresh()->busca);
    }
}
