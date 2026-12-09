<?php

namespace App\Services;

use App\Exceptions\RegraDeNegocioException;
use App\Models\Agendamento;
use App\Models\CatalogoItem;
use App\Models\Pet;
use App\Models\Tutor;
use App\Models\User;
use App\Models\Venda;
use App\Models\VendaItem;
use App\Services\Concerns\ConfereAutorizadorDoSetor;
use App\Services\Concerns\ConfereTenant;
use App\Services\Concerns\EstornoPorItens;
use App\Support\Dinheiro;
use App\Support\RateioCobranca;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Clínica vet: venda avulsa (decisão de 09/11), da loja do petshop ou da clínica. Regras:
 * - qualquer item do catálogo, serviço ou produto, todos do mesmo setor; o estoque só baixa se o item controla estoque;
 * - quem vende depende do setor: clínica = recepção, veterinário ou dono; petshop = vendedor, atendente ou dono;
 * - pode ficar ligada a um atendimento (agendamento) e a um pet, opcionais e do mesmo tenant; o pet é o do
 *   agendamento e o do tutor (sem tutor informado, a venda fica com o tutor do pet);
 * - descrição e preço são cópias do catálogo; total em centavos calculado aqui;
 * - a baixa do estoque acontece na MESMA transação da venda; sem saldo, a venda acontece e o estoque fica negativo
 *   (decisão de 10/11: o card avisa antes do segurar, sem bloquear);
 * - com forma de pagamento, a venda já nasce paga; sem, fica aberta. Cancelar (só aberta) devolve o estoque;
 * - venda PAGA se estorna por itens (T2, resposta E), com a mesma regra da cobrança (EstornoPorItens): parcial fica
 *   paga, com o estornado e o líquido à vista; o estorno que esgota a venda a deixa cancelada.
 */
class VendaService
{
    use ConfereAutorizadorDoSetor, ConfereTenant, EstornoPorItens, \App\Services\Concerns\FiltroPorNome;

    public function __construct(private CatalogoService $catalogo)
    {
    }

    /** Quem vende os itens de cada setor (regra do dado; o RBAC da tool é a lista de papéis dela). */
    private const QUEM_VENDE = ['clinica' => ['recepcao', 'veterinario', 'dono'], 'petshop' => ['vendedor', 'atendente', 'dono']];

    /**
     * @param  array<int, array{catalogo_item_id: mixed, quantidade: int}>  $itens
     * @param  array<int, array<string, mixed>>  $ajustes  29/11: por item do catálogo (catalogo_item_id): preco, preco_motivo, desc_tipo, desc_valor, desc_motivo
     * @param  array{tipo?: mixed, valor?: mixed, motivo?: mixed}|null  $geral  desconto geral (tipo reais|percentual, valor digitado, motivo)
     */
    public function registrar(array $itens, int $vendedorId, ?int $tutorId, ?string $formaPagamento, int $tenantId, ?int $petId = null, ?int $agendamentoId = null,
        array $ajustes = [], ?array $geral = null, ?int $autorizadorId = null, bool $emPrevia = false, ?string $documento = null): Venda
    {
        return DB::transaction(function () use ($itens, $vendedorId, $tutorId, $formaPagamento, $tenantId, $petId, $agendamentoId, $ajustes, $geral, $autorizadorId, $emPrevia, $documento) {
            $vendedor = $this->doTenant(User::class, $vendedorId, $tenantId, 'o vendedor');
            if ($formaPagamento !== null && ! in_array($formaPagamento, ['dinheiro', 'pix', 'cartao'], true)) {
                throw new RegraDeNegocioException('A forma de pagamento deve ser dinheiro, pix ou cartao.');
            }
            ['tutor_id' => $tutorId, 'pet_id' => $petId, 'agendamento_id' => $agendamentoId] = $this->vinculos($tutorId, $petId, $agendamentoId, $tenantId);

            $documentoNota = $this->documentoDaNota($documento);
            $linhas = $this->conferirItens($itens, $tenantId);
            $setor = $linhas[0]['item']->setor;

            if (! in_array($vendedor->papel, self::QUEM_VENDE[$setor], true)) {
                throw new RegraDeNegocioException($setor === 'clinica'
                    ? 'Itens da clínica são vendidos pela recepção, por um veterinário ou pelo dono.'
                    : 'Itens do petshop são vendidos pela loja, pelo banho e tosa ou pelo dono.');
            }

            $venda = Venda::create([
                'setor' => $setor,
                'vendedor_id' => $vendedorId,
                'tutor_id' => $tutorId,
                'pet_id' => $petId,
                'agendamento_id' => $agendamentoId,
                'status' => $formaPagamento === null ? 'aberta' : 'paga',
                'total_centavos' => 0,
                'forma_pagamento' => $formaPagamento,
                'pago_em' => $formaPagamento === null ? null : now(),
                'tenant_id' => $tenantId,
            ]);
            $this->gravarDocumento($venda, $documentoNota, $tutorId, $tenantId);

            // 29/11: ajustes por item do catálogo (nunca por posição: itens repetidos viram uma linha só).
            $ajustesPorItem = [];
            foreach ($ajustes as $a) {
                if (is_array($a) && is_numeric($a['catalogo_item_id'] ?? null)) {
                    $ajustesPorItem[(int) $a['catalogo_item_id']] = $a;
                }
            }

            $subtotal = 0;
            $base = 0; // linhas que aceitam o desconto geral
            foreach ($linhas as ['item' => $item, 'quantidade' => $quantidade]) {
                $baixou = $this->catalogo->baixarEstoque($item, $quantidade, $tenantId); // sem saldo: exceção e rollback de tudo
                $campos = $this->ajusteDaLinha($item, $quantidade, $ajustesPorItem[$item->id] ?? null, $setor, $autorizadorId, $emPrevia, $tenantId);
                $subtotal += $campos['subtotal_centavos'];
                $base += $campos['ajuste'] === 'nenhum' && $campos['aceita_desconto_geral'] ? $campos['subtotal_centavos'] : 0;

                VendaItem::create([
                    'venda_id' => $venda->id,
                    'catalogo_item_id' => $item->id,
                    'descricao' => $item->nome_comercial,
                    'quantidade' => $quantidade,
                    'baixou_estoque' => $baixou,
                    'tenant_id' => $tenantId,
                    ...$campos,
                ]);
            }

            $descontoGeral = $this->descontoGeral($geral, $base, $setor, $autorizadorId, $emPrevia, $tenantId);
            $venda->forceFill(['total_centavos' => $subtotal - $descontoGeral['centavos'], 'desconto_centavos' => $descontoGeral['centavos'],
                'desconto_motivo' => $descontoGeral['motivo'], 'desconto_tipo' => $descontoGeral['tipo'],
                'desconto_percentual_bp' => $descontoGeral['bp'], 'desconto_autorizado_por' => $descontoGeral['autorizado_por']])->save();

            return $venda;
        });
    }

    /**
     * Só leitura, para o card antes do segurar: as linhas e o total que a venda teria AGORA (preço de agora,
     * mesmas regras). Roda o registrar() de verdade numa transação desfeita no fim: a prévia nunca diverge da
     * regra e nada fica gravado (nem a baixa de estoque). Recusa: RegraDeNegocioException com a frase.
     *
     * @return array{setor: string, linhas: array<int, array{descricao: string, quantidade: int, subtotal_centavos: int}>, total_centavos: int, avisos: string[]}
     */
    public function previa(array $itens, int $vendedorId, ?int $tutorId, int $tenantId, ?int $petId = null, ?int $agendamentoId = null, array $ajustes = [], ?array $geral = null, ?string $documento = null): array
    {
        DB::beginTransaction();

        try {
            // Em prévia o PIN não é cobrado (nada é gravado); a pergunta "precisa de PIN?" é exigePinNaVenda.
            $venda = $this->registrar($itens, $vendedorId, $tutorId, null, $tenantId, $petId, $agendamentoId, $ajustes, $geral, null, true, $documento);
            $linhas = $venda->itens()->orderBy('id')->get();
            $descontoLinhas = (int) $linhas->sum('desconto_centavos');

            return [
                'setor' => $venda->setor,
                'linhas' => $linhas->map(fn (VendaItem $l) => ['descricao' => $l->descricao, 'quantidade' => $l->quantidade, 'subtotal_centavos' => $l->subtotal_centavos,
                    'catalogo_item_id' => $l->catalogo_item_id, 'preco_unitario_centavos' => $l->preco_unitario_centavos, 'ajuste' => $l->ajuste])->all(),
                'bruto_centavos' => (int) $linhas->sum('subtotal_centavos') + $descontoLinhas,
                'desconto_linhas_centavos' => $descontoLinhas,
                'desconto_geral_centavos' => (int) $venda->desconto_centavos,
                'total_centavos' => $venda->total_centavos,
                // Lido antes do rollBack: o saldo que a venda deixaria.
                'avisos' => $this->catalogo->avisosDeSaldoNegativo($venda->itens()->pluck('catalogo_item_id')->all(), $tenantId),
            ];
        } finally {
            DB::rollBack();
        }
    }

    /** "12,50" ou "12.5" em reais -> centavos; null se não for um valor positivo (até duas casas). */
    private function centavosDoTexto(string $texto, bool $aceitaZero = false): ?int
    {
        $texto = trim($texto);
        if (preg_match('/^\d{1,9}([,.]\d{1,2})?$/', $texto) !== 1) {
            return null;
        }
        $centavos = Dinheiro::paraCentavos($texto);

        return ($centavos > 0 || $aceitaZero) && $centavos <= 100_000_000 ? $centavos : null;
    }

    /**
     * 29/11: o que a linha da venda leva (preço copiado, ajuste, desconto individual). Só na criação, nunca por edição:
     * preço diferente do catálogo (para mais ou para menos) exige PIN e motivo; desconto individual vai até 10% sem PIN e,
     * acima, com PIN; um ajuste por linha; item que não aceita desconto não recebe desconto.
     *
     * @param  array<string, mixed>|null  $a
     * @return array<string, mixed>
     */
    private function ajusteDaLinha(CatalogoItem $item, int $quantidade, ?array $a, string $setor, ?int $autorizadorId, bool $emPrevia, int $tenantId): array
    {
        $preco = (int) $item->preco_centavos;
        $bruto = $preco * $quantidade;
        $linha = ['preco_unitario_centavos' => $preco, 'subtotal_centavos' => $bruto, 'ajuste' => 'nenhum', 'aceita_desconto_geral' => (bool) $item->permite_desconto,
            'preco_original_centavos' => null, 'preco_motivo' => null, 'preco_autorizado_por' => null, 'desconto_tipo' => null,
            'desconto_percentual_bp' => null, 'desconto_centavos' => 0, 'desconto_motivo' => null, 'desconto_autorizado_por' => null];
        if ($a === null) {
            return $linha;
        }
        $texto = fn (string $k) => is_scalar($a[$k] ?? null) ? trim((string) $a[$k]) : '';
        $precisaPin = function () use ($autorizadorId, $emPrevia, $setor, $tenantId, $item) {
            if ($emPrevia) {
                return;
            }
            if ($autorizadorId === null) {
                throw new RegraDeNegocioException("{$item->nome_comercial}: mudar o preço ou dar desconto acima de 10% exige o PIN de um supervisor ou do dono.");
            }
            $this->conferirAutorizadorDoSetor($setor, $autorizadorId, $tenantId);
        };

        $novo = $texto('preco') === '' ? null : $this->centavosDoTexto($texto('preco'));
        if ($texto('preco') !== '' && $novo === null) {
            throw new RegraDeNegocioException("Informe o preço de {$item->nome_comercial} em reais, maior que zero, com até duas casas decimais.");
        }
        $temDesconto = $texto('desc_valor') !== '' && $this->centavosDoTexto($texto('desc_valor'), aceitaZero: true) !== 0;
        if ($novo !== null && $novo !== $preco) {
            if ($temDesconto) {
                throw new RegraDeNegocioException("{$item->nome_comercial}: um ajuste por linha (preço alterado ou desconto, não os dois).");
            }
            $motivo = $texto('preco_motivo');
            if ($motivo === '' || mb_strlen($motivo) > 200) {
                throw new RegraDeNegocioException("Informe o motivo da mudança de preço de {$item->nome_comercial}, com até 200 caracteres.");
            }
            $precisaPin();

            return [...$linha, 'preco_unitario_centavos' => $novo, 'subtotal_centavos' => $novo * $quantidade, 'ajuste' => 'preco', 'preco_original_centavos' => $preco,
                'preco_motivo' => $motivo, 'preco_autorizado_por' => $emPrevia ? null : $autorizadorId];
        }
        if (! $temDesconto) {
            if ($texto('desc_valor') !== '' && $this->centavosDoTexto($texto('desc_valor'), aceitaZero: true) === null) {
                throw new RegraDeNegocioException("Informe o desconto de {$item->nome_comercial} com até duas casas decimais.");
            }

            return $linha;
        }
        if (! $item->permite_desconto) {
            throw new RegraDeNegocioException("{$item->nome_comercial} não aceita desconto.");
        }
        $digitado = $this->centavosDoTexto($texto('desc_valor'), aceitaZero: true);
        if ($digitado === null) {
            throw new RegraDeNegocioException("Informe o desconto de {$item->nome_comercial} com até duas casas decimais.");
        }
        $tipo = $texto('desc_tipo') === '' ? 'reais' : $texto('desc_tipo');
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
            throw new RegraDeNegocioException("O desconto de {$item->nome_comercial} não pode passar do valor da linha.");
        }
        $motivo = $texto('desc_motivo');
        if ($motivo === '' || mb_strlen($motivo) > 200) {
            throw new RegraDeNegocioException("Informe o motivo do desconto de {$item->nome_comercial}, com até 200 caracteres.");
        }
        $acima = $tipo === 'percentual' ? $bp > 1000 : $centavos > intdiv($bruto, 10);
        if ($acima) {
            $precisaPin();
        }

        return [...$linha, 'subtotal_centavos' => $bruto - $centavos, 'ajuste' => 'desconto', 'desconto_tipo' => $tipo, 'desconto_percentual_bp' => $bp,
            'desconto_centavos' => $centavos, 'desconto_motivo' => $motivo, 'desconto_autorizado_por' => $acima && ! $emPrevia ? $autorizadorId : null];
    }

    /**
     * Desconto geral da venda: sempre com PIN, sem teto além da base (linhas sem ajuste e que aceitam desconto), motivo obrigatório.
     *
     * @return array{centavos: int, motivo: ?string, tipo: ?string, bp: ?int, autorizado_por: ?int}
     */
    private function descontoGeral(?array $geral, int $base, string $setor, ?int $autorizadorId, bool $emPrevia, int $tenantId): array
    {
        $nenhum = ['centavos' => 0, 'motivo' => null, 'tipo' => null, 'bp' => null, 'autorizado_por' => null];
        $texto = is_array($geral) && is_scalar($geral['valor'] ?? null) ? trim((string) $geral['valor']) : '';
        if ($texto === '') {
            return $nenhum;
        }
        $digitado = $this->centavosDoTexto($texto, aceitaZero: true);
        if ($digitado === null) {
            throw new RegraDeNegocioException('Informe um desconto não negativo com até duas casas decimais.');
        }
        if ($digitado === 0) {
            return $nenhum;
        }
        $tipo = is_scalar($geral['tipo'] ?? null) && (string) $geral['tipo'] !== '' ? (string) $geral['tipo'] : 'reais';
        if (! in_array($tipo, ['reais', 'percentual'], true)) {
            throw new RegraDeNegocioException('O tipo de desconto deve ser reais ou percentual.');
        }
        $bp = null;
        $centavos = $digitado;
        if ($tipo === 'percentual') {
            if ($digitado > 10000) {
                throw new RegraDeNegocioException('O desconto não pode passar de 100%.');
            }
            $bp = $digitado;
            $centavos = RateioCobranca::proporcao($base, $digitado, 10000);
        }
        if ($base <= 0) {
            throw new RegraDeNegocioException('Nenhuma linha da venda aceita o desconto geral (todas têm ajuste ou não aceitam desconto).');
        }
        $motivo = is_scalar($geral['motivo'] ?? null) ? trim((string) $geral['motivo']) : '';
        if ($motivo === '' || mb_strlen($motivo) > 200) {
            throw new RegraDeNegocioException('Informe o motivo do desconto geral, com até 200 caracteres.');
        }
        if ($centavos > $base) {
            throw new RegraDeNegocioException('O desconto geral deve estar entre zero e o valor das linhas que aceitam desconto.');
        }
        if (! $emPrevia) {
            if ($autorizadorId === null) {
                throw new RegraDeNegocioException('O desconto geral exige o PIN de um supervisor ou do dono.');
            }
            $this->conferirAutorizadorDoSetor($setor, $autorizadorId, $tenantId);
        }

        return ['centavos' => $centavos, 'motivo' => $motivo, 'tipo' => $tipo, 'bp' => $bp, 'autorizado_por' => $emPrevia ? null : $autorizadorId];
    }

    /**
     * O Confirmar desta venda precisa do PIN? Sim se algum preço difere do catálogo, se algum desconto individual passa de
     * 10% da linha ou se há desconto geral. Só leitura; entrada inválida: não pede (a gravação recusa com a frase certa).
     *
     * @param  array<int, array<string, mixed>>  $itens
     * @param  array<int, array<string, mixed>>  $ajustes
     */
    public function exigePinNaVenda(array $itens, array $ajustes, ?array $geral, int $tenantId): bool
    {
        $quantidades = [];
        foreach ($itens as $l) {
            if (is_array($l) && is_numeric($l['catalogo_item_id'] ?? null) && is_numeric($l['quantidade'] ?? null)) {
                $quantidades[(int) $l['catalogo_item_id']] = ($quantidades[(int) $l['catalogo_item_id']] ?? 0) + (int) $l['quantidade'];
            }
        }
        $texto = fn (array $a, string $k) => is_scalar($a[$k] ?? null) ? trim((string) $a[$k]) : '';
        if (is_array($geral) && ($digitado = $this->centavosDoTexto($texto($geral, 'valor'), aceitaZero: true)) !== null && $digitado > 0) {
            return true;
        }
        foreach ($ajustes as $a) {
            if (! is_array($a) || ! isset($quantidades[(int) ($a['catalogo_item_id'] ?? 0)])) {
                continue;
            }
            $item = CatalogoItem::where('tenant_id', $tenantId)->find((int) $a['catalogo_item_id']);
            if ($item === null) {
                continue;
            }
            $quantidade = $quantidades[$item->id];
            $bruto = (int) $item->preco_centavos * $quantidade;
            $preco = $texto($a, 'preco') === '' ? null : $this->centavosDoTexto($texto($a, 'preco'));
            if ($preco !== null && $preco !== (int) $item->preco_centavos) {
                return true;
            }
            $digitado = $texto($a, 'desc_valor') === '' ? null : $this->centavosDoTexto($texto($a, 'desc_valor'), aceitaZero: true);
            if ($digitado === null || $digitado === 0) {
                continue;
            }
            $tipo = $texto($a, 'desc_tipo') === 'percentual' ? 'percentual' : 'reais';
            if ($tipo === 'percentual' ? ($digitado > 1000 && $digitado <= 10000) : $digitado > intdiv($bruto, 10)) {
                return true;
            }
        }

        return false;
    }


    /** CPF/CNPJ digitado na tela de venda: vazio = nenhum; o que veio é conferido pelos dígitos e fica formatado. */
    private function documentoDaNota(?string $documento): ?string
    {
        $documento = $documento === null ? '' : trim($documento);
        if ($documento === '') {
            return null;
        }
        if (\App\Support\Documento::tipo($documento) === null) {
            throw new RegraDeNegocioException('O CPF ou CNPJ não confere: confira os dígitos.');
        }

        return \App\Support\Documento::formatar($documento);
    }

    /**
     * 01/12: o documento vai para a nota (documento_recibo). Só com cliente cadastrado E sem documento no cadastro ele também é salvo
     * lá, para as próximas vendas; sem cliente, nunca (cliente aleatório). Cadastro que já tem documento não é alterado.
     */
    private function gravarDocumento(Venda $venda, ?string $documento, ?int $tutorId, int $tenantId): void
    {
        if ($documento === null) {
            return;
        }
        $venda->forceFill(['documento_recibo' => $documento])->save();
        if ($tutorId === null) {
            return;
        }
        $tutor = Tutor::query()->where('tenant_id', $tenantId)->find($tutorId);
        if ($tutor !== null && trim((string) $tutor->documento) === '') {
            $tutor->forceFill(['documento' => $documento, 'tipo_pessoa' => \App\Support\Documento::tipo($documento) === 'cnpj' ? 'juridica' : 'fisica'])->save();
        }
    }

    /**
     * Tutor, pet e agendamento da venda: todos do tenant e coerentes entre si (o pet é o do agendamento e o do
     * tutor). Sem tutor informado, vale o tutor do pet; sem pet, o pet do agendamento.
     *
     * @return array{tutor_id: ?int, pet_id: ?int, agendamento_id: ?int}
     */
    private function vinculos(?int $tutorId, ?int $petId, ?int $agendamentoId, int $tenantId): array
    {
        $agendamento = $agendamentoId === null ? null : $this->doTenant(Agendamento::class, $agendamentoId, $tenantId, 'o atendimento');
        if ($agendamento !== null) {
            if ($petId !== null && $petId !== $agendamento->pet_id) {
                throw new RegraDeNegocioException('O pet informado não é o do atendimento.');
            }
            $petId = $agendamento->pet_id;
        }

        $pet = $petId === null ? null : $this->doTenant(Pet::class, $petId, $tenantId, 'o pet');
        if ($pet !== null) {
            if ($pet->inativado_em !== null) {
                throw new RegraDeNegocioException("{$pet->nome} está arquivado: reative o cadastro antes de vender.");
            }
            if ($tutorId !== null && $tutorId !== $pet->tutor_id) {
                throw new RegraDeNegocioException('O pet informado é de outro tutor.');
            }
            $tutorId = $pet->tutor_id;
        }

        if ($tutorId !== null) {
            $this->doTenant(Tutor::class, $tutorId, $tenantId, 'o tutor');
        }

        return ['tutor_id' => $tutorId, 'pet_id' => $petId, 'agendamento_id' => $agendamento?->id];
    }

    /**
     * 09/12 (Lucas): banho e tosa realizado é serviço do petshop, pago no balcão ou no cartão na entrega do animal: vira
     * Venda "a receber" (não Cobrança) e aparece em Vendas. O vendedor é o profissional do atendimento.
     */
    public function registrarDoAtendimento(int $agendamentoId, int $tenantId): Venda
    {
        return DB::transaction(function () use ($agendamentoId, $tenantId) {
            $agendamento = Agendamento::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($agendamentoId);
            if ($agendamento->setor !== 'petshop') {
                throw new RegraDeNegocioException('Só o atendimento do petshop vira venda.');
            }
            if ($agendamento->status !== 'realizado') {
                throw new RegraDeNegocioException("O agendamento está {$agendamento->status}: só o realizado é cobrado.");
            }
            if (Venda::where('tenant_id', $tenantId)->where('agendamento_id', $agendamento->id)->where('status', '!=', 'cancelada')->exists()) {
                throw new RegraDeNegocioException('Este agendamento já tem uma venda.');
            }

            return $this->registrar([['catalogo_item_id' => $agendamento->catalogo_item_id, 'quantidade' => 1]],
                (int) $agendamento->profissional_id, null, null, $tenantId, null, $agendamento->id);
        });
    }

    /** @param  string[]|null  $setores  quando dado, só vendas desses setores (null = sem restrição) */
    public function registrarPagamento(int $id, string $formaPagamento, int $tenantId, ?array $setores = null): Venda
    {
        return DB::transaction(function () use ($id, $formaPagamento, $tenantId, $setores) {
            $venda = Venda::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id);
            $this->exigirSetor($venda, $setores);

            if ($venda->status !== 'aberta') {
                throw new RegraDeNegocioException('Só uma venda aberta pode ser paga (esta está '.$venda->status.').');
            }
            if (! in_array($formaPagamento, ['dinheiro', 'pix', 'cartao'], true)) {
                throw new RegraDeNegocioException('A forma de pagamento deve ser dinheiro, pix ou cartao.');
            }

            $venda->update(['status' => 'paga', 'forma_pagamento' => $formaPagamento, 'pago_em' => now()]);

            return $venda;
        });
    }

    /** Venda de outro setor é "inexistente" para quem só vê um setor. */
    private function exigirSetor(Venda $venda, ?array $setores): void
    {
        if ($setores !== null && ! in_array((string) $venda->setor, $setores, true)) {
            throw (new \Illuminate\Database\Eloquent\ModelNotFoundException)->setModel(Venda::class, [$venda->id]);
        }
    }

    /** Só venda aberta; o estoque de cada item volta na mesma transação. */
    public function cancelar(int $id, int $tenantId, ?array $setores = null): Venda
    {
        return DB::transaction(function () use ($id, $tenantId, $setores) {
            $venda = Venda::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id);
            $this->exigirSetor($venda, $setores);

            if ($venda->status !== 'aberta') {
                throw new RegraDeNegocioException('Só uma venda aberta pode ser cancelada (esta está '.$venda->status.').');
            }

            // Volta só o que a linha de fato baixou (registro da venda), não o que o catálogo diz hoje.
            foreach ($venda->itens()->where('baixou_estoque', true)->orderBy('catalogo_item_id')->get() as $linha) {
                $this->catalogo->devolverEstoque($linha->catalogo_item_id, $linha->quantidade, $tenantId);
            }

            $venda->update(['status' => 'cancelada']);

            return $venda;
        });
    }

    /**
     * T2: estorno por itens de uma venda PAGA (modo "tudo" ou "itens"; a venda não tem item de prontuário, então
     * "tudo_menos_prontuario" é o mesmo que "tudo"). A conferência do PIN fica no card; sem ela, nada muda. Venda e
     * linhas travadas; tudo ou nada.
     *
     * @param  array<int, array{item_id: mixed, quantidade: mixed}>  $itens
     */
    public function estornar(int $vendaId, string $motivo, int $solicitanteId, int $autorizadorId, int $tenantId, bool $autorizacaoConferida, string $modo = 'tudo', array $itens = [], ?array $planoRevisado = null): Venda
    {
        return DB::transaction(function () use ($vendaId, $motivo, $solicitanteId, $autorizadorId, $tenantId, $autorizacaoConferida, $modo, $itens, $planoRevisado) {
            $venda = Venda::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($vendaId);

            if (! $autorizacaoConferida) {
                throw new RegraDeNegocioException('O estorno precisa da confirmação de quem autoriza (PIN do supervisor do setor ou do dono).');
            }
            if ($venda->status !== 'paga') {
                throw new RegraDeNegocioException('Só uma venda paga é estornada (esta está '.$venda->status.'); a aberta é cancelada.');
            }

            [$motivo, $solicitante, $autorizador] = $this->conferirQuemEstorna($venda->setor, $motivo, $solicitanteId, $autorizadorId, $tenantId, 'venda');
            $plano = $this->planoDaVenda($venda, $modo, $itens, travar: true);
            \App\Support\PlanoEstorno::conferir($plano, $planoRevisado);

            $estorno = $this->gravarEstorno('venda_id', $venda->id, $plano, $motivo, $solicitante->id, $autorizador->id, $tenantId);
            if ($plano['esgota']) {
                $venda->update(['status' => 'cancelada']);
            }
            app(\App\Services\DetalhesAuditoria::class)->anotar('valores_anteriores', $this->auditoriaDoEstorno($estorno, $plano));

            return $venda;
        });
    }

    /**
     * Só leitura, para o card: o que o estorno levaria AGORA (linhas, valor, já estornado, líquido). Venda de outro
     * tenant: ModelNotFoundException; não paga, modo ou itens inválidos: RegraDeNegocioException.
     */
    public function planoDoEstorno(int $vendaId, string $modo, array $itens, int $tenantId): array
    {
        $venda = Venda::where('tenant_id', $tenantId)->findOrFail($vendaId);
        if ($venda->status !== 'paga') {
            throw new RegraDeNegocioException('Só uma venda paga é estornada (esta está '.$venda->status.').');
        }

        return $this->planoDaVenda($venda, $modo, $itens, travar: false);
    }

    /** As linhas da venda paga com o que já foi estornado e o que resta (para o editor do card). */
    public function linhasParaEstornar(int $vendaId, int $tenantId): array
    {
        $venda = Venda::where('tenant_id', $tenantId)->where('status', 'paga')->findOrFail($vendaId);

        return $this->ratearEstornoDaVenda($venda, $this->linhasDoEstorno('venda_id', $venda->id, $tenantId, $venda->itens()->orderBy('id')->get()));
    }

    /**
     * 29/11: o líquido de cada linha depois dos descontos (individual da linha e geral, este só nas linhas elegíveis), no mesmo
     * rateio da cobrança; a soma tem de fechar no total pago, ao centavo. Venda sem desconto: o líquido é preço x quantidade.
     *
     * @param  array<int, array<string, mixed>>  $linhas  de linhasDoEstorno()
     * @return array<int, array<string, mixed>>
     */
    private function ratearEstornoDaVenda(Venda $venda, array $linhas): array
    {
        $subtotais = [];
        foreach ($linhas as $l) {
            $subtotais[$l['item_id']] = $l['lancada'] * $l['preco_unitario_centavos'] - (int) ($l['desconto_linha_centavos'] ?? 0);
        }
        $elegiveis = $venda->itens()->get()->filter(fn (VendaItem $l) => $l->elegivelAoDescontoGeral())->pluck('id')->all();
        $liquidos = RateioCobranca::liquidosElegiveis($subtotais, $elegiveis, (int) $venda->desconto_centavos);
        if (array_sum($liquidos) !== (int) $venda->total_centavos) {
            throw new RegraDeNegocioException('O total pago diverge dos itens. Confira a venda antes de estornar.');
        }

        return array_map(fn ($l) => [...$l, 'liquido_linha_centavos' => $liquidos[$l['item_id']]], $linhas);
    }

    private function planoDaVenda(Venda $venda, string $modo, array $itens, bool $travar): array
    {
        $consulta = $venda->itens()->orderBy('id');
        $linhas = $this->linhasDoEstorno('venda_id', $venda->id, $venda->tenant_id, ($travar ? $consulta->lockForUpdate() : $consulta)->get(), $travar);
        $linhas = $this->ratearEstornoDaVenda($venda, $linhas);
        $escolha = $this->escolherDoEstorno($linhas, $modo === 'tudo_menos_prontuario' ? 'tudo' : $modo, $itens, 'venda');

        return $this->planoDoEstornoDe($linhas, $escolha, (int) $venda->total_centavos);
    }

    /**
     * Vendas do tenant, mais novas primeiro, com o tutor, o pet e o estornado (soma dos estornos). Até 100.
     */
    public function buscarPorFiltro(?string $status, ?string $setor, int $tenantId, ?int $id = null, ?array $recorte = null): Collection
    {
        return $this->consultaDeVendas($tenantId)
            ->when($status, fn ($query) => $query->where('vendas.status', $status))
            ->when($setor, fn ($query) => $query->where('vendas.setor', $setor))
            ->when($id, fn ($query) => $query->where('vendas.id', $id))
            // 08/12: busca e período da tela (RecorteDaTela). Período = a data mostrada (pagamento ou registro). Sem recorte, 100.
            ->when($recorte['busca'] ?? null, fn ($query, $busca) => $this->buscarNaTela($query, $busca, 'vendas.id', ['tutores.nome', 'pets.nome']))
            ->when($recorte['de'] ?? null, fn ($query, $de) => $query->whereRaw('date(coalesce(vendas.pago_em, vendas.created_at)) >= ?', [$de]))
            ->when($recorte['ate'] ?? null, fn ($query, $ate) => $query->whereRaw('date(coalesce(vendas.pago_em, vendas.created_at)) <= ?', [$ate]))
            ->orderByDesc('vendas.id')
            ->when($recorte === null, fn ($query) => $query->limit(100))
            ->get();
    }

    /**
     * Acha a venda por id ou pelo nome do tutor ou do pet, só no tenant e só nos status dados (estornar: paga). Até 6,
     * para o agente saber se ficou ambíguo.
     *
     * @param  string[]  $status
     */
    public function localizar(?int $id, ?string $busca, int $tenantId, array $status, ?array $setores = null): Collection
    {
        $busca = trim((string) $busca);

        return $this->consultaDeVendas($tenantId)
            ->whereIn('vendas.status', $status)
            ->when($setores !== null, fn ($query) => $query->whereIn('vendas.setor', $setores))
            ->when($id, fn ($query) => $query->where('vendas.id', $id), fn ($query) => $query->where(fn ($q) => $q
                ->where('tutores.nome', 'like', '%'.addcslashes($busca, '%_\\').'%')
                ->orWhere('pets.nome', 'like', '%'.addcslashes($busca, '%_\\').'%')))
            ->orderByDesc('vendas.id')
            ->limit(6)
            ->get();
    }

    private function consultaDeVendas(int $tenantId): \Illuminate\Database\Eloquent\Builder
    {
        return Venda::query()
            ->leftJoin('tutores', 'tutores.id', '=', 'vendas.tutor_id')
            ->leftJoin('pets', 'pets.id', '=', 'vendas.pet_id')
            ->where('vendas.tenant_id', $tenantId)
            ->select(['vendas.*', 'tutores.nome as tutor', 'pets.nome as pet'])
            // 29/11: soma dos descontos individuais das linhas (bruto e % da lista)
            ->selectSub(fn ($q) => $q->from('venda_itens')->whereColumn('venda_itens.venda_id', 'vendas.id')->where('venda_itens.tenant_id', $tenantId)
                ->selectRaw('coalesce(sum(desconto_centavos), 0)'), 'desconto_linhas_centavos')
            ->selectSub(fn ($q) => $q->from('estornos')->whereColumn('estornos.venda_id', 'vendas.id')->where('estornos.tenant_id', $tenantId)
                ->selectRaw('coalesce(sum(valor_centavos), 0)'), 'estornado_centavos');
    }

    /**
     * Itens repetidos são somados (uma linha por item). Travados até o commit.
     *
     * @return array<int, array{item: CatalogoItem, quantidade: int}>
     */
    private function conferirItens(array $itens, int $tenantId): array
    {
        if ($itens === []) {
            throw new RegraDeNegocioException('A venda precisa de pelo menos um item.');
        }

        $quantidades = [];
        foreach ($itens as $linha) {
            $id = $this->idValido($linha['catalogo_item_id'] ?? null) ?? throw new RegraDeNegocioException('Não encontrei o item do catálogo.');
            $quantidades[$id] = ($quantidades[$id] ?? 0) + $this->quantidadeValida($linha['quantidade'] ?? null);
        }

        // Trava sempre na ordem do id: duas vendas com os mesmos itens em ordens diferentes não se travam (deadlock).
        ksort($quantidades);

        $linhas = [];
        foreach ($quantidades as $id => $quantidade) {
            $item = CatalogoItem::where('tenant_id', $tenantId)->lockForUpdate()->find($id)
                ?? throw new RegraDeNegocioException("Não encontrei o item do catálogo #{$id}.");

            if ($item->inativado_em !== null) {
                throw new RegraDeNegocioException("{$item->nome_comercial} está arquivado e não pode ser vendido. Reative o item antes.");
            }

            $linhas[] = ['item' => $item, 'quantidade' => $quantidade];
        }

        if (count(array_unique(array_map(fn (array $l) => $l['item']->setor, $linhas))) > 1) {
            throw new RegraDeNegocioException('Uma venda é de um setor só: separe os itens da loja e os da farmácia.');
        }

        return $linhas;
    }
}
