<?php

namespace App\Http\Controllers;

use App\Exports\ArrayExport;
use App\SavedReport;
use App\Utils\ReportBuilderUtil;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

class ReportBuilderController extends Controller
{
    protected $reportBuilderUtil;

    public function __construct(ReportBuilderUtil $reportBuilderUtil)
    {
        $this->reportBuilderUtil = $reportBuilderUtil;
    }

    public function index()
    {
        $this->authorizePermission('report_builder.view');
        $business_id = request()->session()->get('user.business_id');

        $reports = SavedReport::visibleTo($business_id, auth()->user()->id)
            ->with('creator:id,surname,first_name,last_name')
            ->orderBy('name')
            ->get();
        $entities = collect($this->reportBuilderUtil->entities())->map(function ($e) {
            return $e['label'];
        });

        return view('report_builder.index')->with(compact('reports', 'entities'));
    }

    public function create()
    {
        $this->authorizePermission('report_builder.manage');
        $report = null;

        return view('report_builder.builder')->with($this->builderData($report));
    }

    public function store(Request $request)
    {
        $this->authorizePermission('report_builder.manage');
        $business_id = $request->session()->get('user.business_id');
        $input = $this->validatedReport($request);

        $report = SavedReport::create(array_merge($input, [
            'business_id' => $business_id,
            'created_by' => auth()->user()->id,
        ]));

        return redirect()->action([\App\Http\Controllers\ReportBuilderController::class, 'show'], [$report->id])
            ->with('status', ['success' => true, 'msg' => __('report_builder.created')]);
    }

    public function show($id)
    {
        $this->authorizePermission('report_builder.view');
        $report = $this->findVisible($id);
        if (! $this->reportBuilderUtil->canUseEntity(auth()->user(), $report->entity)) {
            abort(403, 'Unauthorized action.');
        }
        $has_date = ! empty($this->reportBuilderUtil->entities()[$report->entity]['date_expr']);
        $can_edit = $this->canEdit($report);

        return view('report_builder.show')->with(compact('report', 'has_date', 'can_edit'));
    }

    public function edit($id)
    {
        $this->authorizePermission('report_builder.manage');
        $report = $this->findEditable($id);

        return view('report_builder.builder')->with($this->builderData($report));
    }

    public function update(Request $request, $id)
    {
        $this->authorizePermission('report_builder.manage');
        $report = $this->findEditable($id);
        $report->update($this->validatedReport($request));

        return redirect()->action([\App\Http\Controllers\ReportBuilderController::class, 'show'], [$report->id])
            ->with('status', ['success' => true, 'msg' => __('report_builder.updated')]);
    }

    public function destroy($id)
    {
        $this->authorizePermission('report_builder.manage');
        $this->findEditable($id)->delete();

        return ['success' => true, 'msg' => __('report_builder.deleted')];
    }

    /**
     * Runs either a saved report (report_id, needs view) or an unsaved draft
     * from the builder (definition, needs manage). Returns columns + rows as JSON.
     */
    public function run(Request $request)
    {
        try {
            $definition = $this->resolveDefinition($request);
            $result = $this->reportBuilderUtil->run(
                $definition,
                $request->session()->get('user.business_id'),
                auth()->user(),
                $request->input('start_date'),
                $request->input('end_date')
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $result['limit'] = $definition['limit'];
        $result['chart'] = $definition['chart'];
        $result['grouped'] = ! empty($definition['group_by']);

        return response()->json($result);
    }

    public function export(Request $request, $id)
    {
        $this->authorizePermission('report_builder.view');
        $report = $this->findVisible($id);
        if (! $this->reportBuilderUtil->canUseEntity(auth()->user(), $report->entity)) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $definition = $this->reportBuilderUtil->normalizeDefinition($report->definition);
            $result = $this->reportBuilderUtil->run(
                $definition,
                $request->session()->get('user.business_id'),
                auth()->user(),
                $request->input('start_date'),
                $request->input('end_date')
            );
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        $format = $request->input('format') == 'csv' ? 'csv' : 'xlsx';
        $filename = (Str::slug($report->name) ?: 'report').'-'.date('Y-m-d').'.'.$format;
        $writer = $format == 'csv' ? \Maatwebsite\Excel\Excel::CSV : \Maatwebsite\Excel\Excel::XLSX;

        return Excel::download(new ArrayExport($this->reportBuilderUtil->toExportArray($result)), $filename, $writer);
    }

    protected function resolveDefinition(Request $request)
    {
        if ($request->filled('report_id')) {
            $this->authorizePermission('report_builder.view');
            $report = $this->findVisible($request->input('report_id'));
            $raw = $report->definition;
        } else {
            $this->authorizePermission('report_builder.manage');
            $raw = $request->input('definition');
        }

        $definition = $this->reportBuilderUtil->normalizeDefinition($raw);
        if (! $this->reportBuilderUtil->canUseEntity(auth()->user(), $definition['entity'])) {
            abort(403, 'Unauthorized action.');
        }

        return $definition;
    }

    protected function validatedReport(Request $request)
    {
        $request->validate([
            'name' => 'required|max:191',
            'description' => 'nullable|max:1000',
            'definition' => 'required',
        ]);

        try {
            $definition = $this->reportBuilderUtil->normalizeDefinition($request->input('definition'));
        } catch (\InvalidArgumentException $e) {
            throw \Illuminate\Validation\ValidationException::withMessages(['definition' => $e->getMessage()]);
        }
        if (! $this->reportBuilderUtil->canUseEntity(auth()->user(), $definition['entity'])) {
            abort(403, 'Unauthorized action.');
        }

        return [
            'name' => $request->input('name'),
            'description' => $request->input('description'),
            'entity' => $definition['entity'],
            'definition' => $definition,
            'is_shared' => $request->boolean('is_shared'),
        ];
    }

    protected function builderData($report)
    {
        $entities = $this->reportBuilderUtil->entitiesForUser(auth()->user());
        $limits = ['max' => ReportBuilderUtil::MAX_ROWS, 'default' => ReportBuilderUtil::DEFAULT_ROWS];

        return compact('report', 'entities', 'limits');
    }

    protected function findVisible($id)
    {
        $business_id = request()->session()->get('user.business_id');

        return SavedReport::visibleTo($business_id, auth()->user()->id)->findOrFail($id);
    }

    /**
     * Managers may edit their own reports and shared ones; private reports stay with their owner.
     */
    protected function findEditable($id)
    {
        $report = $this->findVisible($id);
        if (! $this->canEdit($report)) {
            abort(403, 'Unauthorized action.');
        }

        return $report;
    }

    protected function canEdit(SavedReport $report)
    {
        return auth()->user()->can('report_builder.manage')
            && ($report->created_by == auth()->user()->id || $report->is_shared);
    }

    protected function authorizePermission($permission)
    {
        if (! auth()->user()->can($permission)) {
            abort(403, 'Unauthorized action.');
        }
    }
}
