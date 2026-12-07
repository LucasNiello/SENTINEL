<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * RF10: confere a senha de um administrador antes de uma ação sensível
 * (restaurar da lixeira e excluir de vez). Um operador pode chamar um admin
 * para autorizar, e um admin logado digita a própria senha.
 *
 * Pelo agente (Bloco 4), a senha vem do card direto para o /agente/confirmar,
 * que chama autorizar(): ela só existe em memória nesta requisição — nunca vai
 * para a IA, a sessão, o log, a auditoria, o cache ou o histórico do agente.
 */
class ReautenticacaoAdmin
{
    /**
     * Hash bcrypt fixo (custo 12, o mesmo de BCRYPT_ROUNDS) usado quando o admin
     * não é encontrado: a conferência custa o mesmo tempo que a de um admin real.
     */
    private const HASH_FICTICIO = '$2y$12$ezHBDHIf9Iqph0jkQPb3x.xurvG.vVzAgs.I82I7jHRKAqxIFXJgi';

    /** Tentativas erradas por usuário logado + e-mail do admin, a cada JANELA_S. */
    public const LIMITE_POR_ADMIN = 5;

    /** Tentativas erradas por usuário logado, com qualquer e-mail, a cada JANELA_S. */
    public const LIMITE_POR_USUARIO = 10;

    /** Janela dos dois limites: 10 minutos. */
    public const JANELA_S = 600;

    /** CRMV + senha (cirurgia e internação, 15/11): o mesmo limite do login, 5 tentativas erradas por minuto (usuário + IP). */
    public const LIMITE_CRMV_POR_MINUTO = 5;

    public function __construct(private ContextoUsuario $contexto)
    {
    }

    /**
     * true só se o e-mail for de um admin do MESMO tenant de quem está logado
     * e a senha conferir. Sem usuário logado, lança AuthenticationException
     * (via ContextoUsuario) — falha fechada.
     */
    public function confirmar(string $email, string $senha): bool
    {
        return $this->adminQueConfere($email, $senha) !== null;
    }

    /**
     * Bloco 4: a reautenticação pelo card. Mesma conferência de confirmar(), com dois
     * limites de tentativas ERRADAS por janela de 10 min: usuário logado + e-mail do
     * admin (LIMITE_POR_ADMIN) e só o usuário logado, com qualquer e-mail
     * (LIMITE_POR_USUARIO). Nunca lança, exceto a AuthenticationException de quem não
     * está logado: qualquer outra falha vira "invalido", e o log leva só a classe da
     * exceção e onde foi (nunca o e-mail nem a senha).
     *
     * @return array{admin: int}|array{falha: 'faltando'|'limite'|'invalido'}
     */
    public function autorizar(mixed $email, mixed $senha): array
    {
        return $this->comLimite($email, $senha, fn (string $e, string $s) => $this->adminQueConfere($e, $s));
    }

    /** Erros de PIN por faixa; a cada faixa cheia o tenant fica bloqueado por BLOQUEIOS_S[faixa] (o último vale dali em diante). */
    public const PIN_ERROS_POR_FAIXA = 5;

    /** 30 s, 2 min, 10 min, 30 min (decisão do Lucas, 29/11: como o PIN do celular). */
    public const PIN_BLOQUEIOS_S = [30, 120, 600, 1800];

    /** Sem nenhuma tentativa por 1 h, a contagem recomeça. */
    public const PIN_ZERA_APOS_S = 3600;

    /**
     * 29/11: quem autoriza (estorno, preço e desconto geral) só com o PIN, sem e-mail. O sistema descobre de quem é o
     * PIN testando-o contra TODOS os portadores ativos do tenant (dono e supervisores), sem parar no primeiro acerto; se
     * zero ou mais de um conferem (PINs antigos repetidos), recusa. Se a pessoa pode autorizar ESTE ato (setor, papel
     * válido) é conferido de novo no service. Quem tem PIN pode autorizar a si mesmo.
     *
     * Bloqueio crescente POR TENANT: a tentativa conta ANTES de conferir (incremento atômico), a cada 5 erros o tenant
     * trava por 30 s, 2 min, 10 min e 30 min; um acerto devolve só a própria tentativa (não zera); 1 h sem NENHUMA tentativa zera. Sem conferir o PIN enquanto bloqueado.
     * O PIN existe só nesta chamada: nunca vai para log, auditoria, sessão ou cache.
     *
     * @return array{admin: int}|array{falha: 'faltando'|'invalido'}|array{falha: 'limite', segundos: int}
     */
    public function autorizarPorPin(mixed $segredo, ?callable $serve = null): array
    {
        $tenantId = $this->contexto->tenantId();

        if (! is_string($segredo) || trim($segredo) === '') {
            return ['falha' => 'faltando'];
        }

        $chaveErros = "pin:erros:{$tenantId}";
        $chaveBloqueio = "pin:bloqueio:{$tenantId}";
        $chaveUltimo = "pin:ultimo:{$tenantId}";

        try {
            // Um tenant confere um PIN por vez: sem o lock, uma rajada de confirmações passaria inteira pela conferência
            // antes de o 5º erro gravar o bloqueio.
            return Cache::lock("pin:lock:{$tenantId}", 15)->block(10, function () use ($segredo, $chaveErros, $chaveBloqueio, $chaveUltimo, $serve) {
                $ate = (int) Cache::get($chaveBloqueio, 0);
                if ($ate > now()->getTimestamp()) {
                    return ['falha' => 'limite', 'segundos' => $ate - now()->getTimestamp()];
                }

                // 1 h sem tentar errado zera a contagem (o instante da última tentativa é guardado à parte).
                $ultimo = (int) Cache::get($chaveUltimo, 0);
                if ($ultimo > 0 && now()->getTimestamp() - $ultimo > self::PIN_ZERA_APOS_S) {
                    Cache::forget($chaveErros);
                }
                Cache::add($chaveErros, 0, 86400);
                $erros = max(1, (int) Cache::increment($chaveErros));
                Cache::put($chaveUltimo, now()->getTimestamp(), 86400);
                if ($erros % self::PIN_ERROS_POR_FAIXA === 0) {
                    $faixa = min(intdiv($erros, self::PIN_ERROS_POR_FAIXA), count(self::PIN_BLOQUEIOS_S)) - 1;
                    Cache::put($chaveBloqueio, now()->getTimestamp() + self::PIN_BLOQUEIOS_S[$faixa], 86400);
                }

                $portador = strlen($segredo) <= 255 ? $this->portadorDoPin($segredo) : null;
                if ($portador === null) {
                    return ['falha' => 'invalido'];
                }

                // 29/11: PIN válido de quem NÃO vale para esta proposta (outro setor) conta como erro, igual ao PIN errado: a tentativa
                // NÃO é devolvida. Sem isso, o contador (4 erros, depois o candidato; 429 ou 403 na seguinte) revelaria que o PIN existe.
                if ($serve !== null && ! $serve((int) $portador->id)) {
                    return ['falha' => 'invalido'];
                }

                // Acerto devolve só a própria tentativa; NÃO zera a contagem: um PIN válido (mesmo o de outro setor, que o
                // service recusa depois) nunca pode servir para apagar os erros de quem está chutando o PIN dos outros.
                Cache::decrement($chaveErros);
                Cache::forget($chaveBloqueio);

                return ['admin' => (int) $portador->id];
            });
        } catch (AuthenticationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('ReautenticacaoAdmin: falha ao conferir o PIN', [
                'correlation_id' => (string) Str::uuid(),
                'excecao' => $e::class,
                'local' => basename($e->getFile()).':'.$e->getLine(),
            ]);

            return ['falha' => 'invalido'];
        }
    }

    /**
     * Cirurgia e internação (decisão do Lucas, 15/11): o próprio usuário logado confirma com o CRMV do perfil e a senha de
     * login. Os DOIS precisam ser dele: CRMV de outro veterinário ou senha de outra pessoa não servem. Limite igual ao do
     * login (5 erradas por minuto, por usuário + IP); a tentativa conta antes de conferir e volta no acerto. A senha só
     * existe nesta chamada: nunca vai para log, auditoria, sessão ou IA (a auditoria só registra o autorizado_por).
     *
     * @return array{admin: int}|array{falha: 'faltando'|'limite'|'invalido'}  "admin" = o próprio usuário, reautenticado
     */
    public function autorizarComCrmv(mixed $crmv, mixed $senha): array
    {
        $usuario = $this->contexto->usuario();

        if (! is_string($crmv) || ! is_string($senha) || trim($crmv) === '' || $senha === '') {
            return ['falha' => 'faltando'];
        }

        try {
            $chave = 'reautenticacao:crmv:'.$usuario->id.'|'.(string) request()->ip();
            if (RateLimiter::hit($chave, 60) > self::LIMITE_CRMV_POR_MINUTO) {
                $this->devolverTentativa60s($chave);

                return ['falha' => 'limite'];
            }

            $crmvConfere = strlen($crmv) <= 40 && strlen($senha) <= 255 && filled($usuario->crmv)
                && self::crmvNormalizado($crmv) === self::crmvNormalizado((string) $usuario->crmv);
            // A senha é conferida mesmo com o CRMV errado: o tempo de resposta não diz qual dos dois errou.
            $senhaConfere = Hash::check($senha, $crmvConfere ? (string) $usuario->password : self::HASH_FICTICIO);

            if (! $crmvConfere || ! $senhaConfere) {
                return ['falha' => 'invalido'];
            }

            $this->devolverTentativa60s($chave);

            return ['admin' => (int) $usuario->id];
        } catch (AuthenticationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('ReautenticacaoAdmin: falha ao conferir o CRMV', [
                'correlation_id' => (string) Str::uuid(),
                'excecao' => $e::class,
                'local' => basename($e->getFile()).':'.$e->getLine(),
            ]);

            return ['falha' => 'invalido'];
        }
    }

    /** Como devolverTentativa(), na janela de 60 s do CRMV (se a chave venceu no meio, não recria com a janela de 10 min). */
    private function devolverTentativa60s(string $chave): void
    {
        if (RateLimiter::attempts($chave) > 0) {
            RateLimiter::decrement($chave, 60);
        }
    }

    /** "crmv-sp 12.345" e "CRMV-SP 12345" são o mesmo: só letras e números, em maiúsculas, sem acento. */
    private static function crmvNormalizado(string $crmv): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', Str::upper(Str::ascii(trim($crmv))));
    }

    /**
     * A conferência com os dois limites de tentativas erradas por janela.
     *
     * @param  \Closure(string, string): ?User  $conferir
     * @return array{admin: int}|array{falha: 'faltando'|'limite'|'invalido'}
     */
    private function comLimite(mixed $email, mixed $senha, \Closure $conferir): array
    {
        $usuarioId = $this->contexto->usuario()->id;

        if (! is_string($email) || ! is_string($senha) || trim($email) === '' || $senha === '') {
            return ['falha' => 'faltando'];
        }

        try {
            $porUsuario = "reautenticacao:usuario:{$usuarioId}";
            $porAdmin = $this->chavePorAlvo($usuarioId, $email);

            // A tentativa conta ANTES de conferir a senha (incremento atômico no cache): pedidos em
            // paralelo não passam todos pela conferência antes de o primeiro erro ser contado.
            $tentativasDoUsuario = RateLimiter::hit($porUsuario, self::JANELA_S);
            $tentativasNoAdmin = RateLimiter::hit($porAdmin, self::JANELA_S);

            if ($tentativasDoUsuario > self::LIMITE_POR_USUARIO || $tentativasNoAdmin > self::LIMITE_POR_ADMIN) {
                // Barrada sem conferir senha: não é tentativa errada, então não fica nos contadores.
                $this->devolverTentativa($porUsuario, $porAdmin);

                return ['falha' => 'limite'];
            }

            $admin = strlen($email) <= 255 && strlen($senha) <= 255 ? $conferir(trim($email), $senha) : null;

            if ($admin === null) {
                return ['falha' => 'invalido'];
            }

            // Acerto não conta: a tentativa volta.
            $this->devolverTentativa($porUsuario, $porAdmin);

            return ['admin' => (int) $admin->id];
        } catch (AuthenticationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('ReautenticacaoAdmin: falha ao conferir', [
                'correlation_id' => (string) Str::uuid(),
                'excecao' => $e::class,
                'local' => basename($e->getFile()).':'.$e->getLine(),
            ]);

            return ['falha' => 'invalido'];
        }
    }

    /**
     * Chave do limite por quem autoriza (LIMITE_POR_ADMIN). Pendência nº 5-4 (13/11): o e-mail entra em minúsculas e
     * SEM ACENTO, porque a collation do MySQL (utf8mb4_unicode_ci) acha "vét@…" e "VET@…" como a mesma pessoa; com o
     * texto cru na chave, cada variação ganhava um contador novo e só sobrava o limite de 10 por usuário. Não se busca
     * a pessoa no banco: com a chave por id, a diferença entre 429 e 403 dizia se o e-mail é de alguém do tenant.
     * Entra só como HMAC: se alguém digitar a senha no campo do e-mail, ela não fica legível no cache.
     */
    public function chavePorAlvo(int $usuarioId, string $email): string
    {
        return "reautenticacao:admin:{$usuarioId}:".hash_hmac('sha256', Str::lower(Str::ascii(trim($email))), (string) config('app.key'));
    }

    /** Desfaz a tentativa contada; se a janela venceu no meio do pedido, o contador recomeçou e não vai abaixo de zero. */
    private function devolverTentativa(string ...$chaves): void
    {
        foreach ($chaves as $chave) {
            if (RateLimiter::attempts($chave) > 0) {
                RateLimiter::decrement($chave, self::JANELA_S);
            }
        }
    }

    /**
     * O dono ou supervisor ativo do tenant cujo PIN confere. Testa todos (sem sair no primeiro acerto; o tempo cresce com o
     * número de portadores, o que é aceito: o limite de tentativas é por tenant). Sem portador: uma conferência fictícia. Dois acertos (PINs antigos repetidos): null.
     */
    private function portadorDoPin(string $segredo): ?User
    {
        $segredo = trim($segredo); // o PIN gerado são só dígitos; espaços nas pontas, digitados sem querer, não contam
        $candidatos = User::query()
            ->where('tenant_id', $this->contexto->tenantId())
            ->where('ativo', true) // 26/11: conta desativada não autoriza (nem pelo PIN)
            ->whereNotNull('pin_autorizacao')
            ->whereIn('papel', (array) config('sentinel.papeis', []))
            ->get()
            ->filter(fn (User $u) => SupervisaoService::podeTerPin($u));

        if ($candidatos->isEmpty()) {
            Hash::check($segredo, self::HASH_FICTICIO);

            return null;
        }

        $acertos = $candidatos->filter(fn (User $u) => Hash::check($segredo, (string) $u->pin_autorizacao))->values();

        return $acertos->count() === 1 ? $acertos->first() : null;
    }

    private function adminQueConfere(string $email, string $senha): ?User
    {
        $tenantId = $this->contexto->tenantId();

        $admin = User::query()
            ->where('email', $email)
            ->whereIn('papel', ContextoUsuario::papeisAdministrativosDoTenant($tenantId))
            ->where('tenant_id', $tenantId)
            ->where('ativo', true) // 26/11: administrador desativado não autoriza
            ->first();

        if ($admin === null) {
            // Confere mesmo assim, para o tempo de resposta não revelar se o
            // e-mail existe ou se é de um admin.
            Hash::check($senha, self::HASH_FICTICIO);

            return null;
        }

        return Hash::check($senha, $admin->password) ? $admin : null;
    }
}
