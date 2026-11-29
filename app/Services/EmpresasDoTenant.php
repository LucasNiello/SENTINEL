<?php

namespace App\Services;

use App\Exceptions\RegraDeNegocioException;
use App\Models\CatalogoItem;
use App\Models\EmpresaDoTenant;
use App\Support\Documento;

/**
 * As duas empresas do prédio (clínica no 2º andar, petshop no térreo), por tenant e setor. Quem edita é o dono, no Painel.
 * O recibo e o nome nos e-mails vêm daqui; o Sentinel é o sistema, nunca a empresa.
 */
class EmpresasDoTenant
{
    /** @return array{setor: string, nome_fantasia: string, razao_social: string, cnpj: string, endereco: string, telefone: string, cadastrada: bool} */
    public function doSetor(int $tenantId, string $setor): array
    {
        $e = in_array($setor, CatalogoItem::SETORES, true) ? EmpresaDoTenant::where('tenant_id', $tenantId)->where('setor', $setor)->first() : null;

        return [
            'setor' => $setor,
            'nome_fantasia' => (string) ($e?->nome_fantasia ?? ($setor === 'petshop' ? 'Petshop' : 'Clínica veterinária')),
            'razao_social' => (string) $e?->razao_social,
            'cnpj' => $e?->cnpj === null ? '' : Documento::formatar($e->cnpj),
            'endereco' => (string) $e?->endereco,
            'telefone' => (string) $e?->telefone,
            'cadastrada' => $e !== null,
        ];
    }

    /** Só o nome fantasia (e-mails ao tutor); sem cadastro, o texto padrão do setor. */
    public function nome(int $tenantId, string $setor): string
    {
        return $this->doSetor($tenantId, $setor)['nome_fantasia'];
    }

    /** @param array<string, mixed> $dados */
    public function salvar(int $tenantId, string $setor, array $dados): EmpresaDoTenant
    {
        if (! in_array($setor, CatalogoItem::SETORES, true)) {
            throw new RegraDeNegocioException('O setor deve ser clínica ou petshop.');
        }
        $limpo = fn (string $campo, int $max) => ($v = trim(is_scalar($dados[$campo] ?? null) ? (string) $dados[$campo] : '')) === '' ? null : mb_substr(preg_replace('/[\p{C}]+/u', ' ', $v), 0, $max);
        $nome = $limpo('nome_fantasia', 120);
        if ($nome === null) {
            throw new RegraDeNegocioException('Informe o nome fantasia da empresa.');
        }
        $cnpj = $limpo('cnpj', 18);
        if ($cnpj !== null && Documento::tipo($cnpj) !== 'cnpj') {
            throw new RegraDeNegocioException('O CNPJ não confere: confira os 14 dígitos.');
        }

        return EmpresaDoTenant::updateOrCreate(['tenant_id' => $tenantId, 'setor' => $setor], [
            'nome_fantasia' => $nome, 'razao_social' => $limpo('razao_social', 160), 'cnpj' => $cnpj === null ? null : Documento::formatar($cnpj),
            'endereco' => $limpo('endereco', 200), 'telefone' => $limpo('telefone', 30),
        ]);
    }
}
