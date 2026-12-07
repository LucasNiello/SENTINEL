<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 29/11: um prédio, duas empresas (clínica e petshop) no mesmo tenant; o cabeçalho do recibo vem daqui, nunca do Sentinel. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('empresas_do_tenant', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->string('setor', 10); // clinica | petshop
            $table->string('nome_fantasia', 120);
            $table->string('razao_social', 160)->nullable();
            $table->string('cnpj', 18)->nullable();
            $table->string('endereco', 200)->nullable();
            $table->string('telefone', 30)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'setor']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('empresas_do_tenant');
    }
};
