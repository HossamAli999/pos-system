<?php

namespace App\Http\Controllers\Accounting;

use App\ChartOfAccount;
use App\Http\Controllers\Controller;
use App\JournalEntry;
use App\Utils\JournalUtil;
use App\Utils\Util;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;

class JournalEntryController extends Controller
{
    protected $journalUtil;

    protected $commonUtil;

    public function __construct(JournalUtil $journalUtil, Util $commonUtil)
    {
        $this->journalUtil = $journalUtil;
        $this->commonUtil = $commonUtil;
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if (! auth()->user()->can('journal_entry.view')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        if (request()->ajax()) {
            $entries = $this->entriesOfPermittedLocations($business_id)
                ->select(['id', 'entry_date', 'entry_type', 'reference_number', 'narration', 'is_posted']);

            return DataTables::of($entries)
                ->editColumn('entry_date', '{{@format_date($entry_date)}}')
                ->editColumn('entry_type', function ($row) {
                    return __('gl.type_'.$row->entry_type);
                })
                ->addColumn('action', function ($row) {
                    return '<a href="'.action([\App\Http\Controllers\Accounting\JournalEntryController::class, 'show'], [$row->id]).'" class="btn btn-xs btn-info"><i class="fa fa-eye"></i> '.__('messages.view').'</a>';
                })
                ->removeColumn('id')
                ->rawColumns(['action'])
                ->make(true);
        }

        return view('accounting.journal_entries.index');
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        if (! auth()->user()->can('journal_entry.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $accounts = ChartOfAccount::forDropdown($business_id);
        // a user limited to some locations picks one of them; the others may leave it empty for a business-wide entry
        $all_locations = auth()->user()->permitted_locations($business_id) === 'all';
        $business_locations = \App\BusinessLocation::forDropdown($business_id);

        return view('accounting.journal_entries.create')->with(compact('accounts', 'business_locations', 'all_locations'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        if (! auth()->user()->can('journal_entry.create')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = $request->session()->get('user.business_id');
            $user_id = $request->session()->get('user.id');

            $lines = [];
            foreach ($request->input('lines', []) as $line) {
                if (empty($line['chart_of_account_id'])) {
                    continue;
                }

                $debit = ! empty($line['debit']) ? $this->commonUtil->num_uf($line['debit']) : 0;
                $credit = ! empty($line['credit']) ? $this->commonUtil->num_uf($line['credit']) : 0;

                if (empty($debit) && empty($credit)) {
                    continue;
                }
                // a line is a debit or a credit, never negative and never both
                if ($debit < 0 || $credit < 0 || (! empty($debit) && ! empty($credit))) {
                    throw new \InvalidArgumentException(__('gl.error_line_one_side'));
                }

                $lines[] = [
                    'chart_of_account_id' => $line['chart_of_account_id'],
                    'debit' => $debit,
                    'credit' => $credit,
                    'memo' => $line['memo'] ?? null,
                ];
            }

            if (count($lines) < 2) {
                throw new \InvalidArgumentException(__('gl.error_two_lines'));
            }
            $entry_date = $request->input('entry_date');
            if (empty($entry_date) || strtotime($entry_date) === false) {
                throw new \InvalidArgumentException(__('gl.error_entry_date'));
            }

            $location_id = $request->input('location_id') ?: null;
            $permitted = auth()->user()->permitted_locations($business_id);
            if (($location_id === null && $permitted !== 'all')
                || ($location_id !== null && ! \App\User::can_access_this_location($location_id, $business_id))) {
                throw new \InvalidArgumentException(__('lang_v1.error_location_not_permitted'));
            }

            $this->journalUtil->postEntry(
                $business_id,
                $lines,
                $entry_date,
                'manual',
                null,
                $request->input('narration'),
                $user_id,
                $location_id
            );

            $output = ['success' => true, 'msg' => __('gl.entry_added_success')];

            return redirect()->action([\App\Http\Controllers\Accounting\JournalEntryController::class, 'index'])->with('status', $output);
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            // our own checks speak to the user; a database error does not
            $output = ['success' => false, 'msg' => $e instanceof \Illuminate\Database\QueryException || $e->getMessage() === '' ? __('messages.something_went_wrong') : $e->getMessage()];

            return redirect()->action([\App\Http\Controllers\Accounting\JournalEntryController::class, 'create'])->with('status', $output);
        }
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        if (! auth()->user()->can('journal_entry.view')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $entry = $this->entriesOfPermittedLocations($business_id)->with('lines.chart_of_account', 'created_by_user')->findOrFail($id);
        $reversed_by = JournalEntry::where('reversal_of_id', $entry->id)->value('id');

        return view('accounting.journal_entries.show')->with(compact('entry', 'reversed_by'));
    }

    /**
     * Posts a reversing entry for the given entry.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function reverse(Request $request, $id)
    {
        if (! auth()->user()->can('journal_entry.create')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = $request->session()->get('user.business_id');
            $entry = $this->entriesOfPermittedLocations($business_id)->findOrFail($id);

            $this->journalUtil->reverseEntry($entry->id, null, auth()->user()->id);

            $output = ['success' => true, 'msg' => __('gl.entry_reversed_success')];
        } catch (\InvalidArgumentException $e) {
            $output = ['success' => false, 'msg' => $e->getMessage()];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false, 'msg' => __('messages.something_went_wrong')];
        }

        return redirect()->action([\App\Http\Controllers\Accounting\JournalEntryController::class, 'show'], [$id])->with('status', $output);
    }

    /**
     * The business's journal entries a user limited to some locations may
     * see: those of their locations, and the business-wide ones (manual
     * entries and others with no location).
     */
    private function entriesOfPermittedLocations($business_id)
    {
        $query = JournalEntry::where('business_id', $business_id);
        $permitted = auth()->user()->permitted_locations($business_id);
        if ($permitted !== 'all') {
            $query->where(function ($q) use ($permitted) {
                $q->whereNull('location_id')->orWhereIn('location_id', $permitted);
            });
        }

        return $query;
    }
}
