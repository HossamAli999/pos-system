<?php
/**
 * Cross-tenant probe for the routes that take a record id.
 *
 * Seeds one "victim" row per table for a business that does not exist (999999),
 * then, logged in as user 1 (business 1, full permissions), calls every {id}
 * route of the modules listed in $map with the victim's id. It counts as a leak
 * if the victim's marker text is in the response or the victim row is changed
 * or deleted. Everything runs inside a transaction that is rolled back.
 *
 * Run it against a COPY of a seeded MySQL database (a controller that commits
 * without a matching begin could otherwise commit the victim rows):
 *
 *   mysqldump pos | mysql pos_copy
 *   APP_ENV=testing DB_DATABASE=pos_copy php tests/tools/tenancy_probe.php [uri-filter]
 *
 * To check the probe itself, set VB to 1: the victims then belong to the user's
 * own business and most routes should report "LEAK" (i.e. access works).
 */
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;

const VB = 999999;
$filter = $argv[1] ?? '';
$schema = DB::getDatabaseName();

function cols($t) {
    global $schema;
    return DB::select('select column_name c, data_type d, column_type ct, is_nullable n, column_default def, extra e from information_schema.columns where table_schema=? and table_name=? order by ordinal_position', [$schema, $t]);
}
function seed($t, $over = []) {
    $row = [];
    foreach (cols($t) as $c) {
        if (str_contains($c->e, 'auto_increment')) continue;
        $name = $c->c;
        if ($name === 'business_id') { $row[$name] = VB; continue; }
        if (in_array($name, ['deleted_at'])) continue;
        $req = $c->n === 'NO' && $c->def === null;
        $isText = in_array($c->d, ['varchar', 'text', 'mediumtext', 'longtext', 'char']);
        if (! $req && ! ($isText && ! str_ends_with($name, '_type') && ! in_array($name, ['email','url','phone','file_path']))) continue;
        switch (true) {
            case $c->d === 'enum': preg_match("/'([^']*)'/", $c->ct, $m); $row[$name] = $m[1]; break;
            case $c->d === 'json': $row[$name] = '{"columns":[],"filters":[]}'; break;
            case $isText: $row[$name] = str_ends_with($name, '_type') ? 'App\\Contact' : ($name === 'url' ? 'https://example.invalid/LEAK' : ($c->d === 'longtext' ? '{"m":"LEAKMARK'.$t.'"}' : 'LEAKMARK'.$t)); break;
            case in_array($c->d, ['date']): $row[$name] = '2026-01-05'; break;
            case in_array($c->d, ['datetime', 'timestamp']): $row[$name] = '2026-01-05 10:00:00'; break;
            case $c->d === 'time': $row[$name] = '09:00:00'; break;
            default: $row[$name] = 1;
        }
    }
    $row = array_merge($row, $over);
    if (in_array('id', array_column(cols($t), 'c')) && cols($t)[0]->d === 'varchar') $row['id'] = 'leaktoken'.uniqid();
    DB::table($t)->insert($row);
    return $row['id'] ?? DB::getPdo()->lastInsertId();
}

DB::statement('SET FOREIGN_KEY_CHECKS=0');
DB::beginTransaction();
$ids = [];
$ids['saved_reports'] = seed('saved_reports', ['definition' => '{"columns":[],"filters":[]}', 'entity' => 'sells']);
$ids['webhooks'] = seed('webhooks', ['events' => '["sale.created"]', 'secret' => 'LEAKMARKsecret']);
foreach (['chart_of_accounts','journal_entries','approval_workflows','budgets','crm_lead_sources','crm_pipelines','documents','document_folders','attendance_shifts','hr_departments','hr_designations','employees','holidays','leave_types','payroll_components','payroll_runs','document_and_notes','van_sales_trips','contacts','products'] as $t) {
    $ids[$t] = seed($t);
}
$ids['crm_pipeline_stages'] = seed('crm_pipeline_stages', ['crm_pipeline_id' => $ids['crm_pipelines']]);
$ids['crm_leads'] = seed('crm_leads', ['pipeline_id' => $ids['crm_pipelines'], 'stage_id' => $ids['crm_pipeline_stages'], 'status' => 'open']);
$ids['crm_activities'] = seed('crm_activities', ['crm_lead_id' => $ids['crm_leads']]);
$ids['document_versions'] = seed('document_versions', ['document_id' => $ids['documents']]);
$ids['attendance_logs'] = seed('attendance_logs', ['employee_id' => $ids['employees']]);
$ids['leave_requests'] = seed('leave_requests', ['employee_id' => $ids['employees'], 'leave_type_id' => $ids['leave_types'], 'status' => 'pending']);
$ids['approval_steps'] = seed('approval_steps', ['approval_workflow_id' => $ids['approval_workflows'], 'step_order' => 1, 'approver_type' => 'permission', 'approver_id' => null, 'permission_name' => 'purchase.view', 'is_final' => 1]);
$ids['approval_requests'] = seed('approval_requests', ['approval_workflow_id' => $ids['approval_workflows'], 'status' => 'pending', 'current_step_id' => $ids['approval_steps']]);
$ids['payslips'] = seed('payslips', ['payroll_run_id' => $ids['payroll_runs'], 'employee_id' => $ids['employees']]);
$ids['webhook_deliveries'] = seed('webhook_deliveries', ['webhook_id' => $ids['webhooks']]);
$ids['transactions'] = seed('transactions', ['type' => 'sell', 'status' => 'final', 'invoice_no' => 'LEAKMARKsell']);
$ids['transaction_payments'] = seed('transaction_payments', ['transaction_id' => $ids['transactions'], 'payment_for' => $ids['contacts'], 'method' => 'cash', 'amount' => 77, 'payment_ref_no' => 'LEAKMARKpay', 'is_return' => 0]);
$ids['transfer'] = seed('transactions', ['type' => 'sell_transfer', 'status' => 'pending', 'ref_no' => 'LEAKMARKtransfer', 'transaction_date' => now()]);
seed('transactions', ['type' => 'purchase_transfer', 'status' => 'pending', 'transfer_parent_id' => $ids['transfer'], 'transaction_date' => now()]);
$ids['sell_return'] = seed('transactions', ['type' => 'sell_return', 'status' => 'final', 'invoice_no' => 'LEAKMARKsr', 'return_parent_id' => $ids['transactions']]);
$ids['purchase_return'] = seed('transactions', ['type' => 'purchase_return', 'status' => 'final', 'ref_no' => 'LEAKMARKpr']);
$ids['ledger'] = seed('transactions', ['type' => 'ledger_discount', 'status' => 'final', 'additional_notes' => 'LEAKMARKledger']);
foreach (['currency_exchange_rates','fixed_assets','fixed_asset_categories','bill_of_materials','projects','van_sales_vehicles'] as $t) $ids[$t] = seed($t);
$ids['dashboard_configurations'] = seed('dashboard_configurations', ['configuration' => '{"m":"LEAKMARKdash"}']);
$ids['bank_statement_imports'] = seed('bank_statement_imports');
$ids['bank_statement_lines'] = seed('bank_statement_lines', ['bank_statement_import_id' => $ids['bank_statement_imports'], 'match_status' => 'unmatched']);
$ids['work_orders'] = seed('work_orders', ['bill_of_material_id' => $ids['bill_of_materials'], 'status' => 'planned']);
$ids['project_tasks'] = seed('project_tasks', ['project_id' => $ids['projects'], 'status' => 'todo']);
$ids['oauth_access_tokens'] = seed('oauth_access_tokens', ['user_id' => 999998, 'revoked' => 0]);
// core modules
foreach (['brands','categories','units','expense_categories','customer_groups','selling_price_groups','variation_templates','warranties','invoice_schemes','invoice_layouts','barcodes','printers','business_locations','accounts','account_types','discounts','res_tables','types_of_services','roles'] as $t) $ids[$t] = seed($t);
$ids['tax_rates'] = seed('tax_rates', ['is_tax_group' => 0]);
$ids['group_tax'] = seed('tax_rates', ['is_tax_group' => 1]);
$ids['users'] = seed('users', ['username' => 'leakuser'.uniqid(), 'user_type' => 'user', 'is_cmmsn_agnt' => 0]);
$ids['agent'] = seed('users', ['username' => 'leakagent'.uniqid(), 'user_type' => 'user', 'is_cmmsn_agnt' => 1]);
$ids['modifier_set'] = seed('products', ['type' => 'modifier']);
$ids['bookings'] = seed('bookings', ['contact_id' => $ids['contacts'], 'location_id' => $ids['business_locations'], 'booking_status' => 'booked']);
foreach (['purchase' => ['purchase', 'received'], 'expense' => ['expense', 'final'], 'stock_adjustment' => ['stock_adjustment', 'received'],
    'purchase_order' => ['purchase_order', 'ordered'], 'purchase_requisition' => ['purchase_requisition', 'ordered'], 'sales_order' => ['sales_order', 'ordered']] as $k => [$type, $status]) {
    $ids[$k] = seed('transactions', ['type' => $type, 'status' => $status, 'ref_no' => 'LEAKMARK'.$k, 'invoice_no' => 'LEAKMARK'.$k]);
}
$ids['account_transactions'] = seed('account_transactions', ['account_id' => $ids['accounts'], 'type' => 'credit', 'amount' => 5, 'note' => 'LEAKMARKat']);
$ids['media'] = seed('media', ['model_type' => 'App\\Transaction', 'model_id' => $ids['transactions'], 'file_name' => 'LEAKMARKmedia.jpg']);
$ids['cash_registers'] = seed('cash_registers', ['user_id' => 999998, 'status' => 'open']);

$map = [
    'accounting/chart-of-accounts' => 'chart_of_accounts', 'accounting/journal-entries' => 'journal_entries',
    'api-tokens' => 'oauth_access_tokens', 'api/v1/contacts' => 'contacts', 'api/v1/products' => 'products', 'api/v1/sells' => 'transactions',
    'approval-workflows' => 'approval_workflows', 'budgets' => 'budgets', 'crm/activities' => 'crm_activities',
    'crm/lead-sources' => 'crm_lead_sources', 'crm/leads' => 'crm_leads', 'crm/pipeline-stages' => 'crm_pipeline_stages',
    'crm/pipelines' => 'crm_pipelines', 'document-library/documents' => 'documents', 'document-library/folders' => 'document_folders',
    'document-library/versions' => 'document_versions', 'hr/attendance-shifts' => 'attendance_shifts', 'hr/attendance' => 'attendance_logs',
    'hr/departments' => 'hr_departments', 'hr/designations' => 'hr_designations', 'hr/employees' => 'employees', 'hr/holidays' => 'holidays',
    'hr/leave-requests' => 'leave_requests', 'hr/leave-types' => 'leave_types', 'hr/payroll-components' => 'payroll_components',
    'hr/payroll-runs' => 'payroll_runs', 'hr/payslips' => 'payslips', 'ledger-discount' => 'ledger', 'my-approvals' => 'approval_requests',
    'note-documents' => 'document_and_notes', 'report-builder' => 'saved_reports', 'van-sales-trips' => 'van_sales_trips',
    'webhooks/deliveries' => 'webhook_deliveries', 'webhooks' => 'webhooks',
    'payments' => 'transaction_payments', 'contacts' => 'contacts', 'stock-transfers' => 'transfer',
    'sell-return' => 'sell_return', 'purchase-return' => 'purchase_return',
    'bank-reconciliation/imports' => 'bank_statement_imports', 'bank-reconciliation/lines' => 'bank_statement_lines',
    'currency-rates' => 'currency_exchange_rates', 'dashboard-configurator' => 'dashboard_configurations',
    'fixed-assets/assets' => 'fixed_assets', 'fixed-assets/categories' => 'fixed_asset_categories',
    'manufacturing/boms' => 'bill_of_materials', 'manufacturing/work-orders' => 'work_orders',
    'project-tasks' => 'project_tasks', 'projects' => 'projects', 'van-sales-vehicles' => 'van_sales_vehicles',
];
// the more specific prefixes first: the first prefix that matches a route wins
$map = [
    'account/edit-account-transaction' => 'account_transactions', 'account/update-account-transaction' => 'account_transactions',
    'account/delete-account-transaction' => 'account_transactions', 'account-types' => 'account_types', 'account' => 'accounts',
    'brands' => 'brands', 'taxonomies' => 'categories', 'units' => 'units', 'tax-rates' => 'tax_rates', 'group-taxes' => 'group_tax',
    'expense-categories' => 'expense_categories', 'customer-group' => 'customer_groups', 'selling-price-group' => 'selling_price_groups',
    'variation-templates' => 'variation_templates', 'warranties' => 'warranties', 'invoice-schemes' => 'invoice_schemes',
    'invoice-layouts' => 'invoice_layouts', 'barcodes' => 'barcodes', 'printers' => 'printers', 'business-location' => 'business_locations',
    'discount' => 'discounts', 'modules/tables' => 'res_tables', 'types-of-service' => 'types_of_services', 'roles' => 'roles',
    'users' => 'users', 'sales-commission-agents' => 'agent', 'modules/modifiers' => 'modifier_set', 'modules/product-modifiers' => 'products',
    'bookings' => 'bookings', 'products' => 'products', 'opening-stock' => 'products', 'purchases' => 'purchase',
    'purchase-order' => 'purchase_order', 'edit-purchase-orders' => 'purchase_order', 'update-purchase-orders' => 'purchase_order',
    'download-purchase-order' => 'purchase_order', 'get-purchase-order-lines' => 'purchase_order',
    'purchase-requisition' => 'purchase_requisition', 'get-purchase-requisition-lines' => 'purchase_requisition',
    'expenses' => 'expense', 'stock-adjustments' => 'stock_adjustment', 'sells' => 'transactions', 'pos' => 'transactions',
    'download-sells' => 'transactions', 'download-quotation' => 'transactions', 'download-packing-list' => 'transactions',
    'edit-sales-orders' => 'sales_order', 'update-sales-orders' => 'sales_order', 'get-sales-orders' => 'contacts',
    'get-contact-due' => 'contacts', 'get-purchase-orders' => 'contacts', 'cash-register' => 'cash_registers',
    'delete-media' => 'media', 'view-media' => 'media', 'modules/kitchen/mark-as-cooked' => 'transactions',
    'modules/orders/mark-as-served' => 'transactions', 'notification/get-template' => 'transactions',
] + $map;
$core = ['purchase', 'expense', 'stock_adjustment', 'purchase_order', 'purchase_requisition', 'sales_order'];
$tableOf = fn($k) => in_array($k, array_merge(['ledger', 'transfer', 'sell_return', 'purchase_return'], $core)) ? 'transactions'
    : (['group_tax' => 'tax_rates', 'agent' => 'users', 'modifier_set' => 'products'][$k] ?? $k);

$user = App\User::find(1);
$routes = [];
foreach (app('router')->getRoutes() as $r) {
    if (! preg_match('/\{[^}]+\}/', $r->uri())) continue;
    foreach ($map as $prefix => $key) {
        if (str_starts_with($r->uri(), $prefix.'/') && (! $filter || str_contains($r->uri(), $filter))) {
            foreach (array_diff($r->methods(), ['HEAD', 'PATCH']) as $m) $routes[] = [$m, $r->uri(), $key];
            break;
        }
    }
}

$body = ['name' => 'HACKED', 'title' => 'HACKED', 'subject' => 'HACKED', 'url' => 'https://hacked.invalid', 'events' => ['sale.created'],
    'fiscal_year' => 2026, 'code' => 'HX', 'account_category' => 'asset', 'status' => 'approved', 'decision' => 'approve', 'action' => 'approved',
    'comment' => 'x', 'reason' => 'x', 'termination_date' => '2026-02-01', 'start_time' => '08:00', 'end_time' => '17:00',
    'first_name' => 'HACKED', 'employee_code' => 'HX1', 'type' => 'allowance', 'module' => 'purchase', 'heading' => 'HACKED',
    'amount' => 5, 'discount_amount' => 5, 'contact_id' => 1, 'date' => '2026-02-02', 'stage_order' => 1, 'entity' => 'sells',
    'pipeline_id' => 1, 'stage_id' => 1, 'clock_in' => '2026-01-05 08:00', 'basic_salary' => 100, 'days_allowed_per_year' => 1, 'status_to' => 'done', 'new_status' => 'done', 'comment' => 'HACKED', 'hours' => 1, 'minutes' => 30, 'disposed_date' => '2026-02-01', 'disposed_amount' => 1, 'account_transaction_id' => 1, 'rate' => 2, 'configuration' => '[]', 'color' => 'red', 'output_quantity' => 1, 'useful_life_months' => 12, 'purchase_date' => '2026-01-01', 'purchase_cost' => 10];

$leaks = 0;
foreach ($routes as [$m, $uri, $key]) {
    $t = $tableOf($key); $id = $ids[$key];
    $url = '/'.preg_replace('/\{[^}]+\}/', $id, $uri, 1);
    DB::beginTransaction();
    $before = json_encode(DB::table($t)->where('id', $id)->first());
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $req = Illuminate\Http\Request::create($url, $m, $m === 'GET' ? [] : $body, [], [], ['HTTP_USER_AGENT' => 'Mozilla/5.0', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/json, text/html']);
    $app->instance('request', $req);
    $app['auth']->guard()->setUser($user); $app['auth']->guard('api')->setUser($user);
    $level = DB::transactionLevel();
    try { $res = $kernel->handle($req); $code = $res->getStatusCode(); $content = (string) $res->getContent(); }
    catch (Throwable $e) { $code = 'EXC'; $content = $e->getMessage(); }
    while (DB::transactionLevel() < $level) DB::beginTransaction();
    $after = json_encode(DB::table($t)->where('id', $id)->first());
    $why = [];
    if (str_contains($content, 'LEAKMARK') || str_contains($content, 'leaktoken')) $why[] = 'marker in response';
    if ($before !== $after) $why[] = $after === 'null' ? 'ROW DELETED' : 'ROW CHANGED';
    while (DB::transactionLevel() > $level - 1 && DB::transactionLevel() > 1) DB::rollBack();
    if ($why) $leaks++;
    printf("%s %-6s %-58s %-4s %s\n", $why ? 'LEAK' : ' ok ', $m, $url, $code, implode(', ', $why));
    $kernel->terminate($req, $res ?? null ?: new Illuminate\Http\Response());
    unset($res);
}
DB::rollBack();
echo "routes=".count($routes)." leaks=$leaks\n";
