<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 01/12/2026: o estado "arquivado" da lixeira deixou de existir (agora a lixeira apaga de vez em 90 dias).
 * Quem estava "arquivado" (excluído e vencido, sem volta) volta para a lixeira com 90 dias novos, para
 * ninguém perder dado por causa da mudança de regra. Só HarasVet (tutor, pet, item do catálogo).
 * A coluna arquivado_em fica no banco, sem uso: nenhuma coluna é apagada aqui.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['tutores', 'pets', 'catalogo_itens'] as $tabela) {
            DB::table($tabela)
                ->whereIn('tenant_id', config('sentinel.tenants_clinica', []))
                ->whereNotNull('deleted_at')
                ->whereNotNull('arquivado_em')
                ->update(['arquivado_em' => null, 'deleted_at' => now()]);
        }
    }

    public function down(): void
    {
        // Sem volta: não há como saber quais linhas estavam arquivadas.
    }
};
