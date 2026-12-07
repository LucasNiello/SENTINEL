<?php

namespace App\Services;

use App\Exceptions\RegraDeNegocioException;
use App\Models\Tutor;
use Closure;
use Illuminate\Support\Facades\DB;
use App\Services\Concerns\ExclusaoSegura;
use App\Services\Concerns\FiltroPorNome;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/** Clínica vet: tutores (mesmo padrão do ClienteService, com lixeira). */
class TutorService
{
    use ExclusaoSegura, FiltroPorNome;

    private const CAMPOS = ['nome', 'documento', 'email', 'telefone', 'endereco', 'tipo_pessoa'];

    /** Lixeira (RF08/RF12): relações cujos registros impedem excluir. */
    private const DEPENDENTES = ['pets', 'vendas', 'mensagens'];

    private const PAIS = [];

    public function criar(array $dados, int $tenantId): Tutor
    {
        $this->exigirNome($dados['nome'] ?? null);
        $dados = $this->conferirDocumento($dados);

        return Tutor::create([...Arr::only($dados, self::CAMPOS), 'tenant_id' => $tenantId]);
    }

    /**
     * Cadastro unificado (27/11): o tutor e os pets dele numa transação só, tudo ou nada. Erro de um pet recusa o conjunto e
     * aponta qual ("Pet 2 (Rex): ..."). $aoGravar($registro, $tipo) roda dentro da transação, uma vez por registro (auditoria).
     *
     * @param  array<int, array<string, mixed>>  $pets
     * @return array{tutor: Tutor, pets: array<int, Pet>}
     */
    public function criarComPets(array $dados, array $pets, int $tenantId, ?Closure $aoGravar = null): array
    {
        $this->exigirNome($dados['nome'] ?? null);
        $pets = array_values($pets);
        $chips = [];
        foreach ($pets as $i => $pet) {
            $chip = is_array($pet) ? trim((string) ($pet['microchip'] ?? '')) : '';
            if ($chip !== '') {
                if (isset($chips[$chip])) {
                    throw new RegraDeNegocioException('Pet '.($i + 1).': o microchip repete o do pet '.($chips[$chip] + 1).'.');
                }
                $chips[$chip] = $i;
            }
        }

        return DB::transaction(function () use ($dados, $pets, $tenantId, $aoGravar) {
            $tutor = $this->criar($dados, $tenantId);
            $aoGravar?->__invoke($tutor, 'tutor');
            $gravados = [];
            foreach ($pets as $i => $pet) {
                $pet = is_array($pet) ? array_map(fn ($v) => is_string($v) && trim($v) === '' ? null : $v, $pet) : [];
                if (isset($pet['peso_gramas']) && is_string($pet['peso_gramas']) && preg_match('/^\d+$/',trim($pet['peso_gramas'])) === 1) {
                    $pet['peso_gramas'] = (int) trim($pet['peso_gramas']);
                }
                try {
                    $novo = app(PetService::class)->criar([...$pet, 'tutor_id' => $tutor->id], $tenantId);
                } catch (RegraDeNegocioException $e) {
                    throw new RegraDeNegocioException('Pet '.($i + 1).(isset($pet['nome']) ? " ({$pet['nome']})" : '').': '.$e->getMessage());
                }
                $aoGravar?->__invoke($novo, 'pet');
                $gravados[] = $novo;
            }

            return ['tutor' => $tutor, 'pets' => $gravados];
        });
    }

    /**
     * 29/11: pessoa física confere o CPF; jurídica, o CNPJ (pelos dígitos verificadores) e o documento válido sai formatado.
     * Sem tipo informado (e sem tipo no cadastro) nada é conferido: os cadastros antigos continuam como estão. Documento
     * mascarado ("manter o atual") nunca é gravado como novo.
     *
     * @param  array<string, mixed>  $dados
     * @return array<string, mixed>
     */
    private function conferirDocumento(array $dados, ?Tutor $atual = null): array
    {
        $tipo = $dados['tipo_pessoa'] ?? null;
        if ($tipo !== null && ! in_array($tipo, ['fisica', 'juridica'], true)) {
            throw new RegraDeNegocioException('O tipo de pessoa deve ser física ou jurídica.');
        }
        if (array_key_exists('documento', $dados) && \App\Support\Mascara::mascarado($dados['documento'])) {
            unset($dados['documento']); // valor mascarado = "manter o atual": nunca é gravado
        }
        $confere = function (string $documento, string $tipoPessoa): string {
            $achado = \App\Support\Documento::tipo($documento);
            if ($tipoPessoa === 'juridica' && $achado !== 'cnpj') {
                throw new RegraDeNegocioException('Pessoa jurídica precisa de um CNPJ válido: confira os 14 dígitos.');
            }
            if ($tipoPessoa === 'fisica' && $achado !== 'cpf') {
                throw new RegraDeNegocioException('Pessoa física precisa de um CPF válido: confira os 11 dígitos.');
            }

            return \App\Support\Documento::formatar($documento);
        };

        $temDocumento = array_key_exists('documento', $dados) && $dados['documento'] !== null && trim((string) $dados['documento']) !== '';
        if (! $temDocumento) {
            // Só o tipo mudou: o documento JÁ gravado tem de valer para o tipo novo (PF com CPF virando PJ não passa).
            if ($tipo !== null && $atual !== null && $tipo !== $atual->tipo_pessoa && trim((string) $atual->documento) !== '') {
                $confere((string) $atual->documento, $tipo);
            }

            return $dados;
        }

        // Só se confere o que MUDOU: editar o telefone de um cadastro antigo (CPF fictício) não o trava.
        if ($atual !== null
            && \App\Support\Documento::digitos($dados['documento']) === \App\Support\Documento::digitos((string) $atual->documento)
            && ($tipo === null || $tipo === $atual->tipo_pessoa)) {
            return $dados;
        }

        $achado = \App\Support\Documento::tipo($dados['documento']);
        // Sem tipo informado: o cadastro existente manda (física ou jurídica); na criação, deduz pelo documento válido
        // (CNPJ -> jurídica). Criação com documento inválido e sem tipo segue como antes (cadastros legados não são conferidos).
        $tipo ??= $atual?->tipo_pessoa;
        if ($tipo === null && $achado !== null) {
            $tipo = $achado === 'cnpj' ? 'juridica' : 'fisica';
            $dados['tipo_pessoa'] = $tipo;
        }
        if ($tipo === null) {
            return $dados;
        }
        $dados['documento'] = $confere((string) $dados['documento'], $tipo);

        return $dados;
    }

    /** Registro de outro tenant ou na lixeira: ModelNotFoundException (inexistente). */
    public function atualizar(int $id, array $dados, int $tenantId): Tutor
    {
        $tutor = Tutor::where('tenant_id', $tenantId)->findOrFail($id);

        if (array_key_exists('nome', $dados)) {
            $this->exigirNome($dados['nome']);
        }

        $dados = $this->conferirDocumento($dados, $tutor);
        $tutor->update(Arr::only($dados, self::CAMPOS));

        return $tutor;
    }

    public function localizar(?int $id, ?string $busca, int $tenantId, string $situacao = 'ativo'): Collection
    {
        return Tutor::query()
            ->naSituacao($situacao)
            ->where('tenant_id', $tenantId)
            ->when($id, fn ($query) => $query->whereKey($id), fn ($query) => $this->nomeContem($query, (string) $busca))
            ->limit(6)
            ->get();
    }

    public function buscarPorFiltro(?string $nome, int $tenantId, ?int $id = null): Collection
    {
        return Tutor::query()
            ->where('tenant_id', $tenantId)
            ->when($id, fn ($query) => $query->whereKey($id))
            ->when($nome, fn ($query) => $this->nomeContem($query, $nome))
            ->orderBy('nome')
            ->get();
    }

    /** @return array{bloqueado: bool, motivo?: string} */
    public function excluir(int $id, int $tenantId): array
    {
        return $this->excluirComBloqueio(Tutor::where('tenant_id', $tenantId)->findOrFail($id), self::DEPENDENTES);
    }

    /** @return array{restaurado: bool, motivo?: string} */
    public function restaurarDaLixeira(int $id, int $tenantId, bool $reautenticadoComoAdmin): array
    {
        return $this->restaurar(Tutor::onlyTrashed()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id), $reautenticadoComoAdmin);
    }

    /** @return array{excluido: bool, motivo?: string} */
    public function excluirDefinitivo(int $id, int $tenantId, ?int $autorizadoPor): array
    {
        return $this->excluirDeVez(Tutor::onlyTrashed()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id), $autorizadoPor);
    }

    private function exigirNome(mixed $nome): void
    {
        if (! is_string($nome) || trim($nome) === '') {
            throw new RegraDeNegocioException('Informe o nome do tutor.');
        }
    }
}
