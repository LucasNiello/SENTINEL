<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 01/12/2026: arquivar item do catálogo (esconde das listas e da venda, sem prazo, pode reativar), o mesmo molde do pet
     * (inativado_em). Não usa arquivado_em, que ficou sem uso depois que o "arquivado" saiu do meio da lixeira.
     */
    public function up(): void
    {
        Schema::table('catalogo_itens', function (Blueprint $table) {
            $table->timestamp('inativado_em')->nullable()->after('permite_desconto');
        });
    }

    public function down(): void
    {
        Schema::table('catalogo_itens', function (Blueprint $table) {
            $table->dropColumn('inativado_em');
        });
    }
};
