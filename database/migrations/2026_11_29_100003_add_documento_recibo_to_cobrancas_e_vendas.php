<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 29/11: documento (CPF ou CNPJ) do cliente no recibo, só se ele pedir. Completo só no recibo; mascarado em listas e auditoria. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['cobrancas', 'vendas'] as $tabela) {
            Schema::table($tabela, fn (Blueprint $table) => $table->string('documento_recibo', 32)->nullable());
        }
    }

    public function down(): void
    {
        foreach (['cobrancas', 'vendas'] as $tabela) {
            Schema::table($tabela, fn (Blueprint $table) => $table->dropColumn('documento_recibo'));
        }
    }
};
