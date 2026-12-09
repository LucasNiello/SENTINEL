<?php

use App\Models\CatalogoItem;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Instalações já semeadas com os eventos do model desativados.
        DB::table('catalogo_itens')->whereIn('tenant_id', config('sentinel.tenants_clinica', []))
            ->where(fn ($q) => $q->whereNull('codigo')->orWhereNull('busca'))
            ->eachById(function ($item) {
                $registro = DB::table('catalogo_itens')->where('tenant_id', $item->tenant_id)->where('id', $item->id);
                if ($item->codigo === null) {
                    (clone $registro)->whereNull('codigo')->update(['codigo' => str_pad((string) $item->id, 4, '0', STR_PAD_LEFT)]);
                }
                if ($item->busca === null) {
                    (clone $registro)->whereNull('busca')->where('nome_comercial', $item->nome_comercial)
                        ->update(['busca' => CatalogoItem::normalizarBusca($item->nome_comercial)]);
                }
            });
    }

    public function down(): void
    {
        // Os códigos válidos continuam utilizáveis nas versões anteriores.
    }
};
