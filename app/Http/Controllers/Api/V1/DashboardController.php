<?php

namespace App\Http\Controllers\Api\V1;

use App\Utils\ProductUtil;
use App\Utils\TransactionUtil;
use Illuminate\Http\Request;

/**
 * The portal's home page figures for the mobile app: the same totals
 * (HomeController::getTotals), sales of the last 30 days and the number of
 * products below their alert quantity.
 */
class DashboardController extends ApiController
{
    public function __construct(private TransactionUtil $transactionUtil, private ProductUtil $productUtil)
    {
    }

    public function index(Request $request)
    {
        $this->requireAny(['dashboard.data']);
        $business_id = $this->businessId();
        $location_id = $request->input('location_id');
        if (! empty($location_id) && ! \App\User::can_access_this_location($location_id, $business_id)) {
            abort(403, 'Unauthorized action.');
        }
        $start = $request->input('start_date', now()->startOfMonth()->format('Y-m-d'));
        $end = $request->input('end_date', now()->format('Y-m-d'));

        $purchase = $this->transactionUtil->getPurchaseTotals($business_id, $start, $end, $location_id);
        $sell = $this->transactionUtil->getSellTotals($business_id, $start, $end, $location_id);
        $ledger_discount = $this->transactionUtil->getTotalLedgerDiscount($business_id, $start, $end);
        $other = $this->transactionUtil->getTransactionTotals($business_id, ['purchase_return', 'sell_return', 'expense'], $start, $end, $location_id);

        $total_sell = (float) ($sell['total_sell_inc_tax'] ?? 0);
        $invoice_due = (float) $sell['invoice_due'] - (float) $ledger_discount['total_sell_discount'];
        $total_expense = (float) $other['total_expense'];

        // sales by day for the last 30 days (net of returns), permitted locations only
        $from = now()->subDays(29)->format('Y-m-d');
        $rows = $this->transactionUtil->getSellsCurrentFy($business_id, $from, now()->endOfDay()->format('Y-m-d H:i:s'));
        $by_date = [];
        foreach ($rows as $row) {
            if (! empty($location_id) && $row->location_id != $location_id) {
                continue;
            }
            $by_date[$row->date] = ($by_date[$row->date] ?? 0) + (float) $row->total_sells;
        }
        $chart = [];
        for ($i = 29; $i >= 0; $i--) {
            $date = now()->subDays($i)->format('Y-m-d');
            $chart[] = ['date' => $date, 'total' => round($by_date[$date] ?? 0, 4)];
        }

        $low_stock = auth()->user()->can('stock_report.view') || auth()->user()->can('product.view')
            ? (clone $this->productUtil->getStockAlertQuery($business_id, $location_id))->get()->count()
            : null;

        return response()->json(['data' => [
            'start_date' => $start,
            'end_date' => $end,
            'total_sell' => $total_sell,
            'total_sell_return' => (float) ($other['total_sell_return_inc_tax'] ?? 0),
            'invoice_due' => $invoice_due,
            'total_purchase' => (float) ($purchase['total_purchase_inc_tax'] ?? 0),
            'total_purchase_return' => (float) ($other['total_purchase_return_inc_tax'] ?? 0),
            'purchase_due' => (float) $purchase['purchase_due'] - (float) $ledger_discount['total_purchase_discount'],
            'total_expense' => $total_expense,
            // as on the portal: net = total sales - invoice due - expenses
            'net' => $total_sell - $invoice_due - $total_expense,
            'sales_last_30_days' => $chart,
            'low_stock_count' => $low_stock,
        ]]);
    }

    /** The coming days' prayer times, for the app's home screen and its adhan notifications. */
    public function prayerTimes()
    {
        return response()->json(['data' => app(\App\Utils\PrayerTimesUtil::class)->forBusiness(session('business'), 10)]);
    }
}
