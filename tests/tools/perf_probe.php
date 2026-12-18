<?php
/**
 * Performance probe: opens every page in tests/Feature/fixtures/pages.txt as
 * the admin of business 1, then the same URL as a DataTables ajax request
 * (draw/start/length), and prints for each: time, query count, query time,
 * and the most repeated query shape (a sign of N+1).
 *
 *   APP_ENV=testing DB_DATABASE=pos_copy php tests/tools/perf_probe.php [uri-filter] [--min-queries=N] [--slow]
 *
 * --slow also prints each request's two slowest queries with their bindings.
 *
 * Each request runs in a transaction that is rolled back.
 */
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$args = array_slice($argv, 1);
$min = 0;
$show_slow = in_array('--slow', $args);
foreach ($args as $a) {
    if (str_starts_with($a, '--min-queries=')) $min = (int) substr($a, 14);
}
$filter = current(array_filter($args, fn ($a) => ! str_starts_with($a, '--'))) ?: '';

$user = App\User::where('username', 'admin')->where('business_id', 1)->firstOrFail();
$business = App\Business::findOrFail(1);
$session_data = [
    'user' => ['id' => $user->id, 'surname' => '', 'first_name' => $user->first_name, 'last_name' => $user->last_name,
        'email' => $user->email, 'business_id' => 1, 'language' => 'en', ],
    'business' => $business,
    'currency' => ['id' => $business->currency->id, 'code' => $business->currency->code, 'symbol' => $business->currency->symbol,
        'thousand_separator' => $business->currency->thousand_separator, 'decimal_separator' => $business->currency->decimal_separator, ],
    'financial_year' => (new App\Utils\BusinessUtil)->getCurrentFinancialYear(1),
];

$queries = [];
DB::listen(function ($q) use (&$queries) {
    $queries[] = [$q->sql, $q->time, $q->bindings];
});

$pages = array_filter(array_map('trim', file(getcwd().'/tests/Feature/fixtures/pages.txt')), fn ($l) => $l !== '' && $l[0] !== '#');
printf("%-55s %-4s %6s %5s %7s  %s\n", 'page', 'kind', 'ms', 'q', 'q-ms', 'most repeated query');
foreach ($pages as $page) {
    if ($filter && ! str_contains($page, $filter)) continue;
    foreach (['page', 'ajax'] as $kind) {
        $params = $kind === 'ajax' ? ['draw' => 1, 'start' => 0, 'length' => 25] : [];
        $server = ['HTTP_USER_AGENT' => 'Mozilla/5.0', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_ACCEPT' => $kind === 'ajax' ? 'application/json' : 'text/html'];
        if ($kind === 'ajax') $server['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $req = Illuminate\Http\Request::create('/'.$page, 'GET', $params, [], [], $server);
        $req->setLaravelSession($session = app('session')->driver());
        $session->put($session_data);
        $app->instance('request', $req);
        // yajra keeps the first request it resolves; give it this one
        $app->forgetInstance('datatables.request');
        $app['auth']->guard()->setUser($user);
        DB::beginTransaction();
        $queries = [];
        $t = microtime(true);
        try { $res = $kernel->handle($req); $code = $res->getStatusCode(); $body = (string) $res->getContent(); }
        catch (Throwable $e) { $code = 'EXC'; $body = ''; }
        $ms = (microtime(true) - $t) * 1000;
        while (DB::transactionLevel() > 0) DB::rollBack();
        // ajax only counts when the page answered with DataTables JSON
        if ($kind === 'ajax' && ! str_contains($body, '"recordsTotal"')) continue;
        $shapes = [];
        foreach ($queries as [$sql]) {
            $shape = preg_replace(['/\s+/', '/\b\d+\b/', "/'[^']*'/", '/\(\?(, \?)*\)/'], [' ', 'N', "'S'", '(?)'], $sql);
            $shapes[$shape] = ($shapes[$shape] ?? 0) + 1;
        }
        arsort($shapes);
        $top = $shapes ? array_key_first($shapes) : '';
        $count = count($queries);
        if ($count >= $min) {
            printf("%-55s %-4s %6.0f %5d %7.0f  %dx %s\n", substr($page, 0, 55), $kind, $ms, $count, array_sum(array_column($queries, 1)),
                $top ? $shapes[$top] : 0, substr($top, 0, 110));
        }
        if ($show_slow && $count >= $min) {
            usort($queries, fn ($a, $b) => $b[1] <=> $a[1]);
            foreach (array_slice($queries, 0, 2) as [$sql, $time, $bindings]) {
                $full = preg_replace_callback('/\?/', function () use (&$bindings) {
                    $b = array_shift($bindings);
                    return is_numeric($b) ? $b : "'".addslashes((string) $b)."'";
                }, $sql);
                printf("      %7.0f ms  %s\n", $time, $full);
            }
        }
        $kernel->terminate($req, $res ?? new Illuminate\Http\Response());
        unset($res);
        $app['auth']->guard()->logout();
    }
}
