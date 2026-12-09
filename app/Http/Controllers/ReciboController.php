<?php

namespace App\Http\Controllers;

use App\Models\Cobranca;
use App\Models\Estorno;
use App\Models\Venda;
use App\Services\AuditoriaService;
use App\Services\ContextoUsuario;
use App\Services\DetalhesAuditoria;
use App\Services\EmpresasDoTenant;
use App\Services\ResultadosClinica;
use App\Support\Documento;
use App\Support\RateioCobranca;
use Illuminate\Http\Request;

/**
 * Recibo (29/11): comprovante SEM VALOR FISCAL de uma cobrança ou venda PAGA. Cabeçalho = a empresa do setor (cadastrada pelo
 * dono), nunca o Sentinel. Por linha: valor bruto, desconto (R$ e %) e líquido; total; forma de pagamento; data e hora;
 * estorno, se houve. O motivo de mudança de preço NÃO aparece (fica na auditoria). 01/12: o documento é definido na tela de venda (digitado ou do cadastro do
 * cliente) e o recibo só o mostra; o recibo não pergunta nem altera documento. Completo só aqui, mascarado na auditoria.
 * Acesso pela regra de setor (recepção: clínica; atendente e vendedor: petshop; dono: os dois); fora disso, "não encontrado".
 * Tudo é lido do servidor: o navegador só escolhe o número.
 */
class ReciboController extends Controller
{
    public const TOOL_VER = 'ver_recibo';

    public const TOOL_DOCUMENTO = 'documento_do_recibo';

    public function __construct(
        private ContextoUsuario $contexto,
        private AuditoriaService $auditoria,
        private DetalhesAuditoria $detalhes,
        private EmpresasDoTenant $empresas,
    ) {
    }

    public function cobranca(int $id)
    {
        return $this->mostrar('cobranca', $id);
    }

    public function venda(int $id)
    {
        return $this->mostrar('venda', $id);
    }

    /** @return string[] setores que o papel logado enxerga (a regra B); vazio = nenhum. */
    private function setores(string $tipo): array
    {
        return match ($this->contexto->papel()) {
            // 08/12: o veterinário recebe cobrança da clínica, então entrega o recibo dela (venda continua fora).
            'veterinario' => $tipo === 'cobranca' ? ['clinica'] : [],
            'recepcao' => ['clinica'],
            'atendente', 'vendedor' => ['petshop'],
            'dono' => ['clinica', 'petshop'],
            default => [],
        };
    }

    /** A cobrança ou venda PAGA do tenant e do setor do papel; senão null. */
    private function registro(string $tipo, int $id): Cobranca|Venda|null
    {
        $classe = $tipo === 'cobranca' ? Cobranca::class : Venda::class;
        $registro = $classe::query()->where('tenant_id', $this->contexto->tenantId())->whereKey($id)->whereNotNull('pago_em')->first();

        return $registro !== null && in_array((string) $registro->setor, $this->setores($tipo), true) ? $registro : null;
    }

    private function mostrar(string $tipo, int $id)
    {
        abort_unless($this->contexto->dominio() === 'clinica', 404);
        $registro = $this->registro($tipo, $id);
        if ($registro === null) {
            $this->auditar($tipo, $id, 'negado', 'Recibo não encontrado ou fora do setor do papel.', false);
            abort(404);
        }
        $this->auditar($tipo, $id, 'sucesso', 'Recibo aberto.', true);

        return view('recibo', $this->dados($tipo, $registro));
    }

    private function tutorDe(string $tipo, Cobranca|Venda $registro)
    {
        return $tipo === 'cobranca' ? $registro->agendamento?->pet?->tutor : ($registro->tutor ?? $registro->pet?->tutor);
    }

    /** @return array<string, mixed> */
    private function dados(string $tipo, Cobranca|Venda $r): array
    {
        $itens = $r->itens()->when($tipo === 'cobranca', fn ($q) => $q->where('excluido_financeiramente', false))->orderBy('id')->get();
        $subtotais = $itens->pluck('subtotal_centavos', 'id')->map(fn ($v) => (int) $v)->all();
        $geral = (int) $r->desconto_centavos;
        $liquidos = RateioCobranca::liquidosElegiveis($subtotais, $itens->filter(fn ($l) => $l->elegivelAoDescontoGeral())->pluck('id')->all(), $geral);

        $linhas = $itens->map(function ($l) use ($liquidos, $tipo) {
            $individual = (int) $l->desconto_centavos;
            $bruto = (int) $l->subtotal_centavos + $individual;
            $liquido = (int) $liquidos[$l->id];
            $desconto = $bruto - $liquido;

            return ['descricao' => (string) $l->descricao, 'quantidade' => (int) $l->quantidade, 'bruto' => ResultadosClinica::reais($bruto),
                'desconto' => $desconto > 0 ? ResultadosClinica::reais($desconto) : '—',
                'desconto_pct' => $desconto > 0 && $bruto > 0 ? number_format(intdiv($desconto * 10000, $bruto) / 100, 2, ',', '.').'%' : '—',
                'liquido' => ResultadosClinica::reais($liquido), 'bruto_c' => $bruto, 'desconto_c' => $desconto];
        })->all();

        $bruto = array_sum(array_column($linhas, 'bruto_c'));
        $descontoTotal = array_sum(array_column($linhas, 'desconto_c'));
        $estornado = (int) Estorno::query()->where('tenant_id', $r->tenant_id)->where($tipo === 'cobranca' ? 'cobranca_id' : 'venda_id', $r->id)->sum('valor_centavos');
        $tutor = $this->tutorDe($tipo, $r);
        $atendeu = $tipo === 'cobranca' ? $r->agendamento?->profissional?->name : $r->vendedor?->name;
        $fuso = (string) config('app.timezone');
        // 01/12: com cliente cadastrado, o CPF/CNPJ do cadastro já vem na nota; só some se o atendente tirar (grava '').
        $gravado = $r->documento_recibo;
        $docCadastro = $tutor !== null && Documento::tipo((string) $tutor->documento) !== null ? Documento::formatar($tutor->documento) : '';
        $doc = $gravado === null ? $docCadastro : (string) $gravado;
        $origem = $doc === '' ? null : ($gravado === null || Documento::digitos($doc) === Documento::digitos($docCadastro) ? 'cadastro' : 'digitado');

        return [
            'empresa' => $this->empresas->doSetor((int) $r->tenant_id, (string) $r->setor),
            'titulo' => ($tipo === 'cobranca' ? 'Recibo de atendimento nº ' : 'Recibo de venda nº ').$r->id,
            'tipo' => $tipo, 'id' => (int) $r->id,
            'pago_em' => $r->pago_em->setTimezone($fuso)->format('d/m/Y H:i'),
            'forma' => (string) $r->forma_pagamento,
            'cliente' => $tutor?->nome, 'pet' => $tipo === 'cobranca' ? $r->agendamento?->pet?->nome : $r->pet?->nome,
            'atendeu' => $atendeu,
            'documento' => $doc === '' ? null : ['numero' => $doc, 'rotulo' => Documento::tipo($doc) === 'cnpj' ? 'CNPJ' : 'CPF', 'origem' => $origem],
            'linhas' => $linhas,
            'bruto' => ResultadosClinica::reais($bruto), 'desconto_total' => ResultadosClinica::reais($descontoTotal),
            'desconto_total_pct' => $descontoTotal > 0 && $bruto > 0 ? number_format(intdiv($descontoTotal * 10000, $bruto) / 100, 2, ',', '.').'%' : null,
            'total' => ResultadosClinica::reais((int) $r->total_centavos),
            'estornado' => $estornado > 0 ? ResultadosClinica::reais($estornado) : null,
            'liquido_final' => $estornado > 0 ? ResultadosClinica::reais((int) $r->total_centavos - $estornado) : null,
        ];
    }

    private function auditar(string $tipo, int $id, string $resultado, string $mensagem, bool $permitido, string $tool = self::TOOL_VER, string $acao = 'consultar'): void
    {
        $this->detalhes->com(['origem' => 'manual'], fn () => $this->auditoria->registrar(
            tool: $tool, acao: $acao, entidadeTipo: $tipo === 'cobranca' ? 'Cobranca' : 'Venda', entidadeId: $id, parametros: [],
            resultado: $resultado, mensagem: $mensagem, papel: $this->contexto->papel(), permitido: $permitido,
        ));
    }
}
