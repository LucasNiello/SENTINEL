<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 29/11: o desconto geral é guardado COMO FOI DIGITADO (% ou R$); o autorizador do PIN vai em desconto_autorizado_por. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cobrancas', function (Blueprint $table) {
            $table->string('desconto_tipo', 12)->nullable(); // percentual | reais
            $table->unsignedInteger('desconto_percentual_bp')->nullable(); // centésimos de % (10% = 1000)
        });
    }

    public function down(): void
    {
        Schema::table('cobrancas', fn (Blueprint $table) => $table->dropColumn(['desconto_tipo', 'desconto_percentual_bp']));
    }
};
