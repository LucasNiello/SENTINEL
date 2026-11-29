<?php

namespace App\Services\Concerns;

use App\Exceptions\RegraDeNegocioException;
use App\Models\User;

/**
 * 29/11: quem autoriza mudança de preço ou desconto (cobrança e venda) é o dono ou o supervisor DO setor, ativo, de papel
 * válido e nunca o Administrador. O PIN identifica a pessoa; aqui se confere se ela vale para ESTE setor.
 */
trait ConfereAutorizadorDoSetor
{
    private function conferirAutorizadorDoSetor(string $setor, ?int $autorizadorId, int $tenantId): void
    {
        $pessoa = $autorizadorId === null ? null : User::query()->where('tenant_id', $tenantId)->find($autorizadorId);
        $ok = $pessoa !== null && $pessoa->ativo !== false
            && in_array($pessoa->papel, (array) config('sentinel.papeis', []), true) && $pessoa->papel !== 'admin'
            && ($pessoa->papel === 'dono' || $pessoa->supervisor_setor === $setor);
        if (! $ok) {
            throw new RegraDeNegocioException('Só o dono ou um supervisor do setor '.($setor === 'clinica' ? 'clínica' : $setor).' autoriza esta alteração.');
        }
    }
}
