<?php

namespace App\Services;

use App\Exceptions\RegraDeNegocioException;
use App\Models\CatalogoItem;
use App\Services\Concerns\ConfereTenant;
use App\Services\Concerns\ExclusaoSegura;
use App\Services\Concerns\FiltroPorNome;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Clínica vet: catálogo (serviços e produtos dos dois setores) e estoque. Preço em centavos (int).
 * O estoque só muda por entradaDeEstoque/baixarEstoque/devolverEstoque, nunca pelo atualizar().
 * Decisão de 10/11: o estoque PODE ficar negativo (o saldo do sistema pode estar errado em relação à prateleira e
 * isso não trava venda nem atendimento). O estoque inicial do cadastro continua de zero ao teto.
 */
class CatalogoService
{
    use ConfereTenant, ExclusaoSegura, FiltroPorNome;

    /** Lixeira: onde o item já foi usado ele não sai (as cobranças e vendas antigas guardam a cópia, mas a chave estrangeira impede a exclusão de vez). */
    private const DEPENDENTES = ['agendamentos', 'prontuarioItens', 'cobrancaItens', 'vendaItens'];

    private const PAIS = [];

    /** Teto técnico (centavos): preço x quantidade nunca sai do inteiro nem da coluna. */
    private const PRECO_MAXIMO_CENTAVOS = 100_000_000;

    private const CAMPOS =['tipo', 'setor', 'categoria', 'nome_comercial', 'preco_centavos', 'cobranca_por', 'controla_estoque', 'estoque', 'estoque_minimo', 'permite_desconto'];

    public function criar(array $dados, int $tenantId): CatalogoItem
    {
        // Item A (12/11): cobranca_por e controla_estoque são obrigatórios também aqui, sem valor
        // padrão (o conferir() recusa a falta). Só o estoque inicial tem padrão (0, falha segura).
        $dados = ['estoque' => 0, ...Arr::only($dados, self::CAMPOS)];
        $dados = $this->normalizarEstoqueMinimo($this->normalizarPermiteDesconto($dados));
        $this->conferir($dados, criacao: true);

        return CatalogoItem::create([...$dados, 'tenant_id' => $tenantId]);
    }

    /** 29/11: "sim"/"nao" (card e IA) viram boolean; ausente ou vazio não muda nada (padrão sim na criação, pela coluna). */
    private function normalizarPermiteDesconto(array $dados): array
    {
        if (! array_key_exists('permite_desconto', $dados) || $dados['permite_desconto'] === null || $dados['permite_desconto'] === '') {
            unset($dados['permite_desconto']);

            return $dados;
        }
        $dados['permite_desconto'] = $dados['permite_desconto'] === 'sim' || $dados['permite_desconto'] === true;

        return $dados;
    }

    /** 08/12: vazio não muda nada (padrão 10 pela coluna); informado, é inteiro de zero ao teto. */
    private function normalizarEstoqueMinimo(array $dados): array
    {
        $valor = $dados['estoque_minimo'] ?? null;
        if ($valor === null || $valor === '') {
            unset($dados['estoque_minimo']);

            return $dados;
        }
        if (filter_var($valor, FILTER_VALIDATE_INT) === false || (int) $valor < 0 || (int) $valor > self::QUANTIDADE_MAXIMA) {
            throw new RegraDeNegocioException('O estoque mínimo deve ser um número inteiro, de zero a '.self::QUANTIDADE_MAXIMA.'.');
        }
        $dados['estoque_minimo'] = (int) $valor;

        return $dados;
    }

    /** Preço novo vale só daqui para frente: cobranças e vendas guardam a cópia do preço da época. */
    public function atualizar(int $id, array $dados, int $tenantId): CatalogoItem
    {
        $item = CatalogoItem::where('tenant_id', $tenantId)->findOrFail($id);
        $dados = $this->normalizarEstoqueMinimo($this->normalizarPermiteDesconto(Arr::except(Arr::only($dados, self::CAMPOS), ['estoque'])));
        // O estoque de agora não é conferido aqui: ele pode estar negativo e isso não impede corrigir preço ou nome.
        $this->conferir([...$item->only(self::CAMPOS), ...$dados], criacao: false);

        $item->update($dados);

        return $item;
    }

    public function buscarPorFiltro(?string $setor, ?string $categoria, ?string $nome, int $tenantId, ?int $id = null, string $situacao = 'ativo'): Collection
    {
        return CatalogoItem::query()
            ->where('tenant_id', $tenantId)
            // 01/12: item arquivado sai da lista padrão (e da venda); "arquivado" mostra só os arquivados.
            ->when($id === null, fn ($query) => $situacao === 'arquivado' ? $query->whereNotNull('inativado_em') : $query->whereNull('inativado_em'))
            ->when($id, fn ($query) => $query->whereKey($id))
            ->when($setor, fn ($query) => $query->where('setor', $setor))
            ->when($categoria, fn ($query) => $query->where('categoria', $categoria))
            // 01/12: a busca "nome" também acha pelo código (tela de venda).
            // Palavras soltas, sem acento/maiúscula/hífen ("anti inflamatorio" acha "Anti-inflamatório"); ou o código.
            ->when($nome, fn ($query) => $query->where(function ($w) use ($nome) {
                $w->where(function ($p) use ($nome) {
                    foreach (explode(' ', CatalogoItem::normalizarBusca($nome)) as $palavra) {
                        if ($palavra !== '') {
                            $p->whereRaw("busca like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $palavra).'%']);
                        }
                    }
                });
                $termo = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($nome));
                $w->orWhereRaw("codigo like ? escape '!'", ["{$termo}%"]);
            }))
            ->orderBy('nome_comercial')
            ->get();
    }

    /** Acha o item por id ou por parte do nome comercial, só no tenant; por padrão fora da lixeira. Até 6. */
    public function localizar(?int $id, ?string $busca, int $tenantId, string $situacao = 'ativo'): Collection
    {
        return CatalogoItem::query()
            ->naSituacao($situacao)
            ->where('tenant_id', $tenantId)
            ->when($id, fn ($query) => $query->whereKey($id), fn ($query) => $this->nomeContem($query, (string) $busca, 'nome_comercial'))
            ->limit(6)
            ->get();
    }

    /** @return array{bloqueado: bool, motivo?: string} */
    public function excluir(int $id, int $tenantId): array
    {
        return $this->excluirComBloqueio(CatalogoItem::where('tenant_id', $tenantId)->findOrFail($id), self::DEPENDENTES);
    }

    /** @return array{restaurado: bool, motivo?: string} */
    public function restaurarDaLixeira(int $id, int $tenantId, bool $reautenticadoComoAdmin): array
    {
        return $this->restaurar(CatalogoItem::onlyTrashed()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id), $reautenticadoComoAdmin);
    }

    /** @return array{excluido: bool, motivo?: string} */
    public function excluirDefinitivo(int $id, int $tenantId, ?int $autorizadoPor): array
    {
        return $this->excluirDeVez(CatalogoItem::onlyTrashed()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id), $autorizadoPor);
    }

    /**
     * Frases para o card antes do segurar (o card mostra em aviso, sem bloquear): os itens destes ids que controlam
     * estoque e estão com saldo negativo AGORA. A prévia chama isto dentro da transação que vai desfazer, então o
     * saldo lido é o que a operação deixaria.
     *
     * @param  int[]  $ids
     * @return string[]
     */
    public function avisosDeSaldoNegativo(array $ids, int $tenantId): array
    {
        return CatalogoItem::withTrashed()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $ids)
            ->where('controla_estoque', true)
            ->where('estoque', '<', 0)
            ->orderBy('nome_comercial')
            ->get(['nome_comercial', 'estoque'])
            ->map(fn (CatalogoItem $i) => "Estoque de {$i->nome_comercial} ficará em {$i->estoque}. Confira a prateleira; a operação não é bloqueada.")
            ->all();
    }

    /** Reposição (compra de mercadoria). */
    public function entradaDeEstoque(int $id, int $quantidade, int $tenantId): CatalogoItem
    {
        return DB::transaction(function () use ($id, $quantidade, $tenantId) {
            $quantidade = $this->quantidadeValida($quantidade);
            $item = CatalogoItem::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id);

            if (! $item->controla_estoque) {
                throw new RegraDeNegocioException("O produto {$item->nome_comercial} não controla estoque.");
            }
            if ($item->tipo !== 'produto') {
                throw new RegraDeNegocioException('A entrada exige um produto com controle de estoque.');
            }

            $antes = $item->estoque;
            // A trava protege a leitura para auditoria; o incremento continua atômico e limitado ao teto.
            $entrou = CatalogoItem::where('tenant_id', $tenantId)->whereKey($item->id)
                ->where('estoque', '<=', self::QUANTIDADE_MAXIMA - $quantidade)->increment('estoque', $quantidade);

            if ($entrou === 0) {
                throw new RegraDeNegocioException("A entrada levaria o estoque de {$item->nome_comercial} acima de ".self::QUANTIDADE_MAXIMA.'.');
            }

            app(DetalhesAuditoria::class)->anotar('valores_anteriores', ['estoque' => $antes]);

            return $item->refresh();
        });
    }

    /**
     * Recontagem manual (01/12): o saldo passa a ser o contado na prateleira, para mais ou para menos. Só o supervisor do
     * setor ou o dono autoriza (o PIN é conferido no Confirmar); o motivo é obrigatório e o saldo de antes vai para a auditoria.
     */
    public function ajustarEstoque(int $id, int $novoSaldo, string $motivo, int $tenantId): CatalogoItem
    {
        return DB::transaction(function () use ($id, $novoSaldo, $motivo, $tenantId) {
            $item = CatalogoItem::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id);

            if (! $item->controla_estoque || $item->tipo !== 'produto') {
                throw new RegraDeNegocioException("O item {$item->nome_comercial} não controla estoque.");
            }
            if ($novoSaldo < 0 || $novoSaldo > self::QUANTIDADE_MAXIMA) {
                throw new RegraDeNegocioException('O saldo contado deve ficar entre 0 e '.self::QUANTIDADE_MAXIMA.'.');
            }
            if (trim($motivo) === '') {
                throw new RegraDeNegocioException('Informe o motivo da recontagem.');
            }
            if ((int) $item->estoque === $novoSaldo) {
                throw new RegraDeNegocioException("O saldo de {$item->nome_comercial} já é {$novoSaldo}: nada a ajustar.");
            }

            app(DetalhesAuditoria::class)->anotar('valores_anteriores', ['estoque' => $item->estoque]);
            $item->forceFill(['estoque' => $novoSaldo])->save();

            return $item;
        });
    }

    /** Arquiva o item (esconde das listas e da venda; o histórico fica). Sem prazo; reativar traz de volta. */
    public function arquivarCadastro(int $id, int $tenantId): CatalogoItem
    {
        return DB::transaction(function () use ($id, $tenantId) {
            $item = CatalogoItem::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id);
            if ($item->inativado_em !== null) {
                throw new RegraDeNegocioException("O item {$item->nome_comercial} já está arquivado.");
            }
            $item->forceFill(['inativado_em' => now()])->save();

            return $item;
        });
    }

    public function reativarCadastro(int $id, int $tenantId): CatalogoItem
    {
        return DB::transaction(function () use ($id, $tenantId) {
            $item = CatalogoItem::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id);
            if ($item->inativado_em === null) {
                throw new RegraDeNegocioException("O item {$item->nome_comercial} não está arquivado.");
            }
            $item->forceFill(['inativado_em' => null])->save();

            return $item;
        });
    }

    /** Acha o item por id ou nome, só no tenant, na situação pedida (arquivado ou não). Até 6. */
    public function localizarPorCadastro(?int $id, ?string $busca, int $tenantId, bool $arquivados): Collection
    {
        return CatalogoItem::query()
            ->where('tenant_id', $tenantId)
            ->when($arquivados, fn ($q) => $q->whereNotNull('inativado_em'), fn ($q) => $q->whereNull('inativado_em'))
            ->when($id, fn ($query) => $query->whereKey($id), fn ($query) => $this->nomeContem($query, (string) $busca, 'nome_comercial'))
            ->limit(6)
            ->get();
    }

    /**
     * Baixa atômica: um único UPDATE relativo (estoque = estoque - quantidade), então duas vendas ao mesmo tempo
     * nunca perdem uma baixa. Sem saldo, a baixa acontece do mesmo jeito e o estoque fica NEGATIVO (decisão de
     * 10/11: o saldo pode estar errado e não pode travar a venda nem o atendimento; o card avisa antes do segurar).
     * Item sem controle de estoque: nada muda. Roda dentro da transação de quem chama (venda ou cobrança).
     * Devolve se baixou; quem chama grava isso na linha (baixou_estoque), e o estorno segue esse registro.
     * Com withTrashed: item que foi para a lixeira depois de usado no prontuário ainda tem o seu saldo.
     */
    public function baixarEstoque(CatalogoItem $item, int $quantidade, int $tenantId): bool
    {
        if (! $item->controla_estoque) {
            return false;
        }

        $baixou = CatalogoItem::withTrashed()
            ->whereKey($item->id)
            ->where('tenant_id', $tenantId)
            ->decrement('estoque', $this->quantidadeValida($quantidade));

        // Nenhuma linha: o item não é deste tenant (nunca é "falta de saldo": saldo negativo é permitido).
        if ($baixou === 0) {
            throw new RegraDeNegocioException('Não encontrei o item do catálogo #'.$item->id.'.');
        }

        return true;
    }

    /**
     * Estorno de uma linha que BAIXOU estoque (baixou_estoque = true), venda ou cobrança cancelada. Não
     * consulta o controla_estoque de agora: ligar/desligar o controle depois não muda o que volta.
     * Dentro da transação de quem chama.
     */
    public function devolverEstoque(int $catalogoItemId, int $quantidade, int $tenantId): void
    {
        CatalogoItem::withTrashed()->whereKey($catalogoItemId)->where('tenant_id', $tenantId)->increment('estoque', $this->quantidadeValida($quantidade));
    }

    private function conferir(array $d, bool $criacao): void
    {
        $recusar = fn (string $frase) => throw new RegraDeNegocioException($frase);

        if (! is_string($d['nome_comercial'] ?? null) || trim($d['nome_comercial']) === '') {
            $recusar('Informe o nome comercial.');
        }
        if (! in_array($d['tipo'] ?? null, CatalogoItem::TIPOS, true)) {
            $recusar('O tipo deve ser "servico" ou "produto".');
        }
        if (! in_array($d['setor'] ?? null, CatalogoItem::SETORES, true)) {
            $recusar('O setor deve ser "clinica" ou "petshop".');
        }
        if (! in_array($d['categoria'] ?? null, CatalogoItem::CATEGORIAS[$d['setor']], true)) {
            $recusar('Categoria inválida para o setor '.$d['setor'].': use '.implode(', ', CatalogoItem::CATEGORIAS[$d['setor']]).'.');
        }
        // Dinheiro só em centavos inteiros: 12.5 (float) ou "12,50" são recusados.
        if (! is_int($d['preco_centavos'] ?? null) || $d['preco_centavos'] < 0) {
            $recusar('O preço deve ser um número inteiro de centavos (ex.: 4590 para R$ 45,90).');
        }
        if ($d['preco_centavos'] > self::PRECO_MAXIMO_CENTAVOS) {
            $recusar('O preço passa do limite de R$ 1.000.000,00 por item.');
        }
        if ($criacao) {
            if (! isset($d['cobranca_por'])) {
                $recusar('Informe a forma de cobrança: "unidade" ou "diaria".');
            }
            if (! is_bool($d['controla_estoque'] ?? null)) {
                $recusar('Informe se o item controla estoque (sim ou não).');
            }
        }
        if (! in_array($d['cobranca_por'], CatalogoItem::COBRANCA_POR, true)) {
            $recusar('A cobrança deve ser por "unidade" ou por "diaria".');
        }
        if ($d['cobranca_por'] === 'diaria' && $d['tipo'] !== 'servico') {
            $recusar('Só serviço (ex.: internação) é cobrado por diária.');
        }
        if ($d['tipo'] === 'servico' && $d['controla_estoque']) {
            $recusar('Serviço não tem estoque.');
        }
        // Só o estoque inicial do cadastro: depois ele muda por entrada, venda e cobrança, e pode ficar negativo.
        if ($criacao && (! is_int($d['estoque']) || $d['estoque'] < 0 || $d['estoque'] > self::QUANTIDADE_MAXIMA)) {
            $recusar('O estoque deve ser um número inteiro, de zero a '.self::QUANTIDADE_MAXIMA.'.');
        }
    }
}
