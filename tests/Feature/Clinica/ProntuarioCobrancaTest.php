<?php

namespace Tests\Feature\Clinica;

use App\Exceptions\RegraDeNegocioException;
use App\Models\AuditLog;
use App\Models\CatalogoItem;
use App\Models\Cobranca;
use App\Models\Prontuario;
use App\Services\AgendaService;
use App\Services\CobrancaService;
use App\Services\ProntuarioService;
use App\Services\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CenarioClinica;
use Tests\TestCase;

/**
 * 07/12: itens e "Cobrar" no prontuário, cobrança só depois de assinar, vacina como produto e setores sem receita.
 */
class ProntuarioCobrancaTest extends TestCase
{
    use CenarioClinica, RefreshDatabase;

    /** @return array{0: \App\Models\User, 1: \App\Models\Agendamento, 2: \App\Models\CatalogoItem} vet, agendamento em aberto e a vacina */
    private function cenario(): array
    {
        $vet = $this->usuarioClinica('veterinario');
        $agendamento = $this->agendamentoDireto($this->pet(), $vet, $this->item(), ['status' => 'confirmado']);
        $vacina = $this->produto(['setor' => 'clinica', 'categoria' => 'farmacia', 'nome_comercial' => 'Vacina V10', 'preco_centavos' => 9000, 'estoque' => 10]);

        return [$vet, $agendamento, $vacina];
    }

    private function atender($vet, $agendamento, array $itens, bool $cobrarServico = true, bool $assinar = true): Prontuario
    {
        $service = app(ProntuarioService::class);
        $p = $service->abrir(['pet_id' => $agendamento->pet_id, 'tipo' => 'consulta', 'agendamento_id' => $agendamento->id,
            'cobrar_servico' => $cobrarServico, 'itens' => $itens], $vet->id, self::T);

        return $assinar ? $service->assinar($p->id, $vet->id, self::T) : $p;
    }

    private function cobrar($agendamento): Cobranca|\App\Models\Venda
    {
        return app(CobrancaService::class)->cobrarAtendimento($agendamento->id, self::T);
    }

    public function test_clinica_so_cobra_depois_de_assinado_e_assinar_marca_realizado(): void
    {
        [$vet, $agendamento] = $this->cenario();
        $agendamento->update(['status' => 'realizado']);

        foreach (['sem prontuário', 'rascunho'] as $caso) {
            try {
                $this->cobrar($agendamento);
                $this->fail("Deveria recusar: {$caso}.");
            } catch (RegraDeNegocioException $e) {
                $this->assertSame('O atendimento ainda não acabou. Espere a liberação.', $e->getMessage());
            }
            if ($caso === 'sem prontuário') {
                $agendamento->update(['status' => 'confirmado']);
                $p = $this->atender($vet, $agendamento, [], assinar: false);
            }
        }

        app(ProntuarioService::class)->assinar($p->id, $vet->id, self::T);

        $this->assertSame('realizado', $agendamento->fresh()->status);
        $this->assertSame(15000, $this->cobrar($agendamento)->total_centavos);
    }

    public function test_petshop_continua_sem_prontuario(): void
    {
        $banho = $this->item(['setor' => 'petshop', 'categoria' => 'banho', 'nome_comercial' => 'Banho', 'preco_centavos' => 5000]);
        $agendamento = $this->agendamentoDireto($this->pet(), $this->usuarioClinica('atendente'), $banho);

        // 09/12 (Lucas): o banho e tosa realizado vira venda do petshop, não cobrança.
        $venda = $this->cobrar($agendamento);
        $this->assertInstanceOf(\App\Models\Venda::class, $venda);
        $this->assertSame(5000, $venda->total_centavos);
        $this->assertSame('aberta', $venda->status);
        $this->assertSame($agendamento->id, $venda->agendamento_id);
        $this->assertSame(0, Cobranca::where('agendamento_id', $agendamento->id)->count());
    }

    public function test_veterinario_dispensa_a_consulta_ou_a_dose_e_o_estoque_baixa_do_mesmo_jeito(): void
    {
        [$vet, $agendamento, $vacina] = $this->cenario();
        $this->atender($vet, $agendamento, [['catalogo_item_id' => $vacina->id, 'quantidade' => 1, 'cobrar' => true]], cobrarServico: false);
        $this->assertSame(9000, $this->cobrar($agendamento)->total_centavos);
        $this->assertSame(9, $vacina->fresh()->estoque);

        [$vet2, $outro, $vacina2] = $this->cenario();
        $this->atender($vet2, $outro, [['catalogo_item_id' => $vacina2->id, 'quantidade' => 2, 'cobrar' => false]]);
        $this->assertSame(15000, $this->cobrar($outro)->total_centavos);
        $this->assertSame(8, $vacina2->fresh()->estoque);
    }

    public function test_recepcao_recoloca_a_dose_dispensada_sem_baixar_o_estoque_de_novo(): void
    {
        [$vet, $agendamento, $vacina] = $this->cenario();
        $this->atender($vet, $agendamento, [['catalogo_item_id' => $vacina->id, 'quantidade' => 1, 'cobrar' => false]]);
        $cobranca = $this->cobrar($agendamento);
        $service = app(CobrancaService::class);

        $service->editarItens($cobranca->id, ['versao' => $service->editor($cobranca->id, self::T)['versao'], 'linhas' => [],
            'novos' => [['catalogo_item_id' => $vacina->id, 'quantidade' => 1]]], self::T);

        $this->assertSame(24000, $cobranca->fresh()->total_centavos);
        $this->assertSame(9, $vacina->fresh()->estoque);
        $this->assertSame(2, $cobranca->itens()->count());
    }

    public function test_tudo_dispensado_nao_gera_cobranca_mas_tira_do_estoque(): void
    {
        [$vet, $agendamento, $vacina] = $this->cenario();
        $this->atender($vet, $agendamento, [['catalogo_item_id' => $vacina->id, 'quantidade' => 1, 'cobrar' => false]], cobrarServico: false);

        $this->assertSame(9, $vacina->fresh()->estoque);
        $this->assertThrows(fn () => $this->cobrar($agendamento), RegraDeNegocioException::class, 'Nada a cobrar neste atendimento');
        $this->assertSame(0, Cobranca::count());
    }

    public function test_tela_salva_os_itens_sem_preco_e_a_auditoria_so_tem_ids(): void
    {
        config(['sentinel.front' => 'react']);
        [$vet, $agendamento, $vacina] = $this->cenario();
        $this->actingAs($vet);

        $id = $this->postJson('/prontuarios', ['pet_id' => $agendamento->pet_id, 'agendamento_id' => $agendamento->id, 'tipo' => 'consulta',
            'cobrar_servico' => false, 'itens' => [['catalogo_item_id' => $vacina->id, 'quantidade' => 1, 'cobrar' => true]]])->assertOk()->json('id');

        $this->assertFalse(Prontuario::find($id)->cobrar_servico);
        $this->assertSame(1, Prontuario::find($id)->itens()->count());
        $tela = $this->get('/prontuarios/'.$id)->assertOk()->getContent();
        $this->assertStringNotContainsString('preco', $tela);
        $this->assertStringNotContainsString('Vacina V10', (string) json_encode(AuditLog::all()->toArray()));

        // Lista vazia tira o item.
        $this->postJson('/prontuarios/'.$id, ['tipo' => 'consulta', 'itens' => []])->assertOk();
        $this->assertSame(0, Prontuario::find($id)->itens()->count());
    }

    public function test_prontuario_recusa_item_do_petshop_e_cobranca_da_clinica_tambem(): void
    {
        [$vet, $agendamento] = $this->cenario();
        $caminha = $this->produto(['categoria' => 'cama', 'nome_comercial' => 'Caminha']);

        $this->assertThrows(fn () => $this->atender($vet, $agendamento, [['catalogo_item_id' => $caminha->id, 'quantidade' => 1, 'cobrar' => true]]),
            RegraDeNegocioException::class);

        $this->atender($vet, $agendamento, []);
        $cobranca = $this->cobrar($agendamento);
        $service = app(CobrancaService::class);
        $this->assertThrows(fn () => $service->editarItens($cobranca->id, ['versao' => $service->editor($cobranca->id, self::T)['versao'],
            'linhas' => [], 'novos' => [['catalogo_item_id' => $caminha->id, 'quantidade' => 1]]], self::T), RegraDeNegocioException::class);
    }

    public function test_sem_trava_de_receita_mas_petshop_nao_vende_vacina(): void
    {
        [, , $vacina] = $this->cenario();
        $vacina->update(['exige_receita' => true]);
        $vendas = app(VendaService::class);
        $itens = [['catalogo_item_id' => $vacina->id, 'quantidade' => 1]];

        $this->assertThrows(fn () => $vendas->registrar($itens, $this->usuarioClinica('vendedor')->id, null, 'pix', self::T), RegraDeNegocioException::class);
        $this->assertSame(9000, $vendas->registrar($itens, $this->usuarioClinica('recepcao')->id, null, 'pix', self::T)->total_centavos);
    }

    public function test_servico_arquivado_nao_entra_em_agendamento_novo(): void
    {
        $vet = $this->usuarioClinica('veterinario');
        $servico = $this->item(['categoria' => 'vacina', 'nome_comercial' => 'Vacina antiga']);
        $servico->forceFill(['inativado_em' => now()])->save();

        $motivo = app(AgendaService::class)->motivoParaNaoAgendar(['pet_id' => $this->pet()->id, 'profissional_id' => $vet->id,
            'catalogo_item_id' => $servico->id, 'inicio' => now()->addWeek()->startOfWeek()->setTime(9, 0)->format('Y-m-d H:i')], self::T);

        $this->assertSame('Vacina antiga está arquivado: escolha um serviço ativo.', $motivo);
    }

    public function test_emergencia_vincula_ao_encaixe_pela_tela_e_gera_cobranca_a_receber(): void
    {
        [$vet] = $this->cenario();
        $pet = $this->pet();
        $encaixe = $this->agendamentoDireto($pet, $vet, $this->item(), ['status' => 'agendado', 'origem' => 'encaixe_emergencia']);
        $service = app(ProntuarioService::class);
        $p = $service->abrir(['pet_id' => $pet->id, 'tipo' => 'emergencia'], $vet->id, self::T);
        $service->assinar($p->id, $vet->id, self::T);

        $this->actingAs($this->usuarioClinica('recepcao'));
        $this->postJson('/prontuarios/'.$p->id.'/vincular', ['agendamento_id' => $encaixe->id])->assertForbidden();

        $this->actingAs($vet);
        $this->postJson('/prontuarios/'.$p->id.'/vincular', ['agendamento_id' => $encaixe->id])->assertOk();

        $this->assertSame('realizado', $encaixe->fresh()->status);
        $cobranca = Cobranca::where('tenant_id', self::T)->where('agendamento_id', $encaixe->id)->sole();
        $this->assertSame('fechada', $cobranca->status);
        $this->assertSame(15000, $cobranca->total_centavos);
    }

    public function test_migracao_transforma_o_servico_de_vacina_em_produto_uma_unica_vez(): void
    {
        config(['sentinel.tenants_clinica' => [self::T]]);
        $servico = $this->item(['categoria' => 'vacina', 'nome_comercial' => 'Vacina V10', 'preco_centavos' => 9000]);
        $migracao = require database_path('migrations/2026_12_07_110000_vacinas_viram_produtos.php');

        $migracao->up(); // sem usuário logado, como no `php artisan migrate`
        $migracao->up();

        $produto = CatalogoItem::where('nome_comercial', 'Vacina V10')->where('tipo', 'produto')->sole();
        $this->assertSame(['farmacia', 'clinica', 9000, true, 0, self::T],
            [$produto->categoria, $produto->setor, $produto->preco_centavos, $produto->controla_estoque, $produto->estoque, $produto->tenant_id]);
        $this->assertNotNull($servico->fresh()->inativado_em);
        $this->assertSame(2, CatalogoItem::count());
    }

    public function test_agendamento_cancelado_com_rascunho_baixa_na_assinatura_e_audita(): void
    {
        [$vet, $agendamento, $vacina] = $this->cenario();
        $p = $this->atender($vet, $agendamento, [['catalogo_item_id' => $vacina->id, 'quantidade' => 2, 'cobrar' => true]], assinar: false);
        $agendamento->update(['status' => 'cancelado']);

        $assinado = app(ProntuarioService::class)->assinar($p->id, $vet->id, self::T);

        $this->assertSame([['catalogo_item_id' => $vacina->id, 'quantidade' => 2]], $assinado->baixadosNaAssinatura);
        $this->assertSame(['cancelado', 8], [$agendamento->fresh()->status, $vacina->fresh()->estoque]);
        try {
            $this->cobrar($agendamento);
            $this->fail('cancelado não se cobra');
        } catch (RegraDeNegocioException $e) {
            $this->assertNotSame(CobrancaService::AGUARDE_LIBERACAO, $e->getMessage());
        }
        $this->assertSame([0, 8], [Cobranca::count(), $vacina->fresh()->estoque]);
    }

    public function test_mesmo_item_em_duas_linhas_dispensadas_volta_inteiro_sem_baixar_de_novo(): void
    {
        [$vet, $agendamento, $vacina] = $this->cenario();
        $linha = ['catalogo_item_id' => $vacina->id, 'quantidade' => 1, 'cobrar' => false];
        $this->atender($vet, $agendamento, [$linha, $linha]);
        $cobranca = $this->cobrar($agendamento);
        $this->assertSame([15000, 8], [$cobranca->total_centavos, $vacina->fresh()->estoque]);

        $service = app(CobrancaService::class);
        $service->editarItens($cobranca->id, ['versao' => $service->editor($cobranca->id, self::T)['versao'], 'linhas' => [],
            'novos' => [['catalogo_item_id' => $vacina->id, 'quantidade' => 2]]], self::T);

        $this->assertSame([33000, 8, 3], [$cobranca->fresh()->total_centavos, $vacina->fresh()->estoque, $cobranca->itens()->count()]);
    }

    public function test_emergencia_sem_agendamento_tambem_pode_dispensar_o_atendimento(): void
    {
        [$vet, $agendamento, $vacina] = $this->cenario();
        $service = app(ProntuarioService::class);
        $p = $service->abrir(['pet_id' => $agendamento->pet_id, 'tipo' => 'emergencia', 'cobrar_servico' => false,
            'itens' => [['catalogo_item_id' => $vacina->id, 'quantidade' => 1, 'cobrar' => false]]], $vet->id, self::T);

        $assinado = $service->assinar($p->id, $vet->id, self::T);

        $this->assertFalse($assinado->fresh()->cobrar_servico);
        $this->assertSame(9, $vacina->fresh()->estoque);
    }

}
