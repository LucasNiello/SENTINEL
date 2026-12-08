<?php

namespace App\Services\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * B1: filtro "contém" por nome em que %, _ e \ digitados são literais, não curingas
 * (um "%" não pode devolver tudo do tenant). O caractere de escape é "!" porque a
 * sintaxe é a mesma no SQLite (testes), no MySQL (dev) e no ilike do Postgres; com
 * ele, a barra invertida deixa de ser escape e também vira literal.
 */
trait FiltroPorNome
{
    /** $coluna é sempre um nome fixo do código (ex.: 'descricao' no lançamento), nunca o que veio da IA ou do usuário. */
    protected function nomeContem(Builder $query, string $nome, string $coluna = 'nome'): Builder
    {
        $termo = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $nome);

        return $query->whereRaw("{$coluna} like ? escape '!'", ["%{$termo}%"]);
    }

    /**
     * 08/12: campo "Buscar" das listas na tela: número (com ou sem #) é o nº do registro; texto é um dos nomes. Tudo num grupo,
     * para o "ou" não escapar do filtro de tenant. As colunas são nomes fixos do código.
     *
     * @param  string[]  $nomes
     */
    protected function buscarNaTela(Builder $query, string $busca, string $colunaId, array $nomes): Builder
    {
        $busca = trim($busca);
        if (preg_match('/^#?(\d{1,18})$/', $busca, $m) === 1) {
            return $query->where($colunaId, (int) $m[1]);
        }

        return $query->where(function (Builder $grupo) use ($busca, $nomes) {
            foreach ($nomes as $coluna) {
                $grupo->orWhere(fn (Builder $q) => $this->nomeContem($q, $busca, $coluna));
            }
        });
    }
}
