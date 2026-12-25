<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\ProjectController as PortalProjectController;
use App\Http\Controllers\ProjectTaskController;
use App\Project;
use App\ProjectTask;
use App\User;
use App\Utils\ProjectUtil;
use Illuminate\Http\Request;

/** Projects and their tasks for the app; a view_own user reaches only the projects they made or work on. */
class ProjectController extends ApiController
{
    private const VIEW = ['project.view_all', 'project.view_own'];

    protected $projectUtil;

    public function __construct(ProjectUtil $projectUtil)
    {
        $this->projectUtil = $projectUtil;
    }

    private function visible()
    {
        return $this->projectUtil->restrictToVisible(Project::where('projects.business_id', $this->businessId()));
    }

    public function index(Request $request)
    {
        $this->requireAny(self::VIEW);
        $query = $this->visible()->with('contact')
            ->withCount(['tasks', 'tasks as done_count' => fn ($q) => $q->where('status', 'done'),
                'tasks as late_count' => fn ($q) => $q->where('status', '!=', 'done')->where('due_date', '<', now()->toDateString())])
            ->orderByRaw("projects.status = 'active' desc")->orderByDesc('projects.id');
        if ($request->filled('status')) {
            $query->where('projects.status', $request->input('status'));
        }
        if ($q = trim((string) $request->input('q'))) {
            $query->where(fn ($w) => $w->where('projects.name', 'like', "%{$q}%")
                ->orWhereHas('contact', fn ($c) => $c->where('name', 'like', "%{$q}%")->orWhere('supplier_business_name', 'like', "%{$q}%")));
        }

        return $this->paginated($query->paginate($this->perPage()), fn ($p) => $this->projectData($p));
    }

    private function projectData(Project $p): array
    {
        return [
            'id' => $p->id,
            'name' => $p->name,
            'description' => $p->description,
            'contact_id' => $p->contact_id,
            'contact' => $p->contact ? ($p->contact->name ?: $p->contact->supplier_business_name) : null,
            'status' => $p->status,
            'status_label' => __('project.status_'.$p->status),
            'start_date' => $p->start_date?->toDateString(),
            'end_date' => $p->end_date?->toDateString(),
            'tasks_count' => (int) $p->tasks_count,
            'done_count' => (int) $p->done_count,
            'late_count' => (int) $p->late_count,
        ];
    }

    public function show($id)
    {
        $this->requireAny(self::VIEW);

        return response()->json(['data' => $this->projectDetail($id)]);
    }

    private function projectDetail($id): array
    {
        $p = $this->visible()->with(['contact', 'tasks.assigned_to_user', 'tasks.comments.created_by_user', 'tasks.time_logs.user'])->findOrFail($id);
        $tasks = $p->tasks->map(fn ($t) => $this->taskData($t))->values();
        $p->tasks_count = $tasks->count();
        $p->done_count = $tasks->where('status', 'done')->count();
        $p->late_count = $tasks->where('late', true)->count();

        return $this->projectData($p) + [
            'hours' => round($tasks->sum('hours'), 2),
            'statuses' => collect(ProjectUtil::TASK_STATUSES)->map(fn ($s) => ['key' => $s, 'label' => __('project.status_'.$s)]),
            'tasks' => $tasks,
            'users' => auth()->user()->can('project.update')
                ? User::forDropdown($this->businessId(), false)->map(fn ($name, $uid) => ['id' => (int) $uid, 'name' => trim($name)])->values() : [],
        ];
    }

    private function taskData(ProjectTask $t): array
    {
        return [
            'id' => $t->id,
            'title' => $t->title,
            'description' => $t->description,
            'status' => $t->status,
            'assigned_to' => $t->assigned_to,
            'assigned_to_name' => $t->assigned_to_user->user_full_name ?? null,
            'due_date' => $t->due_date?->toDateString(),
            'late' => $t->status != 'done' && $t->due_date !== null && $t->due_date->lt(now()->startOfDay()),
            'hours' => round((float) $t->time_logs->sum('hours'), 2),
            'comments' => $t->comments->map(fn ($c) => ['by' => $c->created_by_user->user_full_name ?? '', 'comment' => $c->comment, 'at' => (string) $c->created_at])->values(),
            'time_logs' => $t->time_logs->sortByDesc('log_date')->map(fn ($l) => [
                'by' => $l->user->user_full_name ?? '', 'hours' => (float) $l->hours, 'date' => \Carbon::parse($l->log_date)->toDateString(), 'notes' => $l->notes,
            ])->values(),
        ];
    }

    private function rules(): array
    {
        return [
            'name' => 'required|string|max:191',
            'description' => 'nullable|string|max:5000',
            'contact_id' => 'nullable|integer',
            'start_date' => 'nullable|date_format:Y-m-d',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:start_date',
        ];
    }

    public function store(Request $request)
    {
        $this->requireAny(['project.create']);
        $data = $request->validate($this->rules());
        $before = (int) Project::max('id');
        $result = $this->portal($request, '/projects', $data, fn ($sub) => app(PortalProjectController::class)->store($sub));
        $id = Project::where('business_id', $this->businessId())->where('created_by', auth()->id())->where('id', '>', $before)->max('id');
        if (! $result['success'] || empty($id)) {
            return $this->refused($result);
        }

        return response()->json(['message' => $result['msg'], 'data' => ['id' => $id]], 201);
    }

    public function update(Request $request, $id)
    {
        $this->requireAny(['project.update']);
        $this->visible()->findOrFail($id);
        $data = $request->validate($this->rules() + ['status' => 'required|in:active,on_hold,completed,cancelled']);
        $result = $this->portal($request, '/projects/'.$id, $data, fn ($sub) => app(PortalProjectController::class)->update($sub, $id));

        return $this->after($result, $id);
    }

    /** The project as it now stands, or the portal's refusal. */
    private function after(array $result, $project_id, int $status = 200)
    {
        return $result['success']
            ? response()->json(['message' => $result['msg'], 'data' => $this->projectDetail($project_id)], $status)
            : $this->refused($result);
    }

    public function storeTask(Request $request, $project_id)
    {
        $this->requireAny(['project.update']);
        $this->visible()->findOrFail($project_id);
        $data = $request->validate([
            'title' => 'required|string|max:191',
            'description' => 'nullable|string|max:5000',
            'assigned_to' => 'nullable|integer',
            'due_date' => 'nullable|date_format:Y-m-d',
        ]);

        return $this->after($this->portal($request, '/projects/'.$project_id.'/tasks', $data,
            fn ($sub) => app(ProjectTaskController::class)->store($sub, $project_id)), $project_id, 201);
    }

    public function moveTask(Request $request, $id)
    {
        $this->requireAny(['project.update']);
        $request->validate(['status' => 'required|in:'.implode(',', ProjectUtil::TASK_STATUSES)]);

        return $this->taskAction($request, $id, 'moveStatus', $request->only('status'));
    }

    public function commentTask(Request $request, $id)
    {
        $this->requireAny(self::VIEW);
        $request->validate(['comment' => 'required|string|max:5000']);

        return $this->taskAction($request, $id, 'addComment', $request->only('comment'));
    }

    public function logTime(Request $request, $id)
    {
        $this->requireAny(self::VIEW);
        $request->validate(['log_date' => 'required|date_format:Y-m-d', 'hours' => 'required|numeric', 'notes' => 'nullable|string|max:1000']);

        return $this->taskAction($request, $id, 'logTime', ['hours' => (float) $request->input('hours')] + $request->only(['log_date', 'notes']));
    }

    private function taskAction(Request $request, $id, string $method, array $form)
    {
        $task = $this->projectUtil->findVisibleTask($id, $this->businessId());

        return $this->after($this->portal($request, '/project-tasks/'.$id, $form,
            fn ($sub) => app(ProjectTaskController::class)->$method($sub, $id)), $task->project_id);
    }

    public function destroyTask(Request $request, $id)
    {
        $this->requireAny(['project.update']);
        $task = $this->projectUtil->findVisibleTask($id, $this->businessId());

        return $this->after($this->portal($request, '/project-tasks/'.$id, [], fn () => app(ProjectTaskController::class)->destroy($id), true), $task->project_id);
    }
}
