<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 07/12/2026: o veterinário decide o que se cobra (decisão do Lucas). Marcações sim/não, sem valor em dinheiro:
 * cobrar_servico é a do serviço do agendamento; prontuario_itens.cobrar, a de cada item. Padrão: cobrar.
 * Só acrescenta colunas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prontuarios', function (Blueprint $table) {
            $table->boolean('cobrar_servico')->default(true);
        });
        Schema::table('prontuario_itens', function (Blueprint $table) {
            $table->boolean('cobrar')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('prontuarios', fn (Blueprint $table) => $table->dropColumn('cobrar_servico'));
        Schema::table('prontuario_itens', fn (Blueprint $table) => $table->dropColumn('cobrar'));
    }
};
