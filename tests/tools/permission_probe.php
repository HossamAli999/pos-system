<?php
/**
 * Permission probe: calls every web route as a user whose role has NO
 * permissions and lists the ones that still answer with a page or carry out
 * the action. Each request runs inside a transaction that is rolled back.
 *
 * Run it against a COPY of a seeded MySQL database:
 *
 *   mysqldump pos | mysql pos_copy
 *   APP_ENV=testing DB_DATABASE=pos_copy php tests/tools/permission_probe.php [uri-filter]
 *
 * It creates (and rolls back) a role "NoPerm#1" and a user "noperm" in business 1.
 * Ids in the URI are filled with the business's first record of the matching
 * table where it can tell, else 1.
 *
 * Output: OPEN (GET answered 200 with a page), DONE (a write answered success),
 * or nothing for routes that refused (403, redirect to login/home, 404 on lookup).
 * Routes listed in $public are expected to be open to every logged-in user.
 *
 * --role="Cashier#1" probes as a user holding that existing role of business 1
 * instead; its output then lists everything the role reaches, to compare with
 * the permissions the role grants. --location=N also limits the user to that
 * business location (the permission location.N), as the users form does.
 */
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

$args = array_slice($argv, 1);
$verbose = in_array('-v', $args);
$as_role = null;
$at_location = null;
foreach ($args as $a) {
    if (str_starts_with($a, '--role=')) $as_role = substr($a, 7);
    if (str_starts_with($a, '--location=')) $at_location = (int) substr($a, 11);
}
$filter = current(array_filter($args, fn ($a) => $a !== '-v' && ! str_starts_with($a, '--'))) ?: '';

DB::beginTransaction();
$role = $as_role ? Spatie\Permission\Models\Role::where('name', $as_role)->firstOrFail()
    : Spatie\Permission\Models\Role::create(['name' => 'NoPerm#1', 'guard_name' => 'web', 'business_id' => 1, 'is_default' => 0]);
$user = App\User::create(['surname' => '', 'first_name' => 'No', 'last_name' => 'Perm', 'username' => 'noperm_probe', 'email' => 'noperm_probe@example.invalid',
    'password' => bcrypt('x'), 'business_id' => 1, 'language' => 'en', 'allow_login' => 1, 'status' => 'active', 'user_type' => 'user']);
$user->assignRole($role->name);
if ($at_location) {
    // a user limited to one location, as ManageUserController grants it
    $user->givePermissionTo(Spatie\Permission\Models\Permission::findOrCreate('location.'.$at_location, 'web'));
}
app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

// Pages every logged-in user may open, and actions every user may take on their own account.
$public = ['/^home$/', '/^home\//', '/^user\/profile$/', '/^user\/update/', '/^logout$/', '/^notifications/', '/^load-more-notifications/',
    '/^my-approvals$/', '/^calendar/', '/^sign-in-as-user/', '/^hr\/attendance\/clock-(in|out)$/', '/^show-notification/',
    '/^get-totals$/', '/^get-sales-payment-dues$/', '/^get-purchase-payment-dues$/', '/^dashboard-configurator$/', '/^locale\//',
    // the user's own POS sales; the kitchen and orders screens have no permission of their own
    '/^sells\/pos\/get-recent-transactions$/', '/^modules\/kitchen/', '/^modules\/orders/'];

$skip = '/^(api|oauth|_debugbar|_ignition|broadcasting|sanctum|login|password|register|business\/register|install|invoice\/|quote\/|pay\/|confirm-payment|webhook-receive|storage|up$)/';

// first id of business 1 per URI prefix, guessed from the table of the same name
$tables = collect(DB::select('show tables'))->map(fn ($r) => array_values((array) $r)[0])->flip();
function firstId($uri, $tables) {
    static $cache = [];
    $seg = explode('/', $uri);
    foreach ([implode('_', array_slice($seg, 0, 2)), $seg[0], str_replace('-', '_', $seg[0]), str_replace('-', '_', $seg[1] ?? ''), str_replace('-', '_', $seg[0]).'s'] as $t) {
        $t = str_replace('-', '_', $t);
        if ($t && isset($tables[$t])) {
            if (! array_key_exists($t, $cache)) {
                $q = DB::table($t);
                if (Schema::hasColumn($t, 'business_id')) $q->where('business_id', 1);
                $cache[$t] = $q->orderBy('id')->value('id');
            }
            if ($cache[$t]) return $cache[$t];
        }
    }
    return 1;
}

$body = ['name' => 'PROBE', 'title' => 'PROBE', 'first_name' => 'PROBE', 'amount' => 1, 'status' => 'final', 'type' => 'customer', 'date' => '2026-02-02',
    'transaction_date' => '01/02/2026 10:00', 'location_id' => 1, 'contact_id' => 1, 'products' => [], 'heading' => 'PROBE', 'description' => 'PROBE'];

// the session a real login leaves (App\Http\Middleware\SetSessionData)
$business = App\Business::findOrFail(1);
$session_data = [
    'user' => ['id' => $user->id, 'surname' => '', 'first_name' => $user->first_name, 'last_name' => $user->last_name,
        'email' => $user->email, 'business_id' => 1, 'language' => 'en', ],
    'business' => $business,
    'currency' => ['id' => $business->currency->id, 'code' => $business->currency->code, 'symbol' => $business->currency->symbol,
        'thousand_separator' => $business->currency->thousand_separator, 'decimal_separator' => $business->currency->decimal_separator, ],
    'financial_year' => (new App\Utils\BusinessUtil)->getCurrentFinancialYear(1),
];

$open = []; $done = []; $n = 0;
foreach (app('router')->getRoutes() as $r) {
    $uri = $r->uri();
    if ($uri === '/') continue;
    if (preg_match($skip, $uri) || ($filter && ! str_contains($uri, $filter))) continue;
    $isPublic = (bool) array_filter($public, fn ($p) => preg_match($p, $uri));
    foreach (array_diff($r->methods(), ['HEAD', 'PATCH', 'OPTIONS']) as $m) {
        $url = '/'.preg_replace_callback('/\{[^}]+\}/', fn () => firstId($uri, $tables), $uri);
        $n++;
        if (! filter_var('http://x'.$url, FILTER_VALIDATE_URL)) { continue; }
        DB::beginTransaction();
        $req = Illuminate\Http\Request::create($url, $m, $m === 'GET' ? [] : $body, [], [], ['HTTP_USER_AGENT' => 'Mozilla/5.0', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_ACCEPT' => 'text/html']);
        $req->setLaravelSession($session = app('session')->driver());
        $session->put($session_data);
        $app->instance('request', $req);
        $app['auth']->guard()->setUser($user);
        $level = DB::transactionLevel();
        try { $res = $kernel->handle($req); $code = $res->getStatusCode(); $content = (string) $res->getContent(); $loc = $res->headers->get('Location', ''); }
        catch (Throwable $e) { $code = 'EXC'; $content = $e->getMessage(); $loc = ''; }
        $flash = session('status');
        while (DB::transactionLevel() > $level - 1 && DB::transactionLevel() > 1) DB::rollBack();
        while (DB::transactionLevel() < 2) DB::beginTransaction();
        DB::rollBack();
        $what = '';
        if ($m === 'GET' && $code === 200 && strlen($content) > 50) $what = 'OPEN';
        if ($m !== 'GET' && (($code === 200 && preg_match('/"success"\s*:\s*(true|1)/', $content)) || ($code === 302 && ! empty($flash['success']) && ! str_contains($loc, 'login')))) $what = 'DONE';
        if ($what && ! $isPublic) { ${$what === 'OPEN' ? 'open' : 'done'}[] = "$m $uri"; }
        if ($verbose || ($what && ! $isPublic)) printf("%-5s %-6s %-60s %s %s\n", $what ?: '-', $m, $url, $code, $loc ? '→ '.parse_url($loc, PHP_URL_PATH) : '');
        $kernel->terminate($req, $res ?? new Illuminate\Http\Response());
        unset($res); $app['auth']->guard()->logout();
    }
}
DB::rollBack();
echo "routes=$n open=".count($open)." done=".count($done)."\n";
