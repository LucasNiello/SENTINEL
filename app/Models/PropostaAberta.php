<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Proposta (rascunho de card) à espera de Confirmar ou Cancelar: do tenant e do usuário que a abriu; não expira por tempo. */
#[Fillable(['proposta', 'tenant_id', 'user_id', 'tool', 'origem', 'conteudo', 'referencia'])]
class PropostaAberta extends Model
{
    protected $table = 'propostas_abertas';

    protected function casts(): array
    {
        return ['conteudo' => 'encrypted:array'];
    }
}
