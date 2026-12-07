<?php

namespace App\Http\Middleware;

use App\Services\AiAgentService;
use App\Services\ConfirmacoesPendentes;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Em toda requisição ao agente, as propostas vencidas na sessão são auditadas
 * como "expirado" e removidas (R3). Roda DEPOIS da ação: o /confirmar e o
 * /cancelar dão o desfecho do próprio token primeiro (expirado ou não, com a
 * mensagem certa), e a varredura cuida só das que ficaram para trás. Uma falha
 * ao auditar não derruba a resposta (ver AiAgentService::auditarDesfecho()).
 */
class VarrerConfirmacoesVencidas
{
    public function __construct(private ConfirmacoesPendentes $pendentes, private AiAgentService $aiAgentService)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        // 07/12: conversa vencida termina ANTES de qualquer ação (senão o Confirmar gravaria uma proposta já encerrada pela
        // regra, e a leitura da conversa apagaria o id sem cancelar as outras).
        $conversa = app(\App\Services\ConversaAgente::class);
        if (($vencida = $conversa->idVencido($request->session())) !== null) {
            $this->pendentes->encerrarAbertas($request->session(), $this->aiAgentService, 'Conversa vencida por inatividade. Nada foi gravado.', $vencida);
            // A conversa em si é apagada na próxima leitura dela; aqui não se mexe na lista do lote, que não vence para o envio (26/11).
        }

        $resposta = $next($request);

        foreach ($this->pendentes->retirarVencidas($request->session()) as $pendente) {
            $this->aiAgentService->auditarDesfecho($pendente['tool'], ConfirmacoesPendentes::propostos($pendente), 'expirado',
                'A confirmação expirou sem resposta. Nada foi gravado.', ConfirmacoesPendentes::origem($pendente),
                entidadeId: ConfirmacoesPendentes::entidadeId($pendente), tempoIaMs: ConfirmacoesPendentes::tempoIa($pendente));
            if (isset($pendente['proposta_id'])) {
                app(\App\Services\ConversaAgente::class)->marcarProposta($request->session(), $pendente['proposta_id'], 'expirada');
            }
        }

        return $resposta;
    }
}
