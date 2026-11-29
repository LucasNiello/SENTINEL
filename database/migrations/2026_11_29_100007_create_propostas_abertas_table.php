<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 29/11 (decisão do Lucas): a proposta (rascunho do card) deixa de viver só na sessão e não expira por tempo nem por PIN errado.
 * Fica aqui, presa ao tenant e ao usuário que a abriu, até ser confirmada, cancelada ou apagada. O conteúdo (valores, CPF/CNPJ,
 * documento do recibo) vai criptografado (cast encrypted:array).
 *
 * tenant_id sem foreign key: a tabela de tenants/empresas ainda não existe (mesma pendência das demais tabelas de domínio).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('propostas_abertas', function (Blueprint $table) {
            $table->id();
            $table->uuid('proposta')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('user_id');
            $table->string('tool', 64);
            $table->string('origem', 20)->default('agente'); // agente | formulario
            $table->longText('conteudo'); // o rascunho inteiro (argumentos, propostos, ids do lote...), criptografado
            $table->string('referencia', 64)->nullable(); // estado de preço/estoque/cobrança visto na proposta; o Confirmar compara
            $table->timestamps();
            $table->index(['tenant_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('propostas_abertas');
    }
};
