<?php

// Opt-in, outside PHPUnit's SQLite suite. Use a disposable MySQL instance:
// php tests/Concurrency/mysql.php 13316
// Creates its own random schema, never copies data, always drops only that schema.
declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\CatalogoItem;
use App\Models\Cobranca;
use App\Models\Estorno;
use App\Models\User;
use App\Models\VendaItem;
use App\Services\CobrancaService;
use App\Services\ConfirmacoesPendentes;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CenarioClinica;

$worker = ($argv[1] ?? '') === 'worker';
$job = $worker ? json_decode(file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR) : null;
$port = $worker ? $job['port'] : (int) ($argv[1] ?? 0);
if ($port < 1024 || $port === 3306 || $port > 65535) {
    throw new RuntimeException('Use an explicit disposable MySQL port, never 3306.');
}
$database = $worker ? $job['database'] : 'sentinel_concurrency_'.bin2hex(random_bytes(8));
if ($database === 'sentinel' || ! preg_match('/^sentinel_concurrency_[a-f0-9]{16}$/D', $database)) {
    throw new RuntimeException('Unsafe database.');
}
$scratch = $worker ? $job['scratch'] : sys_get_temp_dir().DIRECTORY_SEPARATOR.$database;
if (! $worker && ! mkdir($scratch)) {
    throw new RuntimeException('Cannot create scratch directory.');
}
foreach (['APP_ENV' => 'testing', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('x', 32)),
    'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $port,
    'DB_DATABASE' => $database, 'DB_USERNAME' => 'root', 'DB_PASSWORD' => '', 'DB_URL' => '',
    'CACHE_STORE' => 'database', 'SESSION_DRIVER' => 'array', 'SESSION_ENCRYPT' => 'false', 'QUEUE_CONNECTION' => 'sync',
    'MAIL_MAILER' => 'array', 'LOG_CHANNEL' => 'stderr', 'BCRYPT_ROUNDS' => '4',
    'APP_CONFIG_CACHE' => $scratch.'/config.php', 'APP_ROUTES_CACHE' => $scratch.'/routes.php',
    'APP_EVENTS_CACHE' => $scratch.'/events.php', 'SENTINEL_FRONT' => 'blade'] as $key => $value) {
    putenv("$key=$value");
    $_ENV[$key] = $_SERVER[$key] = $value;
}
require dirname(__DIR__, 2).'/vendor/autoload.php';

final class MysqlScenario extends TestCase
{
    use CenarioClinica;

    public function createApplication()
    {
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        if (! $app->environment('testing') || config('database.default') !== 'mysql'
            || config('database.connections.mysql.database') !== $GLOBALS['database']) {
            throw new RuntimeException('Unsafe application configuration.');
        }
        if (DB::selectOne('SELECT DATABASE() AS db')->db !== $GLOBALS['database']) {
            throw new RuntimeException('Unexpected connected database.');
        }

        return $app;
    }

    public function start(): void
    {
        $this->setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
    }

    public function owner(): User
    {
        $u = $this->usuarioClinica('dono');
        $u = $this->comPin($u, (string) (482915 + $u->id));
        $this->actingAs($u);

        return $u;
    }

    public function bill(bool $paid = false): Cobranca
    {
        $s = app(CobrancaService::class);
        $c = $s->abrir($this->agendamentoDireto($this->pet(), $this->usuarioClinica('veterinario'), $this->item(['preco_centavos' => 101]))->id, self::T);
        $s->adicionarItem($c->id, $this->produto(['setor' => 'clinica', 'categoria' => 'farmacia', 'preco_centavos' => 103])->id, 3, self::T);
        $this->discount($c);
        $s->fechar($c->id, self::T);

        return $paid ? $this->receberCobrancaAtual($s, $c->id, 'pix', self::T) : $c->fresh();
    }

    public function discount(Cobranca $c, string $value = '10'): void
    {
        $s = app(CobrancaService::class);
        $s->editarItens($c->id, ['versao' => $s->editor($c->id, self::T)['versao'], 'linhas' => [], 'novos' => [],
            'desconto_tipo' => 'percentual', 'desconto_valor' => $value, 'desconto_motivo' => 'Teste fictício'], self::T, autorizadorId: auth()->id());
    }

    public function product(): CatalogoItem
    {
        return $this->produto();
    }

    public function reviewed(string $tool, array $args, array $values = [], string $path = 'token'): array
    {
        if ($tool === 'registrar_venda') {
            // A sale's immutable lines originate in the server proposal, not formulario's id-only payload.
            $p = app(ConfirmacoesPendentes::class)->guardarRascunho(app('session')->driver(), $tool, [...$args, 'tenant_id' => self::T]);
        } else {
            $form = $this->postJson('/agente/formulario', ['tool' => $tool, ...$args]);
            check($form->status() === 200, 'Form failed: '.$form->getContent());
            $p = $form->json('proposta');
        }
        $r = $this->postJson('/agente/revisar'.($path === 'proposta' ? '?previa=1' : ''), ['proposta' => $p, 'valores' => $values]);
        check($r->status() === 200, 'Review failed: '.$r->getContent());

        return ['body' => [$path => $path === 'token' ? $r->json('token') : $p, 'valores' => $values,
            'email_admin' => auth()->user()->email, 'senha_admin' => (string) (482915 + auth()->id())],
            'session' => app('session')->all(), 'user' => auth()->id(), 'summary' => $r->json('formulario.resumo')];
    }

    public function confirm(array $request): array
    {
        $this->actingAs(User::findOrFail($request['user']));
        if (isset($request['session_id'])) {
            config(['session.driver' => 'database']);
            app('session')->forgetDrivers();
            $this->withCredentials()->withCookie(config('session.cookie'), $request['session_id']);
        } else {
            $this->withSession($request['session']);
        }
        $r = $this->postJson($request['url'] ?? '/agente/confirmar', $request['body']);

        return ['status' => $r->status(), 'body' => $r->json()];
    }
}

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function until(callable $predicate, string $message, int $seconds = 15): void
{
    $end = microtime(true) + $seconds;
    do {
        if ($predicate()) {
            return;
        }
        usleep(20000);
    } while (microtime(true) < $end);
    throw new RuntimeException($message);
}

function parallel(MysqlScenario $test, array $requests, string $table, int $id, int $expectedWaiters = 2, bool $timeout = false): array
{
    global $database, $port, $scratch;
    $tag = bin2hex(random_bytes(4));
    $processes = [];
    DB::beginTransaction();
    DB::table($table)->where('id', $id)->lockForUpdate()->first();
    try {
        foreach ($requests as $i => $request) {
            $file = "$scratch/$tag-$i";
            file_put_contents($file.'.json', json_encode(compact('database', 'port', 'scratch', 'request', 'timeout') + ['file' => $file], JSON_THROW_ON_ERROR));
            $p = proc_open([PHP_BINARY, __FILE__, 'worker', $file.'.json'], [0 => ['pipe', 'r'], 1 => ['file', $file.'.out', 'w'], 2 => ['file', $file.'.err', 'w']], $pipes);
            check(is_resource($p), 'Cannot start worker');
            $GLOBALS['activeWorkers'][] = $p;
            fclose($pipes[0]);
            $processes[] = [$p, $file];
        }
        foreach ($processes as [, $file]) {
            until(fn () => is_file($file.'.ready'), 'Worker did not boot');
        }
        $ids = array_map(fn ($p) => (int) file_get_contents($p[1].'.ready'), $processes);
        check(count(array_unique($ids)) === count($ids), 'Connections must be independent');
        foreach ($processes as [, $file]) {
            touch($file.'.go');
        }
        $observed = 0;
        until(function () use ($ids, $expectedWaiters, &$observed) {
            $observed = (int) DB::selectOne('SELECT COUNT(DISTINCT t.PROCESSLIST_ID) AS n FROM performance_schema.data_lock_waits w JOIN performance_schema.threads t ON t.THREAD_ID=w.REQUESTING_THREAD_ID WHERE t.PROCESSLIST_ID IN ('.implode(',', $ids).')')->n;

            return $observed >= $expectedWaiters;
        }, 'No real overlapping InnoDB waits observed');
        echo json_encode(['connections' => $ids, 'simultaneous_innodb_waiters' => $observed]).PHP_EOL;
        if ($timeout) {
            foreach ($processes as [, $file]) {
                until(fn () => is_file($file.'.result'), 'Timeout not returned');
            }
        }
    } finally {
        DB::rollBack();
    }
    $results = [];
    foreach ($processes as [$p, $file]) {
        until(fn () => is_file($file.'.result'), 'Worker did not finish');
        check(proc_close($p) === 0, 'Worker failed: '.file_get_contents($file.'.err'));
        $results[] = json_decode(file_get_contents($file.'.result'), true, flags: JSON_THROW_ON_ERROR);
    }

    return $results;
}

/** Two tabs share the same persisted session across separate HTTP kernels and DB connections. */
function conversationRace(MysqlScenario $test, ?string $winner): void
{
    global $database, $port, $scratch;
    $product = $test->product();
    $items = [['catalogo_item_id' => $product->id, 'quantidade' => 1]];
    $form = $test->postJson('/agente/formulario', ['tool' => 'registrar_venda', 'itens' => $items, 'chat' => true]);
    check($form->status() === 200, 'Could not open chat card');
    $proposal = $form->json('proposta');
    $manual = $test->postJson('/agente/formulario', ['tool' => 'registrar_venda', 'itens' => $items])->json('proposta');
    $session = app('session')->all();
    $user = auth()->id();
    $sessionId = \Illuminate\Support\Str::random(40);
    DB::table('sessions')->insert([
        'id' => $sessionId, 'user_id' => $user, 'payload' => base64_encode(json_encode($session, JSON_THROW_ON_ERROR)), 'last_activity' => time(),
    ]);
    $tab = ['session_id' => $sessionId, 'user' => $user];
    $save = $tab + ['body' => ['proposta' => $proposal, 'valores' => ['forma_pagamento' => 'pix']]];
    $new = $tab + ['url' => '/agente/nova', 'body' => []];
    $stock = $product->fresh()->estoque;
    $sales = DB::table('vendas')->count();
    $audit = AuditLog::where('tool', 'registrar_venda')->whereIn('resultado', ['sucesso', 'cancelado'])->max('id') ?? 0;

    $tag = bin2hex(random_bytes(4));
    $workers = [];
    foreach (['save' => $save, 'new' => $new] as $name => $request) {
        $file = "$scratch/$tag-$name";
        $gate = $winner === $name;
        $timeout = false;
        file_put_contents($file.'.json', json_encode(compact('database', 'port', 'scratch', 'request', 'file', 'gate', 'timeout'), JSON_THROW_ON_ERROR));
        $process = proc_open([PHP_BINARY, __FILE__, 'worker', $file.'.json'], [0 => ['pipe', 'r'], 1 => ['file', $file.'.out', 'w'], 2 => ['file', $file.'.err', 'w']], $pipes);
        check(is_resource($process), 'Cannot start conversation worker');
        $GLOBALS['activeWorkers'][] = $process;
        fclose($pipes[0]);
        $workers[$name] = [$file, $process];
        until(fn () => is_file($file.'.ready'), 'Missing conversation worker');
    }
    $connections = array_map(fn ($worker) => trim(file_get_contents($worker[0].'.ready')), $workers);
    check(count(array_unique($connections)) === 2, 'Expected distinct MySQL connections');
    if ($winner !== null) {
        $first = $workers[$winner][0];
        $other = $workers[$winner === 'save' ? 'new' : 'save'][0];
        touch($first.'.go');
        try {
            until(fn () => is_file($first.'.claimed'), 'Winner did not reach terminal audit');
            touch($other.'.go');
            until(fn () => is_file($other.'.waiting'), 'Second tab did not contend for the same session lock');
            check(! is_file($first.'.result') && ! is_file($other.'.result'), 'The session lock did not serialize overlapping requests');
        } finally {
            touch($first.'.release');
        }
    } else {
        foreach ($workers as [$file]) {
            touch($file.'.go');
        }
    }

    foreach ($workers as $name => [$file, $process]) {
        until(fn () => is_file($file.'.result'), 'Conversation worker did not finish');
        check(proc_close($process) === 0, 'Conversation worker failed');
        $responses[$name] = json_decode(file_get_contents($file.'.result'), true, flags: JSON_THROW_ON_ERROR);
    }
    $saved = $responses['save']['status'] === 200;
    check($responses['new']['status'] === 200, 'Nova conversa failed');
    check($winner === null || $saved === ($winner === 'save'), 'Unexpected race winner');
    check(DB::table('vendas')->count() === $sales + (int) $saved, 'Sale count diverged from race outcome');
    check($product->fresh()->estoque === $stock - (int) $saved, 'Stock diverged from race outcome');
    check(AuditLog::where('id', '>', $audit)->where('tool', 'registrar_venda')
        ->whereIn('resultado', ['sucesso', 'cancelado'])->pluck('resultado')->all() === [$saved ? 'sucesso' : 'cancelado'], 'Duplicate or incompatible terminal audit');
    check(DB::table('propostas_abertas')->where('proposta', $manual)->exists(), 'Manual proposal was consumed');
    check(! DB::table('propostas_abertas')->where('proposta', $proposal)->exists(), 'Chat proposal survived');
    $payload = DB::table('sessions')->where('id', $sessionId)->value('payload');
    $after = json_decode(base64_decode($payload), true, flags: JSON_THROW_ON_ERROR);
    check(! isset($after['agente_conversa']), 'A stale tab restored the closed conversation');
    check($test->confirm(['body' => $save['body'], 'session' => $session, 'user' => $user])['status'] !== 200, 'Replay was accepted');
    echo json_encode(['scenario' => $winner ?? 'both released', 'connections' => $connections, 'saved' => $saved, 'shared_session_lock_observed' => $winner !== null]).PHP_EOL;

    $test->postJson('/agente/cancelar', ['proposta' => $manual]);
    $test->postJson('/agente/nova');
}

if ($worker) {
    $test = new MysqlScenario('runTest');
    $test->start();
    DB::statement('SET SESSION innodb_lock_wait_timeout = '.($job['timeout'] ? '2' : '15'));
    $auditAttempts = 0;
    if (isset($job['audit_lock'])) {
        // Test-only lock inversion at the success-audit boundary. Business code is unchanged.
        AuditLog::creating(function (AuditLog $log) use ($job, &$auditAttempts) {
            if ($log->resultado === 'sucesso') {
                $auditAttempts++;
                touch($job['file'].'.auditing');
                DB::table('catalogo_itens')->where('id', $job['audit_lock'])->lockForUpdate()->first();
            }
        });
    }
    if (isset($job['request']['session_id'])) {
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query) use ($job) {
            if (str_contains($query->sql, 'cache_locks') && str_starts_with($query->sql, 'update')
                && collect($query->bindings)->contains(fn ($value) => is_string($value) && str_ends_with($value, 'session:'.$job['request']['session_id']))) {
                touch($job['file'].'.waiting');
            }
        });
    }
    if ($job['gate'] ?? false) {
        AuditLog::creating(function (AuditLog $log) use ($job) {
            if ($log->tool === 'registrar_venda' && in_array($log->resultado, ['sucesso', 'cancelado'], true)) {
                touch($job['file'].'.claimed');
                until(fn () => is_file($job['file'].'.release'), 'Missing release after claiming the proposal');
            }
        });
    }
    file_put_contents($job['file'].'.ready', (string) DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
    until(fn () => is_file($job['file'].'.go'), 'Missing coordinator');
    $result = $test->confirm($job['request']);
    $result['audit_attempts'] = $auditAttempts;
    file_put_contents($job['file'].'.result', json_encode($result, JSON_THROW_ON_ERROR));
    exit(0);
}

$server = new PDO("mysql:host=127.0.0.1;port=$port", 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $test = new MysqlScenario('runTest');
    $test->start();
    echo json_encode(['mysql' => DB::selectOne('SELECT VERSION() AS v')->v, 'isolated_database' => DB::selectOne('SELECT DATABASE() AS db')->db]).PHP_EOL;
    check(Artisan::call('migrate', ['--force' => true]) === 0, 'Isolated migrations failed');
    $owner = $test->owner();
    foreach (['save', 'new', null] as $winner) {
        conversationRace($test, $winner);
    }
    $c = $test->bill();
    $a = $test->reviewed('receber_cobranca', ['id' => $c->id], ['forma_pagamento' => 'pix']);
    $b = $test->reviewed('receber_cobranca', ['id' => $c->id], ['forma_pagamento' => 'pix']);
    $r = parallel($test, [$a, $b], 'cobrancas', $c->id);
    check(count(array_filter($r, fn ($r) => $r['status'] === 200)) === 1, 'Exactly one receipt must succeed: '.json_encode($r));
    check($c->fresh()->status === 'paga' && AuditLog::where('tool', 'receber_cobranca')->where('resultado', 'sucesso')->count() === 1, 'Receipt/audit duplicated');
    echo "PASS simultaneous receipt\n";

    $c = $test->bill();
    $a = $test->reviewed('receber_cobranca', ['id' => $c->id], ['forma_pagamento' => 'pix']);
    $test->discount($c, '5');
    $r = $test->confirm($a);
    check($r['status'] === 422 && $c->fresh()->status === 'fechada', 'Stale receipt accepted');
    echo "PASS stale receipt (sequential mutation)\n";

    foreach (['token', 'proposta'] as $path) {
        $owner = $test->owner();
        $c = $test->bill(true);
        $values = ['modo' => 'itens', 'motivo' => 'Teste concorrente', 'linhas' => [['item_id' => $c->itens()->orderByDesc('id')->first()->id, 'quantidade' => 1]]];
        $a = $test->reviewed('estornar_cobranca', ['id' => $c->id], $values, $path);
        $b = $test->reviewed('estornar_cobranca', ['id' => $c->id], $values, $path);
        foreach ([$a, $b] as $review) {
            check(array_column($review['summary'], 'valor', 'rotulo')['Valor do estorno'] === 'R$ 0,92', 'Review must authorize 92');
        }
        $before = Estorno::count();
        $stockId = $c->itens()->orderByDesc('id')->first()->catalogo_item_id;
        $stockBefore = DB::table('catalogo_itens')->where('id', $stockId)->value('estoque');
        $r = parallel($test, [$a, $b], 'cobrancas', $c->id);
        check(count(array_filter($r, fn ($r) => $r['status'] === 200)) === 1, 'Exactly one refund should succeed: '.json_encode($r));
        check(count(array_filter($r, fn ($r) => $r['status'] === 422 && ($r['body']['codigo'] ?? '') === 'AI_STATE_CHANGED' && ($r['body']['proposta_aberta'] ?? false))) === 1, 'Stale plan must be rejected');
        check(Estorno::count() === $before + 1 && Estorno::latest('id')->first()->valor_centavos === 92, 'Unauthorized refund');
        check(DB::table('catalogo_itens')->where('id', $stockId)->value('estoque') === $stockBefore + 1, 'Rejected refund moved stock');
        $logs = AuditLog::where('tool', 'estornar_cobranca')->where('user_id', $owner->id)->get();
        check($logs->where('resultado', 'sucesso')->count() === 1 && $logs->where('resultado', \App\Services\AuditoriaService::REVISAO_COM_ERRO)->count() === 1, 'Refund audit outcome missing/duplicated');
        $log = $logs->firstWhere('resultado', 'sucesso');
        check($log->autorizado_por === $owner->id && $log->tenant_id === 3 && ! empty($log->valores_anteriores), 'Refund audit missing author/tenant/previous values');
        $new = $test->reviewed('estornar_cobranca', ['id' => $c->id], $values, $path);
        check(array_column($new['summary'], 'valor', 'rotulo')['Valor do estorno'] === 'R$ 0,93', 'New review must show 93');
        check($test->confirm($new)['status'] === 200, 'Fresh refund rejected');
        check(Estorno::latest('id')->first()->valor_centavos === 93, 'Wrong fresh refund');
        check(in_array($test->confirm($new)['status'], [409, 422], true), 'Refund replay accepted');
        $rest = $test->reviewed('estornar_cobranca', ['id' => $c->id], ['modo' => 'tudo', 'motivo' => 'Final fictício'], $path);
        check($test->confirm($rest)['status'] === 200, 'Remaining net refund failed');
        check((int) Estorno::where('cobranca_id', $c->id)->sum('valor_centavos') === 369 && $c->fresh()->status === 'cancelada', 'Refund exceeded or failed to exhaust net paid');
        echo "PASS simultaneous refund $path; new review 93 and replay refusal\n";
    }

    $owner = $test->owner();
    $item = $test->product();
    $sale = app(\App\Services\VendaService::class)->registrar([['catalogo_item_id' => $item->id, 'quantidade' => 3]],
        $owner->id, null, 'pix', 3);
    $values = ['modo' => 'itens', 'motivo' => 'Devolução parcial', 'linhas' => [['item_id' => $sale->itens()->sole()->id, 'quantidade' => 1]]];
    $a = $test->reviewed('estornar_venda', ['id' => $sale->id], $values, 'proposta');
    $b = $test->reviewed('estornar_venda', ['id' => $sale->id], $values, 'proposta');
    $r = parallel($test, [$a, $b], 'vendas', $sale->id);
    check(count(array_filter($r, fn ($v) => $v['status'] === 200)) === 1, 'Duplicate sale refund');
    check(count(array_filter($r, fn ($v) => ($v['body']['codigo'] ?? '') === 'AI_STATE_CHANGED')) === 1, 'Stale sale review accepted');
    check(Estorno::where('venda_id', $sale->id)->sum('valor_centavos') == $item->preco_centavos && $item->fresh()->estoque === 8, 'Sale refund or stock mismatch');
    echo "PASS simultaneous partial sale refund\n";

    $owner = $test->owner();
    $product = $test->product();
    $a = $test->reviewed('dar_entrada_estoque', ['id' => $product->id], ['quantidade' => 7, 'motivo' => 'Teste']);
    $b = $test->reviewed('registrar_venda', ['itens' => [['catalogo_item_id' => $product->id, 'quantidade' => 3]]], ['forma_pagamento' => 'pix']);
    $r = parallel($test, [$a, $b], 'catalogo_itens', $product->id);
    check(array_column($r, 'status') === [200, 200], 'Concurrent stock operation failed: '.json_encode($r));
    check($product->fresh()->estoque === 14, 'Lost stock movement');
    check(VendaItem::where('catalogo_item_id', $product->id)->sum('quantidade') == 3, 'Duplicated/missing sale movement');
    check(AuditLog::where('user_id', $owner->id)->where('resultado', 'sucesso')->count() === 2, 'Stock audit missing or duplicated');
    echo "PASS simultaneous stock entry/sale\n";

    $a = $test->reviewed('dar_entrada_estoque', ['id' => $product->id], ['quantidade' => 2]);
    $r = parallel($test, [$a, $a], 'catalogo_itens', $product->id, 1);
    check(count(array_filter($r, fn ($r) => $r['status'] === 200)) === 1 && $product->fresh()->estoque === 16, 'Duplicate stock token executed');
    echo "PASS simultaneous same-token deduplication\n";

    $a = $test->reviewed('dar_entrada_estoque', ['id' => $product->id], ['quantidade' => 2]);
    $before = AuditLog::where('resultado', 'sucesso')->count();
    $timeoutsBefore = (int) DB::selectOne("SELECT COUNT AS n FROM information_schema.innodb_metrics WHERE NAME='lock_timeouts'")->n;
    $r = parallel($test, [$a], 'catalogo_itens', $product->id, 1, true);
    check((int) DB::selectOne("SELECT COUNT AS n FROM information_schema.innodb_metrics WHERE NAME='lock_timeouts'")->n === $timeoutsBefore + 1, 'Expected exactly one real lock timeout, without automatic retry');
    check($r[0]['status'] !== 200 && $product->fresh()->estoque === 16 && AuditLog::where('resultado', 'sucesso')->count() === $before, 'Timeout partially committed');
    check(AuditLog::where('user_id', $owner->id)->where('resultado', 'erro')->count() === 1, 'Timeout error audit missing');
    check(in_array($test->confirm($a)['status'], [409, 422], true), 'Failed token retry must not execute');
    $a = $test->reviewed('dar_entrada_estoque', ['id' => $product->id], ['quantidade' => 2]);
    check($test->confirm($a)['status'] === 200 && $product->fresh()->estoque === 18, 'New proposal after timeout failed');
    echo "PASS timeout rollback, consumed-token refusal, explicit new proposal\n";

    $request = $test->reviewed('dar_entrada_estoque', ['id' => $product->id], ['quantidade' => 2]);
    $audit_lock = $test->product()->id;
    $guards = [$audit_lock];
    for ($i = 0; $i < 12; $i++) {
        $guards[] = $test->product()->id;
    }
    $deadlocksBefore = (int) DB::selectOne("SELECT COUNT AS n FROM information_schema.innodb_metrics WHERE NAME='lock_deadlocks'")->n;
    $successBefore = AuditLog::where('resultado', 'sucesso')->count();
    $file = $scratch.'/deadlock';
    $timeout = false;
    file_put_contents($file.'.json', json_encode(compact('database', 'port', 'scratch', 'request', 'timeout', 'file', 'audit_lock'), JSON_THROW_ON_ERROR));
    DB::beginTransaction();
    // Give the coordinator a larger transaction, so InnoDB selects the business worker as victim.
    foreach ($guards as $guard) {
        DB::table('catalogo_itens')->where('id', $guard)->increment('estoque');
    }
    $p = proc_open([PHP_BINARY, __FILE__, 'worker', $file.'.json'], [0 => ['pipe', 'r'], 1 => ['file', $file.'.out', 'w'], 2 => ['file', $file.'.err', 'w']], $pipes);
    check(is_resource($p), 'Cannot start deadlock worker');
    $GLOBALS['activeWorkers'][] = $p;
    fclose($pipes[0]);
    try {
        until(fn () => is_file($file.'.ready'), 'Deadlock worker did not boot');
        $connection = (int) file_get_contents($file.'.ready');
        touch($file.'.go');
        until(fn () => is_file($file.'.auditing'), 'Worker did not reach success audit');
        until(fn () => (int) DB::selectOne('SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits w JOIN performance_schema.threads t ON t.THREAD_ID=w.REQUESTING_THREAD_ID WHERE t.PROCESSLIST_ID=?', [$connection])->n > 0, 'Audit lock wait missing');
        DB::table('catalogo_itens')->where('id', $product->id)->lockForUpdate()->first();
    } finally {
        DB::rollBack();
    }
    until(fn () => is_file($file.'.result'), 'Deadlock worker did not return');
    check(proc_close($p) === 0, 'Deadlock worker crashed');
    $r = json_decode(file_get_contents($file.'.result'), true, flags: JSON_THROW_ON_ERROR);
    check((int) DB::selectOne("SELECT COUNT AS n FROM information_schema.innodb_metrics WHERE NAME='lock_deadlocks'")->n === $deadlocksBefore + 1, 'Real deadlock not recorded');
    check($r['audit_attempts'] === 1, 'Deadlock must not silently retry');
    check($r['status'] !== 200 && $product->fresh()->estoque === 18 && AuditLog::where('resultado', 'sucesso')->count() === $successBefore, 'Deadlock partially committed');
    check(AuditLog::where('user_id', $owner->id)->where('resultado', 'erro')->count() === 2, 'Deadlock error audit missing');
    check(in_array($test->confirm($request)['status'], [409, 422], true), 'Deadlock token retry must not execute');
    $request = $test->reviewed('dar_entrada_estoque', ['id' => $product->id], ['quantidade' => 2]);
    check($test->confirm($request)['status'] === 200 && $product->fresh()->estoque === 20, 'Explicit new proposal after deadlock failed');
    echo "PASS real deadlock at audit boundary, rollback, no automatic retry, new proposal\n";
    echo "PASS ALL\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e::class.': '.$e->getMessage().PHP_EOL.$e->getTraceAsString().PHP_EOL);
    $failed = true;
} finally {
    foreach ($GLOBALS['activeWorkers'] ?? [] as $process) {
        if (is_resource($process)) {
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            proc_close($process);
        }
    }
    if (isset($test)) {
        DB::disconnect();
    }
    $server->exec("DROP DATABASE `$database`");
    echo "Dropped isolated schema $database; worker evidence: $scratch\n";
}
exit(isset($failed) ? 1 : 0);
