<?php

namespace App\Services;

use App\Exceptions\RegraDeNegocioException;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Concerns\ConfereTenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HarasVet (01/12/2026): a equipe (tabela users) cadastrada pela tela /supervisao. O dono e o Administrador têm o mesmo
 * poder aqui (decisão do Lucas), com estas travas: ninguém mexe na própria conta, ninguém mexe na do dono, e a conta de um
 * Administrador (e a criação de um) é só do dono. Papel, tenant e "quem" vêm do servidor, nunca do corpo.
 *
 * Ciclo: ativo (conta ligada/desligada) -> arquivado (conta desligada e escondida da lista, sem prazo, pode desarquivar)
 * -> excluído (lixeira de 90 dias; restaurar ou excluir de vez; o comando diário apaga o vencido que não tem vínculo).
 * A senha provisória sai UMA vez, para quem cadastrou; só o hash é guardado.
 */
class EquipeService
{
    use ConfereTenant;

    /** Papéis que o dono e o Administrador cadastram; o 'admin' só o dono (ver papeisDoGestor). */
    public const PAPEIS_DA_EQUIPE = ['atendente', 'vendedor', 'recepcao', 'veterinario'];

    private const ALFABETO_SENHA = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';

    public const SITUACOES = ['ativos', 'arquivados', 'excluidos'];

    /** @return string[] */
    public function papeisDoGestor(User $gestor): array
    {
        $papeis = self::PAPEIS_DA_EQUIPE;
        if ($gestor->papel === 'dono') {
            $papeis[] = 'admin';
        }

        return array_values(array_intersect($papeis, (array) config('sentinel.papeis', [])));
    }

    /**
     * A equipe do tenant, na situação pedida. Nunca o hash, a senha nem o PIN; só se tem PIN.
     *
     * @return Collection<int, User>
     */
    public function listar(string $situacao, int $tenantId): Collection
    {
        $consulta = User::query()->where('tenant_id', $tenantId);

        $consulta = match ($situacao) {
            'arquivados' => $consulta->whereNotNull('arquivado_em'),
            'excluidos' => $consulta->onlyTrashed(),
            default => $consulta->whereNull('arquivado_em'),
        };

        return $consulta->orderBy('name')->get();
    }

    /** @return array{usuario: User, senha: string} */
    public function criar(array $dados, int $gestorId, int $tenantId): array
    {
        return DB::transaction(function () use ($dados, $gestorId, $tenantId) {
            $gestor = $this->gestor($gestorId, $tenantId);
            $campos = $this->conferirCampos($dados, null, $gestor, $tenantId);
            $senha = $this->senhaProvisoria();

            $usuario = User::create([...$campos, 'password' => $senha, 'tenant_id' => $tenantId]);
            $usuario->forceFill(['trocar_senha' => true])->save();

            return ['usuario' => $usuario, 'senha' => $senha];
        });
    }

    public function editar(int $usuarioId, array $dados, int $gestorId, int $tenantId): User
    {
        return DB::transaction(function () use ($usuarioId, $dados, $gestorId, $tenantId) {
            $gestor = $this->gestor($gestorId, $tenantId);
            $alvo = $this->alvo($usuarioId, $gestor, $tenantId);
            $campos = $this->conferirCampos($dados, $alvo, $gestor, $tenantId);

            // Trocar o papel zera o setor de supervisor e o PIN (User::booted); a conta não fica autorizando com o que tinha.
            // 07/12: o telefone não é preenchível em massa (User::Fillable); só entra aqui, quando a ficha o manda.
            $alvo->fill(array_diff_key($campos, ['telefone' => true]));
            if (array_key_exists('telefone', $campos)) {
                $alvo->forceFill(['telefone' => $campos['telefone']]);
            }
            $alvo->save();

            return $alvo;
        });
    }

    /** Senha provisória nova; derruba as sessões abertas da pessoa. Devolve o texto UMA vez. */
    public function redefinirSenha(int $usuarioId, int $gestorId, int $tenantId): array
    {
        return DB::transaction(function () use ($usuarioId, $gestorId, $tenantId) {
            $gestor = $this->gestor($gestorId, $tenantId);
            $alvo = $this->alvo($usuarioId, $gestor, $tenantId);
            $senha = $this->senhaProvisoria();

            $alvo->forceFill(['password' => $senha, 'remember_token' => null, 'trocar_senha' => true])->save();
            $this->derrubarSessoes($alvo);

            return ['usuario' => $alvo, 'senha' => $senha];
        });
    }

    public function arquivar(int $usuarioId, int $gestorId, int $tenantId): User
    {
        return DB::transaction(function () use ($usuarioId, $gestorId, $tenantId) {
            $gestor = $this->gestor($gestorId, $tenantId);
            $alvo = $this->alvo($usuarioId, $gestor, $tenantId);
            if ($alvo->arquivado_em !== null) {
                throw new RegraDeNegocioException("{$alvo->name} já está arquivado.");
            }

            $this->desligar($alvo, ['arquivado_em' => now()]);

            return $alvo;
        });
    }

    /** Volta à lista com a conta DESLIGADA: quem liga é o dono ou o Administrador, de propósito (o PIN e o setor não voltam). */
    public function desarquivar(int $usuarioId, int $gestorId, int $tenantId): User
    {
        return DB::transaction(function () use ($usuarioId, $gestorId, $tenantId) {
            $gestor = $this->gestor($gestorId, $tenantId);
            $alvo = $this->alvo($usuarioId, $gestor, $tenantId);
            if ($alvo->arquivado_em === null) {
                throw new RegraDeNegocioException("{$alvo->name} não está arquivado.");
            }
            $alvo->forceFill(['arquivado_em' => null])->save();

            return $alvo;
        });
    }

    /** Vai para a lixeira (90 dias). Conta desligada, sem setor nem PIN, sessões derrubadas; o histórico (agenda, prontuário, vendas) fica. */
    public function excluir(int $usuarioId, int $gestorId, int $tenantId): User
    {
        return DB::transaction(function () use ($usuarioId, $gestorId, $tenantId) {
            $gestor = $this->gestor($gestorId, $tenantId);
            $alvo = $this->alvo($usuarioId, $gestor, $tenantId);

            $this->desligar($alvo, []);
            $alvo->delete();

            return $alvo;
        });
    }

    /** Volta da lixeira com a conta desligada (e fora do arquivo). */
    public function restaurar(int $usuarioId, int $gestorId, int $tenantId): User
    {
        return DB::transaction(function () use ($usuarioId, $gestorId, $tenantId) {
            $gestor = $this->gestor($gestorId, $tenantId);
            $alvo = $this->alvoNaLixeira($usuarioId, $gestor, $tenantId);

            // O e-mail e o CRMV podem ter sido usados por outra pessoa enquanto este cadastro estava na lixeira.
            if (User::query()->where('email', $alvo->email)->exists()) {
                throw new RegraDeNegocioException('O e-mail desta pessoa já é de outra conta: não dá para restaurar.');
            }
            if (filled($alvo->crmv) && User::query()->where('tenant_id', $tenantId)->where('crmv', $alvo->crmv)->exists()) {
                throw new RegraDeNegocioException('O CRMV desta pessoa já é de outra conta: não dá para restaurar.');
            }

            $alvo->restore();
            $alvo->forceFill(['arquivado_em' => null])->save();

            return $alvo;
        });
    }

    /** Apaga de vez, sem volta. Quem tem histórico (agenda, prontuário, venda, estorno, autorização) não sai: as chaves são restrictOnDelete. */
    public function excluirDeVez(int $usuarioId, int $gestorId, int $tenantId): void
    {
        DB::transaction(function () use ($usuarioId, $gestorId, $tenantId) {
            $gestor = $this->gestor($gestorId, $tenantId);
            $alvo = $this->alvoNaLixeira($usuarioId, $gestor, $tenantId);

            // RF06/RF07: audit_logs.user_id e autorizado_por são nullOnDelete e não guardam o nome; apagar quem aparece na
            // auditoria apagaria a prova de quem fez. Linha na auditoria vale como vínculo, como as chaves restrictOnDelete.
            if ($motivo = self::motivoParaNaoApagar($alvo)) {
                throw new RegraDeNegocioException($motivo);
            }

            try {
                // Savepoint: a recusa do banco não derruba a transação de quem chama.
                DB::transaction(fn () => $alvo->forceDelete());
            } catch (QueryException) {
                throw new RegraDeNegocioException("{$alvo->name} tem histórico (agenda, prontuário, vendas ou autorizações) e não pode ser apagado de vez: o cadastro fica na lixeira.");
            }
        });
    }

    /** O motivo para não apagar de vez, ou null. A tela usa o mesmo para apagar o botão (08/12). */
    public static function motivoParaNaoApagar(User $usuario): ?string
    {
        return self::temHistorico($usuario)
            ? "{$usuario->name} tem histórico (agenda, prontuário, vendas, autorizações ou auditoria) e não pode ser apagado de vez: o cadastro fica na lixeira."
            : null;
    }

    /** Aparece em alguma linha da auditoria (como quem fez ou como quem autorizou)? Então não é apagado de vez. */
    public static function temHistorico(User $usuario): bool
    {
        return AuditLog::query()->where('user_id', $usuario->id)->orWhere('autorizado_por', $usuario->id)->exists();
    }

    /** O dono ou o Administrador da clínica (papéis da hierarquia), ativos, no tenant. Fora da clínica, ninguém. */
    private function gestor(int $gestorId, int $tenantId): User
    {
        $papeis = ContextoUsuario::tenantDaClinica($tenantId) ? array_values(array_intersect(['admin', 'dono'], (array) config('sentinel.papeis', []))) : [];

        return $this->usuarioDoTenant($gestorId, $tenantId, $papeis, 'o dono ou o Administrador', 'Só o dono e o Administrador cuidam da equipe.');
    }

    /** O funcionário (ativo ou não, fora da lixeira) que o gestor pode mexer. */
    private function alvo(int $usuarioId, User $gestor, int $tenantId): User
    {
        $alvo = User::query()->where('tenant_id', $tenantId)->lockForUpdate()->find($this->idValido($usuarioId))
            ?? throw new RegraDeNegocioException("Não encontrei o usuário #{$usuarioId}.");
        $this->podeMexer($gestor, $alvo);

        return $alvo;
    }

    private function alvoNaLixeira(int $usuarioId, User $gestor, int $tenantId): User
    {
        $alvo = User::onlyTrashed()->where('tenant_id', $tenantId)->lockForUpdate()->find($this->idValido($usuarioId))
            ?? throw new RegraDeNegocioException("Não encontrei o usuário #{$usuarioId} na lixeira.");
        $this->podeMexer($gestor, $alvo);

        return $alvo;
    }

    private function podeMexer(User $gestor, User $alvo): void
    {
        if ((int) $gestor->id === (int) $alvo->id) {
            throw new RegraDeNegocioException('Você não altera a sua própria conta por aqui.');
        }
        if ($alvo->papel === 'dono') {
            throw new RegraDeNegocioException('A conta do dono não é alterada por aqui.');
        }
        if ($alvo->papel === 'admin' && $gestor->papel !== 'dono') {
            throw new RegraDeNegocioException('Só o dono mexe na conta de um Administrador.');
        }
    }

    /** Desliga a conta e tira o que autoriza (setor de supervisor e PIN), o "lembrar de mim" e as sessões abertas. */
    private function desligar(User $alvo, array $extra): void
    {
        $alvo->forceFill([...$extra, 'ativo' => false, 'supervisor_setor' => null, 'pin_autorizacao' => null, 'remember_token' => null])->save();
        $this->derrubarSessoes($alvo);
    }

    private function derrubarSessoes(User $alvo): void
    {
        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $alvo->id)->delete();
        }
    }

    /**
     * Nome, e-mail, papel e CRMV, já conferidos. O papel só entra na lista do gestor (admin: só o dono). Veterinário tem CRMV
     * (único no tenant); os outros papéis não. E-mail único (inclusive na lixeira, para a restauração não bater).
     *
     * @return array{name: string, email: string, papel: string, crmv: ?string}
     */
    private function conferirCampos(array $dados, ?User $atual, User $gestor, int $tenantId): array
    {
        $nome = is_string($dados['name'] ?? null) ? trim($dados['name']) : '';
        $email = is_string($dados['email'] ?? null) ? mb_strtolower(trim($dados['email'])) : '';
        $papel = $dados['papel'] ?? ($atual?->papel);
        $crmv = is_string($dados['crmv'] ?? null) && trim($dados['crmv']) !== '' ? trim($dados['crmv']) : null;

        if (mb_strlen($nome) < 3 || mb_strlen($nome) > 120) {
            throw new RegraDeNegocioException('Informe o nome (de 3 a 120 caracteres).');
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 190) {
            throw new RegraDeNegocioException('Informe um e-mail válido.');
        }
        if (! is_string($papel) || ! in_array($papel, $this->papeisDoGestor($gestor), true)) {
            throw new RegraDeNegocioException('Papel inválido para este cadastro'.($gestor->papel === 'dono' ? '.' : ' (o Administrador só é cadastrado pelo dono).'));
        }
        if ($papel === 'veterinario' && ($crmv === null || mb_strlen($crmv) > 20)) {
            throw new RegraDeNegocioException('O veterinário precisa do CRMV (até 20 caracteres).');
        }
        if ($papel !== 'veterinario') {
            $crmv = null;
        }

        $existe = User::withTrashed()->where('email', $email)->when($atual, fn ($q) => $q->whereKeyNot($atual->id))->exists();
        if ($existe) {
            throw new RegraDeNegocioException('Já existe uma conta com este e-mail.');
        }
        if ($crmv !== null && User::withTrashed()->where('tenant_id', $tenantId)->where('crmv', $crmv)->when($atual, fn ($q) => $q->whereKeyNot($atual->id))->exists()) {
            throw new RegraDeNegocioException('Já existe uma conta com este CRMV.');
        }

        $campos = ['name' => $nome, 'email' => $email, 'papel' => $papel, 'crmv' => $crmv];

        // 07/12: telefone opcional (mesma regra do "Meu perfil"); sem a chave, o telefone atual não muda (cadastro novo não o pede).
        if (array_key_exists('telefone', $dados)) {
            $telefone = is_string($dados['telefone']) ? trim($dados['telefone']) : '';
            if ($telefone !== '' && preg_match('/^[0-9()+\- ]{8,20}$/', $telefone) !== 1) {
                throw new RegraDeNegocioException('Informe um telefone válido (só números, espaços, parênteses, + e -).');
            }
            $campos['telefone'] = $telefone === '' ? null : $telefone;
        }

        return $campos;
    }

    private function senhaProvisoria(): string
    {
        $senha = '';
        for ($i = 0; $i < 12; $i++) {
            $senha .= self::ALFABETO_SENHA[random_int(0, strlen(self::ALFABETO_SENHA) - 1)];
        }

        return $senha;
    }
}
