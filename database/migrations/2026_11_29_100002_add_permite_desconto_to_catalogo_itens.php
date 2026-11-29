<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalogo_itens', function (Blueprint $table) {
            $table->boolean('permite_desconto')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('catalogo_itens', fn (Blueprint $table) => $table->dropColumn('permite_desconto'));
    }
};
