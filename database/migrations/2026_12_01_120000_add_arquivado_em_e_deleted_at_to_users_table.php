<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 01/12/2026 (tela Supervisão): funcionário arquivado (conta desligada e escondida da lista, sem prazo) e funcionário
     * excluído (lixeira de 90 dias, depois apagado de vez se não tiver vínculo; as chaves de agenda, prontuário e venda são
     * restrictOnDelete, e quem aparece na auditoria também fica: audit_logs é nullOnDelete, então o EquipeService confere à parte).
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('arquivado_em')->nullable();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropColumn('arquivado_em');
        });
    }
};
