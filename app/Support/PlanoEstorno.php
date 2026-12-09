<?php

namespace App\Support;

use App\Exceptions\RegraDeNegocioException;

final class PlanoEstorno
{
    public static function versao(array $plano): string
    {
        // Outra linha pode ser estornada sem mudar o que foi autorizado nesta seleção.
        $linhas = array_values(array_map(fn (array $l) => [
            $l['item_id'], $l['quantidade'], $l['valor_centavos'], $l['devolve_estoque'],
        ], array_filter($plano['linhas'], fn (array $l) => $l['quantidade'] >= 1)));
        usort($linhas, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return hash('sha256', json_encode([$plano['total_centavos'], $plano['estornado_antes_centavos'], $plano['valor_centavos'], $linhas], JSON_THROW_ON_ERROR));
    }

    public static function conferir(array $atual, ?array $revisado): void
    {
        if ($revisado === null || ! hash_equals(self::versao($atual), self::versao($revisado))) {
            throw new RegraDeNegocioException('O plano financeiro do estorno mudou ou ainda não foi revisado. Faça uma nova revisão antes de confirmar.');
        }
    }
}
