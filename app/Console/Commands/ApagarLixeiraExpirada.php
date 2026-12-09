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

        foreach (self::MODELOS as $modelo) {
            $vencidos = $modelo::onlyTrashed()->where('deleted_at', '<=', $limite)
                // Lançamento é despesa só nos tenants da clínica; o resto da tabela não é tocado.
                ->when($modelo === Lancamento::class, fn ($q) => $q->whereIn('tenant_id', (array) config('sentinel.tenants_clinica')));
            foreach ($vencidos->pluck('id') as $id) {
                // Funcionário que aparece na auditoria (quem fez ou quem autorizou) não é apagado: as FKs da audit_logs são
                // nullOnDelete e o nome sumiria da prova (RF06/RF07). Vale como vínculo.
                if ($modelo === User::class) {
                    $usuario = User::onlyTrashed()->find($id);
                    if ($usuario === null) {
                        continue; // restaurado ou apagado entre a lista e agora
                    }
                    if (EquipeService::temHistorico($usuario)) {
                        $pulados[] = class_basename($modelo).' #'.$id;

                        continue;
                    }
                }

                try {
                    // Condicional no próprio DELETE: um registro restaurado depois da lista acima não é apagado.
                    $apagados += $modelo::onlyTrashed()->whereKey($id)->where('deleted_at', '<=', $limite)->forceDelete();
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
