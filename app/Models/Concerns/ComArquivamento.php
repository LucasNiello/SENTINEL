<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Ciclo de vida de exclusão segura (RF08-RF12): ativo -> lixeira
 * (soft delete) -> arquivado (prazo de retenção expirado). Espera que o
 * model também use Illuminate\Database\Eloquent\SoftDeletes.
 */
trait ComArquivamento
{
    public function arquivar(): void
    {
        $this->forceFill(['arquivado_em' => now()])->save();
    }

    public function estaArquivado(): bool
    {
        return $this->arquivado_em !== null;
    }

    protected function scopeNaLixeira(Builder $query): Builder
    {
        // 01/12/2026: não existe mais "arquivado" no meio do caminho; tudo o que está excluído está na lixeira.
        return $query->onlyTrashed();
    }

    protected function scopeArquivados(Builder $query): Builder
    {
        return $query->onlyTrashed()->whereNotNull('arquivado_em');
    }

    /** Lixeira pelo agente (Bloco 4): 'ativo' (padrão do SoftDeletes), 'lixeira' ou 'arquivado'. */
    protected function scopeNaSituacao(Builder $query, string $situacao): Builder
    {
        return match ($situacao) {
            'lixeira' => $this->scopeNaLixeira($query),
            'arquivado' => $this->scopeArquivados($query),
            default => $query,
        };
    }
}
