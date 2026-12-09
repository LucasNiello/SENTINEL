<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 08/12 (Lucas): a despesa é de um setor (clinica | petshop), para o lucro por setor. Nulo = lançamento antigo, sem setor. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lancamentos', function (Blueprint $table) {
            $table->string('setor', 10)->nullable()->after('data');
        });
    }

    public function down(): void
    {
        Schema::table('lancamentos', function (Blueprint $table) {
            $table->dropColumn('setor');
        });
    }
};
