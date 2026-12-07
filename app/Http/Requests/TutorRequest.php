<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Clínica vet: tutor (o "cliente" do domínio novo). As mesmas regras desenham o formulário do card e validam a tool. */
class TutorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'nome' => 'required|string|max:255',
            'documento' => 'nullable|string|max:32',
            'email' => 'nullable|email|max:255',
            'telefone' => 'nullable|string|max:20',
            'endereco' => 'nullable|string|max:255',
            // 29/11: física ou jurídica; informado, o documento é validado pelos dígitos (CPF ou CNPJ) no TutorService.
            'tipo_pessoa' => 'nullable|in:fisica,juridica',
            'tenant_id' => 'required|integer',
        ];
    }
}
