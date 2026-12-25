<?php

namespace App\Api\Reports;

use App\Account;
use App\Api\Records\Area;
use App\Brands;
use App\Category;
use App\ChartOfAccount;
use App\CustomerGroup;
use App\Http\Controllers\Accounting\GlReportController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\AccountReportsController;
use App\Http\Controllers\ReportController;
use App\Transaction;
use App\Utils\TransactionUtil;

/**
 * The portal's report pages as the app shows them. Figures come from the
 * portal's own controllers and Util methods. reports() returns key => description:
 *
 * - title, group, icon, path (the portal page), can (permissions), needs (enabled modules, any), on (a setting)
 * - dates: 'range' (default), 'until' or false; filters: select fields
 * - summary: [label, value, type] lines above; sections: sections as on a record's page
 * - table: ['call' => [controller, method], 'cols' => [data => database name], 'order' => [data, dir], 'row' => …, 'totals' => [data => label]]
 *   for a page fed by DataTables, or ['query' => …, 'row' => …]
 */
class Reports extends Area
{
    public function modules(): array
    {
        return [];
    }

    /** @return array<string, array> the reports this user may open */
    public function all(): array
    {
        $enabled = (array) session('business.enabled_modules');

        return array_filter($this->reports(), fn ($r) => $this->can(...$r['can'])
            && (empty($r['needs']) || array_intersect($r['needs'], $enabled)) && (empty($r['on']) || $r['on']()));
    }

    private function util(): TransactionUtil
    {
        return app(TransactionUtil::class);
    }

    private function loc(): array
    {
        return $this->select('location_id', __('purchase.business_location'), $this->locations());
    }

    private function contact(string $key, string $type): array
    {
        return $this->field('contact', $key, $type == 'supplier' ? __('purchase.supplier') : __('contact.customer'), ['contact_type' => $type]);
    }

    private function goods(bool $unit = false): array
    {
        return [
            $this->select('category_id', __('product.category'), Category::where('business_id', $this->b())->where('category_type', 'product')->where('parent_id', 0)->pluck('name', 'id')),
            $this->select('brand_id', __('product.brand'), $this->names(Brands::class)),
            $unit ? $this->select('unit_id', __('product.unit'), $this->names(\App\Unit::class, 'short_name')) : null,
        ];
    }

    private function groups(): array
    {
        return $this->select('customer_group_id', __('lang_v1.customer_group'), $this->names(CustomerGroup::class));
    }

    /** What the rows show, chosen by chips. */
    private function view(array $options): array
    {
        return $this->select('view', __('messages.view'), $options, ['required' => true, 'default' => array_key_first($options)]);
    }

    private function reports(): array
    {
        return $this->money() + $this->goodsReports() + $this->people() + $this->statements();
    }

    // ---------------------------------------------------------------- money in and out

    private function money(): array
    {
        $r = ReportController::class;

        return [
            'purchase-sell' => [
                'title' => __('report.purchase_sell_report'), 'group' => 'money', 'icon' => 'transfer', 'path' => '/reports/purchase-sell', 'can' => ['purchase_n_sell_report.view'],
                'filters' => fn () => [$this->loc()],
                'sections' => function ($f) use ($r) {
                    $d = $this->ask([$r, 'getPurchaseSell'], $f);

                    return [
                        $this->facts(__('purchase.purchases'), [
                            [__('report.total_purchase'), $d['purchase']['total_purchase_exc_tax'], 'money'], [__('report.purchase_inc_tax'), $d['purchase']['total_purchase_inc_tax'], 'money'],
                            [__('lang_v1.total_purchase_return_inc_tax'), $d['total_purchase_return'], 'money'], [__('report.purchase_due'), $d['purchase']['purchase_due'], 'money'],
                        ]),
                        $this->facts(__('sale.sells'), [
                            [__('report.total_sell'), $d['sell']['total_sell_exc_tax'], 'money'], [__('report.sell_inc_tax'), $d['sell']['total_sell_inc_tax'], 'money'],
                            [__('lang_v1.total_sell_return_inc_tax'), $d['total_sell_return'], 'money'], [__('report.sell_due'), $d['sell']['invoice_due'], 'money'],
                        ]),
                        $this->facts(__('report.sell_minus_purchase'), [[__('report.sell_minus_purchase'), $d['difference']['total'], 'money'], [__('report.difference_due'), $d['difference']['due'], 'money']]),
                    ];
                },
            ],
            'profit' => [
                'title' => __('lang_v1.gross_profit'), 'group' => 'money', 'icon' => 'report', 'can' => ['profit_loss_report.view'],
                'filters' => fn () => [$this->view(['product' => __('sale.product'), 'category' => __('product.category'), 'brand' => __('product.brand'), 'location' => __('sale.location'),
                    'invoice' => __('sale.invoice_no'), 'date' => __('messages.date'), 'customer' => __('contact.customer')]), $this->loc()],
                'table' => function ($f) use ($r) {
                    [$key, $name] = ['product' => ['product', 'product'], 'category' => ['category', 'C.name'], 'brand' => ['brand', 'B.name'], 'location' => ['location', 'L.name'],
                        'invoice' => ['invoice_no', 'sale.invoice_no'], 'date' => ['transaction_date', 'sale.transaction_date'], 'customer' => ['customer', 'CU.name']][$f['view']];

                    return ['call' => [$r, 'getProfit'], 'args' => [$f['view']], 'cols' => [$key => $name, 'gross_profit' => null], 'order' => [$key, $key == 'transaction_date' ? 'desc' : 'asc'],
                        'row' => fn (Row $x) => ['title' => $x->text($key) ?? __('lang_v1.none'), 'amount' => $x->number('gross_profit')], 'totals' => ['gross_profit' => __('lang_v1.gross_profit')]];
                },
            ],
            'tax' => [
                'title' => __('report.tax_report'), 'group' => 'money', 'icon' => 'tax', 'path' => '/reports/tax-report', 'can' => ['tax_report.view'],
                'filters' => fn () => [
                    $this->view(['sell' => __('report.output_tax'), 'purchase' => __('report.input_tax'), 'expense' => __('lang_v1.expense_tax')]), $this->loc(), $this->contact('contact_id', 'both'),
                ],
                'summary' => function ($f) {
                    $args = [$this->b(), $f['start_date'], $f['end_date'], $f['location_id'] ?? null, $f['contact_id'] ?? null];
                    $in = $this->util()->getInputTax(...$args);
                    $out = $this->util()->getOutputTax(...$args);
                    $exp = $this->util()->getExpenseTax(...$args);
                    $by = ['sell' => $out, 'purchase' => $in, 'expense' => $exp][$f['view']];

                    return [
                        [__('report.output_tax'), $out['total_tax'], 'money'], [__('report.input_tax'), $in['total_tax'], 'money'], [__('lang_v1.expense_tax'), $exp['total_tax'], 'money'],
                        [__('lang_v1.tax_overall'), $out['total_tax'] - $in['total_tax'] - $exp['total_tax'], 'money'],
                        ...collect($by['tax_details'])->filter(fn ($t) => ! empty($t['tax_name']))->map(fn ($t) => [$t['tax_name'], $t['tax_amount'], 'money'])->values()->all(),
                    ];
                },
                'table' => fn ($f) => [
                    'call' => [$r, 'getTaxDetails'], 'form' => ['type' => $f['view']], 'order' => ['transaction_date', 'desc'],
                    'cols' => ['transaction_date' => 'transaction_date', $f['view'] == 'sell' ? 'invoice_no' : 'ref_no' => $f['view'] == 'sell' ? 'invoice_no' : 'ref_no'] + ($f['view'] == 'expense' ? [] : ['contact_name' => 'c.name', 'tax_number' => 'c.tax_number']),
                    'row' => fn (Row $x) => [
                        'title' => $x->text($f['view'] == 'sell' ? 'invoice_no' : 'ref_no'), 'subtitle' => [$x->text('contact_name'), $x->text('transaction_date')], 'amount' => $x->number('total_before_tax'),
                        'route' => ['sell' => '/sales/', 'purchase' => '/purchases/', 'expense' => '/records/expenses/'][$f['view']].$x->raw('id'),
                        'cells' => [[__('contact.tax_no'), $x->text('tax_number')], [__('sale.total_amount'), $x->number('total_before_tax'), 'money'], [__('receipt.discount'), $x->text('discount_amount')], [__('sale.order_tax'), $x->number('tax_amount'), 'money']],
                    ],
                ],
            ],
            'purchase-payments' => $this->paymentReport('purchase'),
            'sell-payments' => $this->paymentReport('sell'),
            'register' => [
                'title' => __('report.register_report'), 'group' => 'money', 'icon' => 'payroll', 'path' => '/reports/register-report', 'can' => ['register_report.view'],
                'filters' => fn () => [
                    $this->select('user_id', __('report.user'), $this->users()), $this->select('status', __('sale.status'), ['open' => __('cash_register.open'), 'close' => __('cash_register.close')]),
                ],
                'table' => fn () => [
                    'call' => [$r, 'getRegisterReport'], 'cols' => ['created_at' => 'created_at', 'closed_at' => 'closed_at', 'location_name' => 'bl.name', 'user_name' => null], 'order' => ['created_at', 'desc'],
                    'row' => function (Row $x) {
                        $methods = $this->util()->payment_types(null, true, $this->b());

                        return [
                            'title' => $x->text('user_name'), 'subtitle' => [$x->text('location_name'), $x->text('created_at').($x->text('closed_at') ? $this->arrow().$x->text('closed_at') : '')], 'amount' => $x->number('total'),
                            'status' => $x->raw('status') == 'open' ? $this->status('open', __('cash_register.open'), 'success') : $this->status('close', __('cash_register.close')),
                            'cells' => [...collect($methods)->filter(fn ($l, $m) => $x->number('total_'.$m.'_payment') || $x->number('total_'.$m))->map(fn ($l, $m) => [$l, $x->number('total_'.$m.'_payment') ?: $x->number('total_'.$m), 'money'])->values()->all(),
                                [__('sale.total'), $x->number('total'), 'money'], [__('cash_register.closing_note'), $x->text('closing_note')]],
                        ];
                    },
                    'totals' => ['total' => __('sale.total')],
                ],
            ],
        ];
    }

    private function paymentReport(string $type): array
    {
        $sell = $type == 'sell';
        $who = $sell ? 'customer' : 'supplier';
        $ref = $sell ? 'invoice_no' : 'ref_no';

        return [
            'title' => __($sell ? 'lang_v1.sell_payment_report' : 'lang_v1.purchase_payment_report'), 'group' => 'money', 'icon' => 'payment', 'path' => $sell ? '/reports/sell-payment-report' : '/reports/purchase-payment-report',
            'can' => ['purchase_n_sell_report.view'],
            'filters' => fn () => [
                $this->contact('supplier_id', $who), $this->loc(), // the page calls the customer supplier_id too
                ...($sell ? [$this->select('payment_types', __('lang_v1.payment_method'), $this->util()->payment_types(null, true, $this->b())), $this->groups()] : []),
            ],
            'table' => fn () => [
                'call' => [ReportController::class, $sell ? 'sellPaymentReport' : 'purchasePaymentReport'], 'order' => ['paid_on', 'desc'],
                'cols' => ['payment_ref_no' => 'payment_ref_no', 'paid_on' => 'paid_on', 'amount' => 'transaction_payments.amount', $ref => 't.'.$ref],
                'row' => fn (Row $x) => [
                    'title' => $x->text($who) ?? $x->text('payment_ref_no'), 'subtitle' => [implode(' · ', array_filter([$x->text($ref), $x->text('method')])), $x->text('paid_on')], 'amount' => $x->number('amount'),
                    'route' => $x->raw('transaction_id') ? ($sell ? '/sales/' : '/purchases/').$x->raw('transaction_id') : null,
                    'cells' => [[__('purchase.ref_no'), $x->text('payment_ref_no')], [__($sell ? 'sale.invoice_no' : 'purchase.purchase'), $x->text($ref)], [__('lang_v1.payment_method'), $x->text('method')],
                        [__('lang_v1.paid_on'), $x->text('paid_on')], [__('sale.amount'), $x->number('amount'), 'money']],
                ],
                'totals' => ['amount' => __('sale.total')],
            ],
        ];
    }

    // ---------------------------------------------------------------- products

    private function goodsReports(): array
    {
        $r = ReportController::class;
        $sales = fn () => [$this->loc(), $this->contact('customer_id', 'customer'), $this->groups(), ...$this->goods()];

        return [
            'product-purchase' => [
                'title' => __('lang_v1.product_purchase_report'), 'group' => 'goods', 'icon' => 'order', 'path' => '/reports/product-purchase-report', 'can' => ['purchase_n_sell_report.view'],
                'filters' => fn () => [$this->loc(), $this->contact('supplier_id', 'supplier'), $this->goods()[1]],
                'table' => fn () => [
                    'call' => [$r, 'getproductPurchaseReport'], 'order' => ['transaction_date', 'desc'],
                    'cols' => ['product_name' => 'p.name', 'sub_sku' => 'v.sub_sku', 'supplier' => 'c.name', 'ref_no' => 't.ref_no', 'transaction_date' => 't.transaction_date'],
                    'row' => fn (Row $x) => [
                        'title' => $x->text('product_name'), 'subtitle' => [$x->text('supplier'), $x->quantity('purchase_qty').' × '.$x->text('unit_purchase_price'), $x->text('transaction_date')], 'amount' => $x->number('subtotal'),
                        'route' => '/purchases/'.$x->raw('transaction_id'),
                        'cells' => [[__('product.sku'), $x->text('sub_sku')], [__('purchase.ref_no'), $x->text('ref_no')], [__('sale.qty'), $x->quantity('purchase_qty')], [__('lang_v1.total_unit_adjusted'), $x->quantity('quantity_adjusted')],
                            [__('lang_v1.unit_perchase_price'), $x->number('unit_purchase_price'), 'money'], [__('sale.subtotal'), $x->number('subtotal'), 'money']],
                    ],
                    'totals' => ['subtotal' => __('sale.total')],
                ],
            ],
            'product-sell' => [
                'title' => __('lang_v1.product_sell_report'), 'group' => 'goods', 'icon' => 'price', 'path' => '/reports/product-sell-report', 'can' => ['purchase_n_sell_report.view'],
                'filters' => fn () => [$this->view(['detailed' => __('lang_v1.detailed'), 'grouped' => __('lang_v1.grouped'), 'category' => __('lang_v1.by_category'), 'brand' => __('lang_v1.by_brand'), 'purchase' => __('lang_v1.detailed_with_purchase')]), ...$sales()],
                'table' => fn ($f) => match ($f['view']) {
                    'grouped' => [
                        'call' => [$r, 'getproductSellGroupedReport'], 'cols' => ['product_name' => 'p.name', 'sub_sku' => 'v.sub_sku', 'transaction_date' => 't.transaction_date'], 'order' => ['transaction_date', 'desc'],
                        'row' => fn (Row $x) => ['title' => $x->text('product_name'), 'subtitle' => [$x->quantity('total_qty_sold').' · '.__('report.current_stock').' '.$x->quantity('current_stock'), $x->text('transaction_date')], 'amount' => $x->number('subtotal')],
                        'totals' => ['subtotal' => __('sale.total')],
                    ],
                    'category', 'brand' => [
                        'call' => [$r, 'productSellReportBy'], 'form' => ['group_by' => $f['view']], 'cols' => [$f['view'].'_name' => $f['view'] == 'category' ? 'cat.name' : 'b.name'], 'order' => [$f['view'].'_name', 'asc'],
                        'row' => fn (Row $x) => ['title' => $x->text($f['view'].'_name') ?? __('lang_v1.none'), 'subtitle' => [__('report.total_unit_sold').' '.$x->quantity('total_qty_sold').' · '.__('report.current_stock').' '.$x->quantity('current_stock')], 'amount' => $x->number('subtotal')],
                        'totals' => ['subtotal' => __('sale.total')],
                    ],
                    'purchase' => [
                        'call' => [$r, 'getproductSellReportWithPurchase'], 'order' => ['transaction_date', 'desc'],
                        'cols' => ['product_name' => 'p.name', 'sub_sku' => 'v.sub_sku', 'customer' => 'c.name', 'invoice_no' => 't.invoice_no', 'transaction_date' => 't.transaction_date', 'ref_no' => 'purchase.ref_no', 'lot_number' => 'pl.lot_number', 'supplier_name' => 'supplier.name'],
                        'row' => fn (Row $x) => [
                            'title' => $x->text('product_name'), 'subtitle' => [implode(' · ', array_filter([$x->text('customer'), $x->text('invoice_no')])), $x->text('transaction_date')], 'tag' => $x->quantity('purchase_quantity'), 'route' => '/sales/'.$x->raw('transaction_id'),
                            'cells' => [[__('product.sku'), $x->text('sub_sku')], [__('sale.invoice_no'), $x->text('invoice_no')], [__('purchase.supplier'), $x->text('supplier_name')], [__('lang_v1.purchase_ref_no'), $x->text('ref_no')], [__('lang_v1.lot_number'), $x->text('lot_number')], [__('sale.qty'), $x->quantity('purchase_quantity')]],
                        ],
                    ],
                    default => [
                        'call' => [$r, 'getproductSellReport'], 'order' => ['transaction_date', 'desc'],
                        'cols' => ['product_name' => 'p.name', 'sub_sku' => 'v.sub_sku', 'customer' => 'c.name', 'contact_id' => 'c.contact_id', 'invoice_no' => 't.invoice_no', 'transaction_date' => 't.transaction_date'],
                        'row' => fn (Row $x) => [
                            'title' => $x->text('product_name'), 'subtitle' => [implode(' · ', array_filter([$x->text('customer'), $x->text('invoice_no')])), $x->quantity('sell_qty').' × '.$x->text('unit_sale_price'), $x->text('transaction_date')],
                            'amount' => $x->number('subtotal'), 'route' => '/sales/'.$x->raw('transaction_id'),
                            'cells' => [[__('product.sku'), $x->text('sub_sku')], [__('sale.qty'), $x->quantity('sell_qty')], [__('sale.unit_price'), $x->number('unit_price'), 'money'], [__('sale.discount'), $x->text('discount_amount')],
                                [__('sale.tax'), $x->text('tax')], [__('sale.price_inc_tax'), $x->number('unit_sale_price'), 'money'], [__('sale.total'), $x->number('subtotal'), 'money'], [__('lang_v1.payment_method'), $x->text('payment_methods')]],
                        ],
                        'totals' => ['subtotal' => __('sale.total')],
                    ],
                },
            ],
            'items' => [
                'title' => __('lang_v1.items_report'), 'group' => 'goods', 'icon' => 'history', 'path' => '/reports/items-report', 'can' => ['purchase_n_sell_report.view'],
                'filters' => fn () => [$this->loc(), $this->contact('supplier_id', 'supplier'), $this->contact('customer_id', 'customer')],
                'table' => fn ($f) => [
                    'call' => [$r, 'itemsReport'], 'form' => ['sale_start' => $f['start_date'], 'sale_end' => $f['end_date']], 'order' => ['purchase_date', 'desc'],
                    'cols' => ['product_name' => 'p.name', 'sku' => 'v.sub_sku', 'purchase_date' => 'purchase.transaction_date', 'purchase_ref_no' => 'purchase.ref_no', 'lot_number' => 'PL.lot_number', 'supplier' => 'suppliers.name', 'location' => 'bl.name'],
                    'row' => fn (Row $x) => [
                        'title' => $x->text('product_name'), 'subtitle' => [implode(' · ', array_filter([$x->text('customer'), $x->text('sale_invoice_no')])), $x->quantity('quantity').' × '.$x->text('selling_price'), $x->text('sell_date')], 'amount' => $x->number('subtotal'),
                        'cells' => [[__('product.sku'), $x->text('sku')], [__('lang_v1.description'), $x->text('sell_line_note')], [__('purchase.purchase_date'), $x->text('purchase_date')], [__('lang_v1.purchase'), $x->text('purchase_ref_no')], [__('lang_v1.lot_number'), $x->text('lot_number')],
                            [__('purchase.supplier'), $x->text('supplier')], [__('lang_v1.purchase_price'), $x->number('purchase_price'), 'money'], [__('lang_v1.sell_date'), $x->text('sell_date')], [__('business.location'), $x->text('location')],
                            [__('sale.qty'), $x->quantity('quantity')], [__('lang_v1.selling_price'), $x->number('selling_price'), 'money'], [__('sale.subtotal'), $x->number('subtotal'), 'money']],
                    ],
                    'totals' => ['subtotal' => __('sale.total')],
                ],
            ],
            'stock-adjustment' => [
                'title' => __('report.stock_adjustment_report'), 'group' => 'goods', 'icon' => 'adjustment', 'path' => '/reports/stock-adjustment-report', 'can' => ['stock_report.view'], 'needs' => ['stock_adjustment'],
                'filters' => fn () => [$this->loc()],
                'summary' => function ($f) use ($r) {
                    $d = $this->ask([$r, 'getStockAdjustmentReport'], $f);

                    return [[__('report.total_normal'), $d['total_normal'], 'money'], [__('report.total_abnormal'), $d['total_abnormal'], 'money'], [__('report.total_stock_adjustment'), $d['total_amount'], 'money'], [__('report.total_recovered'), $d['total_recovered'], 'money']];
                },
                'table' => fn ($f) => [
                    'query' => $this->dated(Transaction::where('type', 'stock_adjustment')->with('location:id,name'), $f)->when($f['q'] ?? null, fn ($q, $s) => $q->where('ref_no', 'like', "%$s%")),
                    'row' => fn ($t) => ['title' => $t->ref_no, 'subtitle' => [$t->location->name ?? null, $t->additional_notes, $this->api->day($t->transaction_date)], 'amount' => (float) $t->final_total, 'route' => '/records/stock-adjustments/'.$t->id,
                        'status' => $t->adjustment_type ? $this->status($t->adjustment_type, __('stock_adjustment.'.$t->adjustment_type), $t->adjustment_type == 'abnormal' ? 'warning' : 'muted') : null],
                ],
            ],
            'stock-expiry' => [
                'title' => __('report.stock_expiry_report'), 'group' => 'goods', 'icon' => 'calendar', 'path' => '/reports/stock-expiry', 'can' => ['stock_report.view'], 'on' => fn () => (bool) session('business.enable_product_expiry'), 'dates' => false,
                'filters' => fn () => [
                    $this->select('exp_date_filter', __('report.view_stocks'), [now()->subDay()->format('Y-m-d') => __('report.expired'), now()->addWeek()->format('Y-m-d') => __('report.expiring_in_1_week'), now()->addDays(15)->format('Y-m-d') => __('report.expiring_in_15_days'),
                        now()->addMonth()->format('Y-m-d') => __('report.expiring_in_1_month'), now()->addMonths(3)->format('Y-m-d') => __('report.expiring_in_3_months'), now()->addMonths(6)->format('Y-m-d') => __('report.expiring_in_6_months')]),
                    $this->loc(), ...$this->goods(true),
                ],
                'table' => fn () => [
                    'call' => [$r, 'getStockExpiryReport'], 'order' => ['exp_date', 'asc'],
                    'cols' => ['product' => 'p.name', 'sku' => 'p.sku', 'ref_no' => 't.ref_no', 'location' => 'l.name', 'lot_number' => 'lot_number', 'exp_date' => 'exp_date', 'mfg_date' => 'mfg_date'],
                    'row' => function (Row $x) {
                        $left = $x->raw('exp_date') ? (int) now()->startOfDay()->diffInDays(\Carbon::parse($x->raw('exp_date')), false) : null;

                        return ['title' => $x->text('product'), 'subtitle' => [implode(' · ', array_filter([$x->text('location'), $x->text('lot_number')])), $this->api->day($x->raw('exp_date'))], 'tag' => $x->quantity('stock_left'), 'route' => '/purchases/'.$x->raw('transaction_id'),
                            'status' => $left === null ? null : ($left < 0 ? $this->status('expired', __('report.expired'), 'danger') : $this->status('left', $left.' '.__('lang_v1.days'), $left <= 30 ? 'warning' : 'success'))];
                    },
                ],
            ],
            'lot' => [
                'title' => __('lang_v1.lot_report'), 'group' => 'goods', 'icon' => 'document', 'path' => '/reports/lot-report', 'can' => ['stock_report.view'], 'on' => fn () => (bool) session('business.enable_lot_number'), 'dates' => false,
                'filters' => fn () => [$this->loc(), ...$this->goods(true)],
                'table' => fn () => [
                    'call' => [$r, 'getLotReport'], 'order' => ['exp_date', 'desc'], 'cols' => ['sub_sku' => 'v.sub_sku', 'product' => 'products.name', 'lot_number' => 'pl.lot_number', 'exp_date' => 'pl.exp_date'],
                    'row' => fn (Row $x) => ['title' => $x->text('product'), 'subtitle' => [$x->text('lot_number'), $x->text('exp_date')], 'tag' => $x->quantity('stock'),
                        'cells' => [[__('product.sku'), $x->text('sub_sku')], [__('lang_v1.lot_number'), $x->text('lot_number')], [__('product.exp_date'), $x->text('exp_date')], [__('report.current_stock'), $x->quantity('stock')], [__('report.total_unit_sold'), $x->quantity('total_sold')], [__('lang_v1.total_unit_adjusted'), $x->quantity('total_adjusted')]]],
                ],
            ],
            'gst-sales' => $this->gst('sales'),
            'gst-purchase' => $this->gst('purchase'),
        ];
    }

    private function gst(string $type): array
    {
        $sales = $type == 'sales';
        [$ref, $who, $qty] = $sales ? ['invoice_no', 'customer', 'sell_qty'] : ['ref_no', 'supplier', 'purchase_qty'];

        return [
            'title' => __('lang_v1.gst_'.$type.'_report'), 'group' => 'money', 'icon' => 'tax', 'path' => '/reports/gst-'.$type.'-report', 'can' => ['tax_report.view'], 'on' => fn () => (bool) config('constants.enable_gst_report_india'),
            'filters' => fn () => [$this->contact($who.'_id', $who)],
            'table' => fn () => [
                'call' => [ReportController::class, 'gst'.ucfirst($type).'Report'], 'order' => ['transaction_date', 'desc'],
                'cols' => [$ref => 't.'.$ref, $who => 'c.name', 'tax_number' => 'c.tax_number', 'transaction_date' => 't.transaction_date'],
                'row' => fn (Row $x) => ['title' => $x->text($ref), 'subtitle' => [$x->text($who), $x->text('transaction_date')], 'amount' => $x->number('line_total'),
                    'cells' => [[__('contact.tax_no'), $x->text('tax_number')], [__('sale.tax'), $x->text('tax_percent')], [__('sale.qty'), $x->quantity($qty)], [__('sale.unit_price'), $x->number('unit_price'), 'money'], [__('lang_v1.taxable_value'), $x->number('taxable_value'), 'money'], [__('sale.total'), $x->number('line_total'), 'money']]],
                'totals' => ['taxable_value' => __('lang_v1.taxable_value'), 'line_total' => __('sale.total')],
            ],
        ];
    }

    private function dated($query, array $f)
    {
        return $this->here($query->where('business_id', $this->b()))->when($f['location_id'] ?? null, fn ($q, $id) => $q->where('location_id', $id))
            ->whereDate('transaction_date', '>=', $f['start_date'])->whereDate('transaction_date', '<=', $f['end_date'])->orderByDesc('transaction_date');
    }

    // ---------------------------------------------------------------- people

    private function people(): array
    {
        $r = ReportController::class;
        $sale = fn ($t) => ['title' => $t->invoice_no ?: $t->ref_no, 'subtitle' => [$this->contactName($t->contact), $t->location->name ?? null, $this->api->day($t->transaction_date)], 'amount' => (float) $t->final_total,
            'status' => $this->paid($t->payment_status), 'route' => ($t->type == 'sell' ? '/sales/' : '/records/expenses/').$t->id];
        $sells = fn ($f) => $this->dated(Transaction::where('type', 'sell')->where('status', 'final')->with(['contact:id,name,supplier_business_name', 'location:id,name']), $f)->when($f['q'] ?? null, fn ($q, $s) => $q->where('invoice_no', 'like', "%$s%"));

        return [
            'contacts' => [
                'title' => __('report.contacts'), 'group' => 'people', 'icon' => 'people', 'path' => '/reports/customer-supplier', 'can' => ['contacts_report.view'],
                'filters' => fn () => [$this->select('contact_type', __('contact.contact_type'), ['customer' => __('report.customer'), 'supplier' => __('report.supplier')]), $this->loc(), $this->groups()],
                'table' => fn () => [
                    'call' => [$r, 'getCustomerSuppliers'], 'cols' => ['name' => 'name'], 'order' => ['name', 'asc'],
                    'row' => fn (Row $x) => [
                        'title' => $x->text('name'), 'subtitle' => [$x->raw('contact_type') ? __('report.'.($x->raw('contact_type') == 'both' ? 'customer' : $x->raw('contact_type'))) : null], 'amount' => $x->number('due'), 'route' => preg_match('#/contacts/(\d+)#', (string) $x->raw('name'), $m) ? '/contact/'.$m[1] : null,
                        'cells' => [[__('report.total_purchase'), $x->number('total_purchase'), 'money'], [__('lang_v1.total_purchase_return'), $x->number('total_purchase_return'), 'money'], [__('report.total_sell'), $x->number('total_invoice'), 'money'],
                            [__('lang_v1.total_sell_return'), $x->number('total_sell_return'), 'money'], [__('lang_v1.opening_balance_due'), $x->number('opening_balance_due'), 'money'], [__('report.total_due'), $x->number('due'), 'money']],
                    ],
                    'totals' => ['total_purchase' => __('report.total_purchase'), 'total_invoice' => __('report.total_sell'), 'due' => __('report.total_due')],
                ],
            ],
            'customer-groups' => [
                'title' => __('lang_v1.customer_groups_report'), 'group' => 'people', 'icon' => 'people', 'path' => '/reports/customer-group', 'can' => ['contacts_report.view'],
                'filters' => fn () => [$this->loc(), $this->groups()],
                'table' => fn () => ['call' => [$r, 'getCustomerGroup'], 'cols' => ['name' => 'CG.name'], 'order' => ['name', 'asc'],
                    'row' => fn (Row $x) => ['title' => $x->text('name') ?? __('lang_v1.none'), 'amount' => $x->number('total_sell')], 'totals' => ['total_sell' => __('report.total_sell')]],
            ],
            'sales-representative' => [
                'title' => __('report.sales_representative'), 'group' => 'people', 'icon' => 'badge', 'path' => '/reports/sales-representative-report', 'can' => ['sales_representative.view'],
                'filters' => fn () => [$this->view(['sell' => __('lang_v1.sales_added'), 'commission' => __('lang_v1.sales_with_commission'), 'expense' => __('expense.expenses')]), $this->select('user', __('report.user'), $this->users()), $this->loc()],
                'summary' => function ($f) use ($r) {
                    $user = $f['user'] ?? null;
                    $s = $this->ask([$r, 'getSalesRepresentativeTotalSell'], ['created_by' => $user] + $f);
                    $e = $this->ask([$r, 'getSalesRepresentativeTotalExpense'], ['expense_for' => $user] + $f);
                    $c = $user ? $this->ask([$r, 'getSalesRepresentativeTotalCommission'], ['commission_agent' => $user] + $f) : null;

                    return [
                        [__('report.total_sell'), $s['total_sell_exc_tax'], 'money'], [__('lang_v1.sell_return'), $s['total_sell_return_exc_tax'], 'money'], [__('sale.total'), $s['total_sell'], 'money'], [__('report.total_expense'), $e['total_expense'], 'money'],
                        ...($c ? [[__('lang_v1.commission_percentage'), $c['commission_percentage'], 'percent'], [__('lang_v1.total_sale_commission'), $c['total_commission'], 'money']] : []),
                    ];
                },
                'table' => fn ($f) => ['row' => $sale, 'query' => match ($f['view']) {
                    'expense' => $this->dated(Transaction::where('type', 'expense')->with(['contact:id,name,supplier_business_name', 'location:id,name']), $f)->when($f['user'] ?? null, fn ($q, $u) => $q->where('expense_for', $u), fn ($q) => $q->whereNotNull('expense_for')),
                    'commission' => $sells($f)->when($f['user'] ?? null, fn ($q, $u) => $q->where('commission_agent', $u), fn ($q) => $q->whereNotNull('commission_agent')),
                    default => $sells($f)->when($f['user'] ?? null, fn ($q, $u) => $q->where('created_by', $u)),
                }],
            ],
            'tables' => [
                'title' => __('restaurant.table_report'), 'group' => 'people', 'icon' => 'table', 'path' => '/reports/table-report', 'can' => ['purchase_n_sell_report.view'], 'needs' => ['tables'],
                'filters' => fn () => [$this->loc()],
                'table' => fn () => ['call' => [$r, 'getTableReport'], 'cols' => ['table' => 'res_tables.name'], 'order' => ['table', 'asc'],
                    'row' => fn (Row $x) => ['title' => $x->text('table'), 'amount' => $x->number('total_sell')], 'totals' => ['total_sell' => __('report.total_sell')]],
            ],
            'service-staff' => [
                'title' => __('restaurant.service_staff_report'), 'group' => 'people', 'icon' => 'service', 'path' => '/reports/service-staff-report', 'can' => ['sales_representative.view'], 'needs' => ['service_staff'],
                'filters' => fn () => [$this->view(['orders' => __('restaurant.orders'), 'lines' => __('lang_v1.line_orders')]), $this->select('staff', __('restaurant.service_staff'), $this->util()->serviceStaffDropdown($this->b())), $this->loc()],
                'table' => fn ($f) => $f['view'] == 'orders'
                    ? ['query' => $sells($f)->with('service_staff')->whereNotNull('res_waiter_id')->when($f['staff'] ?? null, fn ($q, $u) => $q->where('res_waiter_id', $u)),
                        'row' => fn ($t) => ['subtitle' => [$t->service_staff->user_full_name ?? null, $this->contactName($t->contact), $this->api->day($t->transaction_date)]] + $sale($t)]
                    : ['call' => [$r, 'serviceStaffLineOrders'], 'form' => ['service_staff_id' => $f['staff'] ?? null], 'order' => ['transaction_date', 'desc'],
                        'cols' => ['transaction_date' => 't.transaction_date', 'invoice_no' => 't.invoice_no', 'service_staff' => 'ss.first_name', 'product_name' => 'p.name'],
                        'row' => fn (Row $x) => ['title' => $x->text('product_name'), 'subtitle' => [implode(' · ', array_filter([$x->text('service_staff'), $x->text('invoice_no')])), $x->quantity('quantity').' × '.$x->text('unit_price_inc_tax'), $x->text('transaction_date')], 'amount' => $x->number('total')],
                        'totals' => ['total' => __('sale.total')]],
            ],
            'activity' => [
                'title' => __('lang_v1.activity_log'), 'group' => 'people', 'icon' => 'history', 'path' => '/reports/activity-log', 'can' => ['audit_log.view'],
                'filters' => fn () => [$this->select('user_id', __('lang_v1.by'), $this->users()), $this->select('subject_type', __('lang_v1.subject_type'), [
                    'contact' => __('report.contact'), 'user' => __('report.user'), 'sell' => __('sale.sale'), 'purchase' => __('lang_v1.purchase'), 'sales_order' => __('lang_v1.sales_order'), 'purchase_order' => __('lang_v1.purchase_order'),
                    'sell_return' => __('lang_v1.sell_return'), 'purchase_return' => __('lang_v1.purchase_return'), 'sell_transfer' => __('lang_v1.stock_transfer'), 'expense' => __('lang_v1.expense')])],
                'table' => fn () => ['call' => [$r, 'activityLog'], 'cols' => ['created_at' => 'created_at', 'description' => 'description', 'created_by' => 'created_by'], 'order' => ['created_at', 'desc'],
                    'row' => fn (Row $x) => ['title' => trim($x->text('subject_type').' · '.$x->text('description'), ' ·'), 'subtitle' => [$this->subject($x->raw('subject')), $x->text('created_by'), $x->text('note'), $x->text('created_at')]]],
            ],
        ];
    }

    /** What an activity was about, by its name. */
    private function subject($record): ?string
    {
        foreach (['title', 'name', 'first_name', 'employee_code'] as $key) {
            if (is_array($record) && ! empty($record[$key]) && is_string($record[$key])) {
                return $record[$key];
            }
        }

        return null;
    }

    // ---------------------------------------------------------------- statements

    private function statements(): array
    {
        $a = AccountReportsController::class;
        $gl = GlReportController::class;
        $day = fn ($d) => $this->api->day($d);
        $total = fn ($rows) => collect($rows)->sum(fn ($r) => $r[1]);
        $ledger = fn ($rows) => collect($rows)->map(fn ($r) => [$r->name, (float) $r->net_amount, 'money'])->all();
        $books = ['group' => 'books', 'icon' => 'account', 'can' => ['account.access'], 'needs' => ['account']];
        $general = ['group' => 'books', 'icon' => 'journal', 'can' => ['gl.view_reports']];

        return [
            'balance-sheet' => $books + [
                'title' => __('account.balance_sheet'), 'path' => '/account/balance-sheet', 'dates' => 'until', 'filters' => fn () => [$this->loc()],
                'sections' => function ($f) use ($a, $day, $total) {
                    $d = $this->ask([$a, 'balanceSheet'], ['end_date' => $day($f['end_date'])] + $f);
                    $assets = [[__('account.customer_due'), (float) $d['customer_due'], 'money'], [__('report.closing_stock'), (float) $d['closing_stock'], 'money'], ...collect($d['account_balances'])->map(fn ($v, $n) => [$n, (float) $v, 'money'])->values()->all()];

                    return [
                        $this->facts(__('account.assets'), [...$assets, [__('account.total_assets'), $total($assets), 'money']]),
                        $this->facts(__('account.liability'), [[__('account.supplier_due'), (float) $d['supplier_due'], 'money'], [__('account.total_liability'), (float) $d['supplier_due'], 'money']]),
                    ];
                },
            ],
            'trial-balance' => $books + [
                'title' => __('account.trial_balance'), 'path' => '/account/trial-balance', 'dates' => 'until', 'filters' => fn () => [$this->loc()],
                'sections' => function ($f) use ($a, $day, $total) {
                    $d = $this->ask([$a, 'trialBalance'], ['end_date' => $day($f['end_date'])] + $f);
                    $debit = [[__('account.customer_due'), (float) $d['customer_due'], 'money'], ...collect($d['account_balances'])->map(fn ($v, $n) => [$n, (float) $v, 'money'])->values()->all()];

                    return [
                        $this->facts(__('account.debit'), [...$debit, [__('sale.total'), $total($debit), 'money']]),
                        $this->facts(__('account.credit'), [[__('account.supplier_due'), (float) $d['supplier_due'], 'money'], [__('sale.total'), (float) $d['supplier_due'], 'money']]),
                    ];
                },
            ],
            'cash-flow' => $books + [
                'title' => __('lang_v1.cash_flow'), 'path' => '/account/cash-flow',
                'filters' => fn () => [$this->select('type', __('account.transaction_type'), ['credit' => __('account.credit'), 'debit' => __('account.debit')]), $this->select('account_id', __('account.account'), $this->names(Account::class)), $this->loc()],
                'table' => fn () => ['call' => [AccountController::class, 'cashFlow'], 'length' => 50, 'cols' => ['operation_date' => 'operation_date', 'account_name' => 'A.name'], 'order' => ['operation_date', 'desc'],
                    'row' => fn (Row $x) => ['title' => $x->text('account_name'), 'subtitle' => [$x->text('sub_type'), $x->text('operation_date')], 'amount' => $x->number('credit') - $x->number('debit'),
                        'status' => $x->raw('type') == 'credit' ? $this->status('credit', __('account.credit'), 'success') : $this->status('debit', __('account.debit'), 'danger'),
                        'cells' => [[__('lang_v1.description'), $x->text('sub_type')], [__('lang_v1.payment_method'), $x->text('method')], [__('lang_v1.payment_details'), $x->text('payment_details')], [__('lang_v1.added_by'), $x->text('added_by')],
                            [__('lang_v1.account_balance'), $x->number('balance'), 'money'], [__('lang_v1.total_balance'), $x->number('total_balance'), 'money']]]],
            ],
            'payment-accounts' => $books + [
                'title' => __('account.payment_account_report'), 'path' => '/account/payment-account-report',
                'filters' => fn () => [$this->select('account_id', __('account.account'), ['none' => __('lang_v1.none')] + $this->names(Account::class)->all())],
                'table' => fn () => ['call' => [$a, 'paymentAccountReport'], 'cols' => ['paid_on' => 'paid_on', 'payment_ref_no' => 'payment_ref_no', 'transaction_number' => null, 'account' => null], 'search' => ['payment_ref_no', 'transaction_number', 'account'], 'order' => ['paid_on', 'desc'],
                    'row' => fn (Row $x) => ['title' => $x->text('account') ?? __('lang_v1.none'), 'subtitle' => [implode(' · ', array_filter([$x->text('type'), $x->text('transaction_number')])), $x->text('contact_name'), $x->text('paid_on')], 'amount' => $x->number('amount'),
                        'route' => ['sell' => '/sales/', 'purchase' => '/purchases/'][str_contains((string) $x->raw('transaction_number'), '/sells/') ? 'sell' : (str_contains((string) $x->raw('transaction_number'), '/purchases/') ? 'purchase' : '')] ?? null ? (str_contains((string) $x->raw('transaction_number'), '/sells/') ? '/sales/' : '/purchases/').$x->raw('transaction_id') : null,
                        'cells' => [[__('purchase.ref_no'), $x->text('payment_ref_no')], [__('account.account'), $x->text('account')], [__('sale.amount'), $x->number('amount'), 'money']]],
                    'totals' => ['amount' => __('sale.total')]],
            ],
            'gl-trial-balance' => $general + [
                'title' => __('gl.trial_balance'), 'path' => '/accounting/reports/trial-balance', 'dates' => 'until', 'filters' => fn () => [$this->loc()],
                'summary' => function ($f) use ($gl) {
                    $d = $this->page([$gl, 'trialBalance'], $f);

                    return [[__('account.debit'), $d['total_debit'], 'money'], [__('account.credit'), $d['total_credit'], 'money']];
                },
                'sections' => fn ($f) => [$this->table(__('gl.trial_balance'), collect($this->page([$gl, 'trialBalance'], $f)['rows'])->map(fn ($l) => [
                    'title' => $l->code.' · '.$l->name, 'subtitle' => implode('   ', array_filter([(float) $l->total_debit ? __('account.debit').' '.$this->cash($l->total_debit) : null, (float) $l->total_credit ? __('account.credit').' '.$this->cash($l->total_credit) : null])), 'value' => (float) $l->total_debit - (float) $l->total_credit,
                ]))],
            ],
            'gl-balance-sheet' => $general + [
                'title' => __('gl.balance_sheet'), 'path' => '/accounting/reports/balance-sheet', 'dates' => 'until', 'filters' => fn () => [$this->loc()],
                'sections' => function ($f) use ($gl, $ledger) {
                    $d = $this->page([$gl, 'balanceSheet'], ['as_of_date' => $f['end_date']] + $f);

                    return [
                        $this->facts(__('gl.assets'), [...$ledger($d['assets']), [__('gl.total_assets'), (float) $d['total_assets'], 'money']]),
                        $this->facts(__('gl.liabilities'), [...$ledger($d['liabilities']), [__('gl.total_liabilities'), (float) $d['total_liabilities'], 'money']]),
                        $this->facts(__('gl.equity'), [...$ledger($d['equity']), [__('gl.retained_earnings_plug'), (float) $d['retained_earnings_plug'], 'money'], [__('gl.total_equity'), (float) $d['total_equity'] + (float) $d['retained_earnings_plug'], 'money']]),
                    ];
                },
            ],
            'gl-profit-loss' => $general + [
                'title' => __('gl.profit_and_loss'), 'path' => '/accounting/reports/profit-and-loss', 'filters' => fn () => [$this->loc()],
                'sections' => function ($f) use ($gl, $ledger) {
                    $d = $this->page([$gl, 'profitAndLoss'], $f);

                    return [
                        $this->facts(__('gl.income'), [...$ledger($d['income']), [__('gl.total_income'), (float) $d['total_income'], 'money']]),
                        $this->facts(__('gl.expenses'), [...$ledger($d['expense']), [__('gl.total_expenses'), (float) $d['total_expense'], 'money']]),
                        $this->facts(__('gl.net_profit'), [[__('gl.net_profit'), (float) $d['net_profit'], 'money']]),
                    ];
                },
            ],
            'general-ledger' => $general + [
                'title' => __('gl.general_ledger'), 'path' => '/accounting/reports/general-ledger',
                'filters' => fn () => [$this->select('chart_of_account_id', __('gl.account'), ChartOfAccount::forDropdown($this->b())), $this->loc()],
                'sections' => function ($f) use ($gl) {
                    if (empty($f['chart_of_account_id'])) {
                        return [];
                    }
                    $d = $this->page([$gl, 'generalLedger'], $f);

                    return [$this->table($d['account']->name ?? '', collect($d['lines'])->map(fn ($l) => [
                        'title' => $l->narration ?: $l->reference_number, 'subtitle' => implode(' · ', array_filter([$this->api->day($l->entry_date), $l->reference_number, (float) $l->debit ? __('account.debit').' '.$this->cash($l->debit) : __('account.credit').' '.$this->cash($l->credit)])),
                        'value' => (float) $l->running_balance,
                    ])->reverse()->values())];
                },
            ],
        ];
    }

    private function cash($number): string
    {
        return app(\App\Utils\Util::class)->num_f($number, true);
    }

    /** What a report page's own request answers. */
    public function ask(array $call, array $form, array $args = []): array
    {
        return $this->api->asPortal($form, fn ($request) => app($call[0])->{$call[1]}(...($args ?: [$request])), true);
    }

    /** What a page made on the server was given to show. */
    private function page(array $call, array $form): array
    {
        return $this->api->asPortal($form, fn () => app($call[0])->{$call[1]}(), false);
    }
}
