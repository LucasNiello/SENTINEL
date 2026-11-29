<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 29/11: tutor pessoa física ou jurídica (fazendas, haras): decide se o documento é CPF ou CNPJ. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tutores', fn (Blueprint $table) => $table->string('tipo_pessoa', 10)->default('fisica'));
    }

    public function down(): void
    {
        Schema::table('tutores', fn (Blueprint $table) => $table->dropColumn('tipo_pessoa'));
    }
};
