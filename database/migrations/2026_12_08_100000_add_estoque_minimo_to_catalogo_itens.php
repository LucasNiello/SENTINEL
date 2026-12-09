<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 08/12 (Lucas): estoque mínimo por produto (padrão 10), definido no cadastro e na alteração; alimenta o "estoque baixo". */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogo_itens', function (Blueprint $table) {
            $table->unsignedInteger('estoque_minimo')->default(10)->after('estoque');
        });
    }

    public function down(): void
    {
        Schema::table('catalogo_itens', function (Blueprint $table) {
            $table->dropColumn('estoque_minimo');
        });
    }
};
