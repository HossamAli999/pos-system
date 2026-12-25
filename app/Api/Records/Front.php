<?php

namespace App\Api\Records;

use App\CrmLead;
use App\CrmLeadSource;
use App\CrmPipeline;
use App\CrmPipelineStage;
use App\Http\Controllers\Crm\LeadSourceController;
use App\Http\Controllers\Crm\PipelineController;
use App\Http\Controllers\Crm\PipelineStageController;
use App\Http\Controllers\ManageUserController;
use App\Http\Controllers\Restaurant\BookingController;
use App\Http\Controllers\Restaurant\KitchenController;
use App\Http\Controllers\Restaurant\OrderController;
use App\Restaurant\Booking;
use App\Restaurant\ResTable;
use App\Transaction;
use App\User;
use App\Utils\RestaurantUtil;
use App\Utils\Util;
use Spatie\Permission\Models\Role;

/** Bookings, the kitchen and the waiters' orders, the set-up of leads, and users. */
class Front extends Area
{
    public function modules(): array
    {
        return [
            'bookings' => $this->bookings(),
            'kitchen' => $this->kitchen(),
            'orders' => $this->orders(),
            'lead-sources' => $this->sources(),
            'pipelines' => $this->pipelines(),
            'pipeline-stages' => $this->stages(),
            'users' => $this->staff(),
        ];
    }

    private function bookings(): array
    {
        $statuses = ['waiting' => __('lang_v1.waiting'), 'booked' => __('restaurant.booked'), 'completed' => __('restaurant.completed'), 'cancelled' => __('restaurant.cancelled')];
        $any = ['crud_all_bookings', 'crud_own_bookings'];
        $on = fn ($module) => in_array($module, (array) session('business.enabled_modules'));

        return [
            'title' => __('restaurant.bookings'), 'add_title' => __('restaurant.add_booking'), 'icon' => 'calendar', 'path' => '/bookings', 'needs' => 'booking',
            'view' => $any, 'create' => $any, 'delete' => $any,
            'query' => fn () => $this->here(app(RestaurantUtil::class)->restrictBookingsTo(Booking::where('bookings.business_id', $this->b()), auth()->user(), $this->b()), 'bookings.location_id')
                ->join('contacts as c', 'c.id', '=', 'bookings.contact_id')->select('bookings.*', 'c.name as customer_name', 'c.mobile')->with(['table', 'waiter', 'correspondent', 'location'])->orderByDesc('booking_start'),
            'search' => ['c.name', 'c.mobile'], 'date' => 'booking_start',
            'filters' => fn () => [
                $this->select('status', __('sale.status'), $statuses, ['column' => 'booking_status']), $this->select('location_id', __('purchase.business_location'), $this->locations(), ['column' => 'bookings.location_id']),
            ],
            'row' => fn ($k) => ['title' => $k->customer_name, 'date' => substr($k->booking_start, 0, 16), 'subtitle' => implode(' · ', array_filter([$k->table->name ?? null, $k->location->name ?? null])),
                'status' => $this->status($k->booking_status, $statuses[$k->booking_status] ?? $k->booking_status, ['waiting' => 'warning', 'booked' => 'info', 'completed' => 'success', 'cancelled' => 'danger'][$k->booking_status] ?? 'muted')],
            'detail' => fn ($k) => [self::facts(null, [
                [__('contact.mobile'), $k->mobile], [__('restaurant.booking_starts'), $k->booking_start, 'datetime'], [__('restaurant.booking_ends'), $k->booking_end, 'datetime'], [__('restaurant.table'), $k->table->name ?? null],
                [__('restaurant.service_staff'), $k->waiter->user_full_name ?? null], [__('restaurant.correspondent'), $k->correspondent->user_full_name ?? null], [__('restaurant.customer_note'), $k->booking_note],
            ])],
            'fields' => fn () => [
                $this->location(), $this->field('contact', 'contact_id', __('contact.customer'), ['required' => true, 'contact_type' => 'customer']),
                $this->field('datetime', 'booking_start', __('restaurant.start_time'), ['required' => true, 'default' => now()->addHour()->startOfHour()]), $this->field('datetime', 'booking_end', __('restaurant.end_time'), ['required' => true, 'default' => now()->addHours(2)->startOfHour()]),
                $on('tables') ? $this->select('res_table_id', __('restaurant.table'), $this->here(ResTable::where('business_id', $this->b()))->with([])->orderBy('name')->get()->mapWithKeys(fn ($t) => [$t->id => $t->name.' ('.($this->locations()[$t->location_id] ?? '').')'])) : null,
                $on('service_staff') ? $this->select('res_waiter_id', __('restaurant.service_staff'), app(RestaurantUtil::class)->service_staff_dropdown($this->b())) : null,
                $this->select('correspondent', __('restaurant.correspondent'), $this->users()), $this->select('booking_status', __('sale.status'), $statuses, ['required' => true, 'default' => 'booked']),
                $this->note('booking_note', __('restaurant.customer_note')),
            ],
            'form' => fn ($v) => ['booking_start' => $this->api->when($v['booking_start']), 'booking_end' => $this->api->when($v['booking_end'])] + $v,
            'store' => [BookingController::class, 'store'], 'destroy' => [BookingController::class, 'destroy'],
            'actions' => fn ($k) => [['key' => 'status', 'label' => __('restaurant.change_booking_status'), 'icon' => 'status', 'style' => 'primary',
                'fields' => [$this->select('booking_status', __('sale.status'), $statuses, ['required' => true, 'value' => $k->booking_status])], 'call' => fn ($request) => app(BookingController::class)->update($request, $k->id)]],
        ];
    }

    /** The last day's orders of the user's locations, as the kitchen screen of the portal takes them. */
    private function live()
    {
        return $this->here(Transaction::where('transactions.business_id', $this->b())->where('transactions.type', 'sell')->where('transactions.status', 'final')->where('transactions.transaction_date', '>=', now()->subDay()), 'transactions.location_id')
            ->leftJoin('contacts as c', 'c.id', '=', 'transactions.contact_id')->leftJoin('res_tables as rt', 'rt.id', '=', 'transactions.res_table_id')
            ->select('transactions.*', 'c.name as customer_name', 'rt.name as table_name')->with(['sell_lines' => fn ($q) => $q->whereNull('parent_sell_line_id')->with(['product', 'variations.product_variation', 'modifiers.product', 'modifiers.variations'])]);
    }

    private function order($t): array
    {
        $rank = ['received' => 0, 'cooked' => 1, 'served' => 2];
        $state = array_search($t->sell_lines->map(fn ($l) => $rank[$l->res_line_order_status ?: 'received'] ?? 0)->min() ?? 0, $rank);

        return ['title' => $t->table_name ?: $t->invoice_no, 'subtitle' => $t->sell_lines->map(fn ($l) => $this->dish($l))->implode("\n"), 'tag' => $t->table_name ? $t->invoice_no : null, 'date' => (string) $t->transaction_date,
            'status' => $this->status($state, $this->orderStatus($state), ['received' => 'warning', 'cooked' => 'info', 'served' => 'success'][$state])];
    }

    /** "2 × Tea", kept in one piece beside Arabic when its name is not. */
    private function dish($l): string
    {
        return "\u{2068}".(float) $l->quantity.' × '.$this->itemName($l)."\u{2069}";
    }

    private function orderStatus(string $state): string
    {
        return ['received' => __('restaurant.order_received'), 'cooked' => __('restaurant.order_cooked'), 'served' => __('restaurant.order_served')][$state];
    }

    private function orderDetail($t): array
    {
        return [
            self::facts(null, [[__('restaurant.order_no'), $t->invoice_no], [__('contact.customer'), $t->customer_name], [__('restaurant.placed_at'), $t->created_at, 'datetime'], [__('sale.sell_note'), $t->additional_notes]]),
            $this->table(__('restaurant.order_details'), $t->sell_lines->map(function ($l) {
                $state = $l->res_line_order_status ?: 'received';

                return ['title' => $this->dish($l), 'subtitle' => implode(' · ', array_filter([$l->modifiers->map(fn ($m) => $m->variations->name ?? '')->filter()->implode(', '), $l->sell_line_note])),
                    'status' => $this->status($state, $this->orderStatus($state), ['received' => 'warning', 'cooked' => 'info', 'served' => 'success'][$state] ?? 'muted')];
            })),
        ];
    }

    private function kitchen(): array
    {
        $raw = fn ($q) => $q->whereNull('res_line_order_status')->orWhere('res_line_order_status', 'received');

        return [
            'title' => __('restaurant.kitchen'), 'icon' => 'kitchen', 'path' => '/modules/kitchen', 'needs' => 'kitchen', 'view' => true,
            // the oldest first: it has waited longest
            'query' => fn () => $this->live()->orderBy('transactions.created_at'), 'listed' => fn ($q) => $q->whereHas('sell_lines', fn ($w) => $w->where(fn ($x) => $raw($x))), 'search' => ['transactions.invoice_no', 'rt.name'],
            'row' => fn ($t) => $this->order($t), 'detail' => fn ($t) => $this->orderDetail($t),
            'actions' => fn ($t) => [$t->sell_lines->contains(fn ($l) => in_array($l->res_line_order_status, [null, '', 'received'])) ? ['key' => 'cooked', 'label' => __('restaurant.mark_as_cooked'), 'icon' => 'done', 'style' => 'primary',
                'call' => fn () => app(KitchenController::class)->markAsCooked($t->id)] : null],
        ];
    }

    private function orders(): array
    {
        $waiter = fn () => app(RestaurantUtil::class)->is_service_staff(auth()->id());

        return [
            'title' => __('restaurant.orders'), 'icon' => 'service', 'path' => '/modules/orders', 'needs' => 'service_staff', 'view' => true,
            // a waiter sees the orders and the lines given to them
            'query' => fn () => $this->live()->when($waiter(), fn ($q) => $q->where(fn ($w) => $w->where('transactions.res_waiter_id', auth()->id())
                ->orWhereHas('sell_lines', fn ($l) => $l->where('res_service_staff_id', auth()->id()))))->orderBy('transactions.created_at'),
            'listed' => fn ($q) => $q->whereHas('sell_lines', fn ($w) => $w->where(fn ($x) => $x->whereNull('res_line_order_status')->orWhere('res_line_order_status', '!=', 'served'))),
            'search' => ['transactions.invoice_no', 'rt.name'],
            'filters' => fn () => $waiter() ? [] : [$this->select('service_staff', __('restaurant.service_staff'), app(RestaurantUtil::class)->service_staff_dropdown($this->b()), ['column' => 'transactions.res_waiter_id'])],
            'row' => fn ($t) => $this->order($t), 'detail' => fn ($t) => $this->orderDetail($t),
            'actions' => function ($t) use ($waiter) {
                $mine = $waiter();
                $lines = $t->sell_lines->filter(fn ($l) => $l->res_line_order_status != 'served' && (! $mine || $l->res_service_staff_id == auth()->id()));

                return [
                    $t->sell_lines->contains(fn ($l) => $l->res_line_order_status != 'served') && (! $mine || $t->res_waiter_id == auth()->id()) ? ['key' => 'served', 'label' => __('restaurant.mark_as_served'), 'icon' => 'done', 'style' => 'primary',
                        'call' => fn () => app(OrderController::class)->markAsServed($t->id)] : null,
                    $lines->isEmpty() || $t->sell_lines->count() < 2 && ! $mine ? null : ['key' => 'line', 'label' => __('restaurant.serve_one_item'), 'icon' => 'approve',
                        'fields' => [$this->select('line_id', __('restaurant.products'), $lines->mapWithKeys(fn ($l) => [$l->id => $this->dish($l)]), ['required' => true])],
                        'call' => fn ($request) => app(OrderController::class)->markLineOrderAsServed($request->input('line_id'))],
                ];
            },
        ];
    }

    private function sources(): array
    {
        return [
            'title' => __('crm.lead_sources'), 'add_title' => __('crm.add_lead_source'), 'icon' => 'lead', 'path' => '/crm/lead-sources', 'needs' => 'crm',
            'view' => 'crm_pipeline.manage', 'create' => 'crm_pipeline.manage', 'edit' => 'crm_pipeline.manage', 'delete' => 'crm_pipeline.manage',
            'query' => fn () => CrmLeadSource::where('business_id', $this->b())->orderBy('name'), 'search' => ['name'],
            'row' => fn ($s) => ['title' => $s->name], 'fields' => fn () => [$this->name(__('crm.source_name'))],
            'store' => [LeadSourceController::class, 'store'], 'update' => [LeadSourceController::class, 'update'], 'destroy' => [LeadSourceController::class, 'destroy'],
        ];
    }

    private function pipelines(): array
    {
        return [
            'title' => __('crm.pipelines'), 'add_title' => __('crm.add_pipeline'), 'icon' => 'pipeline', 'path' => '/crm/pipelines', 'create_path' => '/crm/pipelines/create', 'needs' => 'crm',
            'view' => 'crm_pipeline.manage', 'create' => 'crm_pipeline.manage', 'edit' => 'crm_pipeline.manage', 'delete' => 'crm_pipeline.manage', 'delete_if' => fn ($p) => ! $p->leads()->exists(), 'ajax' => false,
            'query' => fn () => CrmPipeline::where('business_id', $this->b())->with('stages')->orderByDesc('is_default')->orderBy('name'), 'search' => ['name'],
            'row' => fn ($p) => ['title' => $p->name, 'subtitle' => $p->stages->sortBy('stage_order')->pluck('name')->implode(' · '), 'status' => $p->is_default ? $this->status('default', __('crm.is_default'), 'success') : null],
            'detail' => fn ($p) => [$this->table(__('crm.stages'), $p->stages->sortBy('stage_order')->map(fn ($s) => ['title' => $s->name, 'value' => (float) $s->probability_percent, 'type' => 'percent', 'route' => '/records/pipeline-stages/'.$s->id]))],
            'fields' => fn () => [$this->name(__('crm.pipeline_name')), $this->yesNo('is_default', __('crm.is_default'))],
            'store' => [PipelineController::class, 'store'], 'update' => [PipelineController::class, 'update'], 'destroy' => [PipelineController::class, 'destroy'],
            'actions' => fn ($p) => [['key' => 'stage', 'label' => __('crm.add_stage'), 'icon' => 'add', 'fields' => $this->stageFields(), 'form' => fn ($v) => $this->stageForm(array_filter($v, fn ($x) => $x !== false)),
                'call' => fn ($request) => app(PipelineStageController::class)->store($request, $p->id)]],
        ];
    }

    private function stageFields(): array
    {
        return [$this->name(__('crm.stage_name')), $this->number('probability_percent', __('crm.probability_percent'), ['as' => 'percent']), $this->yesNo('is_won', __('crm.is_won_stage')), $this->yesNo('is_lost', __('crm.is_lost_stage'))];
    }

    /** The probability is saved as it comes, a whole number. */
    private function stageForm(array $v): array
    {
        return ['probability_percent' => (int) ($v['probability_percent'] ?? 0)] + $v;
    }

    private function stages(): array
    {
        return [
            'title' => __('crm.stages'), 'icon' => 'pipeline', 'path' => null, 'needs' => 'crm', 'view' => 'crm_pipeline.manage', 'edit' => 'crm_pipeline.manage', 'delete' => 'crm_pipeline.manage',
            'delete_if' => fn ($s) => ! CrmLead::where('stage_id', $s->id)->exists(), 'ajax' => false,
            'query' => fn () => CrmPipelineStage::whereIn('crm_pipeline_id', CrmPipeline::where('business_id', $this->b())->select('id'))->orderBy('crm_pipeline_id')->orderBy('stage_order'),
            'row' => fn ($s) => ['title' => $s->name, 'status' => $s->is_won ? $this->status('won', __('crm.stage_won'), 'success') : ($s->is_lost ? $this->status('lost', __('crm.stage_lost'), 'danger') : null)],
            'fields' => fn () => $this->stageFields(), 'form' => fn ($v) => $this->stageForm($v),
            'update' => [PipelineStageController::class, 'update'], 'destroy' => fn ($request, $id) => app(PipelineStageController::class)->destroy($request, $id),
        ];
    }

    // ---- users

    private function role($u): ?string
    {
        $role = $u->roles->first();

        return $role ? explode('#', $role->name, 2)[0] : null;
    }

    /** The roles this user may give: none that holds more than they do. */
    private function roles($keep): array
    {
        $own = $this->isAdmin() ? null : auth()->user()->getAllPermissions()->pluck('name')->all();

        return Role::where('business_id', $this->b())->with('permissions')->get()
            ->filter(fn ($r) => $own === null || $r->id == $keep || ($r->name != 'Admin#'.$this->b() && ! array_diff($r->permissions->pluck('name')->all(), $own)))
            ->mapWithKeys(fn ($r) => [$r->id => str_replace('#'.$this->b(), '', $r->name)])->all();
    }

    private function mayManage($u): bool
    {
        $util = app(Util::class);

        return $util->coversUserLocations($u) && ($this->isAdmin() || ! $util->is_admin($u, $this->b()));
    }

    private function staff(): array
    {
        return [
            'title' => __('user.users'), 'add_title' => __('user.add_user'), 'icon' => 'people', 'path' => '/users', 'create_path' => '/users/create',
            'view' => 'user.view', 'create' => 'user.create', 'edit' => 'user.update', 'delete' => 'user.delete', 'ajax' => true,
            'edit_if' => fn ($u) => $this->mayManage($u), 'delete_if' => fn ($u) => $u->id != auth()->id() && $this->mayManage($u),
            'query' => function () {
                $users = User::where('users.business_id', $this->b())->user()->where('is_cmmsn_agnt', 0)->with('roles')->orderBy('first_name');
                if (auth()->user()->permitted_locations($this->b()) !== 'all') {
                    $users->whereNotIn('users.id', User::where('business_id', $this->b())->user()->get()->reject(fn ($u) => app(Util::class)->coversUserLocations($u))->pluck('id'));
                }

                return $users;
            },
            'search' => ['first_name', 'last_name', 'username', 'email', 'contact_number'],
            'row' => fn ($u) => ['title' => trim($u->user_full_name), 'subtitle' => implode(' · ', array_filter([$u->username, $this->role($u)])),
                'status' => $u->status != 'active' ? $this->active(false) : ($u->allow_login ? null : $this->status('no_login', __('lang_v1.login_not_allowed')))],
            'detail' => function ($u) {
                $at = $u->permitted_locations($this->b());

                return [self::facts(null, [
                    [__('business.username'), $u->username], [__('business.email'), $u->email], [__('user.role'), $this->role($u)], [__('contact.mobile'), $u->contact_number],
                    [__('business.business_locations'), $at === 'all' ? __('messages.all') : \App\BusinessLocation::where('business_id', $this->b())->whereIn('id', $at)->pluck('name')->implode('، ')],
                    [__('lang_v1.cmmsn_percent'), $u->cmmsn_percent, 'percent'], $u->max_sales_discount_percent === null ? null : [__('lang_v1.max_sales_discount_percent'), $u->max_sales_discount_percent, 'percent'],
                    [__('lang_v1.status_for_user'), $u->status == 'active', 'switch'], [__('lang_v1.allow_login'), $u->allow_login, 'switch'],
                ])];
            },
            'fields' => fn ($u) => $this->userFields($u),
            'form' => fn ($v, $u) => ['is_active' => empty($v['is_active']) ? null : 'active', 'access_all_locations' => empty($v['all_locations']) ? null : 'access_all_locations',
                'location_permissions' => array_map(fn ($id) => 'location.'.$id, empty($v['all_locations']) ? ($v['locations'] ?? []) : [])]
                // what this form does not show stays as it is
                + ($u ? ['selected_contacts' => $u->selected_contacts, 'selected_contact_ids' => $u->contactAccess()->pluck('contacts.id')->all()] : [])
                + array_diff_key($v, ['all_locations' => 1, 'locations' => 1]),
            'store' => [ManageUserController::class, 'store'], 'update' => [ManageUserController::class, 'update'], 'destroy' => [ManageUserController::class, 'destroy'],
        ];
    }

    private function userFields($u): array
    {
        $role = $u?->roles->first()?->id;
        $all = auth()->user()->permitted_locations($this->b()) === 'all';
        $at = $u ? $u->permitted_locations($this->b()) : [];
        $login = ['allow_login', [1]];

        return [
            $this->text('surname', __('business.prefix')), $this->text('first_name', __('business.first_name'), ['required' => true]), $this->text('last_name', __('business.last_name')),
            $this->text('email', __('business.email'), ['required' => true, 'keyboard' => 'email']), $this->text('contact_number', __('contact.mobile'), ['keyboard' => 'phone']),
            $this->yesNo('is_active', __('lang_v1.status_for_user'), ['value' => $u ? $u->status == 'active' : true]),
            $this->yesNo('allow_login', __('lang_v1.allow_login'), ['value' => $u ? (bool) $u->allow_login : true]),
            // the user name is given once, with the sign-in
            $u && $u->allow_login ? null : $this->text('username', __('business.username'), ['help' => __('lang_v1.username_help'), 'when' => $login]),
            $this->text('password', __('business.password'), ['secret' => true, 'value' => null, 'required' => ! $u || ! $u->allow_login, 'help' => $u ? __('user.leave_password_blank') : null, 'when' => $login]),
            $this->text('confirm_password', __('business.confirm_password'), ['secret' => true, 'value' => null, 'required' => ! $u || ! $u->allow_login, 'when' => $login]),
            $this->select('role', __('user.role'), $this->roles($role), ['required' => true, 'value' => $role]),
            $all ? $this->yesNo('all_locations', __('user.access_all_locations'), ['value' => $at === 'all']) : null,
            $this->field('choices', 'locations', __('business.business_locations'), ['options' => $this->locations(), 'value' => is_array($at) ? array_map('intval', $at) : []] + ($all ? ['when' => ['all_locations', [0]]] : [])),
            $this->number('cmmsn_percent', __('lang_v1.cmmsn_percent'), ['as' => 'percent']), $this->number('max_sales_discount_percent', __('lang_v1.max_sales_discount_percent'), ['as' => 'percent', 'help' => __('lang_v1.max_sales_discount_percent_help')]),
        ];
    }
}
