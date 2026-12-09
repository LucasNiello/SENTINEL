<?php

namespace Tests\Feature\Clinica;

use App\Models\Tutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** P-B1: as telas Cadastros e Lixeira da clínica são só configuração da view genérica (as tools vêm do domínio). */
class TelasDaClinicaTest extends TestCase
{
    use RefreshDatabase;

    public function test_cadastros_da_clinica_mostra_tutores_pets_e_catalogo_e_nada_da_contabilidade(): void
    {
        $this->logarComo('recepcao', 3);

        $pagina = $this->get('/cadastros')->assertOk();

        $pagina->assertSee('<option value="tutores">Tutores</option>', false)
            ->assertSee('<option value="pets">Pets</option>', false)
            ->assertSee('<option value="catalogo">Catálogo</option>', false)
            ->assertDontSee('Lançamentos')
            ->assertDontSee('Fornecedores');
    }

    public function test_novo_so_aparece_para_quem_pode_cadastrar_aquela_entidade(): void
    {
        $this->logarComo('recepcao', 3);
        $entidades = $this->get('/cadastros')->assertOk()->viewData('entidades');
        $this->assertSame(['criar_tutor', 'criar_pet', 'criar_item_catalogo'], [$entidades['tutores']['criar'], $entidades['pets']['criar'], $entidades['catalogo']['criar']],
            '01/12: a recepção cadastra tutor, pet e item do catálogo da clínica');

        $this->logarComo('admin', 3);
        $this->assertNotSame(200, $this->get('/cadastros')->status(), 'o Administrador não tem catálogo');

        $this->logarComo('dono', 3);
        $this->assertSame('criar_item_catalogo', $this->get('/cadastros')->viewData('entidades')['catalogo']['criar']);
    }

    public function test_a_consulta_da_tela_usa_a_tool_da_clinica_sem_ia(): void
    {
        $this->logarComo('vendedor', 3);
        Tutor::create(['nome' => 'Ana Souza', 'tenant_id' => 3]);
        Tutor::create(['nome' => 'Ana de Fora', 'tenant_id' => 4]);

        $this->postJson('/agente/consultar', ['tool' => 'consultar_tutores', 'filtros' => ['nome' => 'Ana']])
            ->assertOk()->assertJsonCount(1, 'resultado')->assertJsonPath('resultado.0.nome', 'Ana Souza');
    }

    public function test_lixeira_da_clinica_lista_os_tipos_da_clinica_e_e_do_dono(): void
    {
        $this->logarComo('recepcao', 3);
        $this->get('/lixeira')->assertForbidden();

        $this->logarComo('dono', 3);
        $filtros = $this->get('/lixeira')->assertOk()->viewData('entidades')['lixeira']['filtros'];
        $this->assertSame(['pet' => 'Animais', 'tutor_cpf' => 'CPF', 'tutor_cnpj' => 'CNPJ', 'item_catalogo' => 'Itens do catálogo'], $filtros[0]['opcoes']);
    }

    public function test_lixeira_filtra_clientes_por_cpf_cnpj_e_animais_e_nao_vaza_outro_tenant(): void
    {
        $this->logarComo('dono', 3);
        $pf = Tutor::create(['nome' => 'Ana Física', 'tenant_id' => 3, 'tipo_pessoa' => 'fisica']);
        $pj = Tutor::create(['nome' => 'Haras Jurídico', 'tenant_id' => 3, 'tipo_pessoa' => 'juridica']);
        $fora = Tutor::create(['nome' => 'Outro Tenant', 'tenant_id' => 4, 'tipo_pessoa' => 'juridica']);
        $pf->delete();
        $pj->delete();
        $fora->delete();

        $nomes = fn (string $tipo) => collect($this->postJson('/agente/consultar', ['tool' => 'consultar_lixeira', 'filtros' => ['tipo' => $tipo]])
            ->assertOk()->json('resultado'))->pluck('nome')->all();

        $this->assertSame(['Ana Física'], $nomes('tutor_cpf'));
        $this->assertSame(['Haras Jurídico'], $nomes('tutor_cnpj'));
        $this->assertSame([], $nomes('pet'));
    }

    public function test_o_chat_tem_o_botao_pedir_ao_agente_e_a_tela_sem_chat_nao(): void
    {
        $this->logarComo('recepcao', 3);

        $this->get('/agente')->assertOk()->assertSee('window.pedirAoAgente = (texto, enviar = false) =>', false)->assertSee("'Pedir ao agente'", false);
        // O botão "Pedir ao agente" da tabela só põe o texto no campo (prévia): quem envia é o usuário. O envio direto existe só
        // com o segundo argumento (o painel lateral, para leitura), e é protegido por card aberto/campo preenchido.
        $html = $this->get('/agente')->getContent();
        $pedir = (string) str($html)->after('window.pedirAoAgente = (texto, enviar = false) =>')->before('};');
        $this->assertStringContainsString('campoMensagem.focus()', $pedir);
        $this->assertStringContainsString('if (enviar) form.requestSubmit()', $pedir);
        $this->assertStringContainsString('.card-confirmacao:not(.card--expirado)', $pedir);
        $this->assertStringContainsString('window.pedirAoAgente(l.pedido));', $html, 'o botão da tabela chama sem o segundo argumento');
        // Cadastros usa a mesma tabela, mas não tem o chat: lá a função não existe e o botão não aparece.
        $this->get('/cadastros')->assertOk()->assertDontSee('window.pedirAoAgente = (texto, enviar = false) =>', false);
    }

    public function test_contabilidade_continua_com_as_telas_de_antes(): void
    {
        $this->logarComo('admin', 1);

        $this->get('/cadastros')->assertOk()->assertSee('<option value="lancamentos">Lançamentos</option>', false)->assertDontSee('Tutores');
        $this->assertArrayHasKey('lancamento', $this->get('/lixeira')->assertOk()->viewData('entidades')['lixeira']['filtros'][0]['opcoes']);
    }
}
