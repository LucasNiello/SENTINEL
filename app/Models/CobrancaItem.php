<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Linha da cobrança: descrição e preço são CÓPIAS do catálogo no momento do lançamento. */
#[Fillable(['cobranca_id', 'catalogo_item_id', 'prontuario_item_id', 'descricao', 'preco_unitario_centavos', 'quantidade', 'subtotal_centavos', 'baixou_estoque', 'ajuste', 'aceita_desconto_geral', 'preco_original_centavos', 'preco_motivo', 'preco_autorizado_por', 'desconto_tipo', 'desconto_percentual_bp', 'desconto_centavos', 'desconto_motivo', 'desconto_autorizado_por', 'tenant_id'])]
class CobrancaItem extends Model
{
    protected $table = 'cobranca_itens';

    protected function casts(): array
    {
        return [
            'preco_unitario_centavos' => 'integer',
            'quantidade' => 'integer',
            'subtotal_centavos' => 'integer',
            'baixou_estoque' => 'boolean',
            'excluido_financeiramente' => 'boolean',
            'aceita_desconto_geral' => 'boolean',
        ];
    }

    /** O desconto geral só incide em linha sem ajuste (preço editado ou desconto individual) e de item que aceita desconto. */
    public function elegivelAoDescontoGeral(): bool
    {
        return ((string) $this->ajuste === '' || $this->ajuste === 'nenhum') && $this->aceita_desconto_geral !== false;
    }

    public function cobranca(): BelongsTo
    {
        return $this->belongsTo(Cobranca::class);
    }
}
