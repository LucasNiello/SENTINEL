<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 03/12: quem entrou com senha temporária só usa o "Meu perfil" (para trocá-la) e o Sair. */
class ExigirTrocaDeSenha
{
    private const LIBERADAS = ['perfil', 'perfil/senha', 'perfil/foto', 'logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();
        $liberada = $request->is(...self::LIBERADAS) && ! ($request->isMethod('POST') && $request->is('perfil', 'perfil/foto'));
        if (! $usuario?->trocar_senha || $liberada) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['tipo' => 'negado', 'categoria' => 'authorization_error', 'codigo' => 'AI_PASSWORD_CHANGE_REQUIRED',
                'http_status' => 403, 'mensagem' => 'Troque a senha temporária em Meu perfil para continuar.'], 403);
        }

        return redirect('/perfil');
    }
}
