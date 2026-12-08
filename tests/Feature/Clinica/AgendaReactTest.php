<?php

namespace Tests\Feature\Clinica;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CenarioClinica;
use Tests\TestCase;

/** 26/11: Agenda em React. Mesmos dados do Blade, só os campos exibidos, com tenant e RBAC do servidor. */
class AgendaReactTest extends TestCase
{
    use CenarioClinica, RefreshDatabase;

    public function test_react_recebe_dias_e_linhas_so_com_campos_da_tela_e_o_blade_continua(): void
    {
        $vet = $this->logarComo('veterinario', self::T);
        $tutor = $this->tutor(self::T, 'Maria Souza');
        $pet = $this->pet($tutor, self::T, ['nome' => 'Bolt']);
        $this->agendamentoDireto($pet, $vet, $this->item(), ['inicio' => now()->setTime(10, 0), 'fim' => now()->setTime(10, 30), 'status' => 'agendado']);

        config(['sentinel.front' => 'blade']);
        $this->get('/agenda')->assertOk()->assertSee('Bolt');

        config(['sentinel.front' => 'react']);
        $this->get('/agenda')->assertOk()->assertInertia(fn ($p) => $p->component('Agenda', false)
            ->where('visao', 'dia')->where('total', 1)->where('podeMudarStatus', true)
            ->has('dias.0.linhas.0', fn ($l) => $l->where('pet', 'Bolt')->where('tutor', 'Maria Souza')->where('status', 'agendado')
                ->has('id')->has('hora')->has('servico')->has('profissional')->has('setor')->etc())
            ->missing('dias.0.linhas.0.tenant_id')->missing('dias.0.linhas.0.horario'));
    }

    public function test_outro_tenant_nao_aparece_na_agenda_react(): void
    {
        $vet = $this->logarComo('veterinario', self::T);
        $alheio = $this->pet($this->tutor(self::OUTRO_TENANT), self::OUTRO_TENANT, ['nome' => 'Fantasma']);
        $this->agendamentoDireto($alheio, $vet, $this->item([], self::OUTRO_TENANT), ['inicio' => now()->setTime(10, 0), 'fim' => now()->setTime(10, 30), 'status' => 'agendado']);

        config(['sentinel.front' => 'react']);
        $r = $this->get('/agenda?escopo=geral')->assertOk();
        $r->assertInertia(fn ($p) => $p->where('total', 0));
        $this->assertStringNotContainsString('Fantasma', $r->getContent());
    }

    public function test_quem_atende_abre_na_propria_agenda_e_a_url_nao_troca_o_profissional(): void
    {
        $colega = $this->logarComo('veterinario', self::T);
        $vet = $this->logarComo('veterinario', self::T);
        $this->marcar($vet, 'Meu', 9);
        $this->marcar($colega, 'DoColega', 10);

        config(['sentinel.front' => 'react']);
        $this->get('/agenda?profissional='.$colega->id)->assertOk()->assertInertia(fn ($p) => $p
            ->where('escopo', 'minha')->where('podeMinha', true)->where('total', 1)->where('dias.0.linhas.0.pet', 'Meu'));
        $this->get('/agenda?escopo=geral')->assertInertia(fn ($p) => $p->where('escopo', 'geral')->where('total', 2));
        $this->get('/agenda?escopo=geral&profissional='.$colega->id)->assertInertia(fn ($p) => $p
            ->where('profissional', $colega->id)->where('total', 1)->where('dias.0.linhas.0.pet', 'DoColega'));
    }

    public function test_recepcao_abre_na_geral_sem_aba_pessoal_e_filtra_por_profissional(): void
    {
        $vet = $this->logarComo('veterinario', self::T);
        $outroVet = $this->logarComo('veterinario', self::T);
        $deFora = $this->logarComo('veterinario', self::OUTRO_TENANT);
        $this->logarComo('recepcao', self::T);
        $this->marcar($vet, 'Um', 9);
        $this->marcar($outroVet, 'Dois', 10);

        config(['sentinel.front' => 'react']);
        $this->get('/agenda?escopo=minha')->assertOk()->assertInertia(fn ($p) => $p
            ->where('escopo', 'geral')->where('podeMinha', false)->where('total', 2)->has('profissionais', 2));
        $this->get('/agenda?profissional='.$vet->id)->assertInertia(fn ($p) => $p->where('total', 1)->where('dias.0.linhas.0.pet', 'Um'));
        // Profissional de outro tenant não está na lista: o filtro é ignorado.
        $this->get('/agenda?profissional='.$deFora->id)->assertInertia(fn ($p) => $p->where('profissional', null)->where('total', 2));
    }

    public function test_atendente_so_lista_profissionais_do_banho_e_tosa(): void
    {
        $vet = $this->logarComo('veterinario', self::T);
        $atendente = $this->logarComo('atendente', self::T);

        config(['sentinel.front' => 'react']);
        $this->get('/agenda')->assertOk()->assertInertia(fn ($p) => $p->where('escopo', 'minha')->where('setor', 'petshop'));
        $this->get('/agenda?escopo=geral&profissional='.$vet->id)->assertInertia(fn ($p) => $p
            ->where('profissional', null)->has('profissionais', 1)->where('profissionais.0.id', $atendente->id));
    }

    public function test_dono_abre_na_geral_e_so_tem_aba_pessoal_com_crmv(): void
    {
        $vet = $this->logarComo('veterinario', self::T);
        $dono = $this->logarComo('dono', self::T);
        $this->marcar($vet, 'DoVet', 9);
        $this->marcar($dono, 'DoDono', 10);
        config(['sentinel.front' => 'react']);

        $dono->forceFill(['crmv' => null])->save();
        $this->get('/agenda?escopo=minha')->assertOk()->assertInertia(fn ($p) => $p->where('podeMinha', false)->where('escopo', 'geral')->where('total', 2));

        $dono->forceFill(['crmv' => 'SP-12345'])->save();
        $this->get('/agenda')->assertInertia(fn ($p) => $p->where('podeMinha', true)->where('escopo', 'geral')->where('total', 2));
        $this->get('/agenda?escopo=minha')->assertInertia(fn ($p) => $p->where('escopo', 'minha')->where('total', 1)->where('dias.0.linhas.0.pet', 'DoDono'));
    }

    public function test_blade_ignora_escopo_e_profissional(): void
    {
        $colega = $this->logarComo('veterinario', self::T);
        $vet = $this->logarComo('veterinario', self::T);
        $this->marcar($vet, 'Pipoca', 9);
        $this->marcar($colega, 'Farofa', 10);
        config(['sentinel.front' => 'blade']);

        $this->get('/agenda?escopo=minha&profissional='.$colega->id)->assertOk()->assertSee('Pipoca')->assertSee('Farofa');
    }

    public function test_busca_por_id_acha_em_qualquer_data_e_ignora_os_outros_filtros(): void
    {
        $colega = $this->logarComo('veterinario', self::T);
        $vet = $this->logarComo('veterinario', self::T);
        $pet = $this->pet($this->tutor(self::T), self::T, ['nome' => 'Antigo']);
        $ag = $this->agendamentoDireto($pet, $colega, $this->item(), ['inicio' => now()->subDays(40)->setTime(9, 0), 'fim' => now()->subDays(40)->setTime(9, 30), 'status' => 'cancelado']);
        $this->marcar($vet, 'Hoje', 10);
        config(['sentinel.front' => 'react']);

        // Veterinário abre em "minha"; a busca olha toda a agenda, em qualquer data.
        foreach ([(string) $ag->id, '%23'.$ag->id] as $busca) {
            $this->get("/agenda?busca={$busca}&setor=petshop&profissional={$vet->id}")->assertOk()->assertInertia(fn ($p) => $p
                ->where('escopo', 'geral')->where('total', 1)->where('dias.0.rotulo', $ag->inicio->format('d/m/Y'))->where('dias.0.linhas.0.id', $ag->id));
        }
    }

    public function test_busca_por_pet_ou_tutor_traz_os_dias_do_mais_recente_e_respeita_o_profissional(): void
    {
        $colega = $this->logarComo('veterinario', self::T);
        $vet = $this->logarComo('veterinario', self::T);
        $pet = $this->pet($this->tutor(self::T, 'Larissa Campos'), self::T, ['nome' => 'Luna']);
        foreach ([[-30, 9, $vet], [5, 15, $vet], [5, 8, $colega]] as [$dias, $hora, $quem]) {
            $this->agendamentoDireto($pet, $quem, $this->item(), ['inicio' => now()->addDays($dias)->setTime($hora, 0), 'fim' => now()->addDays($dias)->setTime($hora, 30), 'status' => 'agendado']);
        }
        $this->marcar($vet, 'Outro', 10);
        config(['sentinel.front' => 'react']);

        foreach (['lun', 'larissa'] as $busca) {
            $this->get('/agenda?busca='.$busca)->assertInertia(fn ($p) => $p->where('total', 3)->has('dias', 2)
                ->where('dias.0.rotulo', now()->addDays(5)->format('d/m/Y'))->where('dias.0.linhas.0.hora', '08:00–08:30')->where('dias.1.rotulo', now()->subDays(30)->format('d/m/Y')));
        }
        $this->get('/agenda?busca=luna&profissional='.$colega->id)->assertInertia(fn ($p) => $p->where('total', 1));
    }

    public function test_busca_nao_atravessa_tenant_nem_setor_do_papel_e_o_blade_ignora(): void
    {
        $vet = $this->logarComo('veterinario', self::T);
        $alheio = $this->pet($this->tutor(self::OUTRO_TENANT), self::OUTRO_TENANT, ['nome' => 'Fantasma']);
        $deFora = $this->agendamentoDireto($alheio, $vet, $this->item([], self::OUTRO_TENANT), ['inicio' => now()->setTime(9, 0), 'fim' => now()->setTime(9, 30), 'status' => 'agendado']);
        $pet = $this->pet($this->tutor(self::T), self::T, ['nome' => 'DaClinica']);
        $daClinica = $this->agendamentoDireto($pet, $vet, $this->item(), ['inicio' => now()->setTime(10, 0), 'fim' => now()->setTime(10, 30), 'status' => 'agendado']);
        config(['sentinel.front' => 'react']);

        foreach ([$deFora->id, 'Fantasma'] as $busca) {
            $this->get('/agenda?busca='.$busca)->assertInertia(fn ($p) => $p->where('total', 0));
        }
        $this->logarComo('atendente', self::T);
        foreach ([$daClinica->id, 'DaClinica'] as $busca) {
            $this->get('/agenda?busca='.$busca)->assertInertia(fn ($p) => $p->where('total', 0)->where('setor', 'petshop'));
        }
        config(['sentinel.front' => 'blade']);
        $this->logarComo('recepcao', self::T);
        $this->get('/agenda?busca=Inexistente')->assertOk()->assertSee('DaClinica');
    }

    private function marcar($profissional, string $nome, int $hora): void
    {
        $pet = $this->pet($this->tutor(self::T), self::T, ['nome' => $nome]);
        $this->agendamentoDireto($pet, $profissional, $this->item(), ['inicio' => now()->setTime($hora, 0), 'fim' => now()->setTime($hora, 30), 'status' => 'agendado']);
    }
}
