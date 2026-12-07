<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Clínica vet: recontagem manual do estoque (01/12). O saldo contado substitui o do sistema; o motivo é obrigatório. */
class AjustarEstoqueRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'id' => 'required|integer|min:1',
            'novo_saldo' => 'required|integer|min:0|max:100000',
            'motivo' => 'required|string|min:3|max:200',
            'tenant_id' => 'required|integer',
        ];
    }
}
