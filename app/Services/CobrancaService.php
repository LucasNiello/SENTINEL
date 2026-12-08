<?php

namespace App\Services;

use App\Exceptions\RegraDeNegocioException;
use App\Http\Requests\EditarCobrancaRequest;
use App\Models\Agendamento;
use App\Models\CatalogoItem;
use App\Models\Cobranca;
use App\Models\CobrancaItem;
use App\Models\Prontuario;
use App\Services\Concerns\ConfereAutorizadorDoSetor;
use App\Services\Concerns\ConfereTenant;
use App\Services\Concerns\EstornoPorItens;
use App\Services\Concerns\FiltroPorNome;
use App\Support\Dinheiro;
use App\Support\RateioCobranca;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Clínica vet: cobrança de um agendamento (uma não cancelada por agendamento). Ciclo: aberta -> fechada
 * -> paga; aberta ou fechada -> cancelada; paga -> cancelada só por estorno autorizado. Regras:
 * - nasce com o serviço do agendamento como 1ª linha;
 * - cada linha COPIA descrição e preço do catálogo (mudar o catálogo não muda cobrança antiga);
 * - o total é a soma dos subtotais ativos menos o desconto geral, calculado aqui, em centavos (inteiro) — nunca informado
 *   por ninguém, nunca pela IA;
 * - itens do prontuário entram só depois da assinatura, uma única vez cada; item por diária cobra os
 *   dias de calendário entre a entrada e a alta (mínimo 1);
 * - produto com controle de estoque baixa o estoque ao entrar na cobrança (mesma transação; sem saldo, fica
 *   negativo e o card avisa, decisão de 10/11). Item removido devolve. Cobrança cancelada ou estornada devolve só os itens avulsos: o que
 *   veio do prontuário foi aplicado no animal (não volta, e não baixa de novo numa cobrança seguinte);
 * - cancelada não conta: o agendamento pode ganhar uma cobrança nova;
 * - cobrança PAGA se estorna por itens (T2, 14/11; EstornoPorItens): vários parciais até esgotar; o que esgota a deixa
 *   cancelada, com o estado final de antes (colunas estorno_*).
 * Nenhum texto clínico passa para a cobrança: só o nome comercial do item.
 */
class CobrancaService
{
    use ConfereAutorizadorDoSetor, ConfereTenant, EstornoPorItens, FiltroPorNome;

    public const AGUARDE_LIBERACAO = 'O atendimento ainda não acabou. Espere a liberação.';

    public function __construct(private CatalogoService $catalogo) {}

    public function abrir(int $agendamentoId, int $tenantId): Cobranca
    {
        return DB::transaction(function () use ($agendamentoId, $tenantId) {
            $agendamento = Agendamento::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($agendamentoId);

            // Só se cobra o que já aconteceu: agendado/confirmado ainda não; cancelado/faltou nunca.
            if ($agendamento->status !== 'realizado') {
                throw new RegraDeNegocioException("O agendamento está {$agendamento->status}: só o realizado é cobrado.");
            }
            // O agendamento está travado acima: duas aberturas simultâneas não passam juntas por aqui.
            if ($this->existeTravado(Cobranca::where('agendamento_id', $agendamento->id)->where('status', '!=', 'cancelada'))) {
                throw new RegraDeNegocioException('Este agendamento já tem uma cobrança.');
            }

            $cobranca = Cobranca::create([
                'agendamento_id' => $agendamento->id,
                'setor' => $agendamento->setor,
                'status' => 'aberta',
                'total_centavos' => 0,
                'tenant_id' => $tenantId,
            ]);

            $servico = CatalogoItem::withTrashed()->where('tenant_id', $tenantId)->findOrFail($agendamento->catalogo_item_id);
            $this->lancar($cobranca, $servico, 1);

            return $this->recalcular($cobranca);
        });
    }

    public function adicionarItem(int $cobrancaId, int $catalogoItemId, int $quantidade, int $tenantId): Cobranca
    {
        return DB::transaction(function () use ($cobrancaId, $catalogoItemId, $quantidade, $tenantId) {
            $cobranca = $this->aberta($cobrancaId, $tenantId);
            $item = $this->doTenant(CatalogoItem::class, $catalogoItemId, $tenantId, 'o item do catálogo');

            if ($item->setor !== $cobranca->setor) {
                throw new RegraDeNegocioException("{$item->nome_comercial} não é do setor desta cobrança.");
            }

            $this->lancar($cobranca, $item, $this->quantidadeValida($quantidade));

            return $this->recalcular($cobranca);
        });
    }

    /** Estado financeiro; inclui linhas excluídas para manter o histórico de consumo e detectar cards antigos. */
    public function estadoFinanceiro(Cobranca $cobranca, bool $travar = false): array
    {
        $itens = $cobranca->itens()->orderBy('id');

        return ['status' => $cobranca->status, 'total_centavos' => $cobranca->total_centavos,
            ...$this->descontoDoEstado($cobranca),
            'itens' => ($travar ? $itens->lockForUpdate() : $itens)->get()->map(fn ($l) => $l->only([
                'id', 'catalogo_item_id', 'prontuario_item_id', 'quantidade', 'preco_unitario_centavos',
                'subtotal_centavos', 'baixou_estoque', 'excluido_financeiramente', 'ajuste', 'aceita_desconto_geral', 'desconto_centavos', 'desconto_tipo', 'desconto_percentual_bp',
                'preco_original_centavos', 'preco_motivo', 'preco_autorizado_por', 'desconto_motivo', 'desconto_autorizado_por',
            ]))->all()];
    }

    /**
     * 29/11 (B): quem edita é quem registra no setor. Fora do setor do papel a cobrança "não existe" (mesma resposta
     * do outro tenant). null = chamada interna, sem filtro.
     *
     * @param  string[]|null  $setores
     */
    private function exigirSetor(Cobranca $cobranca, ?array $setores): void
    {
        if ($setores !== null && ! in_array((string) $cobranca->setor, $setores, true)) {
            throw (new \Illuminate\Database\Eloquent\ModelNotFoundException)->setModel(Cobranca::class, [$cobranca->id]);
        }
    }

    /** @param  string[]|null  $setores */
    public function editor(int $id, int $tenantId, ?array $setores = null): array
    {
        $cobranca = Cobranca::where('tenant_id', $tenantId)->findOrFail($id);
        $this->exigirSetor($cobranca, $setores);
        if (! in_array($cobranca->status, ['aberta', 'fechada'], true)) {
            throw new RegraDeNegocioException('Só cobranças abertas ou a receber podem ser editadas.');
        }

        return ['financeiro' => $this->totais($cobranca), 'desconto_motivo' => $cobranca->desconto_motivo,
            'desconto_geral_tipo' => $cobranca->desconto_tipo, 'desconto_geral_bp' => $cobranca->desconto_percentual_bp, 'versao' => hash('sha256', json_encode($this->estadoFinanceiro($cobranca))),
            'linhas' => $cobranca->itens()->where('excluido_financeiramente', false)->orderBy('id')->get()
                ->map(fn ($l) => ['item_id' => $l->id, 'descricao' => $l->descricao, 'quantidade' => $l->quantidade,
                    'preco_unitario_centavos' => (int) $l->preco_unitario_centavos, 'ajuste' => (string) $l->ajuste,
                    'preco_original_centavos' => $l->preco_original_centavos === null ? null : (int) $l->preco_original_centavos,
                    'aceita_desconto' => $l->aceita_desconto_geral !== false, 'desconto_tipo' => $l->ajuste === 'desconto' ? $l->desconto_tipo : null,
                    'desconto_percentual_bp' => $l->desconto_percentual_bp, 'desconto_linha_centavos' => (int) $l->desconto_centavos,
                    'bruto_centavos' => (int) $l->preco_unitario_centavos * (int) $l->quantidade,
                    'clinico' => $l->prontuario_item_id !== null, 'remover' => false, 'motivo' => ''])->all(),
            'catalogo' => CatalogoItem::where('tenant_id', $tenantId)->where('setor', $cobranca->setor)
                ->orderBy('nome_comercial')->get(['id', 'nome_comercial'])->toArray()];
    }

    /** @param  string[]|null  $setores */
    public function editarItens(int $id, array $dados, int $tenantId, ?array $setores = null, ?int $autorizadorId = null, bool $emPrevia = false): Cobranca
    {
        $dados = Validator::make(
            [...$dados, 'id' => $id, 'tenant_id' => $tenantId],
            (new EditarCobrancaRequest)->rules(),
        )->validate();

        return DB::transaction(function () use ($id, $dados, $tenantId, $setores, $autorizadorId, $emPrevia) {
            $cobranca = Cobranca::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id);
            $this->exigirSetor($cobranca, $setores);
            if (! in_array($cobranca->status, ['aberta', 'fechada'], true)) {
                throw new RegraDeNegocioException('Só cobranças abertas ou a receber podem ser editadas.');
            }
            $linhas = $cobranca->itens()->orderBy('catalogo_item_id')->orderBy('id')->lockForUpdate()->get();
            // Calcular a versão com as linhas da leitura travada (não com um snapshot antigo do InnoDB).
            $antes = ['status' => $cobranca->status, 'total_centavos' => $cobranca->total_centavos,
                ...$this->descontoDoEstado($cobranca),
                'itens' => $linhas->sortBy('id')->map(fn ($l) => $l->only(['id', 'catalogo_item_id', 'prontuario_item_id',
                    'quantidade', 'preco_unitario_centavos', 'subtotal_centavos', 'baixou_estoque', 'excluido_financeiramente', 'ajuste', 'aceita_desconto_geral', 'desconto_centavos', 'desconto_tipo', 'desconto_percentual_bp',
                    'preco_original_centavos', 'preco_motivo', 'preco_autorizado_por', 'desconto_motivo', 'desconto_autorizado_por']))->values()->all()];
            if (! hash_equals(hash('sha256', json_encode($antes)), (string) ($dados['versao'] ?? ''))) {
                throw new RegraDeNegocioException('A cobrança mudou. Abra novamente o editor antes de confirmar.');
            }
            $alteracoes = collect($dados['linhas'] ?? [])->keyBy('item_id');
            if ($alteracoes->count() !== count($dados['linhas'] ?? [])) {
                throw new RegraDeNegocioException('Há itens repetidos na edição.');
            }
            foreach ($alteracoes as $itemId => $alteracao) {
                $linha = $linhas->firstWhere('id', $itemId);
                if ($linha === null || $linha->excluido_financeiramente) {
                    throw new RegraDeNegocioException('Item não pertence à cobrança ativa.');
                }
            }
            // Mesma ordem do estoque na venda, inclusive quando a edição mistura remoções e inclusões.
            $catalogoIds = $linhas->pluck('catalogo_item_id')->merge(collect($dados['novos'])->pluck('catalogo_item_id'))->unique()->sort()->values();
            CatalogoItem::withTrashed()->where('tenant_id', $tenantId)->whereIn('id', $catalogoIds)->orderBy('id')->lockForUpdate()->get();
            foreach ($linhas as $linha) {
                $d = $alteracoes->get($linha->id);
                if ($d === null) {
                    continue;
                }
                $quantidade = $this->quantidadeValida((int) $d['quantidade']);
                if ($linha->prontuario_item_id !== null && $quantidade !== $linha->quantidade) {
                    throw new RegraDeNegocioException('A quantidade clínica consumida não pode ser alterada.');
                }
                if ($d['remover']) {
                    $motivo = trim((string) ($d['motivo'] ?? ''));
                    if ($motivo === '' || mb_strlen($motivo) > 200) {
                        throw new RegraDeNegocioException('Remover um item exige motivo de até 200 caracteres.');
                    }
                    if ($linha->prontuario_item_id === null && $linha->baixou_estoque) {
                        $this->catalogo->devolverEstoque($linha->catalogo_item_id, $linha->quantidade, $tenantId);
                    }
                    // Nunca apagar: o vínculo e a prova de consumo clínico continuam disponíveis para recobrança.
                    $linha->forceFill(['excluido_financeiramente' => true])->save();
                } elseif ($linha->prontuario_item_id === null) {
                    $delta = $quantidade - $linha->quantidade;
                    if ($linha->baixou_estoque && $delta !== 0) {
                        if ($delta < 0) {
                            $this->catalogo->devolverEstoque($linha->catalogo_item_id, -$delta, $tenantId);
                        } else {
                            CatalogoItem::withTrashed()->where('tenant_id', $tenantId)->whereKey($linha->catalogo_item_id)->decrement('estoque', $delta);
                        }
                    }
                    $bruto = $quantidade * (int) $linha->preco_unitario_centavos;
                    if ($linha->ajuste === 'desconto' && array_key_exists('desc_valor', $d)) {
                        // O desconto será reavaliado inteiro logo abaixo (aplicarDescontoDaLinha): aqui só a quantidade.
                        $linha->update(['quantidade' => $quantidade, 'subtotal_centavos' => $bruto - min((int) $linha->desconto_centavos, $bruto)]);
                    } else {
                        $desc = $linha->ajuste === 'desconto' ? $this->descontoDaLinha($linha, $bruto) : 0;
                        $campos = ['quantidade' => $quantidade, 'subtotal_centavos' => $bruto - $desc, 'desconto_centavos' => $desc];
                        if ($linha->ajuste === 'desconto') {
                            // Sem o campo do desconto na requisição, a mudança de quantidade não pode estourar o teto de 10% sem PIN.
                            $acima = $linha->desconto_tipo === 'percentual' ? (int) $linha->desconto_percentual_bp > 1000 : $desc > intdiv($bruto, 10);
                            $precisaPin = $acima && $linha->desconto_autorizado_por === null;
                            if ($precisaPin && $autorizadorId === null && ! $emPrevia) {
                                throw new RegraDeNegocioException("Desconto acima de 10% em {$linha->descricao} exige o PIN de um supervisor ou do dono.");
                            }
                            if ($precisaPin && ! $emPrevia) {
                                $this->conferirAutorizadorDoSetor((string) $cobranca->setor, $autorizadorId, $tenantId);
                            }
                            $campos['desconto_autorizado_por'] = $acima ? ($precisaPin ? $autorizadorId : $linha->desconto_autorizado_por) : null;
                        }
                        $linha->update($campos);
                    }
                }
                if (! $d['remover'] && array_key_exists('desc_valor', $d)) {
                    $this->aplicarDescontoDaLinha($linha, $d, $autorizadorId, $emPrevia);
                }
                if (! $d['remover'] && filled($d['preco'] ?? null)) {
                    $this->editarPrecoDaLinha($linha, (string) $d['preco'], (string) ($d['preco_motivo'] ?? ''), $autorizadorId, $emPrevia);
                }
            }
            foreach (collect($dados['novos'] ?? [])->sortBy('catalogo_item_id') as $novo) {
                $item = CatalogoItem::withTrashed()->where('tenant_id', $tenantId)->lockForUpdate()->find($novo['catalogo_item_id']);
                // Na lixeira só volta o que já foi aplicado no atendimento (linha dispensada desta cobrança).
                if ($item === null || ($item->trashed() && ! $cobranca->itens()->where('catalogo_item_id', $item->id)
                    ->where('excluido_financeiramente', true)->whereNotNull('prontuario_item_id')->exists())) {
                    throw new RegraDeNegocioException('Não encontrei o item do catálogo neste tenant.');
                }
                if ($item->setor !== $cobranca->setor) {
                    throw new RegraDeNegocioException('Este item não é do setor desta cobrança.');
                }
                $quantidade = $this->quantidadeValida((int) $novo['quantidade']);
                // Item do prontuário que está fora da conta: voltam as próprias linhas (o estoque já saiu no atendimento).
                // O mesmo item pode ter sido registrado em mais de uma linha: todas voltam antes de lançar linha nova.
                $dispensadas = $cobranca->itens()->where('catalogo_item_id', $item->id)->where('excluido_financeiramente', true)
                    ->whereNotNull('prontuario_item_id')->orderBy('id')->lockForUpdate()->get();
                $aplicada = (int) $dispensadas->sum('quantidade');
                if ($quantidade < $aplicada) {
                    throw new RegraDeNegocioException("{$item->nome_comercial} foi aplicado no atendimento: recoloque com a quantidade aplicada ({$aplicada}).");
                }
                $dispensadas->each(fn (CobrancaItem $l) => $l->forceFill(['excluido_financeiramente' => false])->save());
                $quantidade -= $aplicada;
                if ($quantidade >= 1) {
                    if ($item->trashed()) {
                        throw new RegraDeNegocioException("{$item->nome_comercial} foi excluído do catálogo: recoloque só a quantidade aplicada.");
                    }
                    $this->lancar($cobranca, $item, $quantidade);
                }
            }
            if (! $cobranca->itens()->where('excluido_financeiramente', false)->exists()) {
                throw new RegraDeNegocioException('A cobrança não pode ficar sem itens. Cancele a cobrança.');
            }
            $this->aplicarDesconto($cobranca, $dados, $autorizadorId, $emPrevia);
            $this->recalcular($cobranca);
            app(DetalhesAuditoria::class)->anotar('valores_anteriores', $antes);

            return $cobranca;
        });
    }

    public function removerItem(int $cobrancaItemId, int $tenantId): Cobranca
    {
        return DB::transaction(function () use ($cobrancaItemId, $tenantId) {
            // Linha travada ANTES de decidir a devolução: num duplo clique, a 2ª transação espera e, depois
            // do commit da 1ª, não acha mais a linha (nunca devolve o estoque duas vezes).
            $linha = CobrancaItem::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($cobrancaItemId);
            $cobranca = $this->aberta($linha->cobranca_id, $tenantId);
            // O que veio do prontuário foi aplicado no animal: tirar a linha devolveria ao estoque algo que já saiu
            // e o item deixaria de ser cobrado. Para refazer a conta, cancele a cobrança.
            if ($linha->excluido_financeiramente) {
                throw new RegraDeNegocioException('Este item já foi excluído financeiramente.');
            }
            if ($linha->prontuario_item_id !== null) {
                throw new RegraDeNegocioException("{$linha->descricao} veio do prontuário (já foi aplicado no atendimento) e não sai da cobrança: para refazê-la, cancele a cobrança.");
            }
            if ($linha->baixou_estoque) {
                $this->catalogo->devolverEstoque($linha->catalogo_item_id, $linha->quantidade, $tenantId);
            }
            $linha->delete();

            return $this->recalcular($cobranca);
        });
    }

    /** Puxa os itens do prontuário ASSINADO do agendamento desta cobrança (cada item, uma vez só). */
    public function importarDoProntuario(int $cobrancaId, int $tenantId): Cobranca
    {
        return DB::transaction(function () use ($cobrancaId, $tenantId) {
            $cobranca = $this->aberta($cobrancaId, $tenantId);
            $prontuario = Prontuario::where('tenant_id', $tenantId)->where('agendamento_id', $cobranca->agendamento_id)->first();

            if ($prontuario === null) {
                throw new RegraDeNegocioException('Este agendamento ainda não tem prontuário.');
            }
            if (! $prontuario->estaAssinado()) {
                throw new RegraDeNegocioException('O prontuário ainda não foi assinado: os itens entram na cobrança depois da assinatura.');
            }

            if ($this->lancarDoProntuario($cobranca, $prontuario, $tenantId) === 0) {
                throw new RegraDeNegocioException('Os itens deste prontuário já estão na cobrança.');
            }

            return $this->recalcular($cobranca);
        });
    }

    /**
     * Cobrar o atendimento (P-B4), numa operação só: abre a cobrança (o serviço do agendamento é a 1ª linha), puxa
     * os itens do prontuário ASSINADO, se houver prontuário (com prontuário em rascunho, recusa: o veterinário assina
     * antes), e fecha. A cobrança fica "a receber"; receber é outra tool. Itens avulsos entram e saem pela tela.
     */
    public function cobrarAtendimento(int $agendamentoId, int $tenantId, ?array $setores = null): Cobranca
    {
        return DB::transaction(function () use ($agendamentoId, $tenantId, $setores) {
            $agendamento = Agendamento::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($agendamentoId);
            // 08/12: o veterinário só cobra atendimento da clínica (null = sem restrição, como antes).
            if ($setores !== null && ! in_array((string) $agendamento->setor, $setores, true)) {
                throw new RegraDeNegocioException('Este atendimento é de outro setor.');
            }
            $prontuario = Prontuario::where('tenant_id', $tenantId)->where('agendamento_id', $agendamentoId)->first();

            // Clínica (07/12): só se cobra com o prontuário assinado. Cancelado e faltou seguem com a frase do status.
            if (! in_array($agendamento->status, Agendamento::STATUS_LIVRES, true)
                && ($agendamento->setor === 'clinica' || $prontuario !== null) && ! $prontuario?->estaAssinado()) {
                throw new RegraDeNegocioException(self::AGUARDE_LIBERACAO);
            }
            if ($prontuario?->eCortesia()) {
                throw new RegraDeNegocioException('Nada a cobrar neste atendimento: o veterinário marcou tudo como não cobrado.');
            }

            $cobranca = $this->abrir($agendamentoId, $tenantId);

            if ($prontuario !== null) {
                // O serviço dispensado entra e sai da conta (fica o rastro, como no "Editar").
                if (! $prontuario->cobrar_servico) {
                    $cobranca->itens()->get()->each(fn (CobrancaItem $l) => $l->forceFill(['excluido_financeiramente' => true])->save());
                }
                $this->lancarDoProntuario($cobranca, $prontuario, $tenantId);
                $this->recalcular($cobranca);
            }

            return $this->fechar($cobranca->id, $tenantId);
        });
    }

    /**
     * Só leitura, para o card antes do segurar: as linhas e o total que a cobrança do atendimento teria AGORA.
     * Roda o cobrarAtendimento() de verdade numa transação desfeita no fim: a prévia nunca diverge da regra (nem do
     * abatimento do serviço) e nada fica gravado, nem a baixa de estoque. Recusa: RegraDeNegocioException.
     *
     * @return array{linhas: array<int, array{descricao: string, quantidade: int, subtotal_centavos: int}>, total_centavos: int, avisos: string[]}
     */
    public function previaDaCobranca(int $agendamentoId, int $tenantId, ?array $setores = null): array
    {
        DB::beginTransaction();

        try {
            $cobranca = $this->cobrarAtendimento($agendamentoId, $tenantId, $setores);

            return [
                'linhas' => $cobranca->itens()->where('excluido_financeiramente', false)->orderBy('id')->get()
                    ->map(fn (CobrancaItem $l) => ['descricao' => $l->descricao, 'quantidade' => $l->quantidade, 'subtotal_centavos' => $l->subtotal_centavos])->all(),
                'total_centavos' => $cobranca->total_centavos,
                // Lido antes do rollBack: o saldo que a cobrança deixaria.
                'avisos' => $this->catalogo->avisosDeSaldoNegativo($cobranca->itens()->pluck('catalogo_item_id')->all(), $tenantId),
            ];
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Cobranças do tenant, mais novas primeiro, com o pet e o serviço do atendimento (para a tabela e para achar
     * "a cobrança do Thor"). Até 100.
     */
    public function buscarPorFiltro(?string $status, ?string $setor, int $tenantId, ?int $id = null, ?array $recorte = null): Collection
    {
        return Cobranca::query()
            ->join('agendamentos', 'agendamentos.id', '=', 'cobrancas.agendamento_id')
            ->join('pets', 'pets.id', '=', 'agendamentos.pet_id')
            ->join('catalogo_itens', 'catalogo_itens.id', '=', 'agendamentos.catalogo_item_id')
            ->where('cobrancas.tenant_id', $tenantId)
            ->when($status, fn ($query) => $query->where('cobrancas.status', $status))
            ->when($setor, fn ($query) => $query->where('cobrancas.setor', $setor))
            ->when($id, fn ($query) => $query->where('cobrancas.id', $id))
            // 08/12: busca e período da tela (RecorteDaTela). Período = data do atendimento. Sem recorte (chat), o teto de 100.
            ->join('tutores', 'tutores.id', '=', 'pets.tutor_id')
            ->when($recorte['busca'] ?? null, fn ($query, $busca) => $this->buscarNaTela($query, $busca, 'cobrancas.id', ['pets.nome', 'tutores.nome']))
            ->when($recorte['de'] ?? null, fn ($query, $de) => $query->whereDate('agendamentos.inicio', '>=', $de))
            ->when($recorte['ate'] ?? null, fn ($query, $ate) => $query->whereDate('agendamentos.inicio', '<=', $ate))
            ->orderByDesc('cobrancas.id')
            ->when($recorte === null, fn ($query) => $query->limit(100))
            ->select(['cobrancas.*', 'tutores.nome as tutor', 'pets.nome as pet', 'catalogo_itens.nome_comercial as servico', 'agendamentos.inicio as atendimento_em'])
            // 29/11: soma dos descontos individuais das linhas (o bruto e o % da lista incluem o geral e estes).
            ->selectSub(fn ($q) => $q->from('cobranca_itens')->whereColumn('cobranca_itens.cobranca_id', 'cobrancas.id')->where('cobranca_itens.tenant_id', $tenantId)
                ->where('cobranca_itens.excluido_financeiramente', false)->selectRaw('coalesce(sum(desconto_centavos), 0)'), 'desconto_linhas_centavos')
            // T2: o estornado (soma dos estornos por itens), para a consulta mostrar total, estornado e líquido.
            ->selectSub(fn ($q) => $q->from('estornos')->whereColumn('estornos.cobranca_id', 'cobrancas.id')->where('estornos.tenant_id', $tenantId)
                ->selectRaw('coalesce(sum(valor_centavos), 0)'), 'estornado_centavos')
            ->get();
    }

    /**
     * Acha a cobrança por id ou pelo nome do pet, só no tenant e só nos status dados (receber: fechada; cancelar:
     * aberta ou fechada). Até 6, para o agente saber se ficou ambíguo.
     *
     * @param  string[]  $status
     * @param  string[]|null  $setores  quando dado, só cobranças desses setores (null = todos)
     */
    public function localizar(?int $id, ?string $busca, int $tenantId, array $status, ?array $setores = null): Collection
    {
        return Cobranca::query()
            ->join('agendamentos', 'agendamentos.id', '=', 'cobrancas.agendamento_id')
            ->join('pets', 'pets.id', '=', 'agendamentos.pet_id')
            ->where('cobrancas.tenant_id', $tenantId)
            ->when($setores !== null, fn ($q) => $q->whereIn('cobrancas.setor', $setores))
            ->whereIn('cobrancas.status', $status)
            ->when($id, fn ($query) => $query->where('cobrancas.id', $id), fn ($query) => $this->nomeContem($query, (string) $busca, 'pets.nome'))
            ->orderByDesc('cobrancas.id')
            ->limit(6)
            ->get(['cobrancas.*', 'pets.nome as pet']);
    }

    /** Atendimentos REALIZADOS e ainda sem cobrança viva, por id ou pelo nome do pet, só no tenant. Até 6. */
    public function atendimentosParaCobrar(?int $id, ?string $busca, int $tenantId, ?array $setores = null): Collection
    {
        return Agendamento::query()
            ->join('pets', 'pets.id', '=', 'agendamentos.pet_id')
            ->where('agendamentos.tenant_id', $tenantId)
            ->where('agendamentos.status', 'realizado')
            ->when($setores !== null, fn ($query) => $query->whereIn('agendamentos.setor', $setores))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('cobrancas')
                ->whereColumn('cobrancas.agendamento_id', 'agendamentos.id')->where('cobrancas.status', '!=', 'cancelada'))
            ->when($id, fn ($query) => $query->where('agendamentos.id', $id), fn ($query) => $this->nomeContem($query, (string) $busca, 'pets.nome'))
            ->orderByDesc('agendamentos.inicio')
            ->limit(6)
            ->get(['agendamentos.*', 'pets.nome as pet']);
    }

    /**
     * 08/12: aviso da tela de Cobranças: o que já pode ser cobrado e ficou sem cobrança. Na clínica, só com o prontuário
     * assinado e com algo a cobrar (cortesia total fica de fora).
     *
     * @param  string[]  $setores
     * @return array{total: int, linhas: array<int, array{id: int, pet: string, servico: string, horario: string}>}
     */
    public function semCobranca(int $tenantId, array $setores): array
    {
        $consulta = Agendamento::query()
            ->join('pets', 'pets.id', '=', 'agendamentos.pet_id')
            ->join('catalogo_itens', 'catalogo_itens.id', '=', 'agendamentos.catalogo_item_id')
            ->where('agendamentos.tenant_id', $tenantId)
            ->where('agendamentos.status', 'realizado')
            ->whereIn('agendamentos.setor', $setores)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('cobrancas')
                ->whereColumn('cobrancas.agendamento_id', 'agendamentos.id')->where('cobrancas.status', '!=', 'cancelada'))
            ->where(fn ($q) => $q->where('agendamentos.setor', '!=', 'clinica')->orWhereExists(fn ($p) => $p->selectRaw('1')->from('prontuarios')
                ->whereColumn('prontuarios.agendamento_id', 'agendamentos.id')->where('prontuarios.tenant_id', $tenantId)->whereNotNull('prontuarios.assinado_em')
                ->where(fn ($c) => $c->where('prontuarios.cobrar_servico', true)->orWhereExists(fn ($i) => $i->selectRaw('1')->from('prontuario_itens')
                    ->whereColumn('prontuario_itens.prontuario_id', 'prontuarios.id')->where('prontuario_itens.cobrar', true)))));

        return [
            'total' => (clone $consulta)->count(),
            'linhas' => $consulta->orderByDesc('agendamentos.inicio')->limit(10)
                ->get(['agendamentos.id', 'agendamentos.inicio', 'pets.nome as pet', 'catalogo_itens.nome_comercial as servico'])
                ->map(fn (Agendamento $a) => ['id' => (int) $a->id, 'pet' => (string) $a->getAttribute('pet'), 'servico' => (string) $a->getAttribute('servico'),
                    'horario' => $a->inicio->format('d/m/Y H:i')])->all(),
        ];
    }

    /**
     * Lança na cobrança os itens do prontuário assinado que ainda não estão nela; devolve quantas linhas entraram.
     * O serviço do agendamento já entrou ao abrir (1 unidade): se o prontuário traz o mesmo item, essa unidade
     * não é cobrada de novo; o que passar disso (2 vacinas, 3 diárias...) é cobrado.
     */
    private function lancarDoProntuario(Cobranca $cobranca, Prontuario $prontuario, int $tenantId): int
    {
        $jaLancados = CobrancaItem::whereNotNull('prontuario_item_id')->where('cobranca_id', $cobranca->id)->pluck('prontuario_item_id')->all();
        // Em ordem de item do catálogo: a baixa de estoque trava na mesma ordem da venda (sem deadlock).
        $novos = $prontuario->itens()->whereNotIn('id', $jaLancados)->orderBy('catalogo_item_id')->orderBy('id')->get();

        $abatido = false;
        $paraLancar = [];
        foreach ($novos as $itemDoProntuario) {
            $item = CatalogoItem::withTrashed()->where('tenant_id', $tenantId)->findOrFail($itemDoProntuario->catalogo_item_id);
            // Diária: os dias de calendário da internação; sem entrada/alta, vale a quantidade registrada.
            $quantidade = $item->cobranca_por === 'diaria' ? ($prontuario->diarias() ?? $itemDoProntuario->quantidade) : $itemDoProntuario->quantidade;

            // Com o serviço dispensado, não há unidade já cobrada para abater.
            if (! $abatido && $prontuario->cobrar_servico && $item->id === $cobranca->agendamento->catalogo_item_id) {
                $abatido = true;
                $quantidade--;
            }

            if ($quantidade >= 1) {
                $paraLancar[] = [$itemDoProntuario, $item, $quantidade];
            }
        }

        foreach ($paraLancar as [$itemDoProntuario, $item, $quantidade]) {
            // Já consumido numa cobrança cancelada antes (lá ficou baixou_estoque = true e não voltou): não baixa de novo.
            $jaConsumido = CobrancaItem::where('tenant_id', $tenantId)->where('prontuario_item_id', $itemDoProntuario->id)->where('baixou_estoque', true)->exists();
            $linha = $this->lancar($cobranca, $item, $quantidade, $itemDoProntuario->id, baixar: ! $jaConsumido);
            // Não cobrado (decisão do veterinário): baixa o estoque do mesmo jeito e fica fora da conta.
            if (! $itemDoProntuario->cobrar) {
                $linha->forceFill(['excluido_financeiramente' => true])->save();
            }
        }

        return count($paraLancar);
    }

    public function fechar(int $id, int $tenantId): Cobranca
    {
        return DB::transaction(function () use ($id, $tenantId) {
            $cobranca = $this->aberta($id, $tenantId);

            if (! $cobranca->itens()->where('excluido_financeiramente', false)->exists()) {
                throw new RegraDeNegocioException('A cobrança não tem itens.');
            }

            $this->recalcular($cobranca)->update(['status' => 'fechada', 'fechada_em' => now()]);

            return $cobranca;
        });
    }

    /**
     * Versão do estado financeiro (status, linhas, preços, desconto e total). O card de receber a leva no rascunho e o
     * pagamento a confere sob a trava: se a cobrança mudou depois que o card abriu (editada em outra aba), não se cobra
     * um valor que ninguém viu. '' quando a cobrança não existe no tenant.
     */
    public function versaoFinanceira(int $id, int $tenantId): string
    {
        return $this->lerVersao($id, $tenantId, falhar: false);
    }

    /**
     * 07/12 (merge com o malaman-react): o mesmo cálculo da versaoFinanceira, no contrato do recebimento versionado: a leitura é
     * feita sob trava, numa transação, e uma cobrança que não existe no tenant lança ModelNotFoundException (não devolve '').
     * Não usa updated_at: duas edições podem ocorrer no mesmo segundo.
     */
    public function versaoParaRecebimento(int $id, int $tenantId): string
    {
        return $this->lerVersao($id, $tenantId, falhar: true);
    }

    private function lerVersao(int $id, int $tenantId, bool $falhar): string
    {
        return DB::transaction(function () use ($id, $tenantId, $falhar) {
            $consulta = Cobranca::where('tenant_id', $tenantId)->lockForUpdate();
            $cobranca = $falhar ? $consulta->findOrFail($id) : $consulta->find($id);
            if ($cobranca === null) {
                return '';
            }

            return $this->hashDoEstado($cobranca, $this->rebaixamentos($cobranca, travar: true), travar: true);
        });
    }

    /**
     * A versão é a do estado PROJETADO (já com o menor preço): o que o card mostra é exatamente o que será pago.
     * $travar: as linhas da cobrança são lidas sob trava (também no REPEATABLE READ do MySQL).
     */
    private function hashDoEstado(Cobranca $cobranca, ?array $mudancas = null, bool $travar = false): string
    {
        return hash('sha256', json_encode($this->estadoProjetado($cobranca, $mudancas, $travar)));
    }

    /**
     * 29/11 (C): menor preço. Linhas ativas cujo preço copiado é MAIOR que o do catálogo agora: [linha_id => novo
     * preço unitário]. Linha com preço editado por PIN (travada) não entra — ver $travada.
     *
     * @return array<int, int>
     */
    private function rebaixamentos(Cobranca $cobranca, bool $travar = false): array
    {
        $linhas = $cobranca->itens()->where('excluido_financeiramente', false)->orderBy('id')->get();
        $catalogo = CatalogoItem::withTrashed()->where('tenant_id', $cobranca->tenant_id)->when($travar, fn ($q) => $q->orderBy('id')->lockForUpdate())
            ->whereIn('id', $linhas->pluck('catalogo_item_id')->unique())->pluck('preco_centavos', 'id');
        $mudancas = [];
        foreach ($linhas as $l) {
            if ($this->linhaTravada($l)) {
                continue;
            }
            $atual = $catalogo[$l->catalogo_item_id] ?? null;
            if ($atual !== null && (int) $atual < (int) $l->preco_unitario_centavos) {
                $mudancas[(int) $l->id] = (int) $atual;
            }
        }

        return $mudancas;
    }

    /** Linha com ajuste (preço editado por PIN ou desconto individual) não é rebaixada sozinha. */
    private function linhaTravada(CobrancaItem $linha): bool
    {
        // Um ajuste por linha: preço editado ou desconto individual já foi decidido por alguém; o menor preço não mexe.
        return (string) $linha->ajuste !== '' && $linha->ajuste !== 'nenhum';
    }

    /**
     * Para o card de receber mostrar o que será pago: preço e subtotal por linha com o menor preço já aplicado (em
     * memória) e o total projetado. 'de' só nas linhas rebaixadas.
     *
     * @return array{total_centavos:int, desconto_centavos:int, linhas:array<int, array{preco:int, subtotal:int, de:?int}>}
     */
    public function projecaoDoCard(int $id, int $tenantId): array
    {
        $cobranca = Cobranca::where('tenant_id', $tenantId)->find($id);
        if ($cobranca === null) {
            return ['total_centavos' => 0, 'desconto_centavos' => 0, 'linhas' => []];
        }
        $mudancas = $this->rebaixamentos($cobranca);
        $linhas = [];
        foreach ($cobranca->itens()->where('excluido_financeiramente', false)->orderBy('id')->get() as $l) {
            $novo = $mudancas[(int) $l->id] ?? null;
            $linhas[(int) $l->id] = ['preco' => $novo ?? (int) $l->preco_unitario_centavos,
                'subtotal' => $novo === null ? (int) $l->subtotal_centavos : $novo * (int) $l->quantidade, // já líquido do desconto individual
                'de' => $novo === null ? null : (int) $l->preco_unitario_centavos];
        }

        $subtotal = (int) collect($linhas)->sum('subtotal');
        $desconto = $this->descontoRebaixado($cobranca, $mudancas);

        return ['total_centavos' => $subtotal - $desconto, 'desconto_centavos' => $desconto, 'linhas' => $linhas];
    }

    /** O estado financeiro como ficará depois do menor preço (em memória; nada é gravado). */
    private function estadoProjetado(Cobranca $cobranca, ?array $mudancas = null, bool $travar = false): array
    {
        $estado = $this->estadoFinanceiro($cobranca, $travar);
        $mudancas ??= $this->rebaixamentos($cobranca);
        if ($mudancas === []) {
            return $estado;
        }
        $estado['itens'] = array_map(function (array $l) use ($mudancas) {
            if (isset($mudancas[$l['id']])) {
                $l['preco_unitario_centavos'] = $mudancas[$l['id']];
                $l['subtotal_centavos'] = $mudancas[$l['id']] * (int) $l['quantidade'];
            }

            return $l;
        }, $estado['itens']);
        $subtotal = (int) collect($estado['itens'])->where('excluido_financeiramente', false)->sum('subtotal_centavos');
        $estado['desconto_centavos'] = $this->descontoRebaixado($cobranca, $mudancas);
        $estado['total_centavos'] = $subtotal - $estado['desconto_centavos'];

        return $estado;
    }

    /**
     * Grava o menor preço sob a trava da cobrança e recalcula o total. Devolve o que mudou (para toast e auditoria).
     *
     * @return array<int, array{item_id:int, descricao:string, de_centavos:int, para_centavos:int}>
     */
    private function aplicarMenorPreco(Cobranca $cobranca, array $mudancas): array
    {
        $feitas = [];
        $novoDesconto = $this->descontoRebaixado($cobranca, $mudancas); // antes de gravar as linhas
        foreach ($mudancas as $linhaId => $preco) {
            $linha = CobrancaItem::where('cobranca_id', $cobranca->id)->lockForUpdate()->findOrFail($linhaId);
            $feitas[] = ['item_id' => $linhaId, 'descricao' => (string) $linha->descricao,
                'de_centavos' => (int) $linha->preco_unitario_centavos, 'para_centavos' => $preco];
            $linha->update(['preco_unitario_centavos' => $preco, 'subtotal_centavos' => $preco * (int) $linha->quantidade]);
        }
        if ($feitas !== []) {
            $cobranca->desconto_centavos = $novoDesconto;
            $this->recalcular($cobranca);
        }

        return $feitas;
    }

    /**
     * Desconto geral depois do menor preço: mantém a MESMA proporção da base elegível (arredonda para baixo), para o
     * limite da base continuar valendo e a cobrança nunca ficar impossível de receber. Decisão tomada em 29/11 (revisão).
     */
    private function descontoRebaixado(Cobranca $cobranca, array $mudancas): int
    {
        $desconto = (int) $cobranca->desconto_centavos;
        if ($desconto <= 0 || $mudancas === []) {
            return $desconto;
        }
        $antes = $depois = 0; // só as linhas que aceitam o desconto geral entram na base
        foreach ($cobranca->itens()->where('excluido_financeiramente', false)->get() as $l) {
            if ($l->elegivelAoDescontoGeral()) {
                $antes += (int) $l->subtotal_centavos;
                $depois += isset($mudancas[(int) $l->id]) ? $mudancas[(int) $l->id] * (int) $l->quantidade : (int) $l->subtotal_centavos;
            }
        }
        if ($antes <= 0 || $depois >= $antes) {
            return $desconto;
        }

        return intdiv($desconto * $depois, $antes);
    }

    /**
     * @param  ?string  $versao  a versão que o card mostrou (ver versaoParaRecebimento). 07/12 (merge com o malaman-react): sem versão
     *                           (null ou '') o recebimento é recusado, também numa chamada direta do service: falha fechada.
     */
    public function registrarPagamento(int $id, string $formaPagamento, int $tenantId, ?string $versao = null, ?array $setores = null): Cobranca
    {
        return DB::transaction(function () use ($id, $formaPagamento, $tenantId, $versao, $setores) {
            $cobranca = Cobranca::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id);
            $this->exigirSetor($cobranca, $setores);

            if ($cobranca->status !== 'fechada') {
                throw new RegraDeNegocioException('Só uma cobrança fechada pode ser paga (esta está '.$cobranca->status.').');
            }
            if (! in_array($formaPagamento, Cobranca::FORMAS_PAGAMENTO, true)) {
                throw new RegraDeNegocioException('A forma de pagamento deve ser dinheiro, pix ou cartao.');
            }
            // O catálogo é lido UMA vez, com as linhas travadas: o que se confere é exatamente o que se grava (card = pago).
            $mudancas = $this->rebaixamentos($cobranca, travar: true);
            if (! hash_equals($this->hashDoEstado($cobranca, $mudancas, travar: true), (string) $versao)) {
                throw new RegraDeNegocioException('A cobrança foi alterada. Abra uma nova proposta de recebimento e revise os valores antes de confirmar.');
            }

            // Cobrar só depois de atualizar o preço: rebaixa, recalcula e só então paga (a versão conferida já era a projetada).
            $antes = $cobranca->only(['total_centavos', 'desconto_centavos']);
            $rebaixadas = $this->aplicarMenorPreco($cobranca, $mudancas);
            if ($rebaixadas !== []) {
                app(DetalhesAuditoria::class)->anotar('valores_anteriores', ['total_centavos' => (int) $antes['total_centavos'], 'desconto_centavos' => (int) $antes['desconto_centavos'], 'menor_preco' => $rebaixadas]);
            }

            $cobranca->update(['status' => 'paga', 'forma_pagamento' => $formaPagamento, 'pago_em' => now()]);
            $cobranca->setAttribute('menor_preco', $rebaixadas);

            return $cobranca;
        });
    }

    /** @param  string[]|null  $setores  29/11: quando dado, só cobrança desses setores (fora deles: "não encontrada") */
    public function cancelar(int $id, int $tenantId, ?array $setores = null): Cobranca
    {
        return DB::transaction(function () use ($id, $tenantId, $setores) {
            $cobranca = Cobranca::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id);
            $this->exigirSetor($cobranca, $setores);

            if (! in_array($cobranca->status, ['aberta', 'fechada'], true)) {
                throw new RegraDeNegocioException('Uma cobrança '.$cobranca->status.' não pode ser cancelada.');
            }

            $this->devolverEstoqueDe($cobranca);
            $cobranca->update(['status' => 'cancelada']);

            return $cobranca;
        });
    }

    /**
     * Estorno por itens (T2, 14/11) de uma cobrança PAGA, com duas pessoas. Pede: a recepção (cobrança da clínica), o
     * atendente (do petshop) ou o dono. Autoriza: o dono ou um supervisor do setor da cobrança, com o PIN gerado pelo
     * Administrador (T1). Quem pede não autoriza o próprio pedido, salvo o dono. Motivo obrigatório.
     *
     * $modo: "tudo" (o que resta), "tudo_menos_prontuario" ou "itens" ($itens = [{item_id, quantidade}]). O valor é
     * o líquido rateado por item e quantidade, com arredondamento cumulativo em centavos. Parcial: continua paga. O estorno que esgota a cobrança a deixa
     * cancelada e preenche as colunas estorno_* (quem pediu e quem autorizou o último, o motivo dele, o total estornado).
     * Cobrança e linhas travadas; tudo ou nada.
     *
     * A conferência do PIN NÃO é feita aqui: fica no card, que passa o resultado em $autorizacaoConferida. Sem ela
     * (false), o estorno é recusado. Linha do prontuário estorna só o valor: o estoque nunca volta (resposta D).
     *
     * @param  array<int, array{item_id: mixed, quantidade: mixed}>  $itens
     * @param  ?array  $planoRevisado  fotografia calculada e apresentada pelo servidor; ausência recusa o estorno
     */
    public function estornar(int $cobrancaId, string $motivo, int $solicitanteId, int $autorizadorId, int $tenantId, bool $autorizacaoConferida, string $modo = 'tudo', array $itens = [], ?array $planoRevisado = null): Cobranca
    {
        return DB::transaction(function () use ($cobrancaId, $motivo, $solicitanteId, $autorizadorId, $tenantId, $autorizacaoConferida, $modo, $itens, $planoRevisado) {
            $cobranca = Cobranca::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($cobrancaId);

            // Falha fechada (padrão do restaurarDaLixeira): sem a conferência do autorizador no card, nada muda.
            if (! $autorizacaoConferida) {
                throw new RegraDeNegocioException('O estorno precisa da confirmação de quem autoriza (PIN do supervisor do setor ou do dono).');
            }

            if ($cobranca->status !== 'paga') {
                throw new RegraDeNegocioException('Só uma cobrança paga é estornada (esta está '.$cobranca->status.'); aberta ou fechada é cancelada.');
            }

            [$motivo, $solicitante, $autorizador] = $this->conferirQuemEstorna($cobranca->setor, $motivo, $solicitanteId, $autorizadorId, $tenantId, 'cobrança');
            $plano = $this->planoDaCobranca($cobranca, $modo, $itens, travar: true);
            \App\Support\PlanoEstorno::conferir($plano, $planoRevisado);

            $estorno = $this->gravarEstorno('cobranca_id', $cobranca->id, $plano, $motivo, $solicitante->id, $autorizador->id, $tenantId);
            if ($plano['esgota']) {
                $cobranca->update([
                    'status' => 'cancelada',
                    'estorno_solicitado_por' => $solicitante->id,
                    'estorno_autorizado_por' => $autorizador->id,
                    'estorno_motivo' => $motivo,
                    'estorno_valor_centavos' => $plano['estornado_antes_centavos'] + $plano['valor_centavos'],
                    'estornado_em' => now(),
                ]);
            }
            app(DetalhesAuditoria::class)->anotar('valores_anteriores', $this->auditoriaDoEstorno($estorno, $plano));

            return $cobranca;
        });
    }

    /**
     * Só leitura, para o card: o que o estorno levaria AGORA (linhas, valor, já estornado, líquido). Cobrança de outro
     * tenant: ModelNotFoundException; não paga, modo ou itens inválidos: RegraDeNegocioException.
     */
    public function planoDoEstorno(int $cobrancaId, string $modo, array $itens, int $tenantId): array
    {
        return DB::transaction(function () use ($cobrancaId, $modo, $itens, $tenantId) {
            $cobranca = Cobranca::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($cobrancaId);
            if ($cobranca->status !== 'paga') {
                throw new RegraDeNegocioException('Só uma cobrança paga é estornada (esta está '.$cobranca->status.').');
            }

            return $this->planoDaCobranca($cobranca, $modo, $itens, travar: true);
        });
    }

    /** As linhas da cobrança paga com o que já foi estornado e o que resta (para o editor do card). */
    public function linhasParaEstornar(int $cobrancaId, int $tenantId): array
    {
        $cobranca = Cobranca::where('tenant_id', $tenantId)->where('status', 'paga')->findOrFail($cobrancaId);

        return $this->ratearEstorno($cobranca, $this->linhasDoEstorno('cobranca_id', $cobranca->id, $tenantId, $cobranca->itens()->where('excluido_financeiramente', false)->orderBy('id')->get()));
    }

    private function planoDaCobranca(Cobranca $cobranca, string $modo, array $itens, bool $travar): array
    {
        $consulta = $cobranca->itens()->where('excluido_financeiramente', false)->orderBy('id');
        $linhas = $this->linhasDoEstorno('cobranca_id', $cobranca->id, $cobranca->tenant_id, ($travar ? $consulta->lockForUpdate() : $consulta)->get(), $travar);

        $linhas = $this->ratearEstorno($cobranca, $linhas);

        return $this->planoDoEstornoDe($linhas, $this->escolherDoEstorno($linhas, $modo, $itens, 'cobrança'), (int) $cobranca->total_centavos);
    }

    /**
     * Cobrança cancelada (aberta ou fechada; o estorno devolve por linha, no EstornoPorItens): as linhas AVULSAS que baixaram estoque devolvem o que baixaram, em
     * ordem de item (trava sem deadlock). Linha vinda do prontuário não volta: o produto foi consumido no
     * atendimento (e não baixa de novo se o item for cobrado em outra cobrança; ver importarDoProntuario).
     */
    private function devolverEstoqueDe(Cobranca $cobranca): void
    {
        foreach ($cobranca->itens()->where('excluido_financeiramente', false)->where('baixou_estoque', true)->whereNull('prontuario_item_id')->orderBy('catalogo_item_id')->lockForUpdate()->get() as $linha) {
            $this->catalogo->devolverEstoque($linha->catalogo_item_id, $linha->quantidade, $cobranca->tenant_id);
        }
    }

    private function aberta(int $id, int $tenantId): Cobranca
    {
        $cobranca = Cobranca::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id);

        if ($cobranca->status !== 'aberta') {
            throw new RegraDeNegocioException('A cobrança está '.$cobranca->status.': só a aberta recebe ou perde itens.');
        }

        return $cobranca;
    }

    /**
     * Uma linha com a CÓPIA do nome comercial e do preço de agora; subtotal em centavos (inteiro).
     * Produto com controle de estoque baixa aqui (sem saldo: exceção e rollback de tudo).
     */
    private function lancar(Cobranca $cobranca, CatalogoItem $item, int $quantidade, ?int $prontuarioItemId = null, bool $baixar = true): CobrancaItem
    {
        $baixou = $baixar && $this->catalogo->baixarEstoque($item, $quantidade, $cobranca->tenant_id);

        return CobrancaItem::create([
            'cobranca_id' => $cobranca->id,
            'catalogo_item_id' => $item->id,
            'prontuario_item_id' => $prontuarioItemId,
            'descricao' => $item->nome_comercial,
            'preco_unitario_centavos' => $item->preco_centavos,
            'quantidade' => $quantidade,
            'subtotal_centavos' => $item->preco_centavos * $quantidade,
            'baixou_estoque' => $baixou,
            'aceita_desconto_geral' => (bool) $item->permite_desconto,
            'tenant_id' => $cobranca->tenant_id,
        ]);
    }

    private function descontoDoEstado(Cobranca $c): array
    {
        return ['desconto_centavos' => (int) $c->desconto_centavos, 'desconto_tipo' => $c->desconto_tipo, 'desconto_percentual_bp' => $c->desconto_percentual_bp,
            'desconto_motivo' => $c->desconto_motivo, 'desconto_autorizado_por' => $c->desconto_autorizado_por];
    }

    public function totais(Cobranca $c): array
    {
        $linhas = $c->itens()->where('excluido_financeiramente', false)->get();
        $descontoLinhas = (int) $linhas->sum('desconto_centavos');

        return ['subtotal_centavos' => (int) $linhas->sum('subtotal_centavos'), // já líquido dos descontos individuais
            'bruto_centavos' => (int) $linhas->sum('subtotal_centavos') + $descontoLinhas, 'desconto_linhas_centavos' => $descontoLinhas,
            'desconto_centavos' => (int) $c->desconto_centavos, 'total_centavos' => (int) $c->total_centavos];
    }

    /** Mesma regra da confirmação, mas nada persiste (inclusive estoque e auditoria). */
    /** @param  string[]|null  $setores */
    public function previaEdicao(int $id, array $dados, int $tenantId, ?array $setores = null): array
    {
        return app(DetalhesAuditoria::class)->com([], function () use ($id, $dados, $tenantId, $setores) {
            DB::beginTransaction();
            try {
                return $this->totais($this->editarItens($id, $dados, $tenantId, $setores, null, true));
            } catch (ValidationException $e) {
                throw new RegraDeNegocioException(collect($e->errors())->flatten()->first());
            } finally {
                DB::rollBack();
            }
        });
    }

    /**
     * O desconto geral pedido no card: [centavos, tipo, centésimos de %, motivo, valor digitado em centavos] ou null (nada pedido).
     * O % incide só na base elegível (linhas sem ajuste e que aceitam desconto).
     *
     * @return array{0:int, 1:string, 2:?int, 3:string, 4:int}|null
     */
    private function descontoGeralPedido(Cobranca $c, array $dados): ?array
    {
        if (! isset($dados['desconto_valor']) || $dados['desconto_valor'] === '') {
            return null;
        }
        $texto = trim($dados['desconto_valor']);
        if (preg_match('/^\d{1,12}([,.]\d{1,2})?$/', $texto) !== 1) {
            throw new RegraDeNegocioException('Informe um desconto não negativo com até duas casas decimais.');
        }
        $digitado = Dinheiro::paraCentavos($texto);
        $valor = $digitado;
        $tipo = (string) ($dados['desconto_tipo'] ?? 'reais');
        $bp = null;
        if ($tipo === 'percentual') {
            if ($digitado > 10000) {
                throw new RegraDeNegocioException('O desconto não pode passar de 100%.');
            }
            $bp = $digitado;
            // Frações de centavo arredondam para baixo.
            $valor = RateioCobranca::proporcao($this->baseDoDescontoGeral($c), $digitado, 10000);
        }

        return [$valor, $tipo, $bp, trim((string) ($dados['desconto_motivo'] ?? '')), $digitado];
    }

    /**
     * 29/11: o desconto geral exige o PIN de um supervisor ou do dono sempre que o valor muda para mais que zero (a
     * edição que só repete o desconto que já está gravado não pede). Sem teto além da base elegível. Em prévia (nada é
     * gravado) o PIN não é cobrado.
     */
    private function aplicarDesconto(Cobranca $c, array $dados, ?int $autorizadorId, bool $emPrevia): void
    {
        $pedido = $this->descontoGeralPedido($c, $dados);
        if ($pedido === null) {
            return;
        }
        [$valor, $tipo, $bp, $motivo, $digitado] = $pedido;
        $mudou = $this->descontoGeralMudou($c, $pedido);
        if (! $mudou && $valor > 0 && (string) $c->desconto_motivo !== '') {
            $motivo = (string) $c->desconto_motivo; // o que já foi autorizado não é reescrito sem PIN
        }
        if ($digitado > 0 && $motivo === '') {
            throw new RegraDeNegocioException('Informe o motivo do desconto.');
        }
        if ($digitado > 0 && $mudou && $autorizadorId === null && ! $emPrevia) {
            throw new RegraDeNegocioException('O desconto geral exige o PIN de um supervisor ou do dono.');
        }
        if ($valor > 0 && $mudou && ! $emPrevia) {
            $this->conferirAutorizadorDoSetor((string) $c->setor, $autorizadorId, (int) $c->tenant_id);
        }
        $this->validarDesconto($this->baseDoDescontoGeral($c), $valor, $motivo);
        $c->forceFill(['desconto_centavos' => $valor, 'desconto_motivo' => $valor > 0 ? $motivo : null,
            'desconto_tipo' => $valor > 0 ? $tipo : null, 'desconto_percentual_bp' => $valor > 0 ? $bp : null,
            'desconto_autorizado_por' => $valor > 0 ? ($mudou ? $autorizadorId : $c->desconto_autorizado_por) : null]);
    }

    /** O desconto individual da linha sobre um bruto: em % acompanha o bruto (arredonda para baixo); em R$ é o valor digitado. */
    private function descontoDaLinha(CobrancaItem $linha, int $bruto): int
    {
        $desc = $linha->desconto_tipo === 'percentual'
            ? RateioCobranca::proporcao($bruto, (int) $linha->desconto_percentual_bp, 10000)
            : (int) $linha->desconto_centavos;
        if ($desc > $bruto) {
            throw new RegraDeNegocioException("O desconto de {$linha->descricao} passaria do valor da linha: reduza o desconto.");
        }

        return $desc;
    }

    /**
     * Desconto individual por linha (29/11): até 10% da linha sem PIN; acima de 10% exige o PIN (quem autorizou fica na
     * linha). Um ajuste por linha (não convive com preço editado), só em item que aceita desconto, motivo obrigatório.
     * Valor vazio ou zero tira o desconto. A linha guarda o desconto COMO FOI DIGITADO (% ou R$); subtotal = bruto - desconto.
     */
    private function aplicarDescontoDaLinha(CobrancaItem $linha, array $d, ?int $autorizadorId, bool $emPrevia): void
    {
        $texto = trim((string) ($d['desc_valor'] ?? ''));
        $bruto = (int) $linha->preco_unitario_centavos * (int) $linha->quantidade;
        if ($texto === '' || preg_match('/^0+([,.]0{1,2})?$/', $texto) === 1) {
            if ($linha->ajuste === 'desconto') {
                $linha->update(['ajuste' => 'nenhum', 'desconto_tipo' => null, 'desconto_percentual_bp' => null, 'desconto_centavos' => 0,
                    'desconto_motivo' => null, 'desconto_autorizado_por' => null, 'subtotal_centavos' => $bruto]);
            }

            return;
        }
        if (preg_match('/^\d{1,9}([,.]\d{1,2})?$/', $texto) !== 1) {
            throw new RegraDeNegocioException("Informe o desconto de {$linha->descricao} com até duas casas decimais.");
        }
        if ($linha->ajuste === 'preco') {
            throw new RegraDeNegocioException("{$linha->descricao} já tem o preço alterado: um ajuste por linha (volte ao preço original para dar desconto).");
        }
        if ($linha->aceita_desconto_geral === false) {
            throw new RegraDeNegocioException("{$linha->descricao} não aceita desconto.");
        }
        $digitado = Dinheiro::paraCentavos($texto);
        $tipo = (string) ($d['desc_tipo'] ?? 'reais');
        if (! in_array($tipo, ['reais', 'percentual'], true)) {
            throw new RegraDeNegocioException('O tipo de desconto deve ser reais ou percentual.');
        }
        $bp = null;
        if ($tipo === 'percentual') {
            if ($digitado > 10000) {
                throw new RegraDeNegocioException('O desconto não pode passar de 100%.');
            }
            $bp = $digitado;
            $centavos = RateioCobranca::proporcao($bruto, $digitado, 10000);
        } else {
            $centavos = $digitado;
        }
        if ($centavos > $bruto) {
            throw new RegraDeNegocioException("O desconto de {$linha->descricao} não pode passar do valor da linha.");
        }
        $acima = $tipo === 'percentual' ? $bp > 1000 : $centavos > intdiv($bruto, 10);
        $mudou = ! ($linha->ajuste === 'desconto' && $linha->desconto_tipo === $tipo
            && ($tipo === 'percentual' ? (int) $linha->desconto_percentual_bp === $bp : (int) $linha->desconto_centavos === $centavos));
        // Desconto que já estava gravado e não mudou: o motivo (e quem autorizou) ficam como estavam; ninguém reescreve sem PIN.
        $motivo = $mudou ? trim((string) ($d['desc_motivo'] ?? '')) : (string) $linha->desconto_motivo;
        if ($motivo === '' || mb_strlen($motivo) > 200) {
            throw new RegraDeNegocioException("Informe o motivo do desconto de {$linha->descricao}, com até 200 caracteres.");
        }
        // Acima de 10% pede PIN quando é novo ou quando não há autorizador gravado (ex.: a quantidade desceu e o desconto em R$ passou do teto).
        $precisaPin = $acima && ($mudou || $linha->desconto_autorizado_por === null);
        if ($precisaPin && $autorizadorId === null && ! $emPrevia) {
            throw new RegraDeNegocioException("Desconto acima de 10% em {$linha->descricao} exige o PIN de um supervisor ou do dono.");
        }
        if ($precisaPin && ! $emPrevia) {
            $this->conferirAutorizadorDoSetor((string) $linha->cobranca->setor, $autorizadorId, (int) $linha->tenant_id);
        }
        $linha->update(['ajuste' => 'desconto', 'desconto_tipo' => $tipo, 'desconto_percentual_bp' => $bp, 'desconto_centavos' => $centavos,
            'desconto_motivo' => $motivo, 'subtotal_centavos' => $bruto - $centavos,
            'desconto_autorizado_por' => $acima ? ($precisaPin ? $autorizadorId : $linha->desconto_autorizado_por) : null]);
    }

    /** "12,50" ou "12.5" em reais -> centavos; null se não for um preço (positivo, até duas casas). */
    private function centavosDoPreco(string $texto): ?int
    {
        $texto = trim($texto);
        if (preg_match('/^\d{1,9}([,.]\d{1,2})?$/', $texto) !== 1) {
            return null;
        }
        $centavos = Dinheiro::paraCentavos($texto);

        return $centavos > 0 && $centavos <= 100_000_000 ? $centavos : null;
    }

    /**
     * "Editar item" (29/11): muda o preço unitário da linha, para mais ou para menos, sempre com PIN e motivo. A linha
     * fica travada (ajuste 'preco'): o menor preço não a rebaixa e o desconto geral não a atinge. Voltar ao preço original
     * desfaz o ajuste. Uma linha com desconto individual não aceita preço editado (um ajuste por linha).
     */
    private function editarPrecoDaLinha(CobrancaItem $linha, string $texto, string $motivo, ?int $autorizadorId, bool $emPrevia): void
    {
        $novo = $this->centavosDoPreco($texto);
        if ($novo === null) {
            throw new RegraDeNegocioException('Informe o preço da linha em reais, maior que zero, com até duas casas decimais.');
        }
        if ($novo === (int) $linha->preco_unitario_centavos) {
            return;
        }
        if ($linha->ajuste === 'desconto') {
            throw new RegraDeNegocioException("{$linha->descricao} já tem desconto: tire o desconto antes de mudar o preço (um ajuste por linha).");
        }
        $motivo = trim($motivo);
        if ($motivo === '' || mb_strlen($motivo) > 200) {
            throw new RegraDeNegocioException("Informe o motivo da mudança de preço de {$linha->descricao}, com até 200 caracteres.");
        }
        if ($autorizadorId === null && ! $emPrevia) {
            throw new RegraDeNegocioException('Mudar o preço de um item exige o PIN de um supervisor ou do dono.');
        }
        if (! $emPrevia) {
            $this->conferirAutorizadorDoSetor((string) $linha->cobranca->setor, $autorizadorId, (int) $linha->tenant_id);
        }
        $original = $linha->preco_original_centavos ?? (int) $linha->preco_unitario_centavos;
        $voltou = $novo === (int) $original;
        $linha->update([
            'preco_unitario_centavos' => $novo,
            'subtotal_centavos' => $novo * (int) $linha->quantidade,
            'ajuste' => $voltou ? 'nenhum' : 'preco',
            'preco_original_centavos' => $voltou ? null : $original,
            'preco_motivo' => $voltou ? null : $motivo,
            'preco_autorizado_por' => $voltou ? null : $autorizadorId,
        ]);
    }

    /**
     * O Confirmar desta edição precisa do PIN? Sim se alguma linha muda de preço ou se o desconto geral passa a outro valor
     * maior que zero. Só leitura: nada é gravado. Entrada inválida: não pede (a validação recusa depois, com a mensagem certa).
     */
    public function exigePinNaEdicao(int $id, array $dados, int $tenantId): bool
    {
        $cobranca = Cobranca::where('tenant_id', $tenantId)->find($id);
        if ($cobranca === null) {
            return false;
        }
        foreach ((array) ($dados['linhas'] ?? []) as $pedido) {
            if (! is_array($pedido) || ! empty($pedido['remover'])) {
                continue;
            }
            $linha = $cobranca->itens()->whereKey((int) ($pedido['item_id'] ?? 0))->first();
            if ($linha === null) {
                continue;
            }
            $novo = blank($pedido['preco'] ?? null) ? null : $this->centavosDoPreco((string) $pedido['preco']);
            if ($novo !== null && $novo !== (int) $linha->preco_unitario_centavos) {
                return true;
            }
            if ($this->descontoDaLinhaExigePin($linha, $pedido)) {
                return true;
            }
        }
        try {
            $geral = $this->descontoGeralPedido($cobranca, $dados);
        } catch (RegraDeNegocioException) {
            return false;
        }

        return $geral !== null && $geral[4] > 0 && $this->descontoGeralMudou($cobranca, $geral);
    }

    /** O desconto individual pedido nesta linha passa de 10% da linha e é outro que o já gravado? (só leitura) */
    private function descontoDaLinhaExigePin(CobrancaItem $linha, array $pedido): bool
    {
        $texto = trim((string) ($pedido['desc_valor'] ?? ''));
        if ($texto === '' && $linha->ajuste === 'desconto' && $linha->prontuario_item_id === null && isset($pedido['quantidade']) && ctype_digit((string) $pedido['quantidade']) && ! array_key_exists('desc_valor', $pedido)) {
            // Sem o campo do desconto: só a quantidade muda. O mesmo teste da gravação (editarItens, ramo sem desc_valor).
            $bruto = (int) $linha->preco_unitario_centavos * max(1, (int) $pedido['quantidade']);
            $desc = $linha->desconto_tipo === 'percentual' ? RateioCobranca::proporcao($bruto, (int) $linha->desconto_percentual_bp, 10000) : (int) $linha->desconto_centavos;
            $acima = $linha->desconto_tipo === 'percentual' ? (int) $linha->desconto_percentual_bp > 1000 : $desc > intdiv($bruto, 10);

            return $acima && $linha->desconto_autorizado_por === null;
        }
        if ($texto === '' || preg_match('/^\d{1,9}([,.]\d{1,2})?$/', $texto) !== 1) {
            return false;
        }
        $digitado = Dinheiro::paraCentavos($texto);
        // A quantidade que o editarItens vai usar (linha do prontuário não muda de quantidade).
        $quantidade = $linha->prontuario_item_id !== null || ! isset($pedido['quantidade']) || ! ctype_digit((string) $pedido['quantidade'])
            ? (int) $linha->quantidade : max(1, (int) $pedido['quantidade']);
        $bruto = (int) $linha->preco_unitario_centavos * $quantidade;
        $tipo = (string) ($pedido['desc_tipo'] ?? 'reais');
        if ($tipo === 'percentual' && $digitado > 10000) {
            return false;
        }
        $centavos = $tipo === 'percentual' ? RateioCobranca::proporcao($bruto, $digitado, 10000) : $digitado;
        $acima = $tipo === 'percentual' ? $digitado > 1000 : $centavos > intdiv($bruto, 10);
        if (! $acima) {
            return false;
        }
        $mudou = ! ($linha->ajuste === 'desconto' && $linha->desconto_tipo === $tipo
            && ($tipo === 'percentual' ? (int) $linha->desconto_percentual_bp === $digitado : (int) $linha->desconto_centavos === $centavos));

        return $mudou || $linha->desconto_autorizado_por === null;
    }

    /**
     * O desconto geral pedido é outro que o já autorizado? Em % compara o percentual digitado (a quantidade mudar não pede PIN de
     * novo: o valor em reais acompanha a base, mas o que o PIN autorizou foi o percentual); em R$ compara o valor.
     *
     * @param  array{0:int, 1:string, 2:?int, 3:string, 4:int}  $pedido
     */
    private function descontoGeralMudou(Cobranca $c, array $pedido): bool
    {
        [$valor, $tipo, $bp] = $pedido;
        if ($tipo === 'percentual') {
            return ! ($c->desconto_tipo === 'percentual' && (int) $c->desconto_percentual_bp === (int) $bp);
        }

        return $c->desconto_tipo === 'percentual' || $valor !== (int) $c->desconto_centavos;
    }

    /** Subtotal das linhas ativas que aceitam o desconto geral (sem ajuste e de item que aceita desconto). */
    private function baseDoDescontoGeral(Cobranca $c): int
    {
        return (int) $c->itens()->where('excluido_financeiramente', false)->get()
            ->filter(fn (CobrancaItem $l) => $l->elegivelAoDescontoGeral())->sum('subtotal_centavos');
    }

    /** $base = subtotal das linhas elegíveis. O desconto geral exige PIN (checado em quem o grava); aqui só os limites. */
    private function validarDesconto(int $base, int $desconto, ?string $motivo): void
    {
        if ($desconto < 0 || $desconto > $base) {
            throw new RegraDeNegocioException('O desconto geral deve estar entre zero e o valor das linhas que aceitam desconto.');
        }
        if ($desconto > 0 && (trim((string) $motivo) === '' || mb_strlen($motivo) > 200)) {
            throw new RegraDeNegocioException('Informe o motivo do desconto, com até 200 caracteres.');
        }
    }

    private function ratearEstorno(Cobranca $c, array $linhas): array
    {
        $subtotais = [];
        foreach ($linhas as $l) {
            $subtotais[$l['item_id']] = $l['lancada'] * $l['preco_unitario_centavos'] - (int) ($l['desconto_linha_centavos'] ?? 0);
        }
        $elegiveis = $c->itens()->where('excluido_financeiramente', false)->get()->filter(fn (CobrancaItem $l) => $l->elegivelAoDescontoGeral())->pluck('id')->all();
        $liquidos = RateioCobranca::liquidosElegiveis($subtotais, $elegiveis, (int) $c->desconto_centavos);
        if (array_sum($liquidos) !== $c->total_centavos) {
            throw new RegraDeNegocioException('O total pago diverge dos itens. Confira a cobrança antes de estornar.');
        }

        return array_map(fn ($l) => [...$l, 'liquido_linha_centavos' => $liquidos[$l['item_id']]], $linhas);
    }

    private function recalcular(Cobranca $cobranca): Cobranca
    {
        $subtotal = (int) $cobranca->itens()->where('excluido_financeiramente', false)->sum('subtotal_centavos');
        $desconto = (int) $cobranca->desconto_centavos;
        $this->validarDesconto($this->baseDoDescontoGeral($cobranca), $desconto, $cobranca->desconto_motivo);
        $cobranca->total_centavos = $subtotal - $desconto;
        $cobranca->save();

        return $cobranca;
    }
}
