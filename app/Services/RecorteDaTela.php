<?php

namespace App\Services;

use Closure;

/**
 * 08/12: busca e período das listas de Cobranças e Vendas, e a busca da Agenda, na TELA. Ficam fora dos parâmetros da tool, então a IA não os vê
 * nem os usa. Com um recorte aberto, a lista vem inteira (sem o teto de 100), para a tela paginar e somar o filtro todo.
 * Só estreita a consulta: RBAC, tenant e auditoria continuam os da tool. Uma instância por requisição (scoped).
 */
class RecorteDaTela
{
    /** @var array{busca?: string, de?: string, ate?: string}|null */
    private ?array $atual = null;

    public function com(?array $recorte, Closure $acao): mixed
    {
        $anterior = $this->atual;
        $this->atual = $recorte;

        try {
            return $acao();
        } finally {
            $this->atual = $anterior;
        }
    }

    public function ler(): ?array
    {
        return $this->atual;
    }
}
