<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Clínica vet: venda avulsa. Itens: o id do item do catálogo e a quantidade inteira; o preço é sempre o do catálogo, copiado pelo servidor. Sem forma de pagamento, a venda fica em aberto. */
class RegistrarVendaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'itens' => 'required|array|min:1|max:20',
            'itens.*.catalogo_item_id' => 'required|integer|min:1',
            'itens.*.quantidade' => 'required|integer|min:1|max:100000',
            'forma_pagamento' => 'nullable|in:dinheiro,pix,cartao',
            // 29/11: preço editado e descontos da venda (só pelo card, nunca pela IA): por item do catálogo; PIN conforme a regra.
            'ajustes' => 'nullable|array|max:20',
            'ajustes.*' => 'array:catalogo_item_id,preco,preco_motivo,desc_tipo,desc_valor,desc_motivo',
            'ajustes.*.catalogo_item_id' => 'required|integer|min:1|distinct',
            'ajustes.*.preco' => 'nullable|string|max:15',
            'ajustes.*.preco_motivo' => 'nullable|string|max:200',
            'ajustes.*.desc_tipo' => 'nullable|in:reais,percentual',
            'ajustes.*.desc_valor' => 'nullable|string|max:15',
            'ajustes.*.desc_motivo' => 'nullable|string|max:200',
            'desconto_tipo' => 'nullable|in:reais,percentual',
            'desconto_valor' => 'nullable|string|max:15',
            'desconto_motivo' => 'nullable|string|max:200',
            // 01/12: CPF/CNPJ da nota, digitado na tela de venda. Com cliente cadastrado sem documento, também é salvo no cadastro dele.
            'documento' => 'nullable|string|max:20',
            'tutor_id' => 'nullable|integer|exists:tutores,id',
            'pet_id' => 'nullable|integer|exists:pets,id',
            'agendamento_id' => 'nullable|integer|exists:agendamentos,id',
            'tenant_id' => 'required|integer',
        ];
    }
}
