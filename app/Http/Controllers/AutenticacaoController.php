<?php

namespace App\Http\Controllers;

use App\Services\AiAgentService;
use App\Services\ConfirmacoesPendentes;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * RF10: login e logout com o que o Laravel já traz (Auth::attempt + sessão),
 * sem pacote de autenticação. Não há cadastro público, recuperação de senha
 * nem "lembrar de mim": os usuários vêm do seeder.
 */
class AutenticacaoController extends Controller
{
    /** Mesma frase para e-mail inexistente, senha errada ou conta sem papel/tenant: não revela qual foi. */
    private const MENSAGEM_FALHA = 'E-mail ou senha inválidos.';

    /** Mesmo teto do throttle:login (5 por minuto, por e-mail + IP), contado antes de conferir a senha. */
    private const LIMITE = 5;

    private const JANELA_S = 60;

    /**
     * Chave do teto: HMAC do e-mail em minúsculas e sem acento. A collation do MySQL (utf8mb4_unicode_ci) acha
     * "Dóno@" e "dono@" como a mesma conta; com o texto cru na chave, cada variação ganhava 5 tentativas. Não se
     * busca a conta no banco (2ª passada do reviewer): a chave por id deixava descobrir, pelo 429, se a conta existe.
     */
    public static function chaveDoLimite(string $email, string $ip): string
    {
        return 'login-tentativa:'.hash_hmac('sha256', Str::lower(Str::ascii(trim($email))), (string) config('app.key')).'|'.$ip;
    }

    public function formulario()
    {
        return view('login');
    }

    public function entrar(Request $request, ConfirmacoesPendentes $pendentes, AiAgentService $aiAgentService)
    {
        $credenciais = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        // O throttle:login da rota confere ANTES de contar: uma rajada em paralelo passa toda pela conferência.
        // Aqui a tentativa conta antes do Auth::attempt (incremento atômico, como no ReautenticacaoAdmin e no PIN),
        // numa chave própria (não conta duas vezes na do middleware): acima do teto, nenhuma senha é conferida.
        $chave = self::chaveDoLimite($credenciais['email'], (string) $request->ip());
        if (RateLimiter::hit($chave, self::JANELA_S) > self::LIMITE) {
            throw new ThrottleRequestsException('Muitas tentativas de login.', null, ['Retry-After' => RateLimiter::availableIn($chave)]);
        }

        if (! Auth::attempt($credenciais)) {
            throw ValidationException::withMessages(['email' => self::MENSAGEM_FALHA]);
        }

        // Falha fechada: senha certa não basta. Sem papel da hierarquia ou sem
        // tenant o usuário não teria como agir, então nem entra.
        $usuario = Auth::user();

        // 26/11: conta desativada pelo Administrador/RH não entra. A mensagem específica só vem depois da senha certa
        // (quem não sabe a senha continua vendo a mensagem genérica, sem descobrir quais contas existem).
        if ($usuario->ativo === false) {
            Auth::logout();

            throw ValidationException::withMessages(['email' => 'Esta conta foi desativada. Fale com o administrador.']);
        }

        if (! in_array($usuario->papel, (array) config('sentinel.papeis', []), true) || $usuario->tenant_id === null) {
            Auth::logout();

            throw ValidationException::withMessages(['email' => self::MENSAGEM_FALHA]);
        }

        // Novo id de sessão após o login (contra fixação de sessão).
        $request->session()->regenerate();

        // 07/12: sessão nova começa do zero; o que sobrou de uma sessão que acabou sem logout é cancelado aqui.
        try {
            $pendentes->encerrarAbertas($request->session(), $aiAgentService, 'Encerrada por uma sessão nova. Nada foi gravado.');
        } catch (\Throwable $e) {
            Log::warning('Propostas antigas não encerradas no login', ['erro' => $e::class]);
        }

        return redirect()->intended('/agente');
    }

    public function sair(Request $request, ConfirmacoesPendentes $pendentes, AiAgentService $aiAgentService)
    {
        // Sair encerra tudo: cada proposta aberta ganha desfecho na auditoria (antes do logout, porque a auditoria precisa
        // do usuário). A sessão é invalidada logo abaixo (R3).
        try {
            $pendentes->retirarTodas($request->session());
            $pendentes->encerrarAbertas($request->session(), $aiAgentService, 'Encerrada ao sair do sistema. Nada foi gravado.');
        } catch (\Throwable $e) {
            // Sem papel ou tenant (não dá para auditar em nome dele) ou outra falha: sair nunca pode falhar.
            Log::warning('Propostas não encerradas na saída', ['erro' => $e::class]);
        }

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
