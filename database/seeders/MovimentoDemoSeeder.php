<?php

namespace Database\Seeders;

use App\Models\Agendamento;
use App\Models\CatalogoItem;
use App\Models\Venda;
use App\Models\Lancamento;
use App\Models\Cobranca;
use App\Models\CategoriaLancamento;
use App\Models\Pet;
use App\Models\Tutor;
use App\Models\User;
use App\Services\AgendaService;
use App\Services\CatalogoService;
use App\Services\CobrancaService;
use App\Services\ContextoUsuario;
use App\Services\PetService;
use App\Services\ProntuarioService;
use App\Services\TutorService;
use App\Services\VendaService;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Movimento da demonstração (26/11; 08/12: de 01/09/2026 a 30/01/2027): enche a agenda, os prontuários, as cobranças,
 * as vendas, os estornos e as despesas por setor. ADITIVO: não apaga nada e não mexe nos cadastros e na agenda do
 * ClinicaSeeder; roda uma vez (se "Larissa Campos" já existe, não grava de novo). Uso:
 *   php artisan db:seed --class=MovimentoDemoSeeder
 * (depois do ClinicaSeeder; também entra no migrate:fresh --seed, pelo DatabaseSeeder).
 *
 * Passado (antes de agora, na data em que o seed roda): atendimentos realizados com prontuário assinado e cobrança
 * paga, a receber ou aberta, mais cancelados e faltas, e vendas de balcão. Futuro (até o fim do mês seguinte): só
 * agendado ou confirmado: nada realizado, pago ou vendido no futuro (aparecia na receita dos Resultados).
 * Despesas (08/12): por setor, em cada dia que teve receita, entre 55% e 65% dela (o lucro nunca fica negativo em dia nenhum).
 *
 * Para não mexer nas âncoras da bateria do agente (o bloco lotado do vet2, a atendente estetica1, o Rex), tudo
 * usa pets e tutores NOVOS; nos 7 primeiros dias à frente só o vet3 e a estetica2 recebem agenda nova. O que a grade
 * recusar (domingo, almoço, vaga, conflito) é pulado. Sorteio determinístico: rodar duas vezes dá o mesmo resultado.
 */
class MovimentoDemoSeeder extends Seeder
{
    private const T = ClinicaSeeder::TENANT;

    /** Dias sem expediente na demo (feriados). */
    private const FERIADOS = ['09-07', '10-12', '11-02', '11-15', '11-20', '12-25', '01-01'];

    /** 08/12 (Lucas): o período da demonstração. */
    private const DEMO_INICIO = '2026-09-01';

    private const DEMO_FIM = '2027-01-30';

    private Carbon $de;

    private Carbon $ate;

    private int $semente = 2611;

    private Carbon $agora;

    private Carbon $hoje;

    /** @var array<string, User> */
    private array $u = [];

    /** @var array<string, CatalogoItem> */
    private array $itens = [];

    /** @var int[] itens do catálogo criados aqui (o estoque deles é acertado no fim) */
    private array $criados = [];

    /** @var array<int, Pet> */
    private array $pets = [];

    /** @var array<int, Tutor> */
    private array $tutores = [];

    /** @var array<string, int> */
    private array $contagem = ['agendado' => 0, 'confirmado' => 0, 'realizado' => 0, 'cancelado' => 0, 'faltou' => 0, 'vendas' => 0, 'puladas' => 0, 'estornos' => 0, 'despesas' => 0];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('MovimentoDemoSeeder só pode ser executado em ambiente local.');
        }
        if (! ContextoUsuario::tenantDaClinica(self::T)) {
            throw new \RuntimeException('O tenant '.self::T.' não está em SENTINEL_TENANTS_CLINICA. Nada foi gravado.');
        }
        if (Tutor::where('tenant_id', self::T)->where('nome', 'Larissa Campos')->exists()) {
            $this->command?->info('O movimento da demonstração já foi plantado: nada foi gravado de novo.');

            return;
        }

        config(['sentinel.notificar_agendamento' => false]); // sem e-mail para cada um dos agendamentos
        $this->agora = Carbon::now();
        $this->hoje = $this->agora->copy()->startOfDay();
        $this->de = Carbon::parse(self::DEMO_INICIO)->min($this->agora->copy()->startOfMonth())->startOfDay();
        $this->ate = Carbon::parse(self::DEMO_FIM)->max($this->agora->copy()->addMonthNoOverflow()->endOfMonth())->startOfDay();
        $this->carregarBase();
        $relogio = Carbon::getTestNow();

        try {
            DB::transaction(function () {
                $this->catalogoNovo();
                $this->tutoresEPetsNovos();
                $this->agendaEAtendimentos();
                $this->vendas();
                $this->estornos();
                $this->despesas();
                $this->estoqueFinal();
            });
        } finally {
            Carbon::setTestNow($relogio);
        }

        $c = $this->contagem;
        $this->command?->info("Movimento plantado: {$c['realizado']} realizados, {$c['cancelado']} cancelados, {$c['faltou']} faltas, "
            ."{$c['agendado']} agendados, {$c['confirmado']} confirmados, {$c['vendas']} vendas, {$c['estornos']} estornos, {$c['despesas']} despesas ({$c['puladas']} horários recusados pela grade foram pulados).");
    }

    private function carregarBase(): void
    {
        foreach (['vet1' => 'dono', 'vet2' => 'vet2', 'vet3' => 'vet3', 'estetica1' => 'estetica1', 'estetica2' => 'estetica2',
            'vendas2' => 'vendas2', 'recepcao2' => 'recepcao2', 'recepcao3' => 'recepcao3'] as $login => $chave) {
            $this->u[$chave] = User::where('tenant_id', self::T)->where('email', $login.'@'.ClinicaSeeder::DOMINIO_EMAIL)->first()
                ?? throw new \RuntimeException("Conta {$login} não existe: rode o ClinicaSeeder antes. Nada foi gravado.");
        }
        foreach (['Consulta clínica', 'Retorno', 'Vacina V10', 'Vacina antirrábica', 'Hemograma completo', 'Banho porte pequeno', 'Banho porte grande', 'Tosa higiênica', 'Tosa completa'] as $nome) {
            $this->itens[$nome] = CatalogoItem::where('tenant_id', self::T)->where('nome_comercial', $nome)->first()
                ?? throw new \RuntimeException("Item \"{$nome}\" não existe no catálogo: rode o ClinicaSeeder antes. Nada foi gravado.");
        }
    }

    /** Mais serviços e produtos nos dois setores, com estoque de sobra para as vendas do mês. */
    private function catalogoNovo(): void
    {
        $catalogo = app(CatalogoService::class);
        $criar = function (string $tipo, string $setor, string $categoria, string $nome, int $preco, int $estoque = 0) use ($catalogo) {
            $existente = CatalogoItem::where('tenant_id', self::T)->where('nome_comercial', $nome)->first();
            $this->itens[$nome] = $existente ?? $catalogo->criar(['tipo' => $tipo, 'setor' => $setor, 'categoria' => $categoria, 'nome_comercial' => $nome,
                'preco_centavos' => $preco, 'cobranca_por' => 'unidade', 'controla_estoque' => $tipo === 'produto', 'estoque' => $estoque, 'exige_receita' => false], self::T);
            $this->criados[] = $this->itens[$nome]->id;
        };

        foreach ([['consulta', 'Consulta dermatológica', 18000], ['consulta', 'Retorno pós-cirúrgico', 6000],
            ['exame', 'Ultrassonografia abdominal', 18000], ['exame', 'Raio-X', 14000]] as [$cat, $nome, $preco]) {
            $criar('servico', 'clinica', $cat, $nome, $preco);
        }
        foreach ([['banho', 'Banho porte médio', 6500], ['banho', 'Banho medicamentoso', 9500], ['tosa', 'Tosa na tesoura', 9000]] as [$cat, $nome, $preco]) {
            $criar('servico', 'petshop', $cat, $nome, $preco);
        }
        foreach ([['Vacina gripe canina', 9500], ['Vacina tríplice felina', 8500], ['Anti-inflamatório (uso veterinário)', 3800], ['Suplemento vitamínico', 4900], ['Otológico (gotas)', 3600], ['Vermífugo para gatos', 3300]] as [$nome, $preco]) {
            $criar('produto', 'clinica', 'farmacia', $nome, $preco, 5000);
        }
        foreach ([['racao', 'Ração para filhotes 3 kg', 8900], ['racao', 'Ração gatos castrados 10 kg', 19000], ['petisco', 'Petisco dental', 2200],
            ['acessorio', 'Arranhador', 8900], ['acessorio', 'Peitoral ajustável', 5200], ['brinquedo', 'Corda de brinquedo', 1800],
            ['higiene', 'Condicionador', 3100], ['higiene', 'Tapete higiênico (pacote)', 4500]] as [$cat, $nome, $preco]) {
            $criar('produto', 'petshop', $cat, $nome, $preco, 5000);
        }
    }

    private function tutoresEPetsNovos(): void
    {
        $tutores = app(TutorService::class);
        $pets = app(PetService::class);

        foreach ([
            ['Larissa Campos', '(19) 99701-4410', 'Luna', 'cao', 'Golden Retriever', 'femea', '2020-08-14', 27000, null],
            ['Rafael Mendes', '(19) 99622-1875', 'Mel', 'gato', 'Sem raça definida', 'femea', '2022-02-09', 3600, null],
            ['Patrícia Lima', '(19) 98833-5521', 'Simba', 'gato', 'Maine Coon', 'macho', '2019-12-01', 6800, 'Arisco com estranhos'],
            ['Eduardo Barros', '(19) 99415-7706', 'Pipoca', 'cao', 'Spitz Alemão', 'femea', '2021-09-22', 3300, 'Medo de trovão'],
            ['Juliana Pires', '(19) 99288-3102', 'Zeus', 'cao', 'Rottweiler', 'macho', '2018-04-30', 41000, 'Morde ao ser contido'],
            ['Marcelo Teixeira', '(19) 98744-9063', 'Maya', 'cao', 'Border Collie', 'femea', '2020-11-11', 19000, null],
            ['Camila Azevedo', '(19) 99356-2284', 'Fred', 'cao', 'Bulldog Francês', 'macho', '2021-03-18', 12500, 'Alérgico a frango'],
            ['Thiago Ramos', '(19) 99170-6648', 'Lola', 'gato', 'Persa', 'femea', '2017-07-07', 4300, null],
            ['Renata Siqueira', '(19) 98965-4417', 'Bento', 'cao', 'Beagle', 'macho', '2022-06-25', 11200, null],
            ['Vinícius Moraes', '(19) 99512-8830', 'Tobias', 'gato', 'Siamês', 'macho', '2023-01-15', 4100, null],
        ] as [$tutor, $telefone, $nome, $especie, $raca, $sexo, $nascimento, $peso, $alertas]) {
            $t = $tutores->criar(['nome' => $tutor, 'telefone' => $telefone, 'endereco' => 'Campinas, SP',
                'email' => Str::slug(Str::before($tutor, ' ')).'@exemplo.com'], self::T);
            $this->tutores[] = $t;
            $this->pets[] = $pets->criar(['tutor_id' => $t->id, 'nome' => $nome, 'especie' => $especie, 'raca' => $raca, 'sexo' => $sexo,
                'data_nascimento' => $nascimento, 'peso_gramas' => $peso, 'alertas' => $alertas], self::T);
        }

        // 08/12: mais clientes para a demonstração ter volume (nomes combinados; tudo fictício).
        $nomes = ['Aline', 'Bruno', 'Carla', 'Diego', 'Elisa', 'Fábio', 'Gabriela', 'Henrique', 'Isabela', 'João', 'Karina', 'Leandro', 'Mariana', 'Nicolas', 'Olívia', 'Paulo', 'Rosana', 'Sérgio', 'Tatiane', 'Wagner'];
        $sobrenomes = ['Almeida', 'Cardoso', 'Duarte', 'Ferreira', 'Gonçalves', 'Machado', 'Nogueira', 'Oliveira', 'Pereira', 'Vasconcelos'];
        $bichos = ['Amendoim', 'Belinha', 'Cacau', 'Duque', 'Estrela', 'Faísca', 'Gaia', 'Hércules', 'Iris', 'Jade', 'Kiara', 'Lobo', 'Mingau', 'Nala', 'Ozzy', 'Paçoca', 'Quindim', 'Romeu', 'Suzi', 'Toddy'];
        $racas = ['cao' => ['Sem raça definida', 'Poodle', 'Shih-tzu', 'Labrador', 'Yorkshire'], 'gato' => ['Sem raça definida', 'Siamês', 'Persa', 'Angorá', 'Bengal']];
        for ($i = 0; $i < 60; $i++) {
            $tutor = $nomes[$i % 20].' '.$sobrenomes[($i * 3 + intdiv($i, 20)) % 10];
            $especie = $this->r(100) < 70 ? 'cao' : 'gato';
            $t = $tutores->criar(['nome' => $tutor, 'telefone' => sprintf('(19) 9%04d-%04d', 8000 + $this->r(1999), $this->r(10000)), 'endereco' => 'Campinas, SP',
                'email' => Str::slug($tutor).$i.'@exemplo.com'], self::T);
            $this->tutores[] = $t;
            $this->pets[] = $pets->criar(['tutor_id' => $t->id, 'nome' => $bichos[($i * 7 + intdiv($i, 20)) % 20], 'especie' => $especie,
                'raca' => $racas[$especie][$this->r(5)], 'sexo' => $this->r(2) === 0 ? 'macho' : 'femea', 'peso_gramas' => 3000 + $this->r(25000)], self::T);
        }
    }

    // --- agenda e atendimentos ---------------------------------------------------------------------------------

    private function agendaEAtendimentos(): void
    {
        for ($dia = $this->de->copy(); $dia->lte($this->ate); $dia = $dia->copy()->addDay()) {
            if ($dia->dayOfWeekIso === 7 || in_array($dia->format('m-d'), self::FERIADOS, true)) {
                continue;
            }
            $adiante = (int) $this->hoje->diffInDays($dia, false); // negativo: passado
            $protegido = $adiante >= 0 && $adiante <= 6; // a semana das âncoras da demo (bloco do vet2, estetica1)
            $vets = $protegido ? ['vet3'] : ['vet3', 'dono', 'vet2'];
            $estetica = $protegido ? ['estetica2'] : ['estetica2', 'estetica1'];

            foreach ($vets as $v) {
                for ($i = 0, $n = 3 + $this->r(3); $i < $n; $i++) {
                    $this->agendar($dia->copy()->setTime(8 + $this->r(10), 0), $this->u[$v], true);
                }
            }
            foreach ($estetica as $e) {
                for ($i = 0, $n = 3 + $this->r(3); $i < $n; $i++) {
                    $this->agendar($dia->copy()->setTime(8 + $this->r(9), $this->r(2) * 30), $this->u[$e], false);
                }
            }
        }
    }

    private function agendar(Carbon $inicio, User $profissional, bool $clinica): void
    {
        $agenda = app(AgendaService::class);
        $servico = $clinica ? $this->servicoDaClinica() : $this->servicoDoPetshop();
        $pet = $this->pets[$this->r(count($this->pets))];
        $fim = $inicio->copy()->addMinutes($clinica ? 30 : 60);
        $passado = $fim->lt($this->agora);
        $dados = ['pet_id' => $pet->id, 'profissional_id' => $profissional->id, 'catalogo_item_id' => $servico->id, 'inicio' => $inicio, 'fim' => $fim];

        // Agendar no passado só com o relógio parado antes do atendimento; o futuro, com o relógio na meia-noite de hoje.
        $ag = $this->em($passado ? $inicio->copy()->subDays(2) : $this->hoje, function () use ($agenda, $dados) {
            return $agenda->motivoParaNaoAgendar($dados, self::T) === null ? $agenda->agendar($dados, self::T) : null;
        });
        if ($ag === null) {
            $this->contagem['puladas']++;

            return;
        }

        if (! $passado) {
            $confirmar = $this->r(100) < 40;
            if ($confirmar) {
                $this->em($this->hoje, fn () => $agenda->alterarStatus($ag->id, 'confirmado', self::T));
            }
            $this->contagem[$confirmar ? 'confirmado' : 'agendado']++;

            return;
        }

        $sorteio = $this->r(100);
        foreach ([[7, 'cancelado', $inicio->copy()->subHour()], [12, 'faltou', $fim->copy()->addHour()]] as [$ate, $status, $momento]) {
            if ($sorteio < $ate) {
                try {
                    $this->em($momento, fn () => $agenda->alterarStatus($ag->id, $status, self::T));
                    $this->contagem[$status]++;

                    return;
                } catch (\Throwable) {
                    break; // a regra não deixou: vira atendimento realizado (nunca sobra agendamento no passado)
                }
            }
        }

        $clinica ? $this->atenderNaClinica($ag, $servico, $inicio, $profissional) : $this->atenderNoPetshop($ag, $inicio);
        $this->contagem['realizado']++;
    }

    private function atenderNaClinica(Agendamento $ag, CatalogoItem $servico, Carbon $inicio, User $vet): void
    {
        $tipo = match ($servico->categoria) {
            'vacina' => 'vacinacao', 'exame' => 'exame', default => str_starts_with($servico->nome_comercial, 'Retorno') ? 'retorno' : 'consulta',
        };
        $texto = $this->textoClinico($tipo);
        $extra = $tipo === 'consulta' && $this->r(100) < 45 ? $this->itens[['Anti-inflamatório (uso veterinário)', 'Suplemento vitamínico', 'Otológico (gotas)', 'Vermífugo para gatos',
            'Vacina V10', 'Vacina antirrábica', 'Vacina gripe canina', 'Vacina tríplice felina'][$this->r(8)]] : null;

        $this->em($inicio->copy()->addMinutes(30), function () use ($ag, $tipo, $texto, $extra, $vet) {
            app(AgendaService::class)->alterarStatus($ag->id, 'realizado', self::T);
            $prontuarios = app(ProntuarioService::class);
            $p = $prontuarios->abrir(['pet_id' => $ag->pet_id, 'tipo' => $tipo, 'agendamento_id' => $ag->id, ...$texto], $vet->id, self::T);
            if ($extra !== null) {
                $prontuarios->adicionarItem($p->id, $extra->id, 1, $vet->id, self::T);
            }
            $prontuarios->assinar($p->id, $vet->id, self::T);
        });

        $this->em($inicio->copy()->addMinutes(45), function () use ($ag, $inicio) {
            // 08/12: como na assinatura pela tela, a cobrança da clínica nasce "a receber".
            $c = app(CobrancaService::class)->cobrarAtendimento($ag->id, self::T);
            $this->fecharEPagar($c->id, $inicio, jaFechada: true);
        });
    }

    private function atenderNoPetshop(Agendamento $ag, Carbon $inicio): void
    {
        $this->em($inicio->copy()->addHour(), function () use ($ag, $inicio) {
            app(AgendaService::class)->alterarStatus($ag->id, 'realizado', self::T);
            // 09/12 (Lucas): banho e tosa é venda do petshop, a receber ou paga; não aparece em Cobranças.
            $itens = [['catalogo_item_id' => $ag->catalogo_item_id, 'quantidade' => 1]];
            if ($this->r(100) < 40) {
                $extra = $this->itens[['Tosa higiênica', 'Tosa na tesoura', 'Condicionador', 'Petisco dental'][$this->r(4)]];
                $itens[] = ['catalogo_item_id' => $extra->id, 'quantidade' => 1];
            }
            $recente = $inicio->gt($this->hoje->copy()->subDays(2));
            $sorteio = $this->r(100);
            $aberta = ($recente && $sorteio < 25) || (! $recente && $sorteio < ($inicio->gt($this->hoje->copy()->subDays(20)) ? 8 : 1));
            app(VendaService::class)->registrar($itens, (int) $ag->profissional_id, null, $aberta ? null : ['pix', 'cartao', 'dinheiro'][$this->r(3)], self::T, null, $ag->id);
        });
    }

    /** Paga na forma sorteada; nos últimos 2 dias alguns ficam abertos, e ~12% do resto fica a receber. */
    private function fecharEPagar(int $cobrancaId, Carbon $inicio, bool $jaFechada = false): void
    {
        $cobrancas = app(CobrancaService::class);
        $recente = $inicio->gt($this->hoje->copy()->subDays(2));
        $sorteio = $this->r(100);
        if ($recente && $sorteio < 25) {
            return; // cobrança aberta (na clínica, que já nasce fechada: a receber)
        }
        if (! $jaFechada) {
            $cobrancas->fechar($cobrancaId, self::T);
        }
        // 08/12: pouco fica a receber, e quase só o que é recente (nada saudável acumula meses de atraso).
        if (! $recente && $sorteio < ($inicio->gt($this->hoje->copy()->subDays(20)) ? 8 : 1)) {
            return; // a receber
        }
        $cobrancas->registrarPagamento($cobrancaId, ['pix', 'cartao', 'dinheiro'][$this->r(3)], self::T, $cobrancas->versaoParaRecebimento($cobrancaId, self::T));
    }

    private function servicoDaClinica(): CatalogoItem
    {
        $n = $this->r(100);
        $nomes = match (true) {
            $n < 68 => ['Consulta clínica', 'Consulta clínica', 'Consulta clínica', 'Consulta dermatológica'],
            $n < 88 => ['Retorno', 'Retorno pós-cirúrgico'],
            default => ['Hemograma completo', 'Ultrassonografia abdominal', 'Raio-X'],
        };

        return $this->itens[$nomes[$this->r(count($nomes))]];
    }

    private function servicoDoPetshop(): CatalogoItem
    {
        $nomes = ['Banho porte pequeno', 'Banho porte médio', 'Banho porte grande', 'Banho medicamentoso', 'Tosa higiênica', 'Tosa completa', 'Tosa na tesoura'];

        return $this->itens[$nomes[$this->r(count($nomes))]];
    }

    /** @return array{anamnese: string, exame_fisico: string, diagnostico: string, conduta: string} dado fictício de demonstração */
    private function textoClinico(string $tipo): array
    {
        $por = [
            'consulta' => [
                ['Tutor relata apatia e falta de apetite há dois dias.', 'Mucosas normocoradas, leve desidratação.', 'Gastroenterite leve.', 'Dieta leve, hidratação e retorno em 5 dias.'],
                ['Coceira intensa e perda de pelos nas patas.', 'Lesões eritematosas interdigitais.', 'Dermatite alérgica.', 'Banho medicamentoso e anti-inflamatório por 7 dias.'],
                ['Vômitos esporádicos após as refeições.', 'Abdômen sem dor à palpação.', 'Indiscrição alimentar.', 'Jejum curto, dieta pastosa e observação.'],
                ['Tosse seca há uma semana.', 'Ausculta com discreto ruído de vias altas.', 'Traqueobronquite leve.', 'Repouso e medicação por 7 dias.'],
                ['Check-up de rotina, sem queixas.', 'Dentro da normalidade.', 'Animal hígido.', 'Manter vacinas e vermifugação em dia.'],
            ],
            'retorno' => [
                ['Retorno para reavaliação do quadro anterior.', 'Boa evolução, apetite normal.', 'Melhora clínica.', 'Alta com orientações ao tutor.'],
                ['Retorno após o fim da medicação.', 'Sem alterações ao exame.', 'Quadro resolvido.', 'Sem novas condutas.'],
            ],
            'vacinacao' => [
                ['Vacinação de rotina conforme o calendário.', 'Animal ativo, sem sinais de doença.', 'Apto à vacinação.', 'Dose aplicada; reforço conforme o protocolo.'],
            ],
            'exame' => [
                ['Exame solicitado para acompanhamento.', 'Coleta sem intercorrências.', 'Resultados dentro do esperado para o quadro.', 'Laudo entregue ao tutor; retorno se necessário.'],
                ['Investigação de dor abdominal intermitente.', 'Abdômen levemente tenso.', 'Sem achados que exijam intervenção.', 'Acompanhar e repetir em 30 dias se persistir.'],
            ],
        ];
        $m = $por[$tipo][$this->r(count($por[$tipo]))];

        return ['anamnese' => $m[0].' (dado fictício de demonstração)', 'exame_fisico' => $m[1], 'diagnostico' => $m[2], 'conduta' => $m[3]];
    }

    // --- vendas de balcão (só no passado) ----------------------------------------------------------------------

    private function vendas(): void
    {
        $loja = ['Ração para filhotes 3 kg', 'Ração gatos castrados 10 kg', 'Petisco dental', 'Arranhador', 'Peitoral ajustável', 'Corda de brinquedo', 'Condicionador', 'Tapete higiênico (pacote)'];
        $farmacia = ['Anti-inflamatório (uso veterinário)', 'Suplemento vitamínico', 'Otológico (gotas)', 'Vermífugo para gatos'];
        $vendas = app(VendaService::class);

        for ($dia = $this->de->copy(); $dia->lt($this->hoje); $dia = $dia->copy()->addDay()) {
            if ($dia->dayOfWeekIso === 7 || in_array($dia->format('m-d'), self::FERIADOS, true)) {
                continue;
            }
            for ($i = 0, $n = 4 + $this->r(5); $i < $n; $i++) {
                $daLoja = $this->r(100) < 70;
                $vendedor = $daLoja ? $this->u['vendas2'] : $this->u[['recepcao2', 'recepcao3'][$this->r(2)]];
                $nomes = $daLoja ? $loja : $farmacia;
                $linhas = [];
                for ($k = 0, $m = 1 + $this->r(3); $k < $m; $k++) {
                    $linhas[$nomes[$this->r(count($nomes))]] = ['catalogo_item_id' => 0, 'quantidade' => 1 + $this->r(3)]; // item sorteado de novo: vale a última quantidade
                }
                foreach ($linhas as $nome => $l) {
                    $linhas[$nome]['catalogo_item_id'] = $this->itens[$nome]->id;
                }
                $momento = $dia->copy()->setTime(9 + $this->r(9), $this->r(60));
                $recente = $dia->gt($this->hoje->copy()->subDays(3));
                $forma = $recente && $this->r(100) < 15 ? null : ['pix', 'cartao', 'dinheiro'][$this->r(3)];
                $tutor = $this->r(100) < 70 ? $this->tutores[$this->r(count($this->tutores))]->id : null;
                $this->em($momento, fn () => $vendas->registrar(array_values($linhas), $vendedor->id, $tutor, $forma, self::T));
                $this->contagem['vendas']++;
            }
        }
    }

    // --- estornos, despesas e estoque (08/12) -----------------------------------------------------------------

    /** Algumas devoluções no passado. O dono ganha um PIN só para o seed poder autorizar, e o perde em seguida. */
    private function estornos(): void
    {
        $dono = $this->u['dono'];
        $anterior = $dono->getAttribute('pin_autorizacao');
        $dono->forceFill(['pin_autorizacao' => Hash::make(Str::random(20))])->save();
        try {
            $pagas = Venda::where('tenant_id', self::T)->where('status', 'paga')->where('pago_em', '<', $this->hoje->copy()->subDays(2))
                ->where('pago_em', '>=', $this->de)->orderBy('id')->pluck('pago_em', 'id');
            foreach ($pagas->keys()->values() as $i => $id) {
                if ($i % 45 !== 20) {
                    continue;
                }
                // O estorno exige o plano revisado (o que o card mostra): aqui ele vem do próprio serviço, no mesmo instante.
                $this->em(Carbon::parse($pagas[$id])->addDay(), fn () => app(VendaService::class)
                    ->estornar((int) $id, 'Produto devolvido (demonstração)', $dono->id, $dono->id, self::T, true, 'tudo', [],
                        app(VendaService::class)->planoDoEstorno((int) $id, 'tudo', [], self::T)));
                $this->contagem['estornos']++;
            }
        } finally {
            $dono->forceFill(['pin_autorizacao' => $anterior])->save();
        }
    }

    /** Em cada dia com receita, por setor, as despesas somam de 55% a 65% dela (descontado o que já foi lançado). */
    private function despesas(): void
    {
        $categoria = fn (string $nome) => CategoriaLancamento::firstOrCreate(['nome' => $nome, 'tipo' => 'despesa', 'tenant_id' => self::T]);
        $modelos = [
            'clinica' => [['Compra de medicamentos e vacinas', 'Compras de estoque'], ['Plantão veterinário (diária)', 'Folha e plantões'], ['Material hospitalar', 'Insumos'], ['Aluguel do 2º andar (rateio)', 'Aluguel'], ['Laboratório parceiro', 'Serviços de terceiros']],
            'petshop' => [['Reposição de ração e petiscos', 'Compras de estoque'], ['Diária da equipe do banho e tosa', 'Folha e plantões'], ['Shampoo e material de higiene', 'Insumos'], ['Aluguel do térreo (rateio)', 'Aluguel'], ['Energia e água (rateio)', 'Energia elétrica']],
        ];
        $receita = [];
        foreach ([Cobranca::class, Venda::class] as $modelo) {
            foreach ($modelo::query()->where('tenant_id', self::T)->whereNotNull('pago_em')->where('pago_em', '>=', $this->de)->where('pago_em', '<', $this->hoje)
                ->selectRaw('date(pago_em) as dia, setor, sum(total_centavos) as total')->groupByRaw('date(pago_em), setor')->get() as $l) {
                $receita[$l->getAttribute('dia')][$l->setor] = ($receita[$l->getAttribute('dia')][$l->setor] ?? 0) + (int) $l->getAttribute('total');
            }
        }
        ksort($receita);
        foreach ($receita as $dia => $porSetor) {
            ksort($porSetor);
            foreach ($porSetor as $setor => $total) {
                $jaLancado = (int) round(100 * (float) Lancamento::where('tenant_id', self::T)->where('setor', $setor)->whereDate('data', $dia)->sum('valor'));
                $falta = intdiv($total * (55 + $this->r(11)), 100) - $jaLancado;
                if ($falta < 2000) {
                    continue;
                }
                $primeira = intdiv($falta * (40 + $this->r(31)), 100);
                $sorteado = $this->r(count($modelos[$setor]));
                foreach ([$primeira, $falta - $primeira] as $k => $centavos) {
                    [$descricao, $cat] = $modelos[$setor][($sorteado + $k * 2) % count($modelos[$setor])];
                    Lancamento::create(['descricao' => $descricao, 'valor' => number_format($centavos / 100, 2, '.', ''), 'data' => $dia, 'setor' => $setor,
                        'status' => 'conciliado', 'categoria_lancamento_id' => $categoria($cat)->id, 'tenant_id' => self::T]);
                    $this->contagem['despesas']++;
                }
            }
        }
    }

    /** O estoque dos itens criados aqui termina em níveis reais: a maioria folgada e cinco abaixo do mínimo. */
    private function estoqueFinal(): void
    {
        $produtos = CatalogoItem::where('tenant_id', self::T)->whereIn('id', $this->criados)->where('controla_estoque', true)->orderBy('id')->get();
        foreach ($produtos->values() as $i => $item) {
            $item->forceFill(['estoque' => $i % 4 === 1 && $i < 20 ? 2 + $this->r(8) : 18 + $this->r(60)])->save();
        }
        // Meses de consumo (vacina aplicada no atendimento) passam do estoque inicial: o que faltou foi reposto.
        foreach (CatalogoItem::where('tenant_id', self::T)->where('controla_estoque', true)->where('estoque', '<', 0)->orderBy('id')->get() as $item) {
            $item->forceFill(['estoque' => 18 + $this->r(30)])->save();
        }
    }

    // --- ferramentas -------------------------------------------------------------------------------------------

    /** Sorteio determinístico (gerador congruencial): não mexe no mt_rand do resto da aplicação. 0 ≤ r < $max. */
    private function r(int $max): int
    {
        $this->semente = ($this->semente * 1103515245 + 12345) & 0x7FFFFFFF;

        return ($this->semente >> 8) % max(1, $max);
    }

    /** Roda $acao com o relógio parado em $momento (created_at, pago_em, assinado_em... na data certa). */
    private function em(CarbonInterface $momento, callable $acao): mixed
    {
        $antes = Carbon::getTestNow();
        Carbon::setTestNow($momento);

        try {
            return $acao();
        } finally {
            Carbon::setTestNow($antes);
        }
    }
}
