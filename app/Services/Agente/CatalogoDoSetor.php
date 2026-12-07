<?php

namespace App\Services\Agente;

use App\Models\CatalogoItem;
use App\Services\CatalogoService;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;

/**
 * 01/12/2026: o catálogo e o estoque são dois (clínica e petshop) e cada funcionário só mexe no do seu setor. Esta camada
 * envolve o CatalogoService: o item de OUTRO setor é tratado como inexistente (como o de outro tenant), tanto para achar
 * quanto para alterar e excluir. O setor permitido vem do papel do usuário logado (CatalogoDaClinica::setoresDoCatalogo),
 * nunca do navegador nem da IA. O resto (restaurar, excluir de vez, motivos de bloqueio) passa direto para o service.
 */
class CatalogoDoSetor
{
    /** @param  Closure(): string[]  $setores */
    public function __construct(private CatalogoService $servico, private Closure $setores)
    {
    }

    public function localizar(?int $id, ?string $busca, int $tenantId, string $situacao = 'ativo'): Collection
    {
        return $this->servico->localizar($id, $busca, $tenantId, $situacao)
            ->filter(fn (CatalogoItem $i) => $this->vale($i->setor))->values();
    }

    public function atualizar(int $id, array $dados, int $tenantId): CatalogoItem
    {
        $this->conferir($id, $tenantId);

        return $this->servico->atualizar($id, $dados, $tenantId);
    }

    public function excluir(int $id, int $tenantId): array
    {
        $this->conferir($id, $tenantId);

        return $this->servico->excluir($id, $tenantId);
    }

    public function vale(?string $setor): bool
    {
        return $setor !== null && in_array($setor, ($this->setores)(), true);
    }

    /** O item é deste tenant E de um setor que o papel atual atende; senão, "não encontrei". */
    public function conferir(int $id, int $tenantId): CatalogoItem
    {
        $item = CatalogoItem::withTrashed()->where('tenant_id', $tenantId)->find($id);

        if ($item === null || ! $this->vale($item->setor)) {
            throw (new ModelNotFoundException)->setModel(CatalogoItem::class, [$id]);
        }

        return $item;
    }

    public function __call(string $metodo, array $argumentos): mixed
    {
        return $this->servico->{$metodo}(...$argumentos);
    }
}
