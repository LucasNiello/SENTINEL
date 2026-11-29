<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Linha da venda: descrição e preço são CÓPIAS do catálogo no momento da venda. */
#[Fillable(['venda_id', 'catalogo_item_id', 'descricao', 'preco_unitario_centavos', 'quantidade', 'subtotal_centavos', 'baixou_estoque', 'ajuste', 'aceita_desconto_geral', 'preco_original_centavos', 'preco_motivo', 'preco_autorizado_por', 'desconto_tipo', 'desconto_percentual_bp', 'desconto_centavos', 'desconto_motivo', 'desconto_autorizado_por', 'tenant_id'])]
class VendaItem extends Model
{
    protected $table = 'venda_itens';

    protected function casts(): array
    {
        return [
            'preco_unitario_centavos' => 'integer',
            'quantidade' => 'integer',
            'subtotal_centavos' => 'integer',
            'baixou_estoque' => 'boolean',
            'aceita_desconto_geral' => 'boolean',
        ];
    }

    /** O desconto geral só incide em linha sem ajuste e de item que aceita desconto (mesma regra da cobrança). */
    public function elegivelAoDescontoGeral(): bool
    {
        return ((string) $this->ajuste === '' || $this->ajuste === 'nenhum') && $this->aceita_desconto_geral !== false;
    }

    public function paiSetor(): string
    {
        return (string) $this->venda?->setor;
    }

    public function venda(): BelongsTo
    {
        return $this->belongsTo(Venda::class);
    }
}
