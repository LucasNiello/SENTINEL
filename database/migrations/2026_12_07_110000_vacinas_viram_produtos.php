<?php

use App\Models\CatalogoItem;
use App\Services\CatalogoService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 07/12/2026: vacina é produto aplicado no atendimento, não serviço de agenda (decisão do Lucas). Para cada serviço de
 * vacina ATIVO da clínica: cria o produto de farmácia (mesmo nome e preço, estoque 0 até a entrada) e ARQUIVA o
 * serviço. Nada é apagado: agendamentos e cobranças antigos continuam no serviço arquivado. Sem serviço ativo (banco
 * novo, testes, segunda execução) não faz nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        $servicos = CatalogoItem::query()
            ->whereIn('tenant_id', array_map('intval', (array) config('sentinel.tenants_clinica')))
            ->where('tipo', 'servico')->where('setor', 'clinica')->where('categoria', 'vacina')
            ->whereNull('inativado_em')->get();

        DB::transaction(function () use ($servicos) {
            foreach ($servicos as $servico) {
                app(CatalogoService::class)->criar([
                    'tipo' => 'produto', 'setor' => 'clinica', 'categoria' => 'farmacia', 'nome_comercial' => $servico->nome_comercial,
                    'preco_centavos' => (int) $servico->preco_centavos, 'cobranca_por' => 'unidade', 'controla_estoque' => true, 'estoque' => 0,
                    'permite_desconto' => (bool) $servico->permite_desconto,
                ], (int) $servico->tenant_id);
                $servico->forceFill(['inativado_em' => now()])->save();
            }
        });
    }

    public function down(): void
    {
        // Sem volta automática: o produto pode já ter sido usado. Desarquivar o serviço é pelo sistema.
    }
};
