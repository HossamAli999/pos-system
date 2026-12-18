<?php

namespace App\Http\Controllers\Accounting;

use App\Budget;
use App\ChartOfAccount;
use App\HrDepartment;
use App\Http\Controllers\Controller;
use App\Utils\BudgetUtil;
use App\Utils\Util;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;

class BudgetController extends Controller
{
    protected $budgetUtil;

    protected $commonUtil;

    public function __construct(BudgetUtil $budgetUtil, Util $commonUtil)
    {
        $this->budgetUtil = $budgetUtil;
        $this->commonUtil = $commonUtil;
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if (! auth()->user()->can('budget.view')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        if (request()->ajax()) {
            $budgets = Budget::where('business_id', $business_id)
                ->select(['id', 'name', 'fiscal_year', 'is_active'])
                ->withCount('lines');

            return DataTables::of($budgets)
                ->editColumn('is_active', function ($row) {
                    return $row->is_active ? '<span class="label bg-green">'.__('lang_v1.yes').'</span>' : '<span class="label bg-red">'.__('lang_v1.no').'</span>';
                })
                ->addColumn('action', function ($row) {
                    return '<a href="'.action([\App\Http\Controllers\Accounting\BudgetController::class, 'show'], [$row->id]).'" class="btn btn-xs btn-info"><i class="fa fa-eye"></i> '.__('messages.view').'</a>
                        <a href="'.action([\App\Http\Controllers\Accounting\BudgetController::class, 'edit'], [$row->id]).'" class="btn btn-xs btn-primary"><i class="glyphicon glyphicon-edit"></i> '.__('messages.edit').'</a>
                        <button data-href="'.action([\App\Http\Controllers\Accounting\BudgetController::class, 'destroy'], [$row->id]).'" class="btn btn-xs btn-danger delete_budget_button"><i class="glyphicon glyphicon-trash"></i> '.__('messages.delete').'</button>';
                })
                ->removeColumn('id')
                ->rawColumns(['action', 'is_active'])
                ->make(true);
        }

        return view('accounting.budgets.index');
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        if (! auth()->user()->can('budget.manage')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        return view('accounting.budgets.create')->with($this->formData($business_id));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        if (! auth()->user()->can('budget.manage')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = $request->session()->get('user.business_id');
            $user_id = $request->session()->get('user.id');

            $input = [
                'name' => $request->input('name'),
                'fiscal_year' => $request->input('fiscal_year'),
                'lines' => $this->formatLinesFromRequest($request->input('lines', [])),
            ];

            $budget = $this->budgetUtil->createBudget($input, $business_id, $user_id);

            $output = ['success' => true, 'msg' => __('budget.budget_added_success')];

            return redirect()->action([\App\Http\Controllers\Accounting\BudgetController::class, 'show'], [$budget->id])->with('status', $output);
        } catch (\InvalidArgumentException $e) {
            $output = ['success' => false, 'msg' => $e->getMessage()];

            return redirect()->action([\App\Http\Controllers\Accounting\BudgetController::class, 'create'])->with('status', $output)->withInput();
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];

            return redirect()->action([\App\Http\Controllers\Accounting\BudgetController::class, 'create'])->with('status', $output);
        }
    }

    /**
     * Display the specified resource — budget vs actual comparison.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        if (! auth()->user()->can('budget.view')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $budget = Budget::where('business_id', $business_id)->findOrFail($id);
        $comparison = $this->budgetUtil->getBudgetVsActual($id, $business_id);

        return view('accounting.budgets.show')->with(compact('budget', 'comparison'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        if (! auth()->user()->can('budget.manage')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $budget = Budget::where('business_id', $business_id)->with('lines')->findOrFail($id);

        return view('accounting.budgets.edit')->with(array_merge(['budget' => $budget], $this->formData($business_id)));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        if (! auth()->user()->can('budget.manage')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = $request->session()->get('user.business_id');

            $input = [
                'name' => $request->input('name'),
                'fiscal_year' => $request->input('fiscal_year'),
                'is_active' => $request->boolean('is_active'),
                'lines' => $this->formatLinesFromRequest($request->input('lines', [])),
            ];

            $this->budgetUtil->updateBudget($id, $input, $business_id);

            $output = ['success' => true, 'msg' => __('budget.budget_updated_success')];
        } catch (\InvalidArgumentException $e) {
            $output = ['success' => false, 'msg' => $e->getMessage()];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return redirect()->action([\App\Http\Controllers\Accounting\BudgetController::class, 'show'], [$id])->with('status', $output);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        if (! auth()->user()->can('budget.manage')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');
            Budget::where('business_id', $business_id)->findOrFail($id)->delete();

            $output = ['success' => true, 'msg' => __('budget.budget_deleted_success')];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return $output;
    }

    protected function formatLinesFromRequest(array $lines)
    {
        $formatted = [];
        foreach ($lines as $line) {
            if (empty($line['chart_of_account_id']) || empty($line['period_month'])) {
                continue;
            }

            $formatted[] = [
                'chart_of_account_id' => $line['chart_of_account_id'],
                'department_id' => ! empty($line['department_id']) ? $line['department_id'] : null,
                'period_month' => $line['period_month'],
                'budgeted_amount' => ! empty($line['budgeted_amount']) ? $this->commonUtil->num_uf($line['budgeted_amount']) : 0,
            ];
        }

        return $formatted;
    }

    protected function formData($business_id)
    {
        $accounts = ChartOfAccount::forDropdown($business_id);
        $departments = HrDepartment::forDropdown($business_id);

        return compact('accounts', 'departments');
    }
}
