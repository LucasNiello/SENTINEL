<?php

namespace App\Services;

use App\Models\Agendamento;
use App\Models\CatalogoItem;
use App\Models\Cobranca;
use App\Models\Prontuario;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * 08/12: números do painel do dono e da Administração. SÓ LEITURA, sempre do tenant recebido. Dinheiro vem todo do
 * ResultadosClinica (a mesma conta da tela Resultados): aqui não há segunda fórmula.
 */
class PainelGerencial
{
    public function __construct(private ResultadosClinica $resultados, private CobrancaService $cobrancas) {}

    /** @return array<string, mixed> o dinheiro do mês pedido ("AAAA-MM"; inválido ou futuro demais = mês atual) */
    public function financeiro(int $tenantId, ?string $mes): array
    {
        $hoje = CarbonImmutable::now((string) config('app.timezone'));
        $base = $mes !== null && preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $mes) === 1
            ? CarbonImmutable::createFromFormat('!Y-m-d', $mes.'-01', (string) config('app.timezone'))
            : $hoje;
        [$inicio, $fim] = $this->resultados->intervalo('mes', $base);
        $atual = $this->resultados->resumo($tenantId, $inicio, $fim);

        // No mês em curso a comparação é com os mesmos dias do mês anterior (mês cheio contra meio mês enganaria).
        $anteriorInicio = $inicio->subMonthNoOverflow()->startOfMonth();
        $anteriorFim = $hoje->between($inicio, $fim) ? $anteriorInicio->addDays($hoje->day - 1)->endOfDay() : $anteriorInicio->endOfMonth();
        $anterior = $this->resultados->resumo($tenantId, $anteriorInicio, $anteriorFim);

        $semanas = [];
        for ($de = $inicio; $de->lte($fim) && $de->lte($hoje); $de = $ate->addDay()->startOfDay()) {
            $ate = $de->endOfWeek(CarbonImmutable::SUNDAY)->min($fim);
            $r = $this->resultados->resumo($tenantId, $de, $ate);
            $semanas[] = ['rotulo' => $de->format('d/m').'–'.$ate->format('d/m'),
                'clinica' => $r['setores']['clinica']['liquido'], 'petshop' => $r['setores']['petshop']['liquido']];
        }

        $atendimentos = Agendamento::query()->where('tenant_id', $tenantId)->where('status', 'realizado')->whereBetween('inicio', [$inicio, $fim])
            ->groupBy('setor')->selectRaw('setor, count(*) as quantos')->pluck('quantos', 'setor');
        $setores = $atual['setores'];
        foreach ($setores as $chave => &$s) {
            $s['atendimentos'] = (int) ($atendimentos[$chave] ?? 0);
        }
        unset($s);

        $maisAntiga = Cobranca::query()->where('tenant_id', $tenantId)->where('status', 'fechada')->min('fechada_em');

        return [
            'mes' => $inicio->format('Y-m'),
            'rotulo_mes' => $inicio->locale('pt_BR')->translatedFormat('F \d\e Y'),
            'mes_anterior' => $inicio->subMonthNoOverflow()->format('Y-m'),
            'mes_seguinte' => $inicio->addMonthNoOverflow()->format('Y-m'),
            'liquido' => $atual['liquido'],
            'liquido_anterior' => $anterior['liquido'],
            'despesas' => $atual['despesas'],
            'lucro' => $atual['lucro'],
            'a_receber' => $atual['a_receber'],
            'a_receber_dias' => $maisAntiga === null ? null : (int) CarbonImmutable::parse($maisAntiga)->startOfDay()->diffInDays($hoje->startOfDay()),
            'setores' => $setores,
            'semanas' => $semanas,
            'top_itens' => array_values($atual['top_itens']),
        ];
    }

    /** @return array{pendencias: array<string, int>, hoje: array<string, int>} o dia a dia (só o painel do dono) */
    public function operacao(int $tenantId): array
    {
        $hoje = CarbonImmutable::now((string) config('app.timezone'));
        $doDia = Agendamento::query()->where('tenant_id', $tenantId)->whereBetween('inicio', [$hoje->startOfDay(), $hoje->endOfDay()])
            ->groupBy('status')->selectRaw('status, count(*) as quantos')->pluck('quantos', 'status');

        return [
            'pendencias' => [
                'a_receber' => Cobranca::query()->where('tenant_id', $tenantId)->where('status', 'fechada')->count(),
                'sem_cobranca' => $this->cobrancas->semCobranca($tenantId, ['clinica', 'petshop'])['total'],
                'estoque_baixo' => CatalogoItem::query()->where('tenant_id', $tenantId)->where('controla_estoque', true)->whereNull('inativado_em')
                    ->whereColumn('estoque', '<=', 'estoque_minimo')->count(),
                'sem_assinatura' => Prontuario::query()->where('tenant_id', $tenantId)->whereNull('assinado_em')->count(),
                'faltas_semana' => Agendamento::query()->where('tenant_id', $tenantId)->where('status', 'faltou')
                    ->whereBetween('inicio', [$hoje->startOfWeek(CarbonImmutable::MONDAY), $hoje->endOfWeek(CarbonImmutable::SUNDAY)])->count(),
            ],
            'hoje' => [
                'marcados' => (int) $doDia->except(Agendamento::STATUS_LIVRES)->sum(),
                'realizados' => (int) ($doDia['realizado'] ?? 0),
                'faltas' => (int) ($doDia['faltou'] ?? 0),
                'recebido' => $this->resultados->resumo($tenantId, $hoje->startOfDay(), $hoje->endOfDay())['liquido'],
            ],
        ];
    }

    /** @return array<string, mixed> a equipe (só o painel da Administração): contagens e nomes dos supervisores, nada de senha ou PIN */
    public function equipe(int $tenantId): array
    {
        $contas = User::query()->where('tenant_id', $tenantId)->whereNull('arquivado_em')->get(['id', 'name', 'papel', 'ativo', 'supervisor_setor', 'pin_autorizacao', 'trocar_senha']);
        $ativas = $contas->where('ativo', true);
        $setor = ['veterinario' => 'clinica', 'recepcao' => 'clinica', 'atendente' => 'petshop', 'vendedor' => 'petshop'];

        return [
            'ativos' => $ativas->count(),
            'desligados' => $contas->count() - $ativas->count(),
            'sem_pin' => $ativas->filter(fn (User $u) => $u->supervisor_setor !== null && $u->getAttribute('pin_autorizacao') === null)->count(),
            'senha_provisoria' => $ativas->filter(fn (User $u) => (bool) $u->trocar_senha)->count(),
            'setores' => collect(['clinica' => 'Clínica', 'petshop' => 'Petshop'])->map(fn (string $rotulo, string $chave) => [
                'rotulo' => $rotulo,
                'pessoas' => $ativas->filter(fn (User $u) => ($setor[$u->papel] ?? null) === $chave)->count(),
                'supervisores' => $ativas->where('supervisor_setor', $chave)->pluck('name')->implode(', '),
            ])->values()->all(),
        ];
    }
}
