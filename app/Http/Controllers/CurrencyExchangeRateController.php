<?php

namespace App\Http\Controllers;

use App\Business;
use App\Currency;
use App\CurrencyExchangeRate;
use App\Utils\CurrencyUtil;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;

class CurrencyExchangeRateController extends Controller
{
    protected $currencyUtil;

    public function __construct(CurrencyUtil $currencyUtil)
    {
        $this->currencyUtil = $currencyUtil;
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if (! auth()->user()->can('currency_rate.manage')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        if (request()->ajax()) {
            $rates = CurrencyExchangeRate::where('currency_exchange_rates.business_id', $business_id)
                ->join('currencies as c', 'currency_exchange_rates.currency_id', '=', 'c.id')
                ->select(['currency_exchange_rates.id', 'c.currency as currency_name', 'c.code as currency_code', 'currency_exchange_rates.rate', 'currency_exchange_rates.effective_date']);

            return DataTables::of($rates)
                ->editColumn('effective_date', function ($row) {
                    return $row->effective_date->format('Y-m-d');
                })
                ->addColumn('action', function ($row) {
                    return '<button data-href="'.action([\App\Http\Controllers\CurrencyExchangeRateController::class, 'destroy'], [$row->id]).'" class="btn btn-xs btn-danger delete_rate_button"><i class="glyphicon glyphicon-trash"></i> '.__('messages.delete').'</button>';
                })
                ->filterColumn('currency_name', function ($query, $keyword) {
                    $query->where('c.currency', 'like', "%{$keyword}%");
                })
                ->filterColumn('currency_code', function ($query, $keyword) {
                    $query->where('c.code', 'like', "%{$keyword}%");
                })
                ->removeColumn('id')
                ->rawColumns(['action'])
                ->make(true);
        }

        $business = Business::findOrFail($business_id);
        $currencies = Currency::where('id', '!=', $business->currency_id)
            ->orderBy('country')
            ->get()
            ->mapWithKeys(function ($c) {
                return [$c->id => $c->country.' - '.$c->currency.' ('.$c->code.')'];
            });
        $base_currency = Currency::find($business->currency_id);

        return view('currency_rates.index')->with(compact('currencies', 'base_currency'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        if (! auth()->user()->can('currency_rate.manage')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $request->validate([
                'currency_id' => 'required|exists:currencies,id',
                'rate' => 'required',
                'effective_date' => 'required|date',
            ]);

            $business_id = $request->session()->get('user.business_id');
            $rate = $this->currencyUtil->num_uf($request->input('rate'));
            if ($rate <= 0) {
                return ['success' => false, 'msg' => __('currency.rate_must_be_positive')];
            }

            $this->currencyUtil->setRate(
                $business_id,
                $request->input('currency_id'),
                $rate,
                $request->input('effective_date'),
                $request->session()->get('user.id')
            );

            $request->session()->put('business', Business::find($business_id));

            $output = ['success' => true, 'msg' => __('currency.rate_saved')];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return $output;
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        if (! auth()->user()->can('currency_rate.manage')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');
            CurrencyExchangeRate::where('business_id', $business_id)->findOrFail($id)->delete();

            $output = ['success' => true, 'msg' => __('currency.rate_deleted')];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return $output;
    }
}
