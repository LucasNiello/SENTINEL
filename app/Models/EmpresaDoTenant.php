<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A empresa (clínica ou petshop) de um tenant: o que o recibo mostra no cabeçalho. */
#[Fillable(['tenant_id', 'setor', 'nome_fantasia', 'razao_social', 'cnpj', 'endereco', 'telefone'])]
class EmpresaDoTenant extends Model
{
    protected $table = 'empresas_do_tenant';
}
