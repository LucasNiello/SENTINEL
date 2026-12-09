<?php

namespace Tests\Feature\Clinica;

use App\Models\AuditLog;
use App\Models\Cobranca;
use App\Models\EmpresaDoTenant;
use App\Models\Venda;
use App\Services\CobrancaService;
use App\Services\EmpresasDoTenant;
use App\Support\Documento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CenarioClinica;
use Tests\Concerns\SimulaAgente;
use Tests\TestCase;

/** Recibos de cobranças e vendas pagas, com o documento da operação ou do cadastro. */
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
        $this->get("/cobrancas/{$clinica->id}/recibo")->assertOk();
        $this->get("/cobrancas/{$petshop->id}/recibo")->assertNotFound();

        $this->logarComo('dono', self::T);
        $this->get("/cobrancas/{$clinica->id}/recibo")->assertOk();
        $this->get("/cobrancas/{$petshop->id}/recibo")->assertOk();
    }

    public function test_cobranca_exibe_documento_do_cadastro_ou_da_operacao_sem_editar_pelo_recibo(): void
    {
        $c = $this->paga();
        $url = "/cobrancas/{$c->id}/recibo";
        $this->get($url)->assertOk()->assertSee('CPF do cliente: 529.982.247-25', false);
        $this->assertNull($c->fresh()->documento_recibo);
        $this->post($url.'/documento', ['documento' => '11222333000181'])->assertNotFound();
        $this->assertNull($c->fresh()->documento_recibo);

        $c->refresh()->forceFill(['documento_recibo' => '11.222.333/0001-81'])->save();
        $this->get($url)->assertOk()->assertSee('CNPJ do cliente: 11.222.333/0001-81', false)
            ->assertDontSee('529.982.247-25', false);
        $c->forceFill(['documento_recibo' => ''])->save();
        $this->get($url)->assertOk()->assertDontSee('CPF do cliente')->assertDontSee('CNPJ do cliente');
        $logs = AuditLog::where('tool', 'ver_recibo')->get();
        $this->assertCount(3, $logs);
        $this->assertStringNotContainsString('529.982.247-25', $logs->toJson());
        $this->assertStringNotContainsString('11.222.333', $logs->toJson());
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
    /** 01/12: o documento é definido na venda; o recibo só o mostra (não pergunta nem altera). */
    public function test_documento_da_venda_pelo_agente_nao_vai_em_claro_para_a_auditoria_nem_liga_cliente_de_outro_tenant(): void
    {
        $racao = $this->produto();
        $deOutro = $this->tutor(self::OUTRO_TENANT, 'Cliente de Outro');
        $deOutro->forceFill(['documento' => '529.982.247-25'])->save();
        $this->logarComo('vendedor', self::T);

        // O documento é campo do card (a IA nunca o informa): vai no Salvar, como na tela.
        $proposta = $this->comando('registrar_venda', ['itens' => [['catalogo_item_id' => $racao->id, 'quantidade' => 1]], 'forma_pagamento' => 'pix'])
            ->assertOk()->json('proposta');
        $this->postJson('/agente/confirmar', ['proposta' => $proposta, 'valores' => ['documento' => '529.982.247-25']])->assertOk();

        $venda = \App\Models\Venda::sole();
        $this->assertSame('529.982.247-25', $venda->documento_recibo);
        $this->assertNull($venda->tutor_id);
        $json = json_encode(AuditLog::all()->toArray(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('529.982.247-25', $json);
        $this->assertStringNotContainsString('52998224725', $json);
    }

    public function test_recibo_da_venda_petshop_segue_a_regra_de_setor_e_mostra_o_documento_da_venda(): void
    {
        $this->empresas();
        $racao = $this->produto();
        $vendedor = $this->usuarioClinica('vendedor');
        $tutor = $this->tutor(self::T, 'Carlos Lima');
        $venda = app(\App\Services\VendaService::class)->registrar([['catalogo_item_id' => $racao->id, 'quantidade' => 2]], $vendedor->id, $tutor->id, 'pix', self::T, documento: '52998224725');

        $this->logarComo('vendedor', self::T);
        $r = $this->get("/vendas/{$venda->id}/recibo")->assertOk();
        $r->assertSee('COMPROVANTE SEM VALOR FISCAL')->assertSee('Petshop Vida Animal')->assertSee('Ração 10 kg')->assertSee('R$ 420,00', false)
            ->assertSee('Carlos Lima')->assertSee('CPF do cliente: 529.982.247-25', false)->assertDontSee('CPF/CNPJ na nota?');
        $this->assertStringNotContainsStringIgnoringCase('sentinel', $r->getContent());
        $this->assertStringNotContainsString('Clínica Vida Animal', $r->getContent());

        $this->post("/vendas/{$venda->id}/recibo/documento", ['documento' => '11222333000181'])->assertNotFound();
        $this->assertSame('529.982.247-25', $venda->fresh()->documento_recibo);

        $this->logarComo('recepcao', self::T);
        $this->get("/vendas/{$venda->id}/recibo")->assertNotFound();
        $this->logarComo('dono', self::T);
        $this->get("/vendas/{$venda->id}/recibo")->assertOk()->assertSee('CPF do cliente: 529.982.247-25', false);
    }

    private function cardVenda(): string
    {
        $produto = $this->produto();

        return $this->postJson('/agente/formulario', ['tool' => 'registrar_venda',
            'itens' => [['catalogo_item_id' => $produto->id, 'quantidade' => 1]]])->assertOk()->json('proposta');
    }

    private function confirmarVenda(string $proposta, array $valores): Venda
    {
        $r = $this->postJson('/agente/revisar', ['proposta' => $proposta,
            'valores' => ['forma_pagamento' => 'pix', ...$valores]])->assertOk();
        $this->confirmar($r->json('token'))->assertOk();

        return Venda::latest('id')->firstOrFail();
    }

    public function test_documento_e_validado_na_venda_e_gravado_no_cliente_selecionado_sem_documento(): void
    {
        $this->logarComo('vendedor', self::T);
        $tutor = $this->tutor();
        $p = $this->cardVenda();
        $this->postJson('/agente/revisar', ['proposta' => $p, 'valores' => [
            'forma_pagamento' => 'pix', 'tutor_id' => $tutor->id, 'documento' => '11222333000182',
        ]])->assertStatus(422);
        $this->assertNull($tutor->fresh()->documento);
        $this->assertSame(0, Venda::count());

        $venda = $this->confirmarVenda($p, ['tutor_id' => $tutor->id, 'documento' => '11222333000181']);
        $this->assertEquals($tutor->id, $venda->tutor_id);
        $this->assertSame('11.222.333/0001-81', $venda->documento_recibo);
        $tutor->refresh();
        $this->assertSame('juridica', $tutor->tipo_pessoa);
        $this->assertSame($venda->documento_recibo, $tutor->documento);
        $this->get("/vendas/{$venda->id}/recibo")->assertOk()->assertSee('CNPJ do cliente: 11.222.333/0001-81', false);
        $logs = AuditLog::where('tool', 'registrar_venda')->get();
        $this->assertNotNull($logs->firstWhere('resultado', 'sucesso'));
        foreach (['11222333000181', '11.222.333/0001-81', '11222333000182'] as $documento) {
            $this->assertStringNotContainsString($documento, $logs->toJson());
        }
    }

    public function test_documento_da_nota_nao_substitui_documento_existente_do_cliente(): void
    {
        $this->logarComo('vendedor', self::T);
        $tutor = $this->tutor();
        $tutor->forceFill(['documento' => '529.982.247-25'])->save();
        $venda = $this->confirmarVenda($this->cardVenda(), ['tutor_id' => $tutor->id, 'documento' => '11222333000181']);
        $this->assertSame('529.982.247-25', $tutor->fresh()->documento);
        $this->assertSame('11.222.333/0001-81', $venda->documento_recibo);
        $this->get("/vendas/{$venda->id}/recibo")->assertOk()->assertSee($venda->documento_recibo)->assertDontSee($tutor->documento);
    }

    public function test_documento_avulso_nao_vincula_nem_revela_cliente_por_coincidencia_no_mesmo_ou_em_outro_tenant(): void
    {
        $this->logarComo('vendedor', self::T);
        foreach ([self::T, self::OUTRO_TENANT] as $tenant) {
            $this->tutor($tenant, 'Cliente sigiloso')->forceFill(['documento' => '529.982.247-25'])->save();
        }
        $venda = $this->confirmarVenda($this->cardVenda(), ['documento' => '52998224725']);
        $this->assertNull($venda->tutor_id);
        $this->assertSame('529.982.247-25', $venda->documento_recibo);
        $url = "/vendas/{$venda->id}/recibo";
        $this->get($url)->assertOk()->assertSee('CPF do cliente: 529.982.247-25', false)
            ->assertDontSee('Cliente sigiloso')->assertDontSee('CPF/CNPJ na nota?');
        $this->post($url.'/documento', ['documento_de' => 'vincular'])->assertNotFound();
        $this->assertNull($venda->fresh()->tutor_id);
        config(['sentinel.tenants_clinica' => [self::T, self::OUTRO_TENANT]]);
        $this->logarComo('dono', self::OUTRO_TENANT);
        $this->get($url)->assertNotFound()->assertDontSee('529.982.247-25');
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
