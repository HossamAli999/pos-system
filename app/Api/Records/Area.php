<?php

namespace App\Api\Records;

use App\BusinessLocation;
use App\Http\Controllers\Api\V1\RecordController;

/**
 * A group of modules (HR, stock, …). modules() returns key => description:
 *
 * - title, icon, path (the portal list page it stands for), create_path, needs (enabled module), on (a setting that turns it on)
 * - view, create, edit, delete: the permissions, any of which is enough (the portal controller checks again), or true for everyone;
 *   edit_if / delete_if: whether this very record may be changed
 * - query: the records this user may see; listed: narrows the list only, so a record an action took off it still opens; search: columns; date: column of the from/to filter;
 *   filters: select fields with a 'column' or an 'apply' closure
 * - row: title, subtitle, amount, status of a list row; detail: sections of the detail page
 * - fields: the form (see text(), number(), select() …); form: the values as the portal's form posts them
 * - store, update, destroy: [portal controller, method] or a closure ($request, $id);
 *   actions: buttons on the detail page, each with 'fields', 'form' and 'call'
 */
abstract class Area
{
    public function __construct(protected RecordController $api)
    {
    }

    abstract public function modules(): array;

    protected function b(): int
    {
        return (int) auth()->user()->business_id;
    }

    protected function can(string ...$permissions): bool
    {
        return collect($permissions)->contains(fn ($p) => auth()->user()->can($p));
    }

    protected function qty($number): string
    {
        return (string) app(\App\Utils\Util::class)->num_f($number, false, null, true);
    }

    protected function isAdmin(): bool
    {
        return (bool) app(\App\Utils\Util::class)->is_admin(auth()->user());
    }

    /** May still be changed: within the business's edit days, and nothing of it returned. */
    protected function open($t): bool
    {
        $util = app(\App\Utils\TransactionUtil::class);

        return $util->canBeEdited($t, session('business.transaction_edit_days')) && ! $util->isReturnExist($t->id);
    }

    /** Limits a query to the locations this user may use. */
    protected function here($query, string $column = 'location_id', bool $or_none = false)
    {
        $permitted = auth()->user()->permitted_locations();
        if ($permitted != 'all') {
            $query->where(fn ($w) => $w->whereIn($column, $permitted)->when($or_none, fn ($x) => $x->orWhereNull($column)));
        }

        return $query;
    }

    // ---- fields

    protected function field(string $type, string $key, string $label, array $more = []): array
    {
        return ['key' => $key, 'label' => rtrim(trim($label), ':'), 'type' => $type] + $more + ['required' => false];
    }

    protected function text(string $key, string $label, array $more = []): array
    {
        return $this->field('text', $key, $label, $more);
    }

    protected function name(string $label): array
    {
        return $this->text('name', $label, ['required' => true]);
    }

    protected function note(string $key, string $label, array $more = []): array
    {
        return $this->field('note', $key, $label, $more);
    }

    protected function number(string $key, string $label, array $more = []): array
    {
        return $this->field('number', $key, $label, $more);
    }

    protected function yesNo(string $key, string $label, array $more = []): array
    {
        return $this->field('switch', $key, $label, $more);
    }

    protected function date(string $key, string $label, array $more = []): array
    {
        return $this->field('date', $key, $label, $more);
    }

    protected function select(string $key, string $label, $options, array $more = []): array
    {
        return $this->field('select', $key, $label, ['options' => $options] + $more);
    }

    protected function location(array $more = [], string $key = 'location_id'): array
    {
        $locations = $this->locations();

        return $this->select($key, __('purchase.business_location'), $locations,
            $more + ['required' => true, 'default' => count($locations) == 1 ? array_key_first($locations) : null]);
    }

    protected function locations(): array
    {
        return collect(BusinessLocation::forDropdown($this->b(), false, false, false))->all();
    }

    /** id => name of a business's records, for a select. */
    protected function names(string $model, string $column = 'name', ?callable $where = null)
    {
        return $model::where('business_id', $this->b())->when($where, $where)->orderBy($column)->pluck($column, 'id');
    }

    protected function users()
    {
        return collect(\App\User::forDropdown($this->b(), false));
    }

    /** The payment fields of a form, with the account each method pays into. */
    protected function payment($location_id, float $amount): array
    {
        $methods = app(\App\Utils\TransactionUtil::class)->payment_types($location_id, false, $this->b());

        return [
            $this->number('amount', __('sale.amount'), ['required' => true, 'value' => $amount]),
            $this->select('method', __('lang_v1.payment_method'), $methods, ['required' => true, 'value' => array_key_first($methods)]),
            $this->field('datetime', 'paid_on', __('lang_v1.paid_on'), ['required' => true, 'value' => now()]),
            in_array('account', (array) session('business.enabled_modules'))
                ? $this->select('account_id', __('lang_v1.payment_account'), $this->names(\App\Account::class, 'name', fn ($q) => $q->where('is_closed', 0))) : null,
            $this->note('note', __('lang_v1.payment_note')),
        ];
    }

    /** "Add payment" on a transaction, through the portal's payment form. */
    protected function payAction($t, string ...$permissions): ?array
    {
        if ($t->payment_status == 'paid' || ! $this->can(...$permissions)) {
            return null;
        }
        $due = max((float) $t->final_total - (float) $t->payment_lines()->sum('amount'), 0);

        return [
            'key' => 'pay', 'label' => __('purchase.add_payment'), 'icon' => 'payment', 'style' => 'primary',
            'fields' => $this->payment($t->location_id, $due),
            'form' => fn ($v) => ['transaction_id' => $t->id, 'paid_on' => $this->api->when($v['paid_on'])] + $v,
            'call' => fn ($request) => app(\App\Http\Controllers\TransactionPaymentController::class)->store($request),
        ];
    }

    protected function shippingStatus(?string $status): ?array
    {
        $statuses = app(\App\Utils\Util::class)->shipping_statuses();

        return empty($status) ? null : $this->status($status, $statuses[$status] ?? $status,
            ['ordered' => 'warning', 'packed' => 'info', 'shipped' => 'info', 'delivered' => 'success', 'cancelled' => 'danger'][$status] ?? 'muted');
    }

    protected function shipping($t): array
    {
        return self::facts(__('lang_v1.shipping'), [
            [__('lang_v1.shipping_status'), $this->shippingStatus($t->shipping_status)['label'] ?? null],
            [__('sale.shipping_details'), $t->shipping_details], [__('lang_v1.shipping_address'), $t->shipping_address],
            [__('lang_v1.delivered_to'), $t->delivered_to], [__('lang_v1.delivery_person'), $t->delivery_person_user->user_full_name ?? null],
        ]);
    }

    /** "Edit shipping" on a sale or an order, through the portal's shipping form. */
    protected function shippingAction($t): ?array
    {
        if (! $this->isAdmin() && ! $this->can('access_shipping', 'access_own_shipping', 'access_commission_agent_shipping')) {
            return null;
        }

        return [
            'key' => 'shipping', 'label' => __('lang_v1.edit_shipping'), 'icon' => 'shipping',
            'fields' => [
                $this->select('shipping_status', __('lang_v1.shipping_status'), app(\App\Utils\Util::class)->shipping_statuses(), ['value' => $t->shipping_status]),
                $this->note('shipping_details', __('sale.shipping_details'), ['value' => $t->shipping_details]),
                $this->note('shipping_address', __('lang_v1.shipping_address'), ['value' => $t->shipping_address]),
                $this->text('delivered_to', __('lang_v1.delivered_to'), ['value' => $t->delivered_to]),
                $this->select('delivery_person', __('lang_v1.delivery_person'), $this->users(), ['value' => $t->delivery_person]),
                $this->note('shipping_note', __('lang_v1.shipping_note')),
            ],
            'call' => fn ($request) => app(\App\Http\Controllers\SellController::class)->updateShipping($request, $t->id),
        ];
    }

    // ---- detail sections

    /** Rows of [label, value, type]; the empty ones are left out. */
    public static function facts(?string $title, array $rows): array
    {
        return ['title' => $title, 'type' => 'facts', 'rows' => collect($rows)
            ->filter(fn ($r) => $r && $r[1] !== null && $r[1] !== '')
            ->map(function ($r) {
                $type = $r[2] ?? 'text';
                $value = match ($type) {
                    'money', 'number', 'percent' => (float) $r[1],
                    'switch' => $r[1] ? __('messages.yes') : __('messages.no'),
                    'date' => substr((string) $r[1], 0, 10),
                    'datetime' => substr((string) $r[1], 0, 16),
                    default => trim(strip_tags((string) $r[1])),
                };

                return ['label' => rtrim(trim($r[0]), ':'), 'value' => $value, 'type' => $type === 'switch' ? 'text' : $type];
            })->values()->all()];
    }

    /** Lines of {title, subtitle, value, type}. */
    protected function table(string $title, $lines): array
    {
        return ['title' => rtrim($title, ':'), 'type' => 'lines', 'lines' => collect($lines)
            ->map(fn ($l) => $l + ['subtitle' => null, 'value' => null, 'type' => 'money', 'status' => null, 'route' => null])->values()->all()];
    }

    /** The items of a transaction, "2 Box × 350.00" under each name. */
    protected function items($lines, string $price, ?string $title = null): array
    {
        return $this->table($title ?? __('sale.products'), collect($lines)->map(function ($l) use ($price) {
            $units = $this->unitsIn($l);

            return ['title' => $this->itemName($l), 'qty' => (float) $l->quantity / $units, 'unit' => $l->sub_unit->short_name ?? (($l->product ?? $l->variation->product ?? null)->unit->short_name ?? null),
                'price' => (float) $l->{$price} * $units, 'value' => (float) $l->quantity * (float) $l->{$price}];
        }));
    }

    protected function itemName($l): string
    {
        $v = $l->variations ?? $l->variation ?? null;
        $product = $l->product ?? $v->product ?? null;
        $name = $product->name ?? '';

        return ($product->type ?? '') == 'variable' && $v ? $name.' - '.($v->product_variation->name ?? '').' - '.$v->name : $name;
    }

    /** How many stock units one unit of this line holds (12 when it was bought by the dozen). */
    protected function unitsIn($l): float
    {
        return (float) ($l->sub_unit->base_unit_multiplier ?? 1) ?: 1.0;
    }

    protected function payments($t): array
    {
        $methods = app(\App\Utils\TransactionUtil::class)->payment_types($t->location_id, false, $this->b());

        return $this->table(__('sale.payments'), $t->payment_lines->map(fn ($p) => [
            'title' => $methods[$p->method] ?? $p->method,
            'subtitle' => implode(' · ', array_filter([$p->payment_ref_no, $this->api->day($p->paid_on), $p->note])),
            'value' => (float) $p->amount * ($p->is_return ? -1 : 1),
        ]));
    }

    protected function status(?string $key, string $label, string $tone = 'muted'): array
    {
        return ['key' => $key, 'label' => trim(strip_tags($label)), 'tone' => $tone];
    }

    protected function paid(?string $status): ?array
    {
        return empty($status) ? null : $this->status($status, __('lang_v1.'.$status),
            ['paid' => 'success', 'due' => 'danger', 'overdue' => 'danger', 'partial' => 'warning', 'partial-overdue' => 'danger'][$status] ?? 'muted');
    }

    protected function active($on): array
    {
        return $on ? $this->status('active', __('business.is_active'), 'success') : $this->status('inactive', __('lang_v1.inactive'));
    }

    protected function contactName($c): ?string
    {
        return $c ? ($c->supplier_business_name ?: $c->name) : null;
    }

    /** From one to the other, pointing the way the language reads. */
    protected function arrow(): string
    {
        return in_array(app()->getLocale(), config('constants.langs_rtl', ['ar'])) ? ' ← ' : ' → ';
    }
}
