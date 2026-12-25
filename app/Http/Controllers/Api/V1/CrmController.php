<?php

namespace App\Http\Controllers\Api\V1;

use App\CrmActivity;
use App\CrmLead;
use App\CrmPipeline;
use App\Http\Controllers\Crm\ActivityController;
use App\Http\Controllers\Crm\LeadController;
use App\Transaction;
use App\User;
use App\Utils\CrmUtil;
use Illuminate\Http\Request;

/**
 * Leads, their stages and follow-ups for the app. Whoever sees only their own
 * leads (crm_lead.view_own) can only open and change those.
 */
class CrmController extends ApiController
{
    private const VIEW = ['crm_lead.view_all', 'crm_lead.view_own'];

    protected $crmUtil;

    public function __construct(CrmUtil $crmUtil)
    {
        $this->crmUtil = $crmUtil;
    }

    private function visible()
    {
        return $this->crmUtil->restrictToVisible(CrmLead::where('crm_leads.business_id', $this->businessId()));
    }

    /** The pipelines with each stage's leads counted and valued, and the form's pick lists. */
    public function board()
    {
        $this->requireAny(self::VIEW);
        $business_id = $this->businessId();
        $totals = $this->visible()->whereNotNull('stage_id')->groupBy('stage_id')
            ->selectRaw('stage_id, COUNT(*) as leads, COALESCE(SUM(expected_value), 0) as value')->get()->keyBy('stage_id');
        $default = CrmPipeline::defaultFor($business_id);
        $pairs = fn ($rows) => collect($rows)->map(fn ($name, $id) => ['id' => (int) $id, 'name' => trim($name)])->values();

        return response()->json(['data' => [
            'default_pipeline_id' => $default->id ?? null,
            'pipelines' => CrmPipeline::where('business_id', $business_id)->with('stages')->get()->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'stages' => $p->stages->map(fn ($s) => $this->stageData($s) + [
                    'leads' => (int) ($totals[$s->id]->leads ?? 0),
                    'value' => (float) ($totals[$s->id]->value ?? 0),
                ])->values(),
            ]),
            'sources' => $pairs(\App\CrmLeadSource::forDropdown($business_id)),
            'users' => $pairs(User::forDropdown($business_id, false)),
        ]]);
    }

    private function stageData($s): array
    {
        return ['id' => $s->id, 'name' => $s->name, 'probability' => (float) $s->probability_percent, 'is_won' => (bool) $s->is_won, 'is_lost' => (bool) $s->is_lost];
    }

    public function leads(Request $request)
    {
        $this->requireAny(self::VIEW);
        $query = $this->visible()->with(['stage', 'assigned_to_user', 'source'])->orderByDesc('crm_leads.id');
        foreach (['status', 'stage_id', 'pipeline_id'] as $f) {
            if ($request->filled($f)) {
                $query->where('crm_leads.'.$f, $request->input($f));
            }
        }
        if ($q = trim((string) $request->input('q'))) {
            $query->where(function ($w) use ($q) {
                foreach (['name', 'company_name', 'phone', 'email', 'lead_number'] as $col) {
                    $w->orWhere('crm_leads.'.$col, 'like', "%{$q}%");
                }
            });
        }

        return $this->paginated($query->paginate($this->perPage()), fn ($l) => $this->leadData($l));
    }

    private function leadData(CrmLead $l): array
    {
        return [
            'id' => $l->id,
            'lead_number' => $l->lead_number,
            'name' => $l->name,
            'company_name' => $l->company_name,
            'phone' => $l->phone,
            'email' => $l->email,
            'pipeline_id' => $l->pipeline_id,
            'stage_id' => $l->stage_id,
            'stage' => $l->stage->name ?? null,
            'source_id' => $l->source_id,
            'source' => $l->source->name ?? null,
            'assigned_to' => $l->assigned_to,
            'assigned_to_name' => $l->assigned_to_user->user_full_name ?? null,
            'expected_value' => $l->expected_value === null ? null : (float) $l->expected_value,
            'expected_close_date' => $l->expected_close_date?->toDateString(),
            'status' => $l->status,
            'status_label' => __('crm.status_'.$l->status),
            'contact_id' => $l->converted_contact_id,
        ];
    }

    public function lead($id)
    {
        $this->requireAny(self::VIEW);
        $l = $this->visible()->with(['stage', 'source', 'assigned_to_user', 'pipeline.stages', 'activities.assigned_to_user',
            'lead_products.product', 'lead_products.variation', 'stage_history.to_stage', 'stage_history.changed_by_user'])->findOrFail($id);

        return response()->json(['data' => $this->leadData($l) + [
            'stages' => $l->pipeline ? $l->pipeline->stages->map(fn ($s) => $this->stageData($s))->values() : [],
            'activities' => $l->activities->sortBy('is_done')->map(fn ($a) => $this->activityData($a))->values(),
            'products' => $l->lead_products->map(fn ($p) => [
                'name' => trim(($p->product->name ?? '').(($p->product->type ?? '') == 'variable' ? ' - '.($p->variation->name ?? '') : '')),
                'quantity' => (float) $p->quantity,
                'unit_price' => (float) $p->unit_price,
            ]),
            'history' => $l->stage_history->map(fn ($h) => [
                'stage' => $h->to_stage->name ?? '',
                'by' => $h->changed_by_user->user_full_name ?? '',
                'at' => (string) $h->changed_at,
            ]),
        ]]);
    }

    private function activityData(CrmActivity $a): array
    {
        return [
            'id' => $a->id,
            'lead_id' => $a->crm_lead_id,
            'type' => $a->type,
            'type_label' => __('crm.type_'.$a->type),
            'subject' => $a->subject,
            'description' => $a->description,
            'due_date' => $a->due_date?->format('Y-m-d H:i:s'),
            'overdue' => ! $a->is_done && $a->due_date !== null && $a->due_date->isPast(),
            'is_done' => (bool) $a->is_done,
            'assigned_to_name' => $a->assigned_to_user->user_full_name ?? null,
        ];
    }

    private function rules(bool $creating): array
    {
        return [
            'name' => 'required|string|max:191',
            'company_name' => 'nullable|string|max:191',
            'email' => 'nullable|email|max:191',
            'phone' => 'nullable|string|max:191',
            'source_id' => 'nullable|integer',
            'assigned_to' => 'nullable|integer',
            'expected_value' => 'nullable|numeric|min:0',
            'expected_close_date' => 'nullable|date_format:Y-m-d',
        ] + ($creating ? [
            'pipeline_id' => 'nullable|integer',
            'stage_id' => 'nullable|integer',
            'products' => 'nullable|array',
            'products.*.variation_id' => 'required|integer',
            'products.*.quantity' => 'required|numeric|gt:0',
            'products.*.unit_price' => 'nullable|numeric|min:0',
        ] : []);
    }

    private function leadForm(Request $request, array $data): array
    {
        if (isset($data['expected_value'])) {
            $data['expected_value'] = (float) $data['expected_value'];
        }
        if (! empty($data['products'])) {
            $product_of = \App\Variation::whereIn('id', array_column($data['products'], 'variation_id'))->pluck('product_id', 'id');
            $data['products'] = array_map(fn ($p) => [
                'product_id' => $product_of[$p['variation_id']] ?? 0,
                'variation_id' => $p['variation_id'],
                'quantity' => (float) $p['quantity'],
                'unit_price' => (float) ($p['unit_price'] ?? 0),
            ], array_values($data['products']));
        }

        return $data;
    }

    public function storeLead(Request $request)
    {
        $this->requireAny(['crm_lead.create']);
        $data = $request->validate($this->rules(true));
        $before = (int) CrmLead::max('id');
        $result = $this->portal($request, '/crm/leads', $this->leadForm($request, $data), fn ($sub) => app(LeadController::class)->store($sub));
        $lead = CrmLead::where('business_id', $this->businessId())->where('created_by', auth()->id())->where('id', '>', $before)->latest('id')->first();
        if (! $result['success'] || empty($lead)) {
            return $this->refused($result);
        }

        return response()->json(['message' => $result['msg'], 'data' => $this->leadData($lead)], 201);
    }

    public function updateLead(Request $request, $id)
    {
        $this->requireAny(['crm_lead.update']);
        $this->visible()->findOrFail($id);
        $data = $request->validate($this->rules(false));
        $result = $this->portal($request, '/crm/leads/'.$id, $this->leadForm($request, $data), fn ($sub) => app(LeadController::class)->update($sub, $id));

        return $this->leadAfter($result, $id);
    }

    public function moveLead(Request $request, $id)
    {
        $this->requireAny(['crm_lead.update']);
        $this->visible()->findOrFail($id);
        $request->validate(['stage_id' => 'required|integer']);
        $result = $this->portal($request, '/crm/leads/move-stage', ['lead_id' => $id, 'stage_id' => $request->input('stage_id')],
            fn ($sub) => app(LeadController::class)->postMoveStage($sub), true);

        return $this->leadAfter($result, $id);
    }

    public function convertToCustomer(Request $request, $id)
    {
        $this->requireAny(['crm_lead.update']);
        $this->visible()->findOrFail($id);
        $result = $this->portal($request, '/crm/leads/'.$id.'/convert-to-customer', [], fn ($sub) => app(LeadController::class)->convertToCustomer($sub, $id), true);

        return $this->leadAfter($result, $id);
    }

    public function convertToQuotation(Request $request, $id)
    {
        $this->requireAny(['crm_lead.update']);
        $this->visible()->findOrFail($id);
        $request->validate(['location_id' => 'required|integer']);
        $this->assertLocation($request->input('location_id'));
        $before = (int) Transaction::max('id');
        $result = $this->portal($request, '/crm/leads/'.$id.'/convert-to-quotation', ['location_id' => $request->input('location_id')],
            fn ($sub) => app(LeadController::class)->convertToQuotation($sub, $id));
        $sale = Transaction::where('business_id', $this->businessId())->where('type', 'sell')->where('created_by', auth()->id())->where('id', '>', $before)->max('id');
        if (! $result['success'] || empty($sale)) {
            return $this->refused($result);
        }

        return response()->json(['message' => $result['msg'], 'data' => ['sale_id' => $sale]]);
    }

    private function leadAfter(array $result, $id)
    {
        if (! $result['success']) {
            return $this->refused($result);
        }
        // a lead handed to someone else may no longer be the user's to see
        $lead = CrmLead::where('business_id', $this->businessId())->findOrFail($id);

        return response()->json(['message' => $result['msg'], 'data' => $this->leadData($lead)]);
    }

    /** The user's follow-ups due within a month, late ones first. */
    public function myTasks()
    {
        $this->requireAny(['crm_activity.manage']);
        $tasks = $this->crmUtil->getUpcomingFollowUps($this->businessId(), auth()->id(), 30);

        return response()->json(['data' => $tasks->map(fn ($a) => $this->activityData($a) + [
            'lead' => $a->lead->name ?? null,
            'phone' => $a->lead->phone ?? ($a->contact->mobile ?? null),
        ])->values()]);
    }

    public function storeActivity(Request $request)
    {
        $this->requireAny(['crm_activity.manage']);
        $data = $request->validate([
            'crm_lead_id' => 'required|integer',
            'type' => 'required|in:call,email,meeting,note,task',
            'subject' => 'required|string|max:191',
            'description' => 'nullable|string|max:5000',
            'due_date' => 'nullable|date',
            'assigned_to' => 'nullable|integer',
        ]);
        $this->visible()->findOrFail($data['crm_lead_id']);
        $result = $this->portal($request, '/crm/activities', $data, fn ($sub) => app(ActivityController::class)->store($sub), true);

        return $result['success'] ? response()->json(['message' => $result['msg']], 201) : $this->refused($result);
    }

    public function completeActivity(Request $request, $id)
    {
        $this->requireAny(['crm_activity.manage']);
        $activity = CrmActivity::where('business_id', $this->businessId())->findOrFail($id);
        if ($activity->assigned_to != auth()->id() && $activity->created_by != auth()->id()) {
            $this->visible()->findOrFail($activity->crm_lead_id);
        }
        $result = $this->portal($request, '/crm/activities/'.$id.'/complete', [], fn ($sub) => app(ActivityController::class)->complete($sub, $id), true);

        return $result['success'] ? response()->json(['message' => $result['msg']]) : $this->refused($result);
    }
}
