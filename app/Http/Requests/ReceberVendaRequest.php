<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Receber o pagamento de uma venda aberta ("a receber"): o banho e tosa realizado vira venda do petshop. */
class ReceberVendaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'id' => 'required|integer|min:1',
            'forma_pagamento' => 'required|in:dinheiro,pix,cartao',
            'tenant_id' => 'required|integer',
        ];
    }
}
