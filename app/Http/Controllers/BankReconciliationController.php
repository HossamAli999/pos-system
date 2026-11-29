<?php

namespace App\Http\Controllers;

use App\Account;
use App\BankStatementImport;
use App\BankStatementLine;
use App\Utils\BankReconciliationUtil;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;

class BankReconciliationController extends Controller
{
    protected $bankReconciliationUtil;

    public function __construct(BankReconciliationUtil $bankReconciliationUtil)
    {
        $this->bankReconciliationUtil = $bankReconciliationUtil;
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if (! auth()->user()->can('bank_reconciliation.view')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        if (request()->ajax()) {
            $imports = BankStatementImport::where('business_id', $business_id)
                ->with('account')
                ->select(['id', 'account_id', 'original_filename', 'total_lines', 'matched_lines', 'created_at']);

            return DataTables::of($imports)
                ->addColumn('account_name', function ($row) {
                    return $row->account->name ?? '';
                })
                ->editColumn('created_at', function ($row) {
                    return $row->created_at->format('Y-m-d H:i');
                })
                ->addColumn('action', function ($row) {
                    return '<a href="'.action([\App\Http\Controllers\BankReconciliationController::class, 'show'], [$row->id]).'" class="btn btn-xs btn-info"><i class="fa fa-eye"></i> '.__('messages.view').'</a>';
                })
                ->removeColumn('id')
                ->rawColumns(['action'])
                ->make(true);
        }

        return view('bank_reconciliation.index');
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        if (! auth()->user()->can('bank_reconciliation.manage')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $accounts = Account::forDropdown($business_id, false);

        return view('bank_reconciliation.create')->with(compact('accounts'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        if (! auth()->user()->can('bank_reconciliation.manage')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $request->validate([
                'account_id' => 'required',
                'statement_file' => 'required|file',
            ]);

            $business_id = $request->session()->get('user.business_id');
            $user_id = $request->session()->get('user.id');

            $import = $this->bankReconciliationUtil->importCsv(
                $request->file('statement_file'),
                $request->input('account_id'),
                $business_id,
                $user_id
            );

            $output = ['success' => true, 'msg' => __('bank_reconciliation.import_success', ['count' => $import->total_lines])];

            return redirect()->action([\App\Http\Controllers\BankReconciliationController::class, 'show'], [$import->id])->with('status', $output);
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];

            return redirect()->action([\App\Http\Controllers\BankReconciliationController::class, 'create'])->with('status', $output);
        }
    }

    /**
     * Display the specified resource — statement lines + match status.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        if (! auth()->user()->can('bank_reconciliation.view')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $import = BankStatementImport::where('business_id', $business_id)->with(['account', 'lines.matched_account_transaction'])->findOrFail($id);

        $candidate_transactions = $this->bankReconciliationUtil->getUnmatchedAccountTransactions($import->account_id);

        return view('bank_reconciliation.show')->with(compact('import', 'candidate_transactions'));
    }

    /**
     * Attempt to auto-match every unmatched line in this import.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function autoMatch($id)
    {
        if (! auth()->user()->can('bank_reconciliation.manage')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');
            $matched_count = $this->bankReconciliationUtil->autoMatch($id, $business_id);

            $output = ['success' => true, 'msg' => __('bank_reconciliation.auto_match_success', ['count' => $matched_count])];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return $output;
    }

    /**
     * Manually match one statement line to an account transaction.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $line_id
     * @return \Illuminate\Http\Response
     */
    public function manualMatch(Request $request, $line_id)
    {
        if (! auth()->user()->can('bank_reconciliation.manage')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $request->validate(['account_transaction_id' => 'required']);

            $business_id = $request->session()->get('user.business_id');
            $user_id = $request->session()->get('user.id');

            $this->bankReconciliationUtil->manualMatch($line_id, $request->input('account_transaction_id'), $business_id, $user_id);

            $output = ['success' => true, 'msg' => __('bank_reconciliation.match_success')];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return $output;
    }

    /**
     * Mark one statement line as ignored (not expected to have a matching transaction).
     *
     * @param  int  $line_id
     * @return \Illuminate\Http\Response
     */
    public function ignoreLine($line_id)
    {
        if (! auth()->user()->can('bank_reconciliation.manage')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');
            $this->bankReconciliationUtil->ignoreLine($line_id, $business_id);

            $output = ['success' => true, 'msg' => __('bank_reconciliation.line_ignored')];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return $output;
    }
}
