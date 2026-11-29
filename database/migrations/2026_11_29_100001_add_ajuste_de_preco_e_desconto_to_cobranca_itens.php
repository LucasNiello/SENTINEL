<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 29/11: um ajuste por linha (nenhum | desconto | preco): preço editado com PIN ou desconto individual. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cobranca_itens', function (Blueprint $table) {
            $table->string('ajuste', 10)->default('nenhum');
            // Congelado ao lançar a linha (catalogo_itens.permite_desconto): mudar o catálogo depois não muda o rateio de uma cobrança paga.
            $table->boolean('aceita_desconto_geral')->default(true);
            $table->unsignedBigInteger('preco_original_centavos')->nullable();
            $table->string('preco_motivo', 200)->nullable();
            $table->foreignId('preco_autorizado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('desconto_tipo', 12)->nullable();
            $table->unsignedInteger('desconto_percentual_bp')->nullable();
            $table->unsignedBigInteger('desconto_centavos')->default(0);
            $table->string('desconto_motivo', 200)->nullable();
            $table->foreignId('desconto_autorizado_por')->nullable()->constrained('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cobranca_itens', function (Blueprint $table) {
            $table->dropConstrainedForeignId('preco_autorizado_por');
            $table->dropConstrainedForeignId('desconto_autorizado_por');
            $table->dropColumn(['ajuste', 'aceita_desconto_geral', 'preco_original_centavos', 'preco_motivo', 'desconto_tipo', 'desconto_percentual_bp', 'desconto_centavos', 'desconto_motivo']);
        });
    }
};
