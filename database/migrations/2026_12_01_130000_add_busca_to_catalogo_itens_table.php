<?php

use App\Models\CatalogoItem;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 01/12: nome normalizado (sem acento, minúsculo, pontuação vira espaço) para a busca da tela de venda e do agente. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogo_itens', function (Blueprint $table) {
            $table->string('busca')->nullable()->after('nome_comercial');
        });

        DB::table('catalogo_itens')->orderBy('id')->each(function ($linha) {
            DB::table('catalogo_itens')->where('id', $linha->id)->update(['busca' => CatalogoItem::normalizarBusca((string) $linha->nome_comercial)]);
        });
    }

    public function down(): void
    {
        Schema::table('catalogo_itens', function (Blueprint $table) {
            $table->dropColumn('busca');
        });
    }
};
