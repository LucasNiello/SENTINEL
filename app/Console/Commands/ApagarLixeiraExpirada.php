<?php

namespace App\Console\Commands;

use App\Models\CatalogoItem;
use App\Models\Lancamento;
use App\Models\Pet;
use App\Models\Tutor;
use App\Models\User;
use App\Services\EquipeService;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * RF11 (decisão do Lucas, 01/12/2026): o registro que passou o prazo na lixeira sem ser restaurado é
 * APAGADO DE VEZ. Não existe mais o estado "arquivado" no meio do caminho.
 *
 * Só o HarasVet (tutor, pet, item do catálogo, funcionário e, desde 08/12, despesa). Nada em cascata: as chaves estrangeiras são
 * restrictOnDelete, então um registro que ainda tem dependente (um tutor com pets, um pet com prontuário)
 * é PULADO e fica na lixeira; nunca se apaga prontuário por tabela.
 * Ordem: pets antes dos tutores, para o tutor poder cair quando os pets dele já caíram.
 *
 * O nome antigo (sentinel:arquivar-expirados) segue como apelido: o atalho de Inicializar criado pelo
 * instalador continua funcionando.
 */
class ApagarLixeiraExpirada extends Command
{
    protected $signature = 'sentinel:apagar-lixeira-expirada';

    protected $aliases = ['sentinel:arquivar-expirados'];

    protected $description = 'Apaga de vez os registros que passaram o prazo da lixeira (RF11); pula os que ainda têm vínculo';

    // 01/12: o funcionário excluído (tela Supervisão) também vence em 90 dias; quem tem histórico é pulado pelas FKs restrictOnDelete.
    private const MODELOS = [Pet::class, Tutor::class, CatalogoItem::class, User::class, Lancamento::class];

    public function handle(): int
    {
        $dias = (int) config('sentinel.retencao_lixeira_dias');
        $limite = now()->subDays($dias);
        $apagados = 0;
        $pulados = [];

        $tenants = config('sentinel.tenants_clinica', []);
        foreach (self::MODELOS as $modelo) {
            $vencidos = $modelo::onlyTrashed()->whereIn('tenant_id', $tenants)->where('deleted_at', '<=', $limite);
            foreach ((clone $vencidos)->pluck('id') as $id) {
                $alvo = (clone $vencidos)->whereKey($id);
                try {
                    if ($modelo === User::class) {
                        // As FKs da auditoria aceitam NULL. Trave o usuário antes de conferir sua autoria.
                        $apagados += DB::transaction(function () use ($alvo, &$pulados, $id) {
                            $usuario = (clone $alvo)->lockForUpdate()->first();
                            if ($usuario === null) {
                                return 0;
                            }
                            if (EquipeService::temHistorico($usuario)) {
                                $pulados[] = 'User #'.$id;

                                return 0;
                            }

                            return $alvo->forceDelete();
                        });
                    } else {
                        $apagados += $alvo->forceDelete();
                    }
                } catch (QueryException) {
                    $pulados[] = class_basename($modelo).' #'.$id;
                }
            }
        }

        if ($pulados !== []) {
            // Só metadados (nomes de classe e ids): nada de dado pessoal no log.
            Log::notice('Lixeira: registros vencidos pulados por terem vínculo', ['registros' => $pulados]);
        }

        $this->info("Apagados de vez: {$apagados} registro(s) com mais de {$dias} dia(s) na lixeira. Pulados por vínculo: ".count($pulados).'.');

        return self::SUCCESS;
    }
}
