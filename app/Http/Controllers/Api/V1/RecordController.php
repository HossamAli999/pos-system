<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\Records\Module;
use App\Api\Records\Registry;
use Illuminate\Http\Request;

/**
 * The app's general screens: one list, detail page and form for every module
 * described in App\Api\Records. Everything is saved by the portal's own
 * controllers, so its checks, stock and journal entries are the same.
 */
class RecordController extends ApiController
{
    public function index(Request $request, string $module)
    {
        $m = $this->module($module);
        $query = $m->query();
        if ($m->get('listed')) {
            $m->get('listed')($query);
        }
        $filters = $this->filters($m);
        foreach ($filters as $f) {
            if ($request->filled($f['key'])) {
                $value = Module::read([['required' => false] + $f], $request->only($f['key']))[$f['key']];
                isset($f['apply']) ? $f['apply']($query, $value) : $query->where($f['column'], $value);
            }
        }
        if ($date = $m->get('date')) {
            $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date']);
            $query->when($request->filled('from'), fn ($q) => $q->whereDate($date, '>=', $request->input('from')))
                ->when($request->filled('to'), fn ($q) => $q->whereDate($date, '<=', $request->input('to')));
        }
        $words = trim((string) $request->input('q'));
        if ($words !== '' && $m->get('search')) {
            $query->where(function ($w) use ($m, $words) {
                foreach ($m->get('search') as $column) {
                    $w->orWhere($column, 'like', '%'.$words.'%');
                }
            });
        }
        $answer = $this->paginated($query->paginate($this->perPage()), fn ($row) => $m->row($row));
        $answer->setData($answer->getData(true) + ['module' => [
            'key' => $m->key, 'title' => $m->get('title'), 'icon' => $m->get('icon'), 'can_create' => $m->allows('create'),
            'has_detail' => $m->get('has_detail', true), 'has_dates' => ! empty($date), 'has_search' => ! empty($m->get('search')),
            'filters' => array_map(fn ($f) => $this->sent($f), $filters), 'related' => $this->related($m),
        ]]);

        return $answer;
    }

    public function show(string $module, $id)
    {
        $m = $this->module($module);
        $record = $m->find($id);

        return response()->json(['data' => $this->detail($m, $record)]);
    }

    public function create(Request $request, string $module)
    {
        $m = $this->module($module, 'create');
        // what the link that opened the form already chose ("add quotation")
        $fields = array_map(fn ($f) => $f['type'] === 'select' && collect($f['options'])->contains(fn ($o) => (string) $o['id'] === (string) $request->query($f['key']))
            ? ['value' => $request->query($f['key'])] + $f : $f, $m->fields());

        return response()->json(['data' => ['title' => $m->get('add_title') ?? $m->get('title'), 'fields' => array_map(fn ($f) => $this->sent($f), $fields)]]);
    }

    public function edit(string $module, $id)
    {
        [$m, $record] = $this->editable($module, $id, 'edit');

        return response()->json(['data' => ['title' => $m->row($record)['title'], 'fields' => array_map(fn ($f) => $this->sent($f), $m->fields($record))]]);
    }

    public function store(Request $request, string $module)
    {
        $m = $this->module($module, 'create');
        $values = Module::read($m->fields(), $request->all());

        return $this->saved($this->run($request, $m, 'store', $this->form($m, $values)), 201);
    }

    public function update(Request $request, string $module, $id)
    {
        [$m, $record] = $this->editable($module, $id, 'edit');
        $values = Module::read($m->fields($record), $request->all());

        return $this->saved($this->run($request, $m, 'update', $this->form($m, $values, $record), $record->id));
    }

    public function destroy(Request $request, string $module, $id)
    {
        [$m, $record] = $this->editable($module, $id, 'delete');

        return $this->saved($this->run($request, $m, 'destroy', [], $record->id));
    }

    public function action(Request $request, string $module, $id, string $action)
    {
        $m = $this->module($module);
        $record = $m->find($id);
        $found = collect($m->actions($record))->firstWhere('key', $action);
        if (empty($found['call'])) {
            abort(404);
        }
        $values = Module::read($found['fields'], $request->all());
        $form = isset($found['form']) ? $found['form']($values) : $values;

        return $this->saved($this->portal($request, $m->get('path', '/').'/'.$record->id, $form, $found['call'], true));
    }

    // ---- for the descriptions

    /** A date and time as the portal's forms send it. */
    public function when($date): string
    {
        return $this->formDate($date);
    }

    /** A date in the business's format. */
    public function day($date): ?string
    {
        return empty($date) ? null : \Carbon::parse($date)->format(session('business.date_format'));
    }

    /** What the user may do with a record that has a page of its own in the app. */
    public function manage(string $module, $record): ?array
    {
        $m = Registry::all($this)[$module];

        return $m->allows('view') ? array_intersect_key($this->detail($m, $record), ['can_edit' => 1, 'can_delete' => 1, 'actions' => 1]) : null;
    }

    // ---- helpers

    /** Asks a portal controller as its page would, and returns its data: an ajax answer, or what the view was given. */
    public function asPortal(array $form, callable $call, bool $ajax): array
    {
        app()->forgetInstance('datatables.request');
        try {
            $response = $this->portal(request(), '/reports', $form, $call, $ajax)['response'];
        } finally {
            app()->forgetInstance('datatables.request');
        }

        return $response instanceof \Illuminate\Http\JsonResponse ? $response->getData(true) : ($response instanceof \Illuminate\Contracts\View\View ? $response->getData() : ($response instanceof \Illuminate\Contracts\Support\Arrayable ? $response->toArray() : (array) $response));
    }

    private function module(string $key, string $ability = 'view'): Module
    {
        $module = Registry::all($this)[$key] ?? null;
        abort_if($module === null, 404);
        abort_unless($module->allows($ability), 403, 'Unauthorized action.');

        return $module;
    }

    /** Other lists that belong with this one and have no menu item of their own. */
    private function related(Module $m): array
    {
        $all = Registry::all($this);

        return collect((array) $m->get('related'))->filter(fn ($k) => isset($all[$k]) && $all[$k]->allows('view'))
            ->map(fn ($k) => ['title' => $all[$k]->get('title'), 'route' => '/records/'.$k])->values()->all();
    }

    private function editable(string $module, $id, string $ability): array
    {
        $m = $this->module($module);
        $record = $m->find($id);
        abort_unless($m->allowsOn($ability, $record), 403, 'Unauthorized action.');

        return [$m, $record];
    }

    private function filters(Module $m): array
    {
        return array_map(fn ($f) => Module::fill($f + ['value' => null]), array_values(array_filter($m->get('filters') ? $m->get('filters')() : [])));
    }

    private function detail(Module $m, $record): array
    {
        return $m->row($record) + [
            'module' => $m->get('title'),
            'sections' => $m->sections($record),
            'can_edit' => $m->allowsOn('edit', $record),
            'can_delete' => $m->allowsOn('delete', $record),
            'actions' => array_map(fn ($a) => ['fields' => array_map(fn ($f) => $this->sent($f), $a['fields'])] + $this->sent($a), $m->actions($record)),
        ];
    }

    /** A field, filter or action without the parts only the server uses. */
    public function sent(array $f): array
    {
        unset($f['column'], $f['apply'], $f['form'], $f['call'], $f['display']);

        return $f;
    }

    /** The values as the portal's form posts them: a switch that is off is not sent at all, like a checkbox. */
    private function form(Module $m, array $values, $record = null): array
    {
        $form = array_filter($values, fn ($v) => $v !== false);
        $form = array_map(fn ($v) => $v === true ? 1 : $v, $form);

        return $m->get('form') ? $m->get('form')($form, $record) : $form;
    }

    private function run(Request $request, Module $m, string $method, array $form, $id = null): array
    {
        $call = $m->get($method);
        abort_if(empty($call), 404);
        if (is_array($call)) {
            [$class, $name] = $call;
            $call = match ($method) {
                'store' => fn ($sub) => app($class)->{$name}($sub),
                'update' => fn ($sub) => app($class)->{$name}($sub, $id),
                default => fn ($sub) => app($class)->{$name}($id),
            };
        }

        return $this->portal($request, $m->get('path', '/').($id ? '/'.$id : ''), $form, fn ($sub) => $call($sub, $id), $m->get('ajax', true));
    }

    private function saved(array $result, int $status = 200)
    {
        return $result['success'] ? response()->json(['message' => $result['msg'] ?: __('lang_v1.success')], $status) : $this->refused($result);
    }
}
