<?php

namespace App\Api\Records;

use App\Brands;
use App\Category;
use App\CustomerGroup;
use App\Discount;
use App\ExpenseCategory;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\CustomerGroupController;
use App\Http\Controllers\DiscountController;
use App\Http\Controllers\ExpenseCategoryController;
use App\Http\Controllers\GroupTaxController;
use App\Http\Controllers\Restaurant\ModifierSetsController;
use App\Http\Controllers\Restaurant\TableController;
use App\Http\Controllers\SalesCommissionAgentController;
use App\Http\Controllers\SellingPriceGroupController;
use App\Http\Controllers\TaxonomyController;
use App\Http\Controllers\TaxRateController;
use App\Http\Controllers\TypesOfServiceController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\VariationTemplateController;
use App\Http\Controllers\WarrantyController;
use App\Product;
use App\Restaurant\ResTable;
use App\SellingPriceGroup;
use App\TaxRate;
use App\TypesOfService;
use App\Unit;
use App\User;
use App\VariationTemplate;
use App\Warranty;

/** The lists products, prices, taxes and sales pick from. */
class Catalog extends Area
{
    public function modules(): array
    {
        return [
            'brands' => $this->brands(),
            'units' => $this->units(),
            'categories' => $this->categories(),
            'warranties' => $this->warranties(),
            'variations' => $this->variations(),
            'price-groups' => $this->priceGroups(),
            'customer-groups' => $this->customerGroups(),
            'tax-rates' => $this->taxRates(),
            'tax-groups' => $this->taxGroups(),
            'expense-categories' => $this->expenseCategories(),
            'commission-agents' => $this->agents(),
            'discounts' => $this->discounts(),
            'service-types' => $this->serviceTypes(),
            'tables' => $this->tables(),
            'modifiers' => $this->modifiers(),
        ];
    }

    /** @return array{store: array, update: array, destroy: array} */
    private function through(string $controller): array
    {
        return ['store' => [$controller, 'store'], 'update' => [$controller, 'update'], 'destroy' => [$controller, 'destroy']];
    }

    private function brands(): array
    {
        return [
            'title' => __('brand.brands'), 'add_title' => __('brand.add_brand'), 'icon' => 'brand', 'path' => '/brands',
            'view' => ['brand.view', 'brand.create'], 'create' => 'brand.create', 'edit' => 'brand.update', 'delete' => 'brand.delete',
            'query' => fn () => Brands::where('business_id', $this->b())->orderBy('name'), 'search' => ['name', 'description'],
            'fields' => fn () => [$this->name(__('brand.brand_name')), $this->note('description', __('brand.short_description'))],
        ] + $this->through(BrandController::class);
    }

    private function units(): array
    {
        return [
            'title' => __('unit.units'), 'add_title' => __('unit.add_unit'), 'icon' => 'unit', 'path' => '/units',
            'view' => ['unit.view', 'unit.create'], 'create' => 'unit.create', 'edit' => 'unit.update', 'delete' => 'unit.delete',
            'query' => fn () => Unit::where('business_id', $this->b())->with('base_unit')->orderBy('actual_name'), 'search' => ['actual_name', 'short_name'],
            'row' => fn ($u) => ['title' => $u->actual_name, 'subtitle' => $u->short_name
                .($u->base_unit ? ' · '.(float) $u->base_unit_multiplier.' × '.$u->base_unit->actual_name : '')],
            'fields' => fn ($u) => [
                $this->text('actual_name', __('unit.name'), ['required' => true]), $this->text('short_name', __('unit.short_name'), ['required' => true]),
                $this->yesNo('allow_decimal', __('unit.allow_decimal'), ['help' => __('tooltip.unit_allow_decimal')]),
                $this->yesNo('define_base_unit', __('lang_v1.add_as_multiple_of_base_unit'), ['help' => __('lang_v1.multi_unit_help'), 'value' => ! empty($u->base_unit_id)]),
                $this->number('base_unit_multiplier', __('lang_v1.times_base_unit'), ['required' => true, 'min' => 0.0001, 'when' => ['define_base_unit', [1]]]),
                $this->select('base_unit_id', __('lang_v1.select_base_unit'), $this->names(Unit::class, 'actual_name', fn ($q) => $q->whereNull('base_unit_id')->when($u, fn ($x) => $x->where('id', '!=', $u->id))),
                    ['required' => true, 'when' => ['define_base_unit', [1]]]),
            ],
            'form' => fn ($v) => $v + ['allow_decimal' => 0],
        ] + $this->through(UnitController::class);
    }

    private function categories(): array
    {
        return [
            'title' => __('category.categories'), 'add_title' => __('category.add_category'), 'icon' => 'category', 'path' => '/taxonomies',
            'view' => ['category.view', 'category.create'], 'create' => 'category.create', 'edit' => 'category.update', 'delete' => 'category.delete',
            // each parent followed by its own sub categories
            'query' => fn () => Category::where('categories.business_id', $this->b())->where('categories.category_type', 'product')
                ->leftJoin('categories as p', 'p.id', '=', 'categories.parent_id')->select('categories.*', 'p.name as parent_name')
                ->orderByRaw('COALESCE(p.name, categories.name), categories.parent_id > 0, categories.name'),
            'search' => ['categories.name', 'categories.short_code', 'p.name'],
            'row' => fn ($c) => ['title' => $c->name, 'subtitle' => implode(' · ', array_filter([$c->parent_name, $c->short_code, $c->description]))],
            'fields' => fn ($c) => [
                $this->name(__('category.category_name')), $this->text('short_code', __('category.code'), ['help' => __('lang_v1.category_code_help')]),
                $this->note('description', __('lang_v1.description')),
                $this->select('parent_id', __('category.select_parent_category'),
                    $this->names(Category::class, 'name', fn ($q) => $q->where('category_type', 'product')->where('parent_id', 0)->when($c, fn ($x) => $x->where('id', '!=', $c->id))),
                    ['value' => ($c->parent_id ?? 0) ?: null]),
            ],
            'form' => fn ($v) => $v + ['category_type' => 'product'] + (empty($v['parent_id']) ? [] : ['add_as_sub_cat' => 1]),
        ] + $this->through(TaxonomyController::class);
    }

    private function warranties(): array
    {
        $types = ['days' => __('lang_v1.days'), 'months' => __('lang_v1.months'), 'years' => __('lang_v1.years')];

        return [
            'title' => __('lang_v1.warranties'), 'add_title' => __('lang_v1.add_warranty'), 'icon' => 'warranty', 'path' => '/warranties',
            'view' => ['product.view', 'product.create', 'product.update'], 'create' => ['product.create', 'product.update'], 'edit' => 'product.update',
            'query' => fn () => Warranty::where('business_id', $this->b())->orderBy('name'), 'search' => ['name', 'description'],
            'row' => fn ($w) => ['title' => $w->name, 'subtitle' => implode(' · ', array_filter([$w->duration.' '.($types[$w->duration_type] ?? ''), $w->description]))],
            'fields' => fn () => [
                $this->name(__('lang_v1.name')), $this->note('description', __('lang_v1.description')),
                $this->number('duration', __('lang_v1.duration'), ['required' => true, 'min' => 1]),
                $this->select('duration_type', '', $types, ['required' => true, 'default' => 'months']),
            ],
            'form' => fn ($v) => ['duration' => (int) $v['duration']] + $v,
            'store' => [WarrantyController::class, 'store'], 'update' => [WarrantyController::class, 'update'],
        ];
    }

    private function variations(): array
    {
        return [
            'title' => __('product.variations'), 'add_title' => __('lang_v1.add_variation'), 'icon' => 'variation', 'path' => '/variation-templates',
            'view' => ['product.view', 'product.create', 'product.update'], 'create' => ['product.create', 'product.update'], 'edit' => 'product.update',
            'delete' => ['product.delete', 'product.update'],
            // the portal does not delete a variation that products use either
            'delete_if' => fn ($v) => ! \App\ProductVariation::where('variation_template_id', $v->id)->exists(),
            'query' => fn () => VariationTemplate::where('business_id', $this->b())->with('values')->orderBy('name'), 'search' => ['name'],
            'row' => fn ($v) => ['title' => $v->name, 'subtitle' => $v->values->pluck('name')->implode(', ')],
            'fields' => fn ($v) => [
                $this->name(__('lang_v1.variation_name')),
                $this->field('texts', 'values', __('lang_v1.add_variation_values'), ['required' => true, 'keep' => true,
                    'value' => $v ? $v->values->map(fn ($x) => ['id' => $x->id, 'text' => $x->name])->all() : []]),
            ],
            'form' => function ($v, $m) {
                $own = $m ? $m->values->pluck('id') : collect();
                [$old, $new] = collect($v['values'])->partition(fn ($x) => $own->contains($x['id']));

                return ['name' => $v['name'], 'variation_values' => $new->pluck('text')->all(), 'edit_variation_values' => $old->pluck('text', 'id')->all()];
            },
        ] + $this->through(VariationTemplateController::class);
    }

    private function priceGroups(): array
    {
        return [
            'title' => __('lang_v1.selling_price_group'), 'add_title' => __('lang_v1.add_selling_price_group'), 'icon' => 'price', 'path' => '/selling-price-group',
            'view' => 'product.create', 'create' => 'product.create', 'edit' => 'product.update', 'delete' => 'product.create',
            'query' => fn () => SellingPriceGroup::where('business_id', $this->b())->orderBy('name'), 'search' => ['name', 'description'],
            'row' => fn ($g) => ['title' => $g->name, 'subtitle' => $g->description, 'status' => $this->active($g->is_active)],
            'fields' => fn () => [$this->name(__('lang_v1.name')), $this->note('description', __('lang_v1.description'))],
            'actions' => fn ($g) => [[
                'key' => 'toggle', 'label' => $g->is_active ? __('messages.deactivate') : __('messages.activate'), 'icon' => 'status',
                'call' => fn () => app(SellingPriceGroupController::class)->activateDeactivate($g->id),
            ]],
        ] + $this->through(SellingPriceGroupController::class);
    }

    private function customerGroups(): array
    {
        $types = ['percentage' => __('lang_v1.percentage'), 'selling_price_group' => __('lang_v1.selling_price_group')];
        $groups = fn () => $this->names(SellingPriceGroup::class);

        return [
            'title' => __('lang_v1.customer_groups'), 'add_title' => __('lang_v1.add_customer_group'), 'icon' => 'people', 'path' => '/customer-group',
            'view' => 'customer.view', 'create' => 'customer.create', 'edit' => 'customer.update', 'delete' => 'customer.delete',
            'query' => fn () => CustomerGroup::where('customer_groups.business_id', $this->b())->leftJoin('selling_price_groups as s', 's.id', '=', 'customer_groups.selling_price_group_id')
                ->select('customer_groups.*', 's.name as price_group_name')->orderBy('customer_groups.name'),
            'search' => ['customer_groups.name'],
            'row' => fn ($g) => ['title' => $g->name, 'subtitle' => $g->price_calculation_type == 'selling_price_group' ? $g->price_group_name : (float) $g->amount.'%'],
            'fields' => fn () => [
                $this->name(__('lang_v1.customer_group_name')),
                $this->select('price_calculation_type', __('lang_v1.price_calculation_type'), $types, ['required' => true, 'default' => 'percentage']),
                $this->number('amount', __('lang_v1.calculation_percentage'), ['min' => -100, 'as' => 'percent', 'help' => __('lang_v1.tooltip_calculation_percentage'), 'when' => ['price_calculation_type', ['percentage']]]),
                $this->select('selling_price_group_id', __('lang_v1.selling_price_group'), $groups(), ['required' => true, 'when' => ['price_calculation_type', ['selling_price_group']]]),
            ],
        ] + $this->through(CustomerGroupController::class);
    }

    private function taxRates(): array
    {
        return [
            'title' => __('tax_rate.tax_rates'), 'add_title' => __('tax_rate.add_tax_rate'), 'icon' => 'tax', 'path' => '/tax-rates', 'related' => ['tax-groups'],
            'view' => ['tax_rate.view', 'tax_rate.create'], 'create' => 'tax_rate.create', 'edit' => 'tax_rate.update', 'delete' => 'tax_rate.delete',
            'query' => fn () => TaxRate::where('business_id', $this->b())->where('is_tax_group', 0)->orderBy('name'), 'search' => ['name'],
            'row' => fn ($t) => ['title' => $t->name, 'subtitle' => (float) $t->amount.'%'.($t->for_tax_group ? ' · '.__('lang_v1.for_tax_group_only') : '')],
            'fields' => fn () => [
                $this->name(__('tax_rate.name')), $this->number('amount', __('tax_rate.rate'), ['required' => true, 'as' => 'percent']),
                $this->yesNo('for_tax_group', __('lang_v1.for_tax_group_only'), ['help' => __('lang_v1.for_tax_group_only_help')]),
            ],
        ] + $this->through(TaxRateController::class);
    }

    private function taxGroups(): array
    {
        return [
            'title' => __('tax_rate.tax_groups'), 'icon' => 'tax', 'path' => '/group-taxes',
            'view' => ['tax_rate.view', 'tax_rate.create'], 'create' => 'tax_rate.create', 'edit' => 'tax_rate.update', 'delete' => 'tax_rate.delete',
            'query' => fn () => TaxRate::where('business_id', $this->b())->where('is_tax_group', 1)->with('sub_taxes')->orderBy('name'), 'search' => ['name'],
            'row' => fn ($t) => ['title' => $t->name, 'subtitle' => (float) $t->amount.'% · '.$t->sub_taxes->pluck('name')->implode(' + ')],
            'fields' => fn ($t) => [
                $this->name(__('tax_rate.name')),
                $this->field('choices', 'taxes', __('tax_rate.sub_taxes'), ['required' => true, 'value' => $t ? $t->sub_taxes->pluck('id')->all() : [],
                    'options' => $this->names(TaxRate::class, 'name', fn ($q) => $q->where('is_tax_group', 0))]),
            ],
        ] + $this->through(GroupTaxController::class);
    }

    private function expenseCategories(): array
    {
        return [
            'title' => __('expense.expense_categories'), 'add_title' => __('expense.add_expense_category'), 'icon' => 'category', 'path' => '/expense-categories', 'needs' => 'expenses',
            'view' => ['expense.add', 'expense.edit'], 'create' => ['expense.add', 'expense.edit'], 'edit' => ['expense.add', 'expense.edit'], 'delete' => ['expense.add', 'expense.edit'],
            'query' => fn () => ExpenseCategory::where('expense_categories.business_id', $this->b())->leftJoin('expense_categories as p', 'p.id', '=', 'expense_categories.parent_id')
                ->select('expense_categories.*', 'p.name as parent_name')->orderByRaw('COALESCE(p.name, expense_categories.name), expense_categories.parent_id IS NOT NULL, expense_categories.name'),
            'search' => ['expense_categories.name', 'expense_categories.code'],
            'row' => fn ($c) => ['title' => $c->name, 'subtitle' => implode(' · ', array_filter([$c->parent_name, $c->code]))],
            'fields' => fn ($c) => [
                $this->name(__('expense.category_name')), $this->text('code', __('expense.category_code')),
                $this->select('parent_id', __('category.select_parent_category'), $this->names(ExpenseCategory::class, 'name', fn ($q) => $q->whereNull('parent_id')->when($c, fn ($x) => $x->where('id', '!=', $c->id)))),
            ],
            'form' => fn ($v) => $v + (empty($v['parent_id']) ? [] : ['add_as_sub_cat' => 1]),
        ] + $this->through(ExpenseCategoryController::class);
    }

    private function agents(): array
    {
        $name = fn ($u) => trim(implode(' ', array_filter([$u->surname, $u->first_name, $u->last_name])));

        return [
            'title' => __('lang_v1.sales_commission_agents'), 'add_title' => __('lang_v1.add_sales_commission_agent'), 'icon' => 'people', 'path' => '/sales-commission-agents',
            'view' => ['user.view', 'user.create'], 'create' => 'user.create', 'edit' => 'user.update', 'delete' => 'user.delete',
            'query' => fn () => User::where('business_id', $this->b())->where('is_cmmsn_agnt', 1)->orderBy('first_name'),
            'search' => ['first_name', 'last_name', 'email', 'contact_no'],
            'row' => fn ($u) => ['title' => $name($u), 'subtitle' => implode(' · ', array_filter([(float) $u->cmmsn_percent.'%', $u->contact_no, $u->email]))],
            'fields' => fn () => [
                $this->text('surname', __('business.prefix'), ['help' => __('business.prefix_placeholder')]), $this->text('first_name', __('business.first_name'), ['required' => true]),
                $this->text('last_name', __('business.last_name')), $this->text('email', __('business.email'), ['keyboard' => 'email']),
                $this->text('contact_no', __('lang_v1.contact_no'), ['keyboard' => 'phone']), $this->note('address', __('business.address')),
                $this->number('cmmsn_percent', __('lang_v1.cmmsn_percent'), ['required' => true, 'as' => 'percent']),
            ],
        ] + $this->through(SalesCommissionAgentController::class);
    }

    private function discounts(): array
    {
        $types = ['fixed' => __('lang_v1.fixed'), 'percentage' => __('lang_v1.percentage')];

        return [
            'title' => __('lang_v1.discounts'), 'add_title' => __('lang_v1.add_discount'), 'icon' => 'discount', 'path' => '/discount',
            'view' => 'discount.access', 'create' => 'discount.access', 'edit' => 'discount.access', 'delete' => 'discount.access',
            'query' => fn () => $this->here(Discount::where('discounts.business_id', $this->b())->with(['variations.product.unit', 'variations.product_variation'])
                ->leftJoin('business_locations as l', 'l.id', '=', 'discounts.location_id')->select('discounts.*', 'l.name as location_name'), 'discounts.location_id', true)->orderByDesc('discounts.id'),
            'search' => ['discounts.name'],
            'row' => fn ($d) => [
                'title' => $d->name, 'subtitle' => implode(' · ', array_filter([$d->location_name, $this->api->day($d->starts_at).' – '.$this->api->day($d->ends_at)])),
                'status' => $this->active($d->is_active), 'tag' => $d->discount_type == 'percentage' ? (float) $d->discount_amount.'%' : null,
                'amount' => $d->discount_type == 'percentage' ? null : (float) $d->discount_amount,
            ],
            'fields' => fn ($d) => [
                $this->name(__('unit.name')),
                $this->field('lines', 'products', __('report.products'), ['products' => true, 'location_field' => 'location_id', 'columns' => [],
                    'help' => __('lang_v1.discount_products_help'),
                    'value' => $d ? $d->variations->map(fn ($v) => ['line_id' => null, 'variation_id' => $v->id, 'name' => $v->full_name, 'unit' => null, 'price' => (float) $v->sell_price_inc_tax])->all() : [],
                    'display' => $d ? $d->variations->pluck('full_name')->implode(', ') : null]),
                $this->select('brand_id', __('product.brand'), $this->names(Brands::class)),
                $this->select('category_id', __('product.category'), $this->names(Category::class, 'name', fn ($q) => $q->where('category_type', 'product')->where('parent_id', 0))),
                $this->location(),
                $this->select('discount_type', __('sale.discount_type'), $types, ['required' => true, 'default' => 'percentage']),
                $this->number('discount_amount', __('sale.discount_amount'), ['required' => true, 'min' => 0.0001]),
                $this->number('priority', __('lang_v1.priority'), ['help' => __('lang_v1.discount_priority_help')]),
                $this->field('datetime', 'starts_at', __('lang_v1.starts_at'), ['required' => true, 'default' => now()->startOfDay()]),
                $this->field('datetime', 'ends_at', __('lang_v1.ends_at'), ['required' => true, 'default' => now()->addMonth()->endOfDay()]),
                $this->select('spg', __('lang_v1.selling_price_group'), $this->names(SellingPriceGroup::class)),
                $this->yesNo('applicable_in_cg', __('lang_v1.applicable_in_cg')), $this->yesNo('is_active', __('lang_v1.is_active'), ['default' => true]),
            ],
            'form' => fn ($v) => ['starts_at' => $this->api->when($v['starts_at']), 'ends_at' => $this->api->when($v['ends_at']), 'priority' => (int) ($v['priority'] ?? 0),
                'variation_ids' => array_column($v['products'], 'variation_id'), 'products' => null] + $v,
            'actions' => fn ($d) => $d->is_active ? [] : [[
                'key' => 'activate', 'label' => __('lang_v1.reactivate'), 'icon' => 'status', 'style' => 'primary',
                'call' => fn () => app(DiscountController::class)->activate($d->id),
            ]],
        ] + $this->through(DiscountController::class);
    }

    private function serviceTypes(): array
    {
        $types = ['fixed' => __('lang_v1.fixed'), 'percent' => __('lang_v1.percentage')];

        return [
            'title' => __('lang_v1.types_of_service'), 'add_title' => __('lang_v1.add_type_of_service'), 'icon' => 'service', 'path' => '/types-of-service', 'needs' => 'types_of_service',
            'view' => 'access_types_of_service', 'create' => 'access_types_of_service', 'edit' => 'access_types_of_service', 'delete' => 'access_types_of_service',
            'query' => fn () => TypesOfService::where('business_id', $this->b())->orderBy('name'), 'search' => ['name', 'description'],
            'fields' => function ($t) use ($types) {
                $groups = $this->names(SellingPriceGroup::class);
                $chosen = $t ? (array) $t->location_price_group : [];

                return [
                    $this->name(__('tax_rate.name')), $this->note('description', __('lang_v1.description')),
                    ...collect($this->locations())->map(fn ($name, $id) => $this->select('price_group_'.$id, __('lang_v1.price_group').': '.$name, $groups, ['value' => $chosen[$id] ?? null]))->values()->all(),
                    $this->select('packing_charge_type', __('lang_v1.packing_charge_type'), $types, ['required' => true, 'default' => 'fixed']),
                    $this->number('packing_charge', __('lang_v1.packing_charge')),
                    $this->yesNo('enable_custom_fields', __('lang_v1.enable_custom_fields'), ['help' => __('lang_v1.types_of_service_custom_field_help')]),
                ];
            },
            'form' => function ($v, $t) {
                $groups = $t ? (array) $t->location_price_group : [];
                foreach (array_keys($this->locations()) as $id) {
                    $groups[$id] = $v['price_group_'.$id] ?? null;
                }

                return $v + ['location_price_group' => $groups];
            },
        ] + $this->through(TypesOfServiceController::class);
    }

    private function tables(): array
    {
        return [
            'title' => __('restaurant.tables'), 'add_title' => __('restaurant.add_table'), 'icon' => 'table', 'path' => '/modules/tables', 'needs' => 'tables',
            'view' => 'access_tables', 'create' => 'access_tables', 'edit' => 'access_tables', 'delete' => 'access_tables',
            'query' => fn () => $this->here(ResTable::where('res_tables.business_id', $this->b())->join('business_locations as l', 'l.id', '=', 'res_tables.location_id')
                ->select('res_tables.*', 'l.name as location_name'), 'res_tables.location_id')->orderBy('res_tables.name'),
            'search' => ['res_tables.name'],
            'row' => fn ($t) => ['title' => $t->name, 'subtitle' => implode(' · ', array_filter([$t->location_name, $t->description]))],
            'fields' => fn ($t) => [
                $this->location(['readonly' => (bool) $t]), $this->name(__('restaurant.table_name')), $this->text('description', __('restaurant.short_description')),
            ],
        ] + $this->through(TableController::class);
    }

    private function modifiers(): array
    {
        return [
            'title' => __('restaurant.modifier_sets'), 'add_title' => __('restaurant.add_modifier'), 'icon' => 'variation', 'path' => '/modules/modifiers', 'needs' => 'modifiers',
            'view' => ['product.view', 'product.create'], 'create' => 'product.create', 'edit' => 'product.update', 'delete' => 'product.delete',
            'query' => fn () => Product::where('business_id', $this->b())->where('type', 'modifier')->with(['variations', 'modifier_products'])->orderBy('name'), 'search' => ['name'],
            'row' => fn ($p) => ['title' => $p->name, 'subtitle' => $p->variations->pluck('name')->implode(', ')],
            'detail' => fn ($p) => [
                $this->table(__('restaurant.modifiers'), $p->variations->map(fn ($v) => ['title' => $v->name, 'value' => (float) $v->default_sell_price])),
                $this->table(__('sale.products'), $p->modifier_products->map(fn ($x) => ['title' => $x->name])),
            ],
            'fields' => fn ($p) => [
                $this->name(__('restaurant.modifier_set')),
                $this->field('lines', 'rows', __('restaurant.modifiers'), ['required' => true, 'keep' => true,
                    'columns' => [$this->text('name', __('restaurant.modifier'), ['required' => true]), $this->number('price', __('lang_v1.price'), ['required' => true])],
                    'value' => $p ? $p->variations->map(fn ($v) => ['line_id' => $v->id, 'name' => $v->name, 'price' => (float) $v->default_sell_price])->all() : []]),
            ],
            'form' => function ($v, $p) {
                $own = $p ? $p->variations->pluck('id') : collect();
                [$old, $new] = collect($v['rows'])->partition(fn ($r) => $own->contains($r['line_id']));

                return ['name' => $v['name'], 'modifier_name' => $new->pluck('name')->values()->all(), 'modifier_price' => $new->pluck('price')->values()->all(),
                    'modifier_name_edit' => $old->pluck('name', 'line_id')->all(), 'modifier_price_edit' => $old->pluck('price', 'line_id')->all()];
            },
            'store' => [ModifierSetsController::class, 'store'],
            'update' => fn ($request, $id) => app(ModifierSetsController::class)->update($id, $request),
            'destroy' => fn ($request, $id) => app(ModifierSetsController::class)->destroy($id, $request),
        ];
    }
}
