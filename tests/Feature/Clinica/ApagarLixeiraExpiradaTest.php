<?php

namespace Tests\Feature\Clinica;

use App\Models\CatalogoItem;
use App\Models\Pet;
use App\Models\Tutor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * RF11 (01/12/2026): o que passou de 90 dias na lixeira é APAGADO DE VEZ, sem o estado "arquivado".
 * Quem ainda tem vínculo é pulado (FK restrictOnDelete), e o que está dentro do prazo fica.
 */
class ApagarLixeiraExpiradaTest extends TestCase
{
    use RefreshDatabase;

    private const T = 3;

    private function tutor(string $nome = 'Ana'): Tutor
    {
        return Tutor::create(['nome' => $nome, 'tenant_id' => self::T]);
    }

    private function pet(Tutor $tutor, string $nome = 'Rex'): Pet
    {
        return Pet::create(['tutor_id' => $tutor->id, 'nome' => $nome, 'especie' => 'cao', 'tenant_id' => self::T]);
    }

    private function item(string $nome = 'Consulta'): CatalogoItem
    {
        return CatalogoItem::create(['tipo' => 'servico', 'setor' => 'clinica', 'categoria' => 'consulta', 'nome_comercial' => $nome, 'preco_centavos' => 5000, 'tenant_id' => self::T]);
    }

    /** Exclui para a lixeira e recua a data: $dias na lixeira. */
    private function naLixeira($registro, int $dias)
    {
        $registro->delete();
        $registro->newQuery()->onlyTrashed()->whereKey($registro->getKey())->update(['deleted_at' => now()->subDays($dias)]);

        return $registro;
    }

    public function test_apaga_de_vez_o_que_venceu_e_mantem_o_que_esta_no_prazo(): void
    {
        $vencido = $this->naLixeira($this->tutor('Vencido'), 91);
        $noPrazo = $this->naLixeira($this->tutor('No prazo'), 89);
        $ativo = $this->tutor('Ativo');
        $itemVencido = $this->naLixeira($this->item('Item vencido'), 120);

        $this->artisan('sentinel:apagar-lixeira-expirada')->assertSuccessful();

        $this->assertNull(Tutor::withTrashed()->find($vencido->id), 'venceu: foi apagado de vez');
        $this->assertNull(CatalogoItem::withTrashed()->find($itemVencido->id));
        $this->assertNotNull(Tutor::onlyTrashed()->find($noPrazo->id), 'dentro dos 90 dias: continua na lixeira');
        $this->assertNotNull(Tutor::find($ativo->id), 'ativo não é tocado');
    }

    public function test_pula_o_tutor_vencido_que_ainda_tem_pet_ativo_e_nao_apaga_o_pet(): void
    {
        $tutor = $this->tutor('Dono com pet');
        $pet = $this->pet($tutor);
        $this->naLixeira($tutor, 200);

        $this->artisan('sentinel:apagar-lixeira-expirada')->assertSuccessful();

        $this->assertNotNull(Tutor::onlyTrashed()->find($tutor->id), 'tem vínculo: pulado, segue na lixeira');
        $this->assertNotNull(Pet::find($pet->id), 'o pet não some junto, nunca em cascata');
    }

    public function test_apaga_o_pet_vencido_antes_do_tutor_vencido(): void
    {
        $tutor = $this->tutor('Dono');
        $pet = $this->pet($tutor);
        $this->naLixeira($pet, 100);
        $this->naLixeira($tutor, 100);

        $this->artisan('sentinel:apagar-lixeira-expirada')->assertSuccessful();

        $this->assertNull(Pet::withTrashed()->find($pet->id));
        $this->assertNull(Tutor::withTrashed()->find($tutor->id), 'sem o pet, o tutor também pode cair');
    }

    public function test_conversao_e_expiracao_preservam_outro_tenant(): void
    {
        config(['sentinel.tenants_clinica' => [self::T]]);
        $outro = Tutor::create(['nome' => 'Outro', 'tenant_id' => self::T + 1]);
        $this->naLixeira($outro, 200);
        $outro->forceFill(['arquivado_em' => now()->subDays(100)])->save();
        $antes = $outro->fresh()->getAttributes();

        (require base_path('database/migrations/2026_12_01_100000_converte_arquivados_da_lixeira_em_lixeira.php'))->up();
        $this->assertSame($antes, $outro->fresh()->getAttributes());
        $this->artisan('sentinel:apagar-lixeira-expirada')->assertSuccessful();
        $this->assertSame($antes, $outro->fresh()?->getAttributes());
    }

    public function test_o_nome_antigo_do_comando_continua_valendo(): void
    {
        $vencido = $this->naLixeira($this->item(), 95);

        $this->artisan('sentinel:arquivar-expirados')->assertSuccessful();

        $this->assertNull(CatalogoItem::withTrashed()->find($vencido->id));
    }

    public function test_item_que_estava_arquivado_no_modelo_antigo_volta_para_a_lixeira_e_pode_ser_restaurado(): void
    {
        $item = $this->item('Arquivado antigo');
        $item->delete();
        $item->newQuery()->onlyTrashed()->whereKey($item->id)->update(['deleted_at' => now()->subDays(200), 'arquivado_em' => now()->subDays(100)]);

        (require base_path('database/migrations/2026_12_01_100000_converte_arquivados_da_lixeira_em_lixeira.php'))->up();

        $volta = CatalogoItem::onlyTrashed()->find($item->id);
        $this->assertNull($volta->arquivado_em, 'sem marca de arquivado');
        $this->assertTrue($volta->deleted_at->greaterThan(now()->subMinute()), 'prazo de 90 dias recomeça');
        $this->artisan('sentinel:apagar-lixeira-expirada')->assertSuccessful();
        $this->assertNotNull(CatalogoItem::onlyTrashed()->find($item->id), 'não foi apagado no mesmo dia');
    }
}
