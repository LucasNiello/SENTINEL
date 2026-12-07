<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 01/12: código curto do item para a tela de venda (digitar ou ler no leitor). Gerado pelo sistema: o id com zeros à esquerda. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogo_itens', function (Blueprint $table) {
            $table->string('codigo', 30)->nullable()->after('id');
            $table->index(['tenant_id', 'codigo']);
        });

        DB::table('catalogo_itens')->whereNull('codigo')->orderBy('id')->each(function ($linha) {
            DB::table('catalogo_itens')->where('id', $linha->id)->update(['codigo' => str_pad((string) $linha->id, 4, '0', STR_PAD_LEFT)]);
        });
    }

    public function down(): void
    {
        Schema::table('catalogo_itens', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'codigo']);
            $table->dropColumn('codigo');
        });
    }
};
