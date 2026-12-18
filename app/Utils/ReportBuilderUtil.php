<?php

namespace App\Utils;

use Illuminate\Support\Facades\DB;

/**
 * Custom report engine. A report definition only ever names entity/field keys
 * from the whitelist below; every SQL fragment comes from this file and every
 * user-supplied value is a bound parameter. business_id and the viewer's
 * permitted locations are applied on every run, so a shared report never shows
 * a user more than they could see in the standard reports.
 */
class ReportBuilderUtil extends Util
{
    const MAX_ROWS = 5000;

    const DEFAULT_ROWS = 1000;

    const AGGREGATES = ['sum', 'avg', 'min', 'max'];

    const CHARTS = ['none', 'bar', 'line', 'pie'];

    const OPERATORS = [
        'string' => ['eq', 'neq', 'contains'],
        'enum' => ['eq', 'neq'],
        'date' => ['eq', 'gte', 'lte'],
        'number' => ['eq', 'neq', 'gt', 'gte', 'lt', 'lte'],
        'money' => ['eq', 'neq', 'gt', 'gte', 'lt', 'lte'],
    ];

    protected $entities = null;

    public function entities()
    {
        if (! is_null($this->entities)) {
            return $this->entities;
        }

        $month = function ($col) {
            return "DATE_FORMAT({$col}, '%Y-%m')";
        };
        $user_name = "TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')))";
        $payment_statuses = ['paid' => __('lang_v1.paid'), 'due' => __('lang_v1.due'), 'partial' => __('lang_v1.partial')];

        $this->entities = [
            'sales' => [
                'label' => __('report_builder.entity_sales'),
                'permission' => 'purchase_n_sell_report.view',
                'date_expr' => 't.transaction_date',
                'location_expr' => 't.location_id',
                'query' => function ($business_id) {
                    return DB::table('transactions as t')
                        ->leftJoin('contacts as c', 'c.id', '=', 't.contact_id')
                        ->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')
                        ->leftJoin('users as u', 'u.id', '=', 't.created_by')
                        ->where('t.business_id', $business_id)
                        ->where('t.type', 'sell')
                        ->where('t.status', 'final');
                },
                'fields' => [
                    'invoice_no' => ['label' => __('sale.invoice_no'), 'expr' => 't.invoice_no', 'type' => 'string'],
                    'transaction_date' => ['label' => __('messages.date'), 'expr' => 'DATE(t.transaction_date)', 'type' => 'date'],
                    'month' => ['label' => __('report_builder.month'), 'expr' => $month('t.transaction_date'), 'type' => 'string'],
                    'customer' => ['label' => __('contact.customer'), 'expr' => 'c.name', 'type' => 'string'],
                    'location' => ['label' => __('purchase.business_location'), 'expr' => 'bl.name', 'type' => 'string'],
                    'payment_status' => ['label' => __('sale.payment_status'), 'expr' => 't.payment_status', 'type' => 'enum', 'options' => $payment_statuses],
                    'added_by' => ['label' => __('lang_v1.added_by'), 'expr' => $user_name, 'type' => 'string'],
                    'total_before_tax' => ['label' => __('sale.subtotal'), 'expr' => 't.total_before_tax', 'type' => 'money'],
                    'tax_amount' => ['label' => __('sale.tax'), 'expr' => 't.tax_amount', 'type' => 'money'],
                    'final_total' => ['label' => __('sale.total_amount'), 'expr' => 't.final_total', 'type' => 'money'],
                ],
            ],

            'sale_items' => [
                'label' => __('report_builder.entity_sale_items'),
                'permission' => 'purchase_n_sell_report.view',
                'date_expr' => 't.transaction_date',
                'location_expr' => 't.location_id',
                'query' => function ($business_id) {
                    return DB::table('transaction_sell_lines as tsl')
                        ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
                        ->join('products as p', 'p.id', '=', 'tsl.product_id')
                        ->leftJoin('variations as v', 'v.id', '=', 'tsl.variation_id')
                        ->leftJoin('categories as cat', 'cat.id', '=', 'p.category_id')
                        ->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')
                        ->leftJoin('contacts as c', 'c.id', '=', 't.contact_id')
                        ->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')
                        ->where('t.business_id', $business_id)
                        ->where('t.type', 'sell')
                        ->where('t.status', 'final')
                        // Combo components are priced on the parent line; modifiers carry their own price.
                        ->where(function ($q) {
                            $q->whereNull('tsl.parent_sell_line_id')->orWhere('tsl.children_type', 'modifier');
                        });
                },
                'fields' => [
                    'invoice_no' => ['label' => __('sale.invoice_no'), 'expr' => 't.invoice_no', 'type' => 'string'],
                    'transaction_date' => ['label' => __('messages.date'), 'expr' => 'DATE(t.transaction_date)', 'type' => 'date'],
                    'month' => ['label' => __('report_builder.month'), 'expr' => $month('t.transaction_date'), 'type' => 'string'],
                    'product' => ['label' => __('sale.product'), 'expr' => 'p.name', 'type' => 'string'],
                    'sku' => ['label' => __('product.sku'), 'expr' => 'COALESCE(v.sub_sku, p.sku)', 'type' => 'string'],
                    'category' => ['label' => __('product.category'), 'expr' => 'cat.name', 'type' => 'string'],
                    'brand' => ['label' => __('product.brand'), 'expr' => 'b.name', 'type' => 'string'],
                    'customer' => ['label' => __('contact.customer'), 'expr' => 'c.name', 'type' => 'string'],
                    'location' => ['label' => __('purchase.business_location'), 'expr' => 'bl.name', 'type' => 'string'],
                    'quantity' => ['label' => __('sale.qty'), 'expr' => '(tsl.quantity - tsl.quantity_returned)', 'type' => 'number'],
                    'unit_price' => ['label' => __('sale.unit_price'), 'expr' => 'tsl.unit_price_inc_tax', 'type' => 'money'],
                    'line_total' => ['label' => __('sale.subtotal'), 'expr' => '((tsl.quantity - tsl.quantity_returned) * tsl.unit_price_inc_tax)', 'type' => 'money'],
                ],
            ],

            'purchases' => [
                'label' => __('report_builder.entity_purchases'),
                'permission' => 'purchase_n_sell_report.view',
                'date_expr' => 't.transaction_date',
                'location_expr' => 't.location_id',
                'query' => function ($business_id) {
                    return DB::table('transactions as t')
                        ->leftJoin('contacts as c', 'c.id', '=', 't.contact_id')
                        ->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')
                        ->where('t.business_id', $business_id)
                        ->where('t.type', 'purchase');
                },
                'fields' => [
                    'ref_no' => ['label' => __('purchase.ref_no'), 'expr' => 't.ref_no', 'type' => 'string'],
                    'transaction_date' => ['label' => __('messages.date'), 'expr' => 'DATE(t.transaction_date)', 'type' => 'date'],
                    'month' => ['label' => __('report_builder.month'), 'expr' => $month('t.transaction_date'), 'type' => 'string'],
                    'supplier' => ['label' => __('purchase.supplier'), 'expr' => "COALESCE(NULLIF(c.supplier_business_name, ''), c.name)", 'type' => 'string'],
                    'location' => ['label' => __('purchase.business_location'), 'expr' => 'bl.name', 'type' => 'string'],
                    'status' => ['label' => __('purchase.purchase_status'), 'expr' => 't.status', 'type' => 'enum',
                        'options' => ['received' => __('lang_v1.received'), 'pending' => __('lang_v1.pending'), 'ordered' => __('lang_v1.ordered')], ],
                    'payment_status' => ['label' => __('purchase.payment_status'), 'expr' => 't.payment_status', 'type' => 'enum', 'options' => $payment_statuses],
                    'total_before_tax' => ['label' => __('sale.subtotal'), 'expr' => 't.total_before_tax', 'type' => 'money'],
                    'tax_amount' => ['label' => __('sale.tax'), 'expr' => 't.tax_amount', 'type' => 'money'],
                    'final_total' => ['label' => __('sale.total_amount'), 'expr' => 't.final_total', 'type' => 'money'],
                ],
            ],

            'expenses' => [
                'label' => __('report_builder.entity_expenses'),
                'permission' => 'expense_report.view',
                'date_expr' => 't.transaction_date',
                'location_expr' => 't.location_id',
                'query' => function ($business_id) {
                    return DB::table('transactions as t')
                        ->leftJoin('expense_categories as ec', 'ec.id', '=', 't.expense_category_id')
                        ->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')
                        ->where('t.business_id', $business_id)
                        ->where('t.type', 'expense');
                },
                'fields' => [
                    'ref_no' => ['label' => __('purchase.ref_no'), 'expr' => 't.ref_no', 'type' => 'string'],
                    'transaction_date' => ['label' => __('messages.date'), 'expr' => 'DATE(t.transaction_date)', 'type' => 'date'],
                    'month' => ['label' => __('report_builder.month'), 'expr' => $month('t.transaction_date'), 'type' => 'string'],
                    'category' => ['label' => __('expense.expense_category'), 'expr' => 'ec.name', 'type' => 'string'],
                    'location' => ['label' => __('purchase.business_location'), 'expr' => 'bl.name', 'type' => 'string'],
                    'payment_status' => ['label' => __('sale.payment_status'), 'expr' => 't.payment_status', 'type' => 'enum', 'options' => $payment_statuses],
                    'final_total' => ['label' => __('sale.total_amount'), 'expr' => 't.final_total', 'type' => 'money'],
                ],
            ],

            'stock' => [
                'label' => __('report_builder.entity_stock'),
                'permission' => 'stock_report.view',
                'date_expr' => null,
                'location_expr' => 'vld.location_id',
                'query' => function ($business_id) {
                    return DB::table('variation_location_details as vld')
                        ->join('variations as v', 'v.id', '=', 'vld.variation_id')
                        ->join('products as p', 'p.id', '=', 'vld.product_id')
                        ->leftJoin('categories as cat', 'cat.id', '=', 'p.category_id')
                        ->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')
                        ->leftJoin('business_locations as bl', 'bl.id', '=', 'vld.location_id')
                        ->where('p.business_id', $business_id)
                        ->where('p.enable_stock', 1)
                        ->whereNull('v.deleted_at');
                },
                'fields' => [
                    'product' => ['label' => __('sale.product'), 'expr' => 'p.name', 'type' => 'string'],
                    'sku' => ['label' => __('product.sku'), 'expr' => 'v.sub_sku', 'type' => 'string'],
                    'category' => ['label' => __('product.category'), 'expr' => 'cat.name', 'type' => 'string'],
                    'brand' => ['label' => __('product.brand'), 'expr' => 'b.name', 'type' => 'string'],
                    'location' => ['label' => __('purchase.business_location'), 'expr' => 'bl.name', 'type' => 'string'],
                    'qty_available' => ['label' => __('report.current_stock'), 'expr' => 'vld.qty_available', 'type' => 'number'],
                    'unit_cost' => ['label' => __('product.default_purchase_price'), 'expr' => 'v.dpp_inc_tax', 'type' => 'money'],
                    'stock_value' => ['label' => __('report_builder.stock_value'), 'expr' => '(vld.qty_available * v.dpp_inc_tax)', 'type' => 'money'],
                ],
            ],

            'gl_lines' => [
                'label' => __('report_builder.entity_gl_lines'),
                'permission' => 'gl.view_reports',
                'date_expr' => 'je.entry_date',
                'location_expr' => null,
                'query' => function ($business_id) {
                    return DB::table('journal_lines as jl')
                        ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
                        ->join('chart_of_accounts as coa', 'coa.id', '=', 'jl.chart_of_account_id')
                        ->where('je.business_id', $business_id)
                        ->whereNull('je.deleted_at')
                        ->where('je.is_posted', 1);
                },
                'fields' => [
                    'entry_date' => ['label' => __('messages.date'), 'expr' => 'je.entry_date', 'type' => 'date'],
                    'month' => ['label' => __('report_builder.month'), 'expr' => $month('je.entry_date'), 'type' => 'string'],
                    'reference_number' => ['label' => __('purchase.ref_no'), 'expr' => 'je.reference_number', 'type' => 'string'],
                    'entry_type' => ['label' => __('report_builder.entry_type'), 'expr' => 'je.entry_type', 'type' => 'string'],
                    'account' => ['label' => __('report_builder.account'), 'expr' => "TRIM(CONCAT(COALESCE(coa.code, ''), ' ', coa.name))", 'type' => 'string'],
                    'account_category' => ['label' => __('report_builder.account_category'), 'expr' => 'coa.account_category', 'type' => 'enum',
                        'options' => ['asset' => 'Asset', 'liability' => 'Liability', 'equity' => 'Equity', 'income' => 'Income', 'expense' => 'Expense'], ],
                    'memo' => ['label' => __('report_builder.memo'), 'expr' => 'jl.memo', 'type' => 'string'],
                    'debit' => ['label' => __('account.debit'), 'expr' => 'jl.debit', 'type' => 'money'],
                    'credit' => ['label' => __('account.credit'), 'expr' => 'jl.credit', 'type' => 'money'],
                    'net' => ['label' => __('report_builder.net'), 'expr' => '(jl.debit - jl.credit)', 'type' => 'money'],
                ],
            ],
        ];

        return $this->entities;
    }

    public function canUseEntity($user, $entity_key)
    {
        $entities = $this->entities();

        return isset($entities[$entity_key]) && $user->can($entities[$entity_key]['permission']);
    }

    /**
     * Entity metadata for the builder UI (no SQL), limited to what the user may query.
     */
    public function entitiesForUser($user)
    {
        $out = [];
        foreach ($this->entities() as $key => $entity) {
            if (! $user->can($entity['permission'])) {
                continue;
            }
            $fields = [];
            foreach ($entity['fields'] as $field_key => $field) {
                $fields[$field_key] = [
                    'label' => $field['label'],
                    'type' => $field['type'],
                    'options' => $field['options'] ?? null,
                    'groupable' => $this->isGroupable($field),
                    'aggregatable' => $this->isAggregatable($field),
                    'operators' => self::OPERATORS[$field['type']],
                ];
            }
            $out[$key] = ['label' => $entity['label'], 'has_date' => ! empty($entity['date_expr']), 'fields' => $fields];
        }

        return $out;
    }

    protected function isGroupable($field)
    {
        return in_array($field['type'], ['string', 'enum', 'date']);
    }

    protected function isAggregatable($field)
    {
        return in_array($field['type'], ['number', 'money']);
    }

    /**
     * Validates a raw definition against the whitelist and returns a clean copy.
     * Unknown keys are rejected (not silently dropped) so a tampered request fails loudly.
     *
     * @throws \InvalidArgumentException
     */
    public function normalizeDefinition($input)
    {
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        if (! is_array($input)) {
            throw new \InvalidArgumentException(__('report_builder.invalid_definition'));
        }

        $entities = $this->entities();
        $entity_key = $input['entity'] ?? null;
        if (! is_string($entity_key) || ! isset($entities[$entity_key])) {
            throw new \InvalidArgumentException(__('report_builder.invalid_entity'));
        }
        $fields = $entities[$entity_key]['fields'];

        $field = function ($key, $check = null) use ($fields) {
            if (! is_string($key) || ! isset($fields[$key]) || ($check && ! $this->$check($fields[$key]))) {
                throw new \InvalidArgumentException(__('report_builder.invalid_field', ['field' => is_scalar($key) ? $key : '?']));
            }

            return $key;
        };

        $group_by = [];
        foreach ((array) ($input['group_by'] ?? []) as $key) {
            $group_by[] = $field($key, 'isGroupable');
        }
        $group_by = array_values(array_unique($group_by));

        $columns = [];
        $metrics = [];
        if (empty($group_by)) {
            foreach ((array) ($input['columns'] ?? []) as $key) {
                $columns[] = $field($key);
            }
            $columns = array_values(array_unique($columns));
            if (empty($columns)) {
                throw new \InvalidArgumentException(__('report_builder.need_columns'));
            }
        } else {
            foreach ((array) ($input['metrics'] ?? []) as $metric) {
                $agg = $metric['agg'] ?? null;
                if ($agg === 'count') {
                    $metrics['count'] = ['agg' => 'count', 'field' => null];
                    continue;
                }
                if (! in_array($agg, self::AGGREGATES, true)) {
                    throw new \InvalidArgumentException(__('report_builder.invalid_definition'));
                }
                $f = $field($metric['field'] ?? null, 'isAggregatable');
                $metrics[$agg.'__'.$f] = ['agg' => $agg, 'field' => $f];
            }
            if (empty($metrics)) {
                $metrics['count'] = ['agg' => 'count', 'field' => null];
            }
            $metrics = array_values($metrics);
        }

        $filters = [];
        foreach ((array) ($input['filters'] ?? []) as $filter) {
            $value = $filter['value'] ?? null;
            if (is_null($value) || (is_string($value) && trim($value) === '')) {
                continue;
            }
            $f = $field($filter['field'] ?? null);
            $type = $fields[$f]['type'];
            $op = $filter['op'] ?? null;
            if (! in_array($op, self::OPERATORS[$type], true) || ! is_scalar($value)) {
                throw new \InvalidArgumentException(__('report_builder.invalid_filter', ['field' => $fields[$f]['label']]));
            }
            $value = trim((string) $value);
            if (in_array($type, ['number', 'money']) && ! is_numeric($value)) {
                throw new \InvalidArgumentException(__('report_builder.invalid_filter', ['field' => $fields[$f]['label']]));
            }
            if ($type == 'date') {
                $value = $this->validDate($value, $fields[$f]['label']);
            }
            if ($type == 'enum' && ! array_key_exists($value, $fields[$f]['options'])) {
                throw new \InvalidArgumentException(__('report_builder.invalid_filter', ['field' => $fields[$f]['label']]));
            }
            $filters[] = ['field' => $f, 'op' => $op, 'value' => mb_substr($value, 0, 191)];
        }

        $definition = [
            'entity' => $entity_key,
            'columns' => $columns,
            'group_by' => $group_by,
            'metrics' => $metrics,
            'filters' => $filters,
            'sort' => null,
            'limit' => min(max((int) ($input['limit'] ?? self::DEFAULT_ROWS), 1), self::MAX_ROWS),
            'chart' => in_array($input['chart'] ?? 'none', self::CHARTS, true) ? ($input['chart'] ?? 'none') : 'none',
        ];

        $sort_key = $input['sort']['field'] ?? null;
        if (! empty($sort_key)) {
            if (! in_array($sort_key, array_column($this->resultColumns($definition), 'key'), true)) {
                throw new \InvalidArgumentException(__('report_builder.invalid_field', ['field' => is_scalar($sort_key) ? $sort_key : '?']));
            }
            $definition['sort'] = [
                'field' => $sort_key,
                'dir' => strtolower($input['sort']['dir'] ?? 'asc') == 'desc' ? 'desc' : 'asc',
            ];
        }

        return $definition;
    }

    /**
     * Output columns of a normalized definition: [key, label, type].
     */
    public function resultColumns(array $definition)
    {
        $fields = $this->entities()[$definition['entity']]['fields'];
        $columns = [];

        if (empty($definition['group_by'])) {
            foreach ($definition['columns'] as $key) {
                $columns[] = ['key' => $key, 'label' => $fields[$key]['label'], 'type' => $fields[$key]['type']];
            }

            return $columns;
        }

        foreach ($definition['group_by'] as $key) {
            $columns[] = ['key' => $key, 'label' => $fields[$key]['label'], 'type' => $fields[$key]['type']];
        }
        foreach ($definition['metrics'] as $metric) {
            if ($metric['agg'] == 'count') {
                $columns[] = ['key' => 'count', 'label' => __('report_builder.agg_count'), 'type' => 'number'];
            } else {
                $f = $fields[$metric['field']];
                $columns[] = [
                    'key' => $metric['agg'].'__'.$metric['field'],
                    'label' => __('report_builder.agg_'.$metric['agg']).': '.$f['label'],
                    'type' => $metric['agg'] == 'avg' && $f['type'] == 'number' ? 'number' : $f['type'],
                ];
            }
        }

        return $columns;
    }

    /**
     * Runs a normalized definition for $user within $business_id.
     *
     * @return array ['columns' => [...], 'rows' => [[key => value]], 'truncated' => bool]
     */
    public function run(array $definition, $business_id, $user, $start_date = null, $end_date = null)
    {
        $entity = $this->entities()[$definition['entity']];
        $fields = $entity['fields'];
        $query = $entity['query']($business_id);

        if (! empty($entity['location_expr'])) {
            $permitted = $user->permitted_locations($business_id);
            if ($permitted != 'all') {
                $query->whereIn($entity['location_expr'], $permitted);
            }
        }

        if (! empty($entity['date_expr'])) {
            if (! empty($start_date)) {
                $query->whereRaw("DATE({$entity['date_expr']}) >= ?", [$this->validDate($start_date, __('business.start_date'))]);
            }
            if (! empty($end_date)) {
                $query->whereRaw("DATE({$entity['date_expr']}) <= ?", [$this->validDate($end_date, __('report_builder.end_date'))]);
            }
        }

        foreach ($definition['filters'] as $filter) {
            $this->applyFilter($query, $fields[$filter['field']], $filter['op'], $filter['value']);
        }

        if (empty($definition['group_by'])) {
            foreach ($definition['columns'] as $key) {
                $query->selectRaw("{$fields[$key]['expr']} as `{$key}`");
            }
            $default_sort = ! empty($entity['date_expr']) ? [$entity['date_expr'], 'desc'] : [$definition['columns'][0], 'asc'];
        } else {
            foreach ($definition['group_by'] as $key) {
                $query->selectRaw("{$fields[$key]['expr']} as `{$key}`");
                $query->groupByRaw($fields[$key]['expr']);
            }
            foreach ($definition['metrics'] as $metric) {
                if ($metric['agg'] == 'count') {
                    $query->selectRaw('COUNT(*) as `count`');
                } else {
                    $fn = strtoupper($metric['agg']);
                    $query->selectRaw("{$fn}({$fields[$metric['field']]['expr']}) as `{$metric['agg']}__{$metric['field']}`");
                }
            }
            $default_sort = [$definition['group_by'][0], 'asc'];
        }

        if (! empty($definition['sort'])) {
            $query->orderBy($definition['sort']['field'], $definition['sort']['dir']);
        } else {
            $query->orderBy(DB::raw($default_sort[0]), $default_sort[1]);
        }

        $limit = $definition['limit'] ?? self::DEFAULT_ROWS;
        $rows = $query->limit($limit + 1)->get();
        $truncated = $rows->count() > $limit;

        $columns = $this->resultColumns($definition);
        $numeric = array_column(array_filter($columns, function ($c) {
            return in_array($c['type'], ['number', 'money']);
        }), 'key');

        $out = [];
        foreach ($rows->take($limit) as $row) {
            $item = [];
            foreach ($columns as $column) {
                $value = $row->{$column['key']} ?? null;
                if (! is_null($value) && in_array($column['key'], $numeric)) {
                    $value = (float) $value;
                }
                $item[$column['key']] = $value;
            }
            $out[] = $item;
        }

        return ['columns' => $columns, 'rows' => $out, 'truncated' => $truncated];
    }

    protected function applyFilter($query, array $field, $op, $value)
    {
        $expr = $field['type'] == 'date' ? "DATE({$field['expr']})" : $field['expr'];

        switch ($op) {
            case 'eq':
                $query->whereRaw("{$expr} = ?", [$value]);
                break;
            case 'neq':
                $query->whereRaw("({$expr} <> ? OR {$expr} IS NULL)", [$value]);
                break;
            case 'contains':
                $query->whereRaw("{$expr} LIKE ?", ['%'.addcslashes($value, '%_\\').'%']);
                break;
            case 'gt':
                $query->whereRaw("{$expr} > ?", [$value]);
                break;
            case 'gte':
                $query->whereRaw("{$expr} >= ?", [$value]);
                break;
            case 'lt':
                $query->whereRaw("{$expr} < ?", [$value]);
                break;
            case 'lte':
                $query->whereRaw("{$expr} <= ?", [$value]);
                break;
        }
    }

    protected function validDate($value, $label)
    {
        $date = \DateTime::createFromFormat('!Y-m-d', (string) $value);
        if (! $date || $date->format('Y-m-d') !== $value) {
            throw new \InvalidArgumentException(__('report_builder.invalid_filter', ['field' => $label]));
        }

        return $value;
    }

    /**
     * Header + rows for spreadsheet export.
     */
    public function toExportArray(array $result)
    {
        $rows = [array_column($result['columns'], 'label')];
        foreach ($result['rows'] as $row) {
            $rows[] = array_values($row);
        }

        return $rows;
    }
}
