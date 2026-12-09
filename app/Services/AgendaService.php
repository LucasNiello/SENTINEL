<?php

namespace App\Services;

use App\Exceptions\RegraDeNegocioException;
use App\Models\Agendamento;
use App\Models\CatalogoItem;
use App\Models\Cobranca;
use App\Models\Pet;
use App\Models\User;
use App\Models\Prontuario;
use App\Services\Concerns\ConfereTenant;
use App\Services\Concerns\FiltroPorNome;
use App\Services\Concerns\InterpretaMomento;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Clínica vet: agenda da clínica e do banho e tosa.
 * - Modelo de horário (decisão do Lucas, 15/11, que substitui o "pico de sobreposição" e a duração padrão da clínica):
 *   as regras ficam no GradeDaAgenda (PHP puro, config('sentinel.agenda')). Clínica: blocos de 1 h com 4 vagas por
 *   veterinário, fim = fim do bloco, cirurgia ocupa todas as vagas dos 2 blocos que cobre, internação 1 vaga no bloco
 *   de entrada, bloco em andamento aceita enquanto não terminou. Petshop: duração do serviço, um por vez, grade de
 *   15 min, só de agora em diante, inteiro no expediente. Cancelado e faltou liberam o horário.
 * - A conferência de vaga/conflito é feita na GRAVAÇÃO, na mesma transação, com o profissional e a leitura travados.
 *   O calendário da ficha (disponibilidade) só mostra; nunca é a trava.
 * - O fim nunca é informado: o servidor calcula (o "fim" que chegar nos dados é ignorado).
 * - encaixe_emergencia registra um atendimento que JÁ aconteceu: não confere vaga nem grade, mas só aceita
 *   início até agora (encaixe no futuro é recusado) e só na clínica.
 * - Remarcar, trocar o serviço e mudar o status conferem a "versao" (o updated_at de quando a ficha abriu; precisão
 *   de segundo): se o agendamento mudou depois, recusa.
 * - Profissional: clínica = veterinário ou dono; petshop = atendente.
 * Datas no fuso da aplicação (America/Sao_Paulo).
 */
class AgendaService
{
    use ConfereTenant, FiltroPorNome, InterpretaMomento;

    private const PROFISSIONAIS = ['clinica' => ['veterinario', 'dono'], 'petshop' => ['atendente']];

    private const RECUSA_PROFISSIONAL = [
        'clinica' => 'Na clínica, o profissional precisa ser um veterinário.',
        'petshop' => 'No banho e tosa, o profissional precisa ser um atendente.',
    ];

    /** A ficha abriu com uma versão do agendamento e ele mudou depois (outra pessoa, outra aba). */
    public const RECUSA_VERSAO = 'Este agendamento mudou. Reabra a ficha.';

    /** Cirurgia e internação (config restritas_crmv; decisão do Lucas, 15/11): só quem tem CRMV no perfil. */
    public const RECUSA_SEM_CRMV = 'Cirurgia só é agendada, assumida, remarcada ou cancelada por um veterinário com CRMV no perfil. Sem CRMV, você só consulta as cirurgias.';

    public const RECUSA_SEM_REAUTENTICACAO = 'Confirme com o seu CRMV e a sua senha para gravar.';

    public const RECUSA_SUBSTITUICAO = 'Na cirurgia, o profissional depois da mudança só pode ser você: remarque a sua ou assuma a do colega.';

    public const RECUSA_CIRURGIA_PARA_OUTRO = 'Cirurgia nova só é agendada pelo próprio veterinário, para si mesmo.';

    public const RECUSA_TROCA_CIRURGIA = 'Trocar de ou para cirurgia não é feito por aqui: cancele e agende de novo.';

    /**
     * Decisão do Lucas (16/11): nestas categorias "faltou" só vale a partir do início do agendamento (a cirurgia já
     * deveria ter começado; a internação, dado entrada). Antes disso, "faltou" seria um cancelamento disfarçado (libera
     * os blocos sem CRMV): é recusado, e quem precisa desfazer usa cancelar.
     */
    private const FALTOU_SO_DEPOIS_DO_INICIO = ['cirurgia', 'internacao'];

    private const TRANSICOES = [
        'agendado' => ['confirmado', 'realizado', 'cancelado', 'faltou'],
        'confirmado' => ['realizado', 'cancelado', 'faltou'],
    ];

    /**
     * @param  array{pet_id: mixed, profissional_id: mixed, catalogo_item_id: mixed, inicio: mixed, origem?: string}  $dados
     * @param  ?array{ator: User, reautenticado: ?bool}  $autorizacao  quem grava e se confirmou com CRMV + senha (cirurgia e
     *         internação). Null = sem ator (seeder, código): cirurgia e internação são recusadas (falha fechada).
     */
    public function agendar(array $dados, int $tenantId, ?array $autorizacao = null): Agendamento
    {
        return DB::transaction(function () use ($dados, $tenantId, $autorizacao) {
            // Serializa os agendamentos do mesmo profissional até o commit: dois pedidos simultâneos
            // não passam os dois pela conferência de vaga. (O SQLite dos testes ignora FOR UPDATE.)
            // "Qualquer profissional" (profissional_id em branco): trava TODOS os candidatos do setor em ordem de id (o mesmo
            // padrão de travarProfissionais) e só então escolhe, dentro desta transação.
            if (blank($dados['profissional_id'] ?? null)) {
                $this->travarProfissionais(0, null, $this->idsDosCandidatos($this->servicoDoTenant($dados['catalogo_item_id'] ?? null, $tenantId)->setor, $tenantId));
            } else {
                User::query()->whereKey($this->idValido($dados['profissional_id'] ?? null) ?? 0)->lockForUpdate()->first();
            }

            ['servico' => $servico, 'inicio' => $inicio, 'fim' => $fim, 'origem' => $origem, 'profissional_id' => $profissionalId]
                = $this->conferir($dados, $tenantId, $autorizacao, travar: true);

            $agendamento = Agendamento::create([
                'pet_id' => (int) $dados['pet_id'],
                'profissional_id' => $profissionalId,
                'setor' => $servico->setor,
                'catalogo_item_id' => $servico->id,
                'inicio' => $inicio,
                'fim' => $fim,
                'status' => 'agendado',
                'origem' => $origem,
                'tenant_id' => $tenantId,
            ]);
            $this->avisarDepoisDoCommit($agendamento, 'criado');

            return $agendamento;
        });
    }

    /**
     * 24/11: e-mail ao tutor (criado, confirmado, cancelado) só DEPOIS do commit mais externo (o do agente, inclusive): se a
     * transação desfaz, nada sai. A falha do e-mail nunca chega aqui (a NotificacaoDeAgendamento a engole).
     */
    private function avisarDepoisDoCommit(Agendamento $agendamento, string $evento): void
    {
        $id = (int) $agendamento->id;
        $tenantId = (int) $agendamento->tenant_id;
        DB::afterCommit(fn () => app(NotificacaoDeAgendamento::class)->avisar($id, $tenantId, $evento));
    }

    /** Só leitura (para o Revisar, antes do Confirmar): a frase do motivo de recusa, ou null. */
    public function motivoParaNaoAgendar(array $dados, int $tenantId, ?array $autorizacao = null): ?string
    {
        try {
            $this->conferir($dados, $tenantId, $autorizacao);

            return null;
        } catch (RegraDeNegocioException $e) {
            return $e->getMessage();
        }
    }

    /**
     * Registro de outro tenant: ModelNotFoundException (inexistente). $versao: a da ficha (null = quem chama não tem ficha).
     * Cancelar cirurgia (adendo final, 15/11): qualquer usuário com CRMV, confirmando com CRMV + senha ($autorizacao).
     */
    public function alterarStatus(int $id, string $novoStatus, int $tenantId, ?string $versao = null, ?array $autorizacao = null): Agendamento
    {
        return DB::transaction(function () use ($id, $novoStatus, $tenantId, $versao, $autorizacao) {
            $agendamento = Agendamento::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id);
            $this->conferirVersao($agendamento, $versao);
            $this->conferirCancelamento($agendamento, $novoStatus, $autorizacao, $tenantId);
            $this->conferirFaltou($agendamento, $novoStatus, $tenantId);
            $this->conferirStatus($agendamento, $novoStatus);

            $agendamento->update(['status' => $novoStatus]);
            if (in_array($novoStatus, ['confirmado', 'cancelado'], true)) {
                $this->avisarDepoisDoCommit($agendamento, $novoStatus);
            }

            return $agendamento;
        });
    }

    /** Só leitura (para o Revisar): a frase do motivo de recusa da mudança de status, ou null. */
    public function motivoParaNaoAlterarStatus(int $id, string $novoStatus, int $tenantId, ?string $versao = null, ?array $autorizacao = null): ?string
    {
        $agendamento = Agendamento::where('tenant_id', $tenantId)->find($id);

        if ($agendamento === null) {
            return 'Não encontrei o agendamento #'.$id.'.';
        }

        try {
            $this->conferirVersao($agendamento, $versao);
            $this->conferirCancelamento($agendamento, $novoStatus, $autorizacao, $tenantId);
            $this->conferirFaltou($agendamento, $novoStatus, $tenantId);
            $this->conferirStatus($agendamento, $novoStatus);

            return null;
        } catch (RegraDeNegocioException $e) {
            return $e->getMessage();
        }
    }

    /**
     * O que a tela precisa para o "Segure para cancelar" de cada horário: se pede CRMV (aí o cancelamento continua no card)
     * e, senão, o impedimento, pelas mesmas conferências do Confirmar. Chave: o id do agendamento.
     *
     * @param  array<int, int>  $ids
     * @return array<int, array{crmv: bool, impedimento: ?string, versao: string}>
     */
    public function paraCancelar(array $ids, int $tenantId): array
    {
        $saida = [];
        // A versão que a tela viu: se o horário mudar antes do segurar, o cancelamento é recusado.
        $versoes = Agendamento::query()->where('tenant_id', $tenantId)->whereIn('id', $ids)->get(['id', 'updated_at'])
            ->mapWithKeys(fn (Agendamento $a) => [$a->id => (string) $a->getRawOriginal('updated_at')]);
        foreach ($ids as $id) {
            $crmv = $this->exigeCrmvNoStatus($id, 'cancelado', $tenantId);
            $saida[$id] = ['crmv' => $crmv, 'impedimento' => $crmv ? null : $this->motivoParaNaoAlterarStatus($id, 'cancelado', $tenantId),
                'versao' => $versoes[$id] ?? ''];
        }

        return $saida;
    }

    /**
     * A agenda do tenant num período (padrão: de hoje até 6 dias depois), com o pet, o tutor, o profissional e o
     * serviço de cada horário. Datas AAAA-MM-DD no fuso da aplicação; até 200, do mais cedo para o mais tarde.
     */
    public function buscarPorFiltro(?string $dataInicio, ?string $dataFim, ?string $setor, ?int $profissionalId, ?int $petId, ?string $status, int $tenantId, ?string $petNome = null, ?string $tutorNome = null, ?string $profissionalNome = null): Collection
    {
        $fuso = (string) config('app.timezone');
        foreach (['de início' => $dataInicio, 'de fim' => $dataFim] as $qual => $informada) {
            if ($informada !== null && $informada !== '' && $this->dia($informada) === null) {
                throw new RegraDeNegocioException("A data {$qual} da agenda deve estar no formato AAAA-MM-DD (ex.: 2026-12-15).");
            }
        }
        $inicio = $this->dia($dataInicio) ?? CarbonImmutable::now($fuso)->startOfDay();
        $fim = ($this->dia($dataFim) ?? $inicio->addDays(6))->endOfDay();

        return Agendamento::query()
            ->join('pets', 'pets.id', '=', 'agendamentos.pet_id')
            ->join('tutores', 'tutores.id', '=', 'pets.tutor_id')
            ->join('users', 'users.id', '=', 'agendamentos.profissional_id')
            ->join('catalogo_itens', 'catalogo_itens.id', '=', 'agendamentos.catalogo_item_id')
            ->where('agendamentos.tenant_id', $tenantId)
            ->whereBetween('agendamentos.inicio', [$inicio, $fim])
            ->when($setor, fn ($query) => $query->where('agendamentos.setor', $setor))
            ->when($profissionalId, fn ($query) => $query->where('agendamentos.profissional_id', $profissionalId))
            ->when($petId, fn ($query) => $query->where('agendamentos.pet_id', $petId))
            // 25/11: filtros POR NOME, sem número, todos combináveis: o animal ("agenda do Thor"), o cliente/tutor ("os do Diego") e o
            // profissional ("os da estetica1"). Cada palavra do nome precisa casar; o join já é do tenant.
            ->tap(fn (Builder $query) => $this->comPalavrasDoNome($query, $petNome, 'pets.nome'))
            ->tap(fn (Builder $query) => $this->comPalavrasDoNome($query, $tutorNome, 'tutores.nome'))
            ->tap(fn (Builder $query) => $this->comPalavrasDoNome($query, $profissionalNome, 'users.name'))
            ->when($status, fn ($query) => $query->where('agendamentos.status', $status))
            ->orderBy('agendamentos.inicio')
            ->limit(200)
            ->get(['agendamentos.*', 'pets.nome as pet', 'tutores.nome as tutor', 'users.name as profissional', 'catalogo_itens.nome_comercial as servico']);
    }

    /** Tipos de data da consulta: o dia marcado do atendimento, o momento em que foi gravado e o da última alteração. */
    public const TIPOS_DE_DATA = ['marcado' => 'agendamentos.inicio', 'gravacao' => 'agendamentos.created_at', 'alteracao' => 'agendamentos.updated_at'];

    /** Teto de linhas de uma consulta da agenda (e do "quantos" pedido). */
    public const LIMITE_DA_CONSULTA = 200;

    /**
     * Consulta da agenda com todos os filtros (26/11): período pelo TIPO de data (dia marcado, gravação ou última alteração), hora,
     * dia da semana, passado/futuro, serviço (nome ou categoria), pet, tutor, profissional, status, origem, cobrado, id, ordenar e
     * quantos. O tenant é sempre o do chamador; filtros combinam (E). Sem datas, o padrão é hoje + 6 dias — a não ser que o pedido
     * já limite por si ("o último realizado", status fechado, passado/futuro, outro tipo de data): aí vale o histórico todo.
     *
     * @param  array<string, mixed>  $f
     * @return Collection<int, Agendamento>
     */
    public function buscarAvancado(array $f, int $tenantId): Collection
    {
        $f = self::sanearFiltros($f);
        $fuso = (string) config('app.timezone');
        $texto = fn (string $chave): ?string => is_string($f[$chave] ?? null) && trim($f[$chave]) !== '' ? trim($f[$chave]) : null;
        $tipo = isset(self::TIPOS_DE_DATA[$f['tipo_data'] ?? null]) ? $f['tipo_data'] : 'marcado';
        $ordem = isset(self::TIPOS_DE_DATA[$f['ordenar'] ?? null]) ? $f['ordenar'] : null;
        $sentido = ($f['sentido'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $limite = isset($f['limite']) && is_numeric($f['limite']) ? max(1, min((int) $f['limite'], 50)) : null;
        $quando = in_array($f['quando'] ?? null, ['passado', 'futuro'], true) ? $f['quando'] : null;
        $status = $texto('status');

        $dia = $texto('dia');
        $ini = $dia ?? $texto('data_inicio');
        $fim = $dia ?? $texto('data_fim');
        foreach (['de início' => $ini, 'de fim' => $fim] as $qual => $informada) {
            if ($informada !== null && $this->dia($informada) === null) {
                throw new RegraDeNegocioException("A data {$qual} da agenda deve estar no formato AAAA-MM-DD (ex.: 2026-12-15).");
            }
        }
        // Sem período e sem dizer a ordem: status fechado ("os realizados") mostra os MAIS RECENTES primeiro, e só um "quantos"
        // ("os 3 próximos") vale para o que ainda vai acontecer — nunca os mais antigos de toda a história.
        $fechado = in_array($status, ['realizado', 'faltou', 'cancelado'], true);
        $semPeriodoPedido = $ini === null && $fim === null;
        $sentido = self::sentidoEfetivo($f);
        if ($quando === null && $semPeriodoPedido && $ordem === null && $limite !== null && ! $fechado && $tipo === 'marcado' && ! isset($f['id']) && $sentido === 'asc') {
            $quando = 'futuro';
        }
        // 08/12: busca da TELA (pet, tutor ou ID), fora dos parâmetros da tool: a IA não a vê. Olha o histórico todo, do mais recente.
        $busca = app(RecorteDaTela::class)->ler()['busca'] ?? null;
        if ($busca !== null) {
            $sentido = 'desc';
        }
        // O pedido já se limita sozinho: sem período, a consulta olha o histórico todo (o teto e o "quantos" seguram o tamanho).
        $limitaSozinho = $busca !== null || $tipo !== 'marcado' || $ordem !== null || $limite !== null || $quando !== null || isset($f['id'])
            || in_array($status, ['realizado', 'faltou', 'cancelado'], true);
        if ($ini === null && $fim === null && ! $limitaSozinho) {
            $inicioDia = CarbonImmutable::now($fuso)->startOfDay();
            $inicio = $inicioDia;
            $fimDia = $inicioDia->addDays(6)->endOfDay();
        } else {
            $inicio = $ini === null ? null : $this->dia($ini);
            $fimDia = $fim !== null ? $this->dia($fim)->endOfDay() : ($inicio !== null && ! $limitaSozinho ? $inicio->addDays(6)->endOfDay() : null);
        }
        $coluna = self::TIPOS_DE_DATA[$tipo];
        $horaDe = $this->horaDoFiltro($texto('hora_de'));
        $horaAte = $this->horaDoFiltro($texto('hora_ate'));
        $servico = $texto('servico');
        $palavrasDoServico = $servico === null ? [] : ($this->palavrasDaBusca($servico) ?: [$servico]);
        $semana = $this->diaDaSemana($texto('dia_semana'));

        $linhas = Agendamento::query()
            ->join('pets', 'pets.id', '=', 'agendamentos.pet_id')
            ->join('tutores', 'tutores.id', '=', 'pets.tutor_id')
            ->join('users', 'users.id', '=', 'agendamentos.profissional_id')
            ->join('catalogo_itens', 'catalogo_itens.id', '=', 'agendamentos.catalogo_item_id')
            ->where('agendamentos.tenant_id', $tenantId)
            ->when($inicio !== null, fn ($q) => $q->where($coluna, '>=', $inicio))
            ->when($fimDia !== null, fn ($q) => $q->where($coluna, '<=', $fimDia))
            ->when($quando === 'passado', fn ($q) => $q->where('agendamentos.inicio', '<', CarbonImmutable::now($fuso)))
            ->when($quando === 'futuro', fn ($q) => $q->where('agendamentos.inicio', '>=', CarbonImmutable::now($fuso)))
            ->when($horaDe !== null, fn ($q) => $q->whereRaw('time(agendamentos.inicio) >= ?', [$horaDe]))
            ->when($horaAte !== null, fn ($q) => $q->whereRaw('time(agendamentos.inicio) <= ?', [$horaAte]))
            // Dia da semana no SQL (0 = domingo), antes do teto de linhas: o corte nunca esconde resultado em silêncio.
            ->when($semana !== null, fn ($q) => $q->whereRaw((DB::getDriverName() === 'sqlite' ? "cast(strftime('%w', agendamentos.inicio) as integer)" : '(dayofweek(agendamentos.inicio) - 1)').' = ?', [$semana]))
            ->when(isset($f['id']) && is_numeric($f['id']), fn ($q) => $q->where('agendamentos.id', (int) $f['id']))
            ->when($texto('setor'), fn ($q, $setor) => $q->where('agendamentos.setor', $setor))
            ->when(isset($f['profissional_id']), fn ($q) => $q->where('agendamentos.profissional_id', (int) $f['profissional_id']))
            ->when(isset($f['pet_id']), fn ($q) => $q->where('agendamentos.pet_id', (int) $f['pet_id']))
            ->tap(fn (Builder $q) => $this->comPalavrasDoNome($q, $texto('pet'), 'pets.nome'))
            ->tap(fn (Builder $q) => $this->comPalavrasDoNome($q, $texto('tutor'), 'tutores.nome'))
            ->tap(fn (Builder $q) => $this->comPalavrasDoNome($q, $texto('profissional'), 'users.name'))
            ->when($status !== null, fn ($q) => $q->where('agendamentos.status', $status))
            ->when(in_array($f['origem'] ?? null, Agendamento::ORIGENS, true), fn ($q) => $q->where('agendamentos.origem', $f['origem']))
            ->when($busca !== null, fn ($q) => $this->buscarNaTela($q, $busca, 'agendamentos.id', ['pets.nome', 'tutores.nome']))
            ->when(in_array($f['cobrado'] ?? null, ['sim', 'nao'], true), function ($q) use ($f, $tenantId) {
                $existe = fn ($sub) => $sub->select(DB::raw(1))->from('cobrancas')->whereColumn('cobrancas.agendamento_id', 'agendamentos.id')
                    ->where('cobrancas.tenant_id', $tenantId)->where('cobrancas.status', '!=', 'cancelada');

                return $f['cobrado'] === 'sim' ? $q->whereExists($existe) : $q->whereNotExists($existe);
            })
            ->tap(function (Builder $q) use ($palavrasDoServico) {
                // "banho", "consulta", "cirurgia": casa com o nome do serviço OU com a categoria dele.
                foreach ($palavrasDoServico as $palavra) {
                    $nome = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $palavra);
                    $categoria = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Str::ascii($palavra));
                    $q->where(fn ($w) => $w->whereRaw("catalogo_itens.nome_comercial like ? escape '!'", ["%{$nome}%"])
                        ->orWhereRaw("catalogo_itens.categoria like ? escape '!'", ["%{$categoria}%"]));
                }
            })
            ->orderBy($ordem !== null ? self::TIPOS_DE_DATA[$ordem] : 'agendamentos.inicio', $sentido)
            ->orderBy('agendamentos.id', $sentido)
            ->limit(self::LIMITE_DA_CONSULTA)
            ->get(['agendamentos.*', 'pets.nome as pet', 'tutores.nome as tutor', 'users.name as profissional', 'catalogo_itens.nome_comercial as servico']);

        return $limite === null ? $linhas : $linhas->take($limite)->values();
    }

    /** O sentido que a consulta realmente usa (a frase usa o mesmo): o pedido, ou "mais recentes primeiro" para status fechado sem período nem ordem. */
    public static function sentidoEfetivo(array $f): string
    {
        $f = self::sanearFiltros($f);
        if (isset($f['sentido'])) {
            return $f['sentido'];
        }
        $fechado = in_array($f['status'] ?? null, ['realizado', 'faltou', 'cancelado'], true);

        return $fechado && ! isset($f['ordenar']) && ! isset($f['dia']) && ! isset($f['data_inicio']) && ! isset($f['data_fim']) ? 'desc' : 'asc';
    }

    /**
     * Só chaves conhecidas e com o tipo certo (a IA pode mandar array ou texto onde se espera número). O que não serve é descartado.
     *
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    public static function sanearFiltros(array $f): array
    {
        $limpo = [];
        foreach (['dia', 'data_inicio', 'data_fim', 'setor', 'pet', 'tutor', 'profissional', 'servico', 'hora_de', 'hora_ate', 'dia_semana'] as $chave) {
            if (is_string($f[$chave] ?? null) && trim($f[$chave]) !== '') {
                $limpo[$chave] = mb_substr(trim($f[$chave]), 0, 100);
            }
        }
        $enums = ['tipo_data' => array_keys(self::TIPOS_DE_DATA), 'ordenar' => array_keys(self::TIPOS_DE_DATA), 'sentido' => ['asc', 'desc'],
            'quando' => ['passado', 'futuro'], 'origem' => Agendamento::ORIGENS, 'cobrado' => ['sim', 'nao'], 'status' => Agendamento::STATUS];
        foreach ($enums as $chave => $validos) {
            if (is_string($f[$chave] ?? null) && in_array($f[$chave], $validos, true)) {
                $limpo[$chave] = $f[$chave];
            }
        }
        foreach (['id', 'limite', 'profissional_id', 'pet_id'] as $chave) {
            $valor = $f[$chave] ?? null;
            if ((is_int($valor) || (is_string($valor) && preg_match('/^\d{1,18}$/', $valor) === 1)) && (int) $valor >= 1) {
                $limpo[$chave] = (int) $valor;
            }
        }

        return $limpo;
    }

    /** "9", "09:30", "9h30" → "09:30:00"; fora disso, sem filtro de hora. */
    private function horaDoFiltro(?string $valor): ?string
    {
        if ($valor !== null && preg_match('/^(\d{1,2})(?:[:h](\d{2}))?h?$/', $valor, $m) === 1 && (int) $m[1] <= 23 && (int) ($m[2] ?? 0) <= 59) {
            return sprintf('%02d:%02d:00', (int) $m[1], (int) ($m[2] ?? 0));
        }

        return null;
    }

    /** "segunda", "sáb", "domingo" → 0 (domingo) a 6 (sábado); desconhecido → null. */
    private function diaDaSemana(?string $valor): ?int
    {
        $chave = $valor === null ? '' : substr(Str::ascii(mb_strtolower($valor)), 0, 3);

        return ['dom' => 0, 'seg' => 1, 'ter' => 2, 'qua' => 3, 'qui' => 4, 'sex' => 5, 'sab' => 6][$chave] ?? null;
    }

    /** Quantos candidatos a lista de escolha mostra; os localizadores trazem um a mais para ela saber que há outros. */
    public const LIMITE_DA_ESCOLHA = 6;

    /**
     * Para mudar o status: agendamento ainda em aberto (agendado ou confirmado), por id ou pelo que o usuário disse.
     * $setores (15/11): só os setores que o papel vê na agenda; fora deles o agendamento é tratado como inexistente.
     * Cada um vem com as colunas da tabela da agenda (lista de escolha igual à da agenda).
     */
    public function localizarEmAberto(?int $id, ?string $busca, int $tenantId, ?array $setores = null): Collection
    {
        [$nome, $quando] = $this->separarQuando((string) $busca);
        $palavras = $this->palavrasDaBusca($nome);
        // Nome curto ("Bo") não vira palavra: procura o texto inteiro.
        if ($palavras === [] && $nome !== '') {
            $palavras = [$nome];
        }
        if (! $id && $palavras === [] && $quando === []) {
            return new Collection;
        }

        $consulta = $this->comColunasDaAgenda(Agendamento::query())
            ->where('agendamentos.tenant_id', $tenantId)
            ->when($setores !== null, fn ($query) => $query->whereIn('agendamentos.setor', $setores))
            ->whereIn('agendamentos.status', array_keys(self::TRANSICOES))
            ->when($id, fn ($query) => $query->where('agendamentos.id', $id));
        if (! $id) {
            $this->filtrarPorQuando($consulta, $quando);
            $this->filtrarPorPalavras($consulta, $palavras);
        }

        return $this->futurosPrimeiro($consulta)
            ->limit(self::LIMITE_DA_ESCOLHA + 1)
            ->get($this->selecaoDaAgenda())
            ->each(fn (Agendamento $a) => $this->horarioNaLinha($a));
    }

    /** Cancelar um agendamento de categoria restrita (cirurgia) passa pela mesma regra do CRMV + senha. */
    private function conferirCancelamento(Agendamento $agendamento, string $novoStatus, ?array $autorizacao, int $tenantId): void
    {
        if ($novoStatus === 'cancelado') {
            $this->conferirRestrito($this->servicoDoTenant($agendamento->catalogo_item_id, $tenantId), $agendamento, (int) $agendamento->profissional_id, $autorizacao, $tenantId, cancelamento: true);
        }
    }

    /** Cirurgia e internação: "faltou" só a partir do início do agendamento (FALTOU_SO_DEPOIS_DO_INICIO). */
    private function conferirFaltou(Agendamento $agendamento, string $novoStatus, int $tenantId): void
    {
        if ($novoStatus !== 'faltou') {
            return;
        }
        $categoria = CatalogoItem::query()->where('tenant_id', $tenantId)->whereKey($agendamento->catalogo_item_id)->value('categoria');
        if (! in_array($categoria, self::FALTOU_SO_DEPOIS_DO_INICIO, true)) {
            return;
        }
        $inicio = CarbonImmutable::instance($agendamento->inicio)->setTimezone((string) config('app.timezone'));
        if ($inicio->gt(CarbonImmutable::now($inicio->getTimezone()))) {
            $comoDesfazer = in_array($categoria, $this->categoriasRestritas(), true) ? 'use cancelar (com CRMV e senha)' : 'use cancelar';
            throw new RegraDeNegocioException('"Faltou" só vale a partir do início do agendamento ('.$inicio->format('d/m H:i').'). Antes disso, para desfazer, '.$comoDesfazer.'.');
        }
    }

    /** O Confirmar desta mudança de status pede CRMV + senha? Só cancelar cirurgia. */
    public function exigeCrmvNoStatus(int $id, mixed $novoStatus, int $tenantId): bool
    {
        return $novoStatus === 'cancelado' && $this->exigeCrmv($id, null, $tenantId);
    }

    /** As regras da mudança de status (transição, cobrança viva, prontuário), com leitura travada. */
    private function conferirStatus(Agendamento $agendamento, string $novoStatus): void
    {
        if (! in_array($novoStatus, self::TRANSICOES[$agendamento->status] ?? [], true)) {
            throw new RegraDeNegocioException("Um agendamento {$agendamento->status} não pode passar para {$novoStatus}.");
        }
        if (in_array($novoStatus, Agendamento::STATUS_LIVRES, true)) {
            // Defesa: com cobrança viva (não cancelada), o agendamento não é desfeito. Paga sai por estorno.
            if ($this->existeTravado(Cobranca::where('agendamento_id', $agendamento->id)->where('status', '!=', 'cancelada'))) {
                throw new RegraDeNegocioException("Este agendamento tem cobrança: cancele ou estorne a cobrança antes de marcá-lo como {$novoStatus}.");
            }
            // O atendimento já foi registrado: cancelado ou faltou seria um estado final que impede a cobrança para sempre.
            if ($this->existeTravado(Prontuario::where('agendamento_id', $agendamento->id))) {
                throw new RegraDeNegocioException("Este agendamento já tem prontuário: o atendimento aconteceu e não pode ser marcado como {$novoStatus}.");
            }
        }
    }

    /** A ficha abriu com $versao (o updated_at de então); se o agendamento mudou depois, recusa. Null = sem ficha (seeder, código). */
    private function conferirVersao(Agendamento $agendamento, ?string $versao): void
    {
        if ($versao !== null && (string) $agendamento->getRawOriginal('updated_at') !== $versao) {
            throw new RegraDeNegocioException(self::RECUSA_VERSAO);
        }
    }

    /** AAAA-MM-DD estrito, no fuso da aplicação, ou null. */
    private function dia(?string $valor): ?CarbonImmutable
    {
        if ($valor === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) !== 1) {
            return null;
        }
        $dia = CarbonImmutable::createFromFormat('!Y-m-d', $valor, (string) config('app.timezone'));

        return $dia !== false && $dia->format('Y-m-d') === $valor ? $dia : null;
    }

    private function grade(int $tenantId): GradeDaAgenda
    {
        return GradeDaAgenda::daConfiguracao($tenantId);
    }

    /** @return array{servico: CatalogoItem, inicio: CarbonImmutable, fim: CarbonImmutable, origem: string, profissional_id: int} */
    private function conferir(array $dados, int $tenantId, ?array $autorizacao = null, bool $travar = false): array
    {
        $origem = $dados['origem'] ?? 'normal';
        if (! in_array($origem, Agendamento::ORIGENS, true)) {
            throw new RegraDeNegocioException('Origem do agendamento inválida.');
        }

        $pet = $this->doTenant(Pet::class, $dados['pet_id'] ?? null, $tenantId, 'o pet');
        // Corrida com o arquivar: na gravação (travar) relê o pet com trava, na mesma ordem do arquivar (pet antes dos agendamentos).
        if ($travar) {
            $pet = Pet::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($pet->id);
        }
        if ($pet->inativado_em !== null) {
            throw new RegraDeNegocioException("{$pet->nome} está arquivado: reative o cadastro antes de agendar.");
        }
        $servico = $this->servicoDoTenant($dados['catalogo_item_id'] ?? null, $tenantId);
        $this->conferirServicoAtivo($servico);
        // Em branco = "qualquer profissional" (escolhido abaixo, depois do início). Encaixe de emergência não escolhe: exige o profissional.
        if (blank($dados['profissional_id'] ?? null) && ($dados['origem'] ?? 'normal') === 'encaixe_emergencia') {
            throw new RegraDeNegocioException('O encaixe de emergência exige o profissional: escolha quem atendeu.');
        }
        $qualquer = blank($dados['profissional_id'] ?? null) && ($dados['origem'] ?? 'normal') !== 'encaixe_emergencia';
        if (! $qualquer) {
            $this->profissionalDoSetor($dados['profissional_id'] ?? null, $servico->setor, $tenantId);
        }

        $inicio = $this->momento($dados['inicio'] ?? null);
        if ($inicio === null) {
            throw new RegraDeNegocioException('Informe o início com data e hora.');
        }
        if ($qualquer) {
            $dados['profissional_id'] = $this->escolherProfissional($servico, $inicio, $tenantId, null, $travar);
        }
        // O fim não é pedido na tela nem à IA: o servidor calcula pelo modelo do setor (o "fim" dos dados é ignorado).
        $fim = $this->grade($tenantId)->fim($servico->setor, $servico->categoria, $inicio);
        $this->conferirDuracaoMaxima($inicio, $fim, 'agendamento');

        if ($origem === 'encaixe_emergencia') {
            if ($servico->setor !== 'clinica') {
                throw new RegraDeNegocioException('Encaixe de emergência é só da clínica.');
            }
            if ($inicio->gt(now())) {
                throw new RegraDeNegocioException('Encaixe de emergência registra um atendimento que já começou: o início não pode estar no futuro.');
            }
        } else {
            $this->conferirRestrito($servico, null, (int) $dados['profissional_id'], $autorizacao, $tenantId);
            $this->conferirNaoPassou($servico->setor, $inicio, 'agendar', $tenantId);
            $this->conferirHorario($servico, (int) $dados['profissional_id'], $inicio, $tenantId);
        }

        return ['servico' => $servico, 'inicio' => $inicio, 'fim' => $fim, 'origem' => $origem, 'profissional_id' => (int) $dados['profissional_id']];
    }

    /**
     * Quem atende nos setores informados (contas ativas do tenant), para o filtro por profissional da tela da Agenda.
     *
     * @return array<int, array{id: int, nome: string}>
     */
    public function profissionaisDosSetores(array $setores, int $tenantId): array
    {
        $papeis = array_merge(...array_values(array_intersect_key(self::PROFISSIONAIS, array_flip($setores))) ?: [[]]);

        return User::query()->where('tenant_id', $tenantId)->where('ativo', true)->whereIn('papel', $papeis)->orderBy('name')
            ->get(['id', 'name'])->map(fn (User $u) => ['id' => (int) $u->id, 'nome' => (string) $u->name])->all();
    }

    /** Os profissionais do setor no tenant, em ordem de id (a ordem única de trava e de desempate). @return int[] */
    private function idsDosCandidatos(string $setor, int $tenantId): array
    {
        return User::query()->where('tenant_id', $tenantId)->where('ativo', true)->whereIn('papel', self::PROFISSIONAIS[$setor] ?? [])->orderBy('id')
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** Cirurgia, internação e afins: o profissional é explícito (CRMV), não existe "qualquer". */
    private function exigeEscolherProfissional(CatalogoItem $servico, int $tenantId): bool
    {
        return $servico->setor === 'clinica' && (in_array($servico->categoria, $this->categoriasRestritas(), true) || $this->grade($tenantId)->foraDaAgenda($servico->categoria));
    }

    /**
     * "Qualquer profissional" (25/11, decisão do Lucas): entre os do setor com vaga no horário, o que tem MENOS atendimentos
     * no dia (ativos e realizados; cancelado e faltou não contam); empate vai para o menor id. $preferido (remarcar: o atual)
     * ganha se tiver vaga. Cirurgia e internação não usam: o profissional é explícito (regra do CRMV). Com $travar, a leitura
     * dos agendamentos é a travada da transação de quem grava.
     */
    private function escolherProfissional(CatalogoItem $servico, CarbonImmutable $inicio, int $tenantId, ?int $ignorarId, bool $travar, ?int $preferido = null, ?int $seNinguemLivre = null): int
    {
        if ($this->exigeEscolherProfissional($servico, $tenantId)) {
            throw new RegraDeNegocioException('Este serviço não tem "qualquer profissional": escolha quem atende.');
        }
        $ids = $this->idsDosCandidatos($servico->setor, $tenantId);
        if ($ids === []) {
            throw new RegraDeNegocioException(self::RECUSA_PROFISSIONAL[$servico->setor] ?? 'Não há profissional para este serviço.');
        }
        $grade = $this->grade($tenantId);
        $dia = $inicio->startOfDay();
        $ocupados = $this->ocupados($ids, $dia, $dia->addDay(), $tenantId, $ignorarId, $travar);
        $livres = [];
        foreach ($ids as $id) {
            if ($grade->motivo($servico->setor, $servico->categoria, $inicio, $ocupados[$id] ?? []) === null) {
                $livres[$id] = count($ocupados[$id] ?? []);
            }
        }
        if ($livres === []) {
            // Remarcar e trocar o serviço: sem ninguém livre, segue com o atual e a própria grade explica o motivo (vaga, conflito).
            if ($seNinguemLivre !== null) {
                return $seNinguemLivre;
            }

            throw new RegraDeNegocioException('Nenhum profissional livre neste horário. Escolha outro horário.');
        }
        if ($preferido !== null && isset($livres[$preferido])) {
            return $preferido;
        }
        asort($livres); // estável: o empate mantém a ordem de id

        return (int) array_key_first($livres);
    }

    private function servicoDoTenant(mixed $id, int $tenantId): CatalogoItem
    {
        $servico = $this->doTenant(CatalogoItem::class, $id, $tenantId, 'o serviço');
        if ($servico->tipo !== 'servico') {
            throw new RegraDeNegocioException("{$servico->nome_comercial} é um produto: agende um serviço.");
        }

        return $servico;
    }

    /** Só para marcação NOVA (agendar e trocar o serviço): o que já está na agenda segue remarcável e cancelável. */
    private function conferirServicoAtivo(CatalogoItem $servico): void
    {
        if ($servico->inativado_em !== null) {
            throw new RegraDeNegocioException("{$servico->nome_comercial} está arquivado: escolha um serviço ativo.");
        }
    }

    private function profissionalDoSetor(mixed $id, string $setor, int $tenantId): User
    {
        return $this->usuarioDoTenant($id, $tenantId, self::PROFISSIONAIS[$setor] ?? [], 'o profissional', self::RECUSA_PROFISSIONAL[$setor] ?? 'Profissional inválido para este serviço.');
    }

    /** Sem um máximo válido na configuração, recusa (falha fechada). */
    private function conferirDuracaoMaxima(CarbonImmutable $inicio, CarbonImmutable $fim, string $oQue): void
    {
        $maximo = max(0, (int) config('sentinel.agenda_duracao_maxima_minutos'));
        if ($maximo < 1) {
            throw new RegraDeNegocioException("Não dá para gravar o {$oQue}: o limite de duração da agenda não está configurado.");
        }
        if ($inicio->diffInMinutes($fim) > $maximo) {
            throw new RegraDeNegocioException('Um agendamento dura no máximo '.$this->duracaoPorExtenso($maximo).'.');
        }
    }

    /** Clínica: bloco encerrado fica fechado (em andamento, ainda aceita). Petshop: início antes de agora é recusado. */
    private function conferirNaoPassou(string $setor, CarbonImmutable $inicio, string $verbo, int $tenantId): void
    {
        if (! $this->grade($tenantId)->jaPassou($setor, $inicio, CarbonImmutable::now($inicio->getTimezone()))) {
            return;
        }
        $para = $verbo === 'agendar' ? 'agendar no passado' : $verbo.' para um horário que já passou';

        throw new RegraDeNegocioException($setor === 'clinica'
            ? "Não dá para {$para}: esse bloco já terminou. Escolha um bloco de agora em diante."
            : "Não dá para {$para}: o início precisa ser agora ou depois.");
    }

    /**
     * Vaga (clínica) ou conflito (petshop) do profissional no horário, pela GradeDaAgenda, com a leitura dos
     * agendamentos dele TRAVADA: dentro da transação de quem grava, dois pedidos simultâneos não passam os dois.
     * $ignorarId: o próprio agendamento (remarcar, trocar o serviço).
     */
    private function conferirHorario(CatalogoItem $servico, int $profissionalId, CarbonImmutable $inicio, int $tenantId, ?int $ignorarId = null): void
    {
        if ($servico->setor === 'clinica' && $this->grade($tenantId)->foraDaAgenda($servico->categoria)) {
            return; // internação: registrada com a data de entrada, sem ocupar a agenda do veterinário
        }
        $dia = $inicio->startOfDay();
        $ocupados = $this->ocupados([$profissionalId], $dia, $dia->addDay(), $tenantId, $ignorarId, travar: true)[$profissionalId] ?? [];
        $grade = $this->grade($tenantId);
        $motivo = $grade->motivo($servico->setor, $servico->categoria, $inicio, $ocupados);

        if ($motivo !== null) {
            // 15/11 (substituição): quem está no caminho, pelo número e pelo horário (sem pet nem tutor), para escolher outro.
            $de = $servico->setor === 'clinica' ? ($grade->blocoQueContem($inicio) ?? $inicio) : $inicio;
            $ate = $grade->fim($servico->setor, $servico->categoria, $inicio);
            $noCaminho = array_filter($ocupados, fn (array $o) => $o['inicio']->lt($ate) && $o['fim']->gt($de));
            if ($servico->setor === 'clinica' && $noCaminho !== []) {
                $motivo .= ' No caminho: '.implode(', ', array_map(fn (array $o) => '#'.$o['id'].' ('.$o['inicio']->format('H:i').'–'.$o['fim']->format('H:i').')', $noCaminho)).'.';
            }

            throw new RegraDeNegocioException($motivo);
        }
    }

    /**
     * Cirurgia e internação (config sentinel.agenda.clinica.restritas_crmv; decisão do Lucas, 15/11): agendar, remarcar ou
     * trocar PARA elas, ou mexer num agendamento que já é delas, só por quem tem CRMV no perfil. Substituição (o vet
     * faltou): trocar o profissional de um desses só para o próprio usuário logado. A gravação exige que o usuário tenha
     * confirmado com CRMV + senha (reautenticado = true, posto pelo /agente/confirmar). reautenticado = null é o Revisar
     * (a senha só vem no Confirmar). Sem $autorizacao (seeder, código): recusa. O encaixe de emergência não passa aqui.
     *
     * @param  ?array{ator: User, reautenticado: ?bool}  $autorizacao
     */
    private function conferirRestrito(CatalogoItem $alvo, ?Agendamento $atual, int $profissionalNovo, ?array $autorizacao, int $tenantId, bool $cancelamento = false): void
    {
        $restritas = $this->categoriasRestritas();
        $atualRestrito = $atual !== null && in_array(CatalogoItem::query()->where('tenant_id', $tenantId)->whereKey($atual->catalogo_item_id)->value('categoria'), $restritas, true);
        if (! $atualRestrito && ! in_array($alvo->categoria, $restritas, true)) {
            return;
        }

        $ator = $autorizacao['ator'] ?? null;
        if (! $ator instanceof User || (int) $ator->tenant_id !== $tenantId || blank($ator->crmv)) {
            throw new RegraDeNegocioException(self::RECUSA_SEM_CRMV);
        }
        if ($atual === null && $profissionalNovo !== (int) $ator->id) {
            throw new RegraDeNegocioException(self::RECUSA_CIRURGIA_PARA_OUTRO);
        }
        // Remarcar (ou assumir) uma cirurgia que já existe: depois da mudança, o profissional é quem está logado. Mover a de um
        // colega mantendo o colega é recusado (revisão de 16/11). Cancelar vale para qualquer usuário com CRMV.
        if ($atual !== null && ! $cancelamento && $profissionalNovo !== (int) $ator->id) {
            throw new RegraDeNegocioException(self::RECUSA_SUBSTITUICAO);
        }
        $noRevisar = array_key_exists('reautenticado', $autorizacao) && $autorizacao['reautenticado'] === null;
        if (! $noRevisar && ($autorizacao['reautenticado'] ?? false) !== true) {
            throw new RegraDeNegocioException(self::RECUSA_SEM_REAUTENTICACAO);
        }
    }

    /** @return string[] */
    private function categoriasRestritas(): array
    {
        return array_values(array_map('strval', (array) (config('sentinel.agenda.clinica.restritas_crmv') ?? ['cirurgia'])));
    }

    /**
     * O Confirmar desta ficha pede CRMV + senha? Sim quando o serviço pedido ou o do agendamento que já existe é de uma
     * categoria restrita (cirurgia, internação). Só leitura, no tenant.
     */
    public function exigeCrmv(?int $agendamentoId, mixed $catalogoItemId, int $tenantId): bool
    {
        $ids = array_values(array_filter([
            $this->idValido($catalogoItemId),
            $agendamentoId !== null && $agendamentoId >= 1 ? Agendamento::query()->where('tenant_id', $tenantId)->whereKey($agendamentoId)->value('catalogo_item_id') : null,
        ]));

        return $ids !== [] && CatalogoItem::query()->where('tenant_id', $tenantId)->whereIn('id', $ids)->whereIn('categoria', $this->categoriasRestritas())->exists();
    }

    /**
     * Agendamentos ATIVOS (não cancelados nem faltas) dos profissionais que cruzam [de, ate), por profissional, no
     * formato da GradeDaAgenda (exclusivo = a categoria ocupa o bloco inteiro). Travada, a leitura é a que vale dentro
     * da transação do executor: uma leitura comum veria a foto de antes (InnoDB, REPEATABLE READ). A categoria vem de
     * uma 2ª leitura, sem trava (o catálogo não muda a vaga de ninguém).
     *
     * @param  int[]  $profissionais
     * @return array<int, array<int, array{inicio: CarbonImmutable, fim: CarbonImmutable, exclusivo: bool}>>
     */
    private function ocupados(array $profissionais, CarbonInterface $de, CarbonInterface $ate, int $tenantId, ?int $ignorarId, bool $travar): array
    {
        $consulta = Agendamento::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('profissional_id', $profissionais)
            ->whereNotIn('status', Agendamento::STATUS_LIVRES)
            ->where('inicio', '<', $ate)
            ->where('fim', '>', $de)
            ->when($ignorarId, fn ($query) => $query->where('id', '!=', $ignorarId));
        $linhas = ($travar ? $consulta->lockForUpdate() : $consulta)->get(['id', 'profissional_id', 'catalogo_item_id', 'inicio', 'fim']);

        $categorias = CatalogoItem::query()->where('tenant_id', $tenantId)
            ->whereIn('id', $linhas->pluck('catalogo_item_id')->unique()->all())->pluck('categoria', 'id');
        $grade = $this->grade($tenantId);
        $porProfissional = [];
        foreach ($linhas as $linha) {
            if ($grade->foraDaAgenda($categorias[$linha->catalogo_item_id] ?? null)) {
                continue; // internação não ocupa a agenda do veterinário
            }
            $porProfissional[(int) $linha->profissional_id][] = [
                'id' => (int) $linha->id,
                'inicio' => CarbonImmutable::instance($linha->inicio),
                'fim' => CarbonImmutable::instance($linha->fim),
                'exclusivo' => $grade->blocosExclusivos($categorias[$linha->catalogo_item_id] ?? null) > 0,
            ];
        }

        return $porProfissional;
    }

    /**
     * Remarcar: muda o início (e, se pedido, o profissional, do mesmo setor) de um agendamento em aberto; o fim
     * recalcula pelo modelo do setor. Pet, serviço, setor, origem e status continuam. Nunca cria um agendamento novo.
     * Mesmas regras do agendar para o novo horário, sem contar o próprio agendamento.
     * Registro de outro tenant: ModelNotFoundException (inexistente).
     */
    public function remarcar(int $id, mixed $inicio, int $tenantId, mixed $profissionalId = null, ?string $versao = null, ?array $autorizacao = null): Agendamento
    {
        return DB::transaction(function () use ($id, $inicio, $tenantId, $profissionalId, $versao, $autorizacao) {
            // Mesma ordem de trava do agendar (o profissional primeiro, depois os agendamentos): sem impasse entre os dois.
            // A 1ª leitura não trava: só diz de quem é o agendamento (outro tenant: ModelNotFoundException).
            $atual = Agendamento::query()->where('tenant_id', $tenantId)->findOrFail($id);
            // Em branco = "qualquer": trava também todos os candidatos do setor (em ordem de id) antes de escolher.
            $this->travarProfissionais((int) $atual->profissional_id, $this->idValido($profissionalId), blank($profissionalId) ? $this->idsDosCandidatos((string) $atual->setor, $tenantId) : []);
            $agendamento = Agendamento::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id);
            $this->conferirVersao($agendamento, $versao);

            [$novoInicio, $novoFim, $novoProfissional] = $this->conferirRemarcacao($agendamento, $inicio, $profissionalId, $tenantId, $autorizacao, travar: true);
            $agendamento->update(['inicio' => $novoInicio, 'fim' => $novoFim, 'profissional_id' => $novoProfissional]);

            return $agendamento;
        });
    }

    /**
     * Remarcar e trocar o serviço podem mudar o profissional: travam o atual e o de destino SEMPRE em ordem de id. Duas
     * trocas cruzadas (A→B e B→A ao mesmo tempo) esperam uma pela outra em vez de travar em impasse.
     */
    private function travarProfissionais(int $atual, ?int $destino, array $candidatos = []): void
    {
        User::query()->whereKey(array_values(array_unique(array_filter([$atual, $destino, ...$candidatos]))))->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /** Só leitura (para o Revisar): a frase do motivo de recusa da remarcação, ou null. */
    public function motivoParaNaoRemarcar(int $id, mixed $inicio, int $tenantId, mixed $profissionalId = null, ?string $versao = null, ?array $autorizacao = null): ?string
    {
        $agendamento = Agendamento::query()->where('tenant_id', $tenantId)->find($id);

        if ($agendamento === null) {
            return 'Não encontrei o agendamento #'.$id.'.';
        }

        try {
            $this->conferirVersao($agendamento, $versao);
            $this->conferirRemarcacao($agendamento, $inicio, $profissionalId, $tenantId, $autorizacao);

            return null;
        } catch (RegraDeNegocioException $e) {
            return $e->getMessage();
        }
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: int} o novo início, o novo fim e o profissional */
    private function conferirRemarcacao(Agendamento $agendamento, mixed $inicio, mixed $profissionalId, int $tenantId, ?array $autorizacao = null, bool $travar = false): array
    {
        if (! array_key_exists($agendamento->status, self::TRANSICOES)) {
            throw new RegraDeNegocioException("Um agendamento {$agendamento->status} não pode ser remarcado: só os que ainda estão em aberto.");
        }
        if ($agendamento->origem === 'encaixe_emergencia') {
            throw new RegraDeNegocioException('Um encaixe de emergência já aconteceu: não é remarcado.');
        }

        $setor = (string) $agendamento->setor;
        $explicito = blank($profissionalId) ? null : (int) $this->profissionalDoSetor($profissionalId, $setor, $tenantId)->id;

        $novoInicio = $this->momento($inicio);
        if ($novoInicio === null) {
            throw new RegraDeNegocioException('Informe o novo início com data e hora (AAAA-MM-DD HH:MM).');
        }
        $this->conferirNaoPassou($setor, $novoInicio, 'remarcar', $tenantId);

        $servico = $this->servicoDoTenant($agendamento->catalogo_item_id, $tenantId);
        // Em branco = "qualquer": o atual se tiver vaga no novo horário, senão o de menos atendimentos no dia. Cirurgia e
        // internação (regra do CRMV) seguem como antes: em branco mantém o atual.
        $restrito = $setor === 'clinica' && (in_array($servico->categoria, $this->categoriasRestritas(), true) || $this->grade($tenantId)->foraDaAgenda($servico->categoria));
        $profissional = $explicito ?? ($restrito ? (int) $agendamento->profissional_id
            : $this->escolherProfissional($servico, $novoInicio, $tenantId, (int) $agendamento->id, $travar, (int) $agendamento->profissional_id, (int) $agendamento->profissional_id));
        if ($novoInicio->equalTo($this->momento($agendamento->inicio)) && $profissional === (int) $agendamento->profissional_id) {
            throw new RegraDeNegocioException('O agendamento já está nesse horário.');
        }

        $this->conferirRestrito($servico, $agendamento, $profissional, $autorizacao, $tenantId);
        $novoFim = $this->grade($tenantId)->fim($setor, $servico->categoria, $novoInicio);
        $this->conferirDuracaoMaxima($novoInicio, $novoFim, 'novo horário');
        $this->conferirHorario($servico, $profissional, $novoInicio, $tenantId, (int) $agendamento->id);

        return [$novoInicio, $novoFim, $profissional];
    }

    /**
     * Trocar o serviço de um agendamento em aberto ("não era banho, era consulta"). O MESMO agendamento é alterado,
     * nunca duplicado: serviço, setor, profissional e início novos (no mesmo setor a ficha mantém o profissional e o
     * horário; o fim recalcula). Recusa: realizado, cancelado ou faltou, encaixe de emergência, com cobrança válida
     * (não cancelada), serviço que é produto, profissional de outro setor, horário sem vaga ou em conflito.
     * Registro de outro tenant: ModelNotFoundException (inexistente).
     */
    public function trocarServico(int $id, mixed $catalogoItemId, mixed $profissionalId, mixed $inicio, int $tenantId, ?string $versao = null, ?array $autorizacao = null): Agendamento
    {
        return DB::transaction(function () use ($id, $catalogoItemId, $profissionalId, $inicio, $tenantId, $versao, $autorizacao) {
            $atual = Agendamento::query()->where('tenant_id', $tenantId)->findOrFail($id);
            // Em branco = "qualquer": trava também todos os candidatos do setor do serviço novo (em ordem de id).
            $candidatos = blank($profissionalId) ? $this->idsDosCandidatos($this->servicoDoTenant($catalogoItemId, $tenantId)->setor, $tenantId) : [];
            $this->travarProfissionais((int) $atual->profissional_id, $this->idValido($profissionalId), $candidatos);
            $agendamento = Agendamento::query()->where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id);
            $this->conferirVersao($agendamento, $versao);

            ['servico' => $servico, 'profissional' => $profissional, 'inicio' => $novoInicio, 'fim' => $novoFim]
                = $this->conferirTroca($agendamento, $catalogoItemId, $profissionalId, $inicio, $tenantId, $autorizacao, travar: true);

            $agendamento->update([
                'catalogo_item_id' => $servico->id,
                'setor' => $servico->setor,
                'profissional_id' => $profissional,
                'inicio' => $novoInicio,
                'fim' => $novoFim,
            ]);

            return $agendamento;
        });
    }

    /** Só leitura (para o Revisar): a frase do motivo de recusa da troca de serviço, ou null. */
    public function motivoParaNaoTrocarServico(int $id, mixed $catalogoItemId, mixed $profissionalId, mixed $inicio, int $tenantId, ?string $versao = null, ?array $autorizacao = null): ?string
    {
        $agendamento = Agendamento::query()->where('tenant_id', $tenantId)->find($id);

        if ($agendamento === null) {
            return 'Não encontrei o agendamento #'.$id.'.';
        }

        try {
            $this->conferirVersao($agendamento, $versao);
            $this->conferirTroca($agendamento, $catalogoItemId, $profissionalId, $inicio, $tenantId, $autorizacao);

            return null;
        } catch (RegraDeNegocioException $e) {
            return $e->getMessage();
        }
    }

    /** @return array{servico: CatalogoItem, profissional: int, inicio: CarbonImmutable, fim: CarbonImmutable} */
    private function conferirTroca(Agendamento $agendamento, mixed $catalogoItemId, mixed $profissionalId, mixed $inicio, int $tenantId, ?array $autorizacao = null, bool $travar = false): array
    {
        if (! array_key_exists($agendamento->status, self::TRANSICOES)) {
            throw new RegraDeNegocioException("Um agendamento {$agendamento->status} não troca de serviço: só os que ainda estão em aberto.");
        }
        if ($agendamento->origem === 'encaixe_emergencia') {
            throw new RegraDeNegocioException('Um encaixe de emergência já aconteceu: o serviço dele não é trocado por aqui.');
        }
        // Com cobrança válida, o serviço cobrado ficaria diferente do agendado: cancele ou estorne antes.
        if ($this->existeTravado(Cobranca::where('agendamento_id', $agendamento->id)->where('status', '!=', 'cancelada'))) {
            throw new RegraDeNegocioException('Este agendamento já tem cobrança: cancele ou estorne a cobrança antes de trocar o serviço.');
        }

        $servico = $this->servicoDoTenant($catalogoItemId, $tenantId);
        if ((int) $servico->id === (int) $agendamento->catalogo_item_id) {
            throw new RegraDeNegocioException('O agendamento já é deste serviço: escolha o serviço novo.');
        }
        $this->conferirServicoAtivo($servico);
        $restritas = $this->categoriasRestritas();
        $atual = CatalogoItem::query()->where('tenant_id', $tenantId)->whereKey($agendamento->catalogo_item_id)->value('categoria');
        if (in_array($servico->categoria, $restritas, true) || in_array($atual, $restritas, true)) {
            throw new RegraDeNegocioException(self::RECUSA_TROCA_CIRURGIA);
        }
        $explicito = blank($profissionalId) ? null : (int) $this->profissionalDoSetor($profissionalId, $servico->setor, $tenantId)->id;
        if ($explicito !== null) {
            $this->conferirRestrito($servico, $agendamento, $explicito, $autorizacao, $tenantId);
        }

        $novoInicio = $this->momento($inicio);
        if ($novoInicio === null) {
            throw new RegraDeNegocioException('Informe o início com data e hora (AAAA-MM-DD HH:MM).');
        }
        // Em branco = "qualquer" (cirurgia e internação já foram recusadas acima; o atual ganha se ficar no mesmo setor e tiver vaga).
        $mesmoSetor = $servico->setor === (string) $agendamento->setor ? (int) $agendamento->profissional_id : null;
        $profissional = $explicito ?? $this->escolherProfissional($servico, $novoInicio, $tenantId, (int) $agendamento->id, $travar, $mesmoSetor, $mesmoSetor);
        if ($explicito === null) {
            $this->conferirRestrito($servico, $agendamento, $profissional, $autorizacao, $tenantId);
        }
        $this->conferirNaoPassou($servico->setor, $novoInicio, 'trocar o serviço', $tenantId);
        $novoFim = $this->grade($tenantId)->fim($servico->setor, $servico->categoria, $novoInicio);
        $this->conferirDuracaoMaxima($novoInicio, $novoFim, 'agendamento');
        $this->conferirHorario($servico, $profissional, $novoInicio, $tenantId, (int) $agendamento->id);

        return ['servico' => $servico, 'profissional' => $profissional, 'inicio' => $novoInicio, 'fim' => $novoFim];
    }

    /**
     * Para remarcar, trocar o serviço ou abrir a ficha: agendamento em aberto, por id ou pelo que o usuário disse
     * ("o retorno do dr. rafael", "o banho do Thor"): cada palavra da busca precisa aparecer no nome do pet, do tutor,
     * do serviço ou do profissional. Até 6. $setores: só os setores que o papel vê na agenda (o atendente não acha
     * horário da clínica). Cada candidato vem com as colunas da tabela da agenda (e o "resumo" numa frase).
     */
    public function localizarParaRemarcar(?int $id, ?string $busca, int $tenantId, ?array $setores = null): Collection
    {
        [$texto, $quando] = $this->separarQuando($id ? '' : (string) $busca);
        $palavras = $this->palavrasDaBusca($texto);

        // "O último", "o mais recente": ordem de criação, não palavra para casar com nome. Sobram as demais palavras como filtro.
        $maisRecente = ! $id && $this->pedeOMaisRecente($palavras);
        if ($maisRecente) {
            $palavras = array_values(array_filter($palavras, fn (string $p) => ! in_array(Str::ascii($p), self::PALAVRAS_DO_MAIS_RECENTE, true)));
        }

        if (! $id && ! $maisRecente && $palavras === [] && $quando === []) {
            return new Collection;
        }

        $consulta = $this->comColunasDaAgenda(Agendamento::query())
            ->where('agendamentos.tenant_id', $tenantId)
            ->when($setores !== null, fn ($query) => $query->whereIn('agendamentos.setor', $setores))
            ->whereIn('agendamentos.status', array_keys(self::TRANSICOES))
            ->when($id, fn ($query) => $query->where('agendamentos.id', $id));
        $this->filtrarPorQuando($consulta, $quando);

        $this->filtrarPorPalavras($consulta, $palavras);

        // O mais recente é UM só (o último criado em aberto); a busca comum traz os de hoje em diante primeiro.
        $consulta = $maisRecente
            ? $consulta->orderByDesc('agendamentos.created_at')->orderByDesc('agendamentos.id')->limit(1)
            : $this->futurosPrimeiro($consulta)->limit(self::LIMITE_DA_ESCOLHA + 1);

        return $consulta
            ->get($this->selecaoDaAgenda())
            ->each(function (Agendamento $a) {
                $this->horarioNaLinha($a);
                $a->setAttribute('resumo', $a->getAttribute('pet').' · '.$a->getAttribute('servico').' · '.$a->getAttribute('profissional')
                    .' · '.$a->inicio->format('d/m H:i'));
            });
    }

    /** Cada palavra precisa aparecer no nome do pet, do tutor, do serviço ou do profissional. */
    private function filtrarPorPalavras(Builder $consulta, array $palavras): void
    {
        foreach ($palavras as $palavra) {
            $consulta->where(function ($grupo) use ($palavra) {
                foreach (['pets.nome', 'tutores.nome', 'catalogo_itens.nome_comercial', 'users.name'] as $coluna) {
                    $grupo->orWhere(fn ($um) => $this->nomeContem($um, $palavra, $coluna));
                }
            });
        }
    }

    /** De hoje em diante primeiro, depois os passados ainda em aberto; em cada grupo, por data. */
    private function futurosPrimeiro(Builder $consulta): Builder
    {
        $hoje = CarbonImmutable::now((string) config('app.timezone'))->startOfDay()->format('Y-m-d H:i:s');

        return $consulta->orderByRaw('case when agendamentos.inicio >= ? then 0 else 1 end', [$hoje])->orderBy('agendamentos.inicio');
    }

    /** Palavras que dizem "o último criado" (sem acento) e as de enfeite que vêm junto ("o último agendamento que criei"). */
    public const PALAVRAS_DO_MAIS_RECENTE = ['ultimo', 'ultima', 'recente', 'mais', 'agendamento', 'agendado', 'criei', 'criado', 'criada', 'quero', 'queria', 'remarca', 'remarcar', 'aquele', 'aquela', 'meu', 'minha'];

    /**
     * Restringe pelo NOME dito pelo usuário: cada palavra (3+ letras) precisa aparecer na coluna ("Ana Beatriz" casa com
     * "Ana Beatriz Souza"). Texto em branco não filtra; texto só de palavras curtas casa inteiro.
     */
    private function comPalavrasDoNome(Builder $query, ?string $texto, string $coluna): void
    {
        $texto = is_string($texto) ? trim($texto) : '';
        if ($texto === '') {
            return;
        }
        $palavras = $this->palavrasDaBusca($texto);
        foreach ($palavras === [] ? [$texto] : $palavras as $palavra) {
            $this->nomeContem($query, $palavra, $coluna);
        }
    }

    /** Até quantos agendamentos uma lista de cancelamento em lote mostra (acima disso, pede para restringir; nunca trunca). */
    public const LIMITE_CANCELAR_EM_LOTE = 25;

    /**
     * Cancelar em lote (25/11): os agendamentos EM ABERTO do período que o usuário pode ver (setores do papel), no tenant, para
     * ele MARCAR quais cancelar. Nada é cancelado aqui. Cada linha diz se pode ser marcada: cirurgia e internação (exigem CRMV
     * e senha, um a um) e os que têm cobrança ou prontuário (regra do cancelamento) vêm bloqueados, com o motivo.
     *
     * @param  string[]  $setoresDoPapel
     * @return array<int, array<string, mixed>>
     */
    public function candidatosParaCancelarEmLote(?string $de, ?string $ate, ?string $setor, ?string $petNome, ?string $exetoDia, array $setoresDoPapel, int $tenantId, ?string $tutorNome = null, ?string $profissionalNome = null): array
    {
        if (is_string($exetoDia) && trim($exetoDia) !== '' && $this->dia(trim($exetoDia)) === null) {
            throw new RegraDeNegocioException('A data a manter deve estar no formato AAAA-MM-DD (ex.: 2026-11-25).');
        }
        $exeto = is_string($exetoDia) && trim($exetoDia) !== '' ? trim($exetoDia) : null;

        $achados = $this->buscarPorFiltro($de, $ate, $setor, null, null, null, $tenantId, $petNome, $tutorNome, $profissionalNome);
        // A consulta corta em 200 ANTES de filtrar por aberto/setor/dia: se bateu no teto, a lista sairia incompleta sem aviso.
        if ($achados->count() >= 200) {
            throw new RegraDeNegocioException('Achei agendamentos demais para listar de uma vez. Pode restringir por período, cliente, animal ou profissional?');
        }

        return $achados
            ->filter(fn (Agendamento $a) => array_key_exists((string) $a->status, self::TRANSICOES)
                && in_array((string) $a->setor, $setoresDoPapel, true)
                && ($exeto === null || $a->inicio->format('Y-m-d') !== $exeto))
            ->map(fn (Agendamento $a) => $this->linhaParaCancelar($a, $tenantId))->values()->all();
    }

    /**
     * Uma linha da lista de cancelar (com caixa de marcar): o que o usuário vê, se pode ser marcada e a versão de quando ele a viu.
     * O agendamento vem com pet, tutor, serviço e profissional (comColunasDaAgenda). Serve à lista do lote e à de "qual deles?".
     *
     * @return array<string, mixed>
     */
    public function linhaParaCancelar(Agendamento $a, int $tenantId): array
    {
        $motivo = $this->exigeCrmv((int) $a->id, null, $tenantId)
            ? 'Cirurgia ou internação: cancele um a um (exige CRMV e senha).'
            : $this->motivoParaNaoAlterarStatus((int) $a->id, 'cancelado', $tenantId, null, null);

        return [
            'id' => (int) $a->id,
            'horario' => $a->inicio->format('d/m/Y H:i').'–'.$a->fim->format('H:i'),
            'pet' => $a->getAttribute('pet'),
            'tutor' => $a->getAttribute('tutor'),
            'servico' => $a->getAttribute('servico'),
            'profissional' => $a->getAttribute('profissional'),
            'setor' => $a->setor,
            'status' => $a->status,
            'observacao' => $motivo ?? '',
            'bloqueado' => $motivo !== null,
            // Só para o servidor guardar (a versão de quando o usuário viu a linha); o navegador não a recebe.
            'versao' => (string) $a->getRawOriginal('updated_at'),
        ];
    }

    public const LIMITE_REMARCAR_EM_LOTE = 25;

    /** Até quantos dias à frente a remarcação em lote procura vaga. */
    private const DIAS_DE_BUSCA_NO_LOTE = 30;

    /**
     * Remarcar em lote (26/11, decisão do Lucas): o PLANO, nada é gravado. Os agendamentos em aberto que casam com o filtro, cada um
     * com o novo horário que o servidor propõe. Dois modos:
     * - "mesmo_horario": mesmo horário e mesmo profissional, todos deslocados pelo mesmo número de dias: o primeiro dia (a partir do
     *   dia seguinte, ou de $aPartirDe) em que TODOS cabem; se nenhum couber, o dia que acomoda mais (o resto vem bloqueado, com o motivo).
     *   $diaDestino fixa o dia (só quando os agendamentos são de um único dia).
     * - "proximo_livre" (exploratório): por ordem de horário, cada um vai para o primeiro horário livre do mesmo profissional, e o
     *   seguinte já enxerga o que o anterior ocupou.
     * A simulação roda numa transação DESFEITA no fim (como a prévia da venda): usa as regras reais da grade, e nada fica gravado.
     * Cada linha traz "bloqueado" (sem horário, com o motivo em "observacao"), "novo_inicio" e "versao" (só para o servidor guardar).
     *
     * @param  string[]  $setoresDoPapel
     * @return array<int, array<string, mixed>>
     */
    public function planoParaRemarcarEmLote(?string $de, ?string $ate, ?string $setor, ?string $petNome, ?string $tutorNome, ?string $profissionalNome,
        string $modo, ?string $diaDestino, ?string $aPartirDe, array $setoresDoPapel, int $tenantId): array
    {
        if (! in_array($modo, ['mesmo_horario', 'proximo_livre'], true)) {
            throw new RegraDeNegocioException('O modo da remarcação deve ser "mesmo_horario" ou "proximo_livre".');
        }
        foreach (['de destino' => $diaDestino, 'a partir de' => $aPartirDe] as $qual => $dia) {
            if (is_string($dia) && trim($dia) !== '' && $this->dia(trim($dia)) === null) {
                throw new RegraDeNegocioException("A data {$qual} deve estar no formato AAAA-MM-DD (ex.: 2026-11-28).");
            }
        }
        $diaDestino = is_string($diaDestino) && trim($diaDestino) !== '' ? trim($diaDestino) : null;
        $aPartirDe = is_string($aPartirDe) && trim($aPartirDe) !== '' ? trim($aPartirDe) : null;

        $achados = $this->buscarPorFiltro($de, $ate, $setor, null, null, null, $tenantId, $petNome, $tutorNome, $profissionalNome);
        if ($achados->count() >= self::LIMITE_DA_CONSULTA) {
            throw new RegraDeNegocioException('Achei agendamentos demais para listar de uma vez. Pode restringir por período, cliente, animal ou profissional?');
        }
        $itens = $achados
            ->filter(fn (Agendamento $a) => array_key_exists((string) $a->status, self::TRANSICOES) && in_array((string) $a->setor, $setoresDoPapel, true))
            ->values();
        if ($itens->count() > self::LIMITE_REMARCAR_EM_LOTE) {
            throw new RegraDeNegocioException('Achei mais de '.self::LIMITE_REMARCAR_EM_LOTE.' agendamentos em aberto: são muitos para remarcar de uma vez. Pode restringir por dia, cliente, animal ou profissional?');
        }
        if ($itens->isEmpty()) {
            return [];
        }

        $fuso = (string) config('app.timezone');
        // Cirurgia e internação (CRMV + senha, um a um) ficam fora do lote, com o motivo na linha.
        $bloqueios = [];
        foreach ($itens as $a) {
            if ($this->exigeCrmv((int) $a->id, null, $tenantId)) {
                $bloqueios[(int) $a->id] = 'Cirurgia ou internação: remarque um a um (exige CRMV e senha).';
            }
        }
        $remarcaveis = $itens->reject(fn (Agendamento $a) => isset($bloqueios[(int) $a->id]))->values();

        // Tudo numa transação desfeita no fim: as remarcações simuladas ocupam vaga para as seguintes, e nada fica gravado.
        DB::beginTransaction();
        try {
            $resultado = $modo === 'proximo_livre'
                ? $this->planoDoProximoLivre($remarcaveis, $aPartirDe, $setoresDoPapel, $tenantId, $fuso)
                : $this->planoDoMesmoHorario($remarcaveis, $diaDestino, $aPartirDe, $tenantId, $fuso);
        } finally {
            DB::rollBack();
        }

        return $itens->map(function (Agendamento $a) use ($resultado, $bloqueios) {
            $r = $resultado[(int) $a->id] ?? ['ok' => false, 'motivo' => $bloqueios[(int) $a->id] ?? 'Sem horário para este agendamento.'];

            return [
                'id' => (int) $a->id,
                'horario' => $a->inicio->format('d/m/Y H:i').'–'.$a->fim->format('H:i'),
                'pet' => $a->getAttribute('pet'),
                'tutor' => $a->getAttribute('tutor'),
                'servico' => $a->getAttribute('servico'),
                'profissional' => $a->getAttribute('profissional'),
                'setor' => $a->setor,
                'status' => $a->status,
                'novo_horario' => $r['ok'] ? $r['inicio']->format('d/m/Y H:i').'–'.$r['fim']->format('H:i') : '—',
                'observacao' => $r['ok'] ? '' : (string) $r['motivo'],
                'bloqueado' => ! $r['ok'],
                // Só para o servidor guardar (o navegador não recebe): o horário PROPOSTO e a versão de quando o usuário viu a linha.
                'novo_inicio' => $r['ok'] ? $r['inicio']->format('Y-m-d H:i') : null,
                'versao' => (string) $a->getRawOriginal('updated_at'),
            ];
        })->all();
    }

    /**
     * Tenta remarcar (de verdade, dentro da transação desfeita do plano) e diz se coube. Recusa de regra = a frase, nunca erro.
     *
     * @return array{ok: bool, inicio?: CarbonInterface, fim?: CarbonInterface, motivo?: string}
     */
    private function tentarRemarcarNoPlano(Agendamento $a, CarbonInterface $novoInicio, int $tenantId): array
    {
        try {
            $r = $this->remarcar((int) $a->id, $novoInicio->format('Y-m-d H:i'), $tenantId);

            return ['ok' => true, 'inicio' => $r->inicio, 'fim' => $r->fim];
        } catch (RegraDeNegocioException $e) {
            return ['ok' => false, 'motivo' => $e->getMessage()];
        }
    }

    /**
     * @param  Collection<int, Agendamento>  $itens
     * @return array<int, array<string, mixed>>
     */
    private function planoDoMesmoHorario(Collection $itens, ?string $diaDestino, ?string $aPartirDe, int $tenantId, string $fuso): array
    {
        if ($itens->isEmpty()) {
            return [];
        }
        $primeiroDia = CarbonImmutable::instance($itens->first()->inicio)->setTimezone($fuso)->startOfDay();
        $dias = $itens->map(fn (Agendamento $a) => CarbonImmutable::instance($a->inicio)->setTimezone($fuso)->format('Y-m-d'))->unique();

        if ($diaDestino !== null) {
            if ($dias->count() !== 1) {
                throw new RegraDeNegocioException('Para mandar todos para um dia só, os agendamentos precisam ser de um único dia. Restrinja o período ou use o próximo horário livre.');
            }
            $deltas = [(int) $primeiroDia->diffInDays(CarbonImmutable::parse($diaDestino, $fuso)->startOfDay(), false)];
            if ($deltas[0] < 1) {
                throw new RegraDeNegocioException('O dia de destino deve ser depois do dia dos agendamentos.');
            }
        } else {
            $minimo = $aPartirDe === null ? 1 : max(1, (int) $primeiroDia->diffInDays(CarbonImmutable::parse($aPartirDe, $fuso)->startOfDay(), false));
            $deltas = range($minimo, $minimo + self::DIAS_DE_BUSCA_NO_LOTE - 1);
        }

        $melhor = null;
        $melhorCabem = -1;
        foreach ($deltas as $delta) {
            $grade = $this->grade($tenantId);
            if ($grade->expediente($primeiroDia->addDays($delta)) === null) {
                continue; // dia sem expediente (domingo): nem tenta
            }
            DB::beginTransaction(); // savepoint: cada tentativa começa do zero
            try {
                $tentativa = [];
                foreach ($itens as $a) {
                    $tentativa[(int) $a->id] = $this->tentarRemarcarNoPlano($a, CarbonImmutable::instance($a->inicio)->setTimezone($fuso)->addDays($delta), $tenantId);
                }
            } finally {
                DB::rollBack();
            }
            $cabem = count(array_filter($tentativa, fn (array $r) => $r['ok']));
            if ($cabem > $melhorCabem) {
                [$melhor, $melhorCabem] = [$tentativa, $cabem];
            }
            if ($cabem === $itens->count()) {
                break; // o primeiro dia em que todos cabem
            }
        }

        return $melhor ?? $itens->mapWithKeys(fn (Agendamento $a) => [(int) $a->id => ['ok' => false, 'motivo' => 'Não achei um dia com expediente nos próximos '.self::DIAS_DE_BUSCA_NO_LOTE.' dias.']])->all();
    }

    /**
     * @param  Collection<int, Agendamento>  $itens
     * @param  string[]  $setoresDoPapel
     * @return array<int, array<string, mixed>>
     */
    private function planoDoProximoLivre(Collection $itens, ?string $aPartirDe, array $setoresDoPapel, int $tenantId, string $fuso): array
    {
        if ($itens->isEmpty()) {
            return [];
        }
        $ultimoDia = $itens->map(fn (Agendamento $a) => CarbonImmutable::instance($a->inicio)->setTimezone($fuso)->startOfDay())->max();
        $busca = $aPartirDe !== null ? CarbonImmutable::parse($aPartirDe, $fuso)->startOfDay() : $ultimoDia->addDay();
        $resultado = [];

        // Por ordem de horário (e de id): quem estava marcado antes é atendido primeiro; as remarcações que ficam gravadas AQUI
        // (a transação é desfeita no fim) ocupam a vaga para o seguinte.
        foreach ($itens->sortBy([['inicio', 'asc'], ['id', 'asc']]) as $a) {
            $achou = null;
            for ($d = 0; $d < self::DIAS_DE_BUSCA_NO_LOTE && $achou === null; $d++) {
                try {
                    $disp = $this->disponibilidadeDoDia((int) $a->catalogo_item_id, $busca->addDays($d)->format('Y-m-d'), (int) $a->profissional_id, (int) $a->id, $setoresDoPapel, $tenantId);
                } catch (RegraDeNegocioException) {
                    continue;
                }
                foreach ($disp['horarios'] as $h) {
                    if ($h['vagas'] < 1) {
                        continue;
                    }
                    $tentativa = $this->tentarRemarcarNoPlano($a, CarbonImmutable::parse($h['inicio'], $fuso), $tenantId);
                    if ($tentativa['ok']) {
                        $achou = $tentativa;
                        break;
                    }
                }
            }
            $resultado[(int) $a->id] = $achou ?? ['ok' => false, 'motivo' => 'Não achei horário livre nos próximos '.self::DIAS_DE_BUSCA_NO_LOTE.' dias.'];
        }

        return $resultado;
    }

    /** @param  string[]  $palavras */
    private function pedeOMaisRecente(array $palavras): bool
    {
        foreach ($palavras as $p) {
            if (in_array(Str::ascii($p), ['ultimo', 'ultima', 'recente'], true)) {
                return true;
            }
        }

        return false;
    }

    /** As colunas da tabela da agenda (pet, tutor, serviço, profissional) nas listas de escolha. */
    private function comColunasDaAgenda(Builder $consulta): Builder
    {
        return $consulta
            ->join('pets', 'pets.id', '=', 'agendamentos.pet_id')
            ->join('tutores', 'tutores.id', '=', 'pets.tutor_id')
            ->join('users', 'users.id', '=', 'agendamentos.profissional_id')
            ->join('catalogo_itens', 'catalogo_itens.id', '=', 'agendamentos.catalogo_item_id');
    }

    /** @return string[] */
    private function selecaoDaAgenda(): array
    {
        return ['agendamentos.*', 'pets.nome as pet', 'tutores.nome as tutor', 'tutores.id as tutor_numero', 'catalogo_itens.nome_comercial as servico', 'users.name as profissional'];
    }

    /** "16/11/2026 09:00–10:00": o mesmo texto da coluna "horario" da consulta da agenda. */
    private function horarioNaLinha(Agendamento $a): void
    {
        $a->setAttribute('horario', $a->inicio->format('d/m/Y H:i').'–'.$a->fim->format('H:i'));
    }

    /**
     * Calendário da ficha (só mostra; a trava é a da gravação): os horários de UM dia para o serviço, por profissional
     * do setor. Devolve só hora, vagas e livre/lotado, e o nome dos profissionais do setor (nunca pet, tutor ou o que
     * está agendado). Clínica: os blocos ainda não encerrados, com as vagas (0 = lotado). Petshop: só os livres.
     * Sem $profissionalId, a união ("qualquer veterinário"): as vagas somam e cada horário lista quem tem vaga nele.
     * $ignorarId (remarcar, trocar o serviço): o próprio agendamento, só se for do tenant e de um setor do papel.
     *
     * @param  string[]  $setores  os setores que o papel vê na agenda
     */
    public function disponibilidadeDoDia(mixed $servicoId, ?string $dia, mixed $profissionalId, mixed $ignorarId, array $setores, int $tenantId): array
    {
        ['servico' => $servico, 'profissionais' => $profissionais, 'escolhidos' => $escolhidos, 'ignorar' => $ignorar]
            = $this->contextoDaDisponibilidade($servicoId, $profissionalId, $ignorarId, $setores, $tenantId);
        $data = $this->dia($dia);
        if ($data === null) {
            throw new RegraDeNegocioException('Informe o dia no formato AAAA-MM-DD.');
        }

        $grade = $this->grade($tenantId);
        $agora = CarbonImmutable::now((string) config('app.timezone'));
        $ocupados = $this->ocupados($escolhidos, $data, $data->addDay(), $tenantId, $ignorar, travar: false);
        $porHora = [];
        foreach ($escolhidos as $id) {
            foreach ($grade->horariosDoDia($servico->setor, $servico->categoria, $data, $ocupados[$id] ?? [], $agora) as $h) {
                $chave = $h['inicio']->format('H:i');
                $porHora[$chave] ??= ['hora' => $chave, 'inicio' => $h['inicio']->format('Y-m-d H:i'), 'vagas' => 0, 'profissionais' => []];
                $porHora[$chave]['vagas'] += $h['vagas'];
                if ($h['vagas'] > 0) {
                    $porHora[$chave]['profissionais'][] = ['id' => $id, 'vagas' => $h['vagas']];
                }
            }
        }
        ksort($porHora);

        return [
            'setor' => $servico->setor,
            'modelo' => $servico->setor === 'clinica' ? 'blocos' : 'grade',
            // "09:00 · 2 vagas" só para consulta; os demais serviços, só livre/ocupado.
            'mostra_vagas' => $servico->setor === 'clinica' && $grade->mostraVagas($servico->categoria),
            // 26/11: sem "qualquer profissional" (cirurgia etc.): a tela obriga a escolher quem atende.
            'exige_profissional' => $this->exigeEscolherProfissional($servico, $tenantId),
            'dia' => $data->format('Y-m-d'),
            'profissionais' => $profissionais,
            'horarios' => array_values($porHora),
        ];
    }

    /** O mini mês do calendário: para cada dia do mês (AAAA-MM), se há algum horário livre (no profissional ou em qualquer um). */
    public function disponibilidadeDoMes(mixed $servicoId, ?string $mes, mixed $profissionalId, mixed $ignorarId, array $setores, int $tenantId): array
    {
        ['servico' => $servico, 'profissionais' => $profissionais, 'escolhidos' => $escolhidos, 'ignorar' => $ignorar]
            = $this->contextoDaDisponibilidade($servicoId, $profissionalId, $ignorarId, $setores, $tenantId);
        $primeiro = is_string($mes) && preg_match('/^\d{4}-\d{2}$/', $mes) === 1 ? $this->dia($mes.'-01') : null;
        if ($primeiro === null) {
            throw new RegraDeNegocioException('Informe o mês no formato AAAA-MM.');
        }

        $grade = $this->grade($tenantId);
        $agora = CarbonImmutable::now((string) config('app.timezone'));
        $depois = $primeiro->addMonth();
        $ocupados = $this->ocupados($escolhidos, $primeiro, $depois, $tenantId, $ignorar, travar: false);
        $dias = [];
        for ($dia = $primeiro; $dia->lt($depois); $dia = $dia->addDay()) {
            $livre = false;
            foreach ($escolhidos as $id) {
                $horarios = $grade->horariosDoDia($servico->setor, $servico->categoria, $dia, $ocupados[$id] ?? [], $agora);
                if (array_filter($horarios, fn (array $h) => $h['vagas'] > 0) !== []) {
                    $livre = true;
                    break;
                }
            }
            $dias[$dia->format('Y-m-d')] = $livre;
        }

        return ['setor' => $servico->setor, 'mes' => $primeiro->format('Y-m'), 'profissionais' => $profissionais, 'dias' => $dias];
    }

    /**
     * O que a disponibilidade pode ver: o serviço (do tenant, serviço e de um setor do papel; senão "não encontrei"),
     * os profissionais do setor (id e nome), o escolhido (precisa ser um deles) e o agendamento a ignorar.
     */
    private function contextoDaDisponibilidade(mixed $servicoId, mixed $profissionalId, mixed $ignorarId, array $setores, int $tenantId): array
    {
        $id = $this->idValido($servicoId);
        $servico = $id === null ? null : CatalogoItem::query()->where('tenant_id', $tenantId)->where('tipo', 'servico')->whereIn('setor', $setores)->find($id);
        if ($servico === null) {
            throw new RegraDeNegocioException('Não encontrei o serviço.');
        }

        $profissionais = User::query()->where('tenant_id', $tenantId)->where('ativo', true)->whereIn('papel', self::PROFISSIONAIS[$servico->setor] ?? [])
            ->orderBy('name')->orderBy('id')->get(['id', 'name'])
            ->map(fn (User $u) => ['id' => (int) $u->id, 'nome' => (string) $u->name])->all();
        $ids = array_column($profissionais, 'id');

        $escolhido = $this->idValido($profissionalId);
        if (! blank($profissionalId) && ($escolhido === null || ! in_array($escolhido, $ids, true))) {
            throw new RegraDeNegocioException('Não encontrei o profissional.');
        }

        $ignorar = $this->idValido($ignorarId);
        if ($ignorar !== null && ! Agendamento::query()->where('tenant_id', $tenantId)->whereIn('setor', $setores)->whereKey($ignorar)->exists()) {
            $ignorar = null; // de outro tenant ou de outro setor: não muda a contagem de ninguém
        }

        return ['servico' => $servico, 'profissionais' => $profissionais, 'escolhidos' => $escolhido === null ? $ids : [$escolhido], 'ignorar' => $ignorar];
    }

    /** @return string[] as palavras úteis de uma busca livre (sem tratamento, artigos nem as de até 2 letras) */
    private function palavrasDaBusca(string $busca): array
    {
        $ignoradas = ['dra', 'dos', 'das', 'com', 'para', 'por', 'uma', 'uns', 'pro', 'pra', 'que', 'dia', 'hoje'];
        $palavras = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($busca), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($palavras, fn (string $p) => mb_strlen($p) >= 3 && ! in_array($p, $ignoradas, true))));
    }

    /**
     * A busca reduzida ao dia dito e às palavras que são nome de pet ou de tutor do tenant (saem hora, serviço e
     * profissional). Vazia quando falta o dia ou o nome: aí não há o que sugerir.
     */
    public function buscaSoPeloDia(?string $busca, int $tenantId): string
    {
        [$texto, $quando] = $this->separarQuando((string) $busca);
        if (! isset($quando['dia'])) {
            return '';
        }

        $nomes = array_values(array_filter($this->palavrasDaBusca($texto), fn (string $palavra) => $this->comColunasDaAgenda(Agendamento::query())
            ->where('agendamentos.tenant_id', $tenantId)
            ->where(function ($grupo) use ($palavra) {
                $grupo->where(fn ($um) => $this->nomeContem($um, $palavra, 'pets.nome'))
                    ->orWhere(fn ($um) => $this->nomeContem($um, $palavra, 'tutores.nome'));
            })
            ->exists()));

        if ($nomes === []) {
            return '';
        }

        $data = isset($quando['mes'])
            ? sprintf('%02d/%02d', $quando['dia'], $quando['mes']).(isset($quando['ano']) ? '/'.$quando['ano'] : '')
            : 'dia '.$quando['dia'];

        return implode(' ', $nomes).' '.$data;
    }

    /**
     * Separa da busca o dia e a hora em que o agendamento ESTÁ marcado ("Zeus consulta 16/12 15h"): dd/mm(/aaaa), "dia 16",
     * "15h", "15h30" e "15:30". O horário gravado é o local (app.timezone). Devolve o texto que sobra e o que foi reconhecido.
     *
     * @return array{0: string, 1: array<string, int|string>}
     */
    private function separarQuando(string $busca): array
    {
        $quando = [];
        $texto = preg_replace_callback('~(?:\b(?:no |do |de )?dia |\b(?:de|do|em) )?\b(0?[1-9]|[12]\d|3[01])/(0?[1-9]|1[0-2])(?:/(\d{4}|\d{2}))?\b~iu', function (array $m) use (&$quando) {
            $quando += ['dia' => (int) $m[1], 'mes' => (int) $m[2]];
            if (isset($m[3])) {
                $quando['ano'] = strlen($m[3]) === 2 ? 2000 + (int) $m[3] : (int) $m[3];
            }

            return ' ';
        }, $busca);
        $texto = preg_replace_callback('~\b(?:no |do |de )?dia (0?[1-9]|[12]\d|3[01])\b~iu', function (array $m) use (&$quando) {
            $quando += ['dia' => (int) $m[1]];

            return ' ';
        }, (string) $texto);
        $texto = preg_replace_callback('~(?<![\p{L}\p{N}])(?:(?:às|as|das) )?([01]?\d|2[0-3])(?::([0-5]\d)|\s?h(?:oras?|rs?)?\s?([0-5]\d)?)(?![\p{L}\p{N}])~iu', function (array $m) use (&$quando) {
            $minuto = ($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '');
            $hora = str_pad($m[1], 2, '0', STR_PAD_LEFT);
            // "15h" vale a hora cheia inteira (15:00 a 15:59); "15h30" é exato.
            $quando += ['de' => $hora.':'.($minuto !== '' ? $minuto : '00').':00', 'ate' => $hora.':'.($minuto !== '' ? $minuto : '59').':59'];

            return ' ';
        }, (string) $texto);

        return [trim((string) preg_replace('~[\s,;]+~u', ' ', (string) $texto)), $quando];
    }

    /** @param  array<string, int|string>  $quando  o que separarQuando() reconheceu */
    private function filtrarPorQuando(Builder $consulta, array $quando): void
    {
        $consulta
            ->when(isset($quando['dia']), fn ($q) => $q->whereDay('agendamentos.inicio', $quando['dia']))
            ->when(isset($quando['mes']), fn ($q) => $q->whereMonth('agendamentos.inicio', $quando['mes']))
            ->when(isset($quando['ano']), fn ($q) => $q->whereYear('agendamentos.inicio', $quando['ano']))
            ->when(isset($quando['de']), fn ($q) => $q->whereRaw('time(agendamentos.inicio) between ? and ?', [$quando['de'], $quando['ate']]));
    }

    /** "8 h" ou "45 min": a duração máxima como aparece na frase de recusa. */
    private function duracaoPorExtenso(int $minutos): string
    {
        return $minutos % 60 === 0 ? ($minutos / 60).' h' : $minutos.' min';
    }
}
