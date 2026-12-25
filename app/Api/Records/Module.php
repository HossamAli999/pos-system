<?php

namespace App\Api\Records;

use Illuminate\Support\Carbon;

/**
 * One kind of record the mobile app shows with its general screens (a list,
 * a detail page and a form). What the screens show and which portal
 * controller saves the form is described by an array, see Area for the keys.
 */
class Module
{
    public function __construct(public readonly string $key, private array $def)
    {
    }

    public function get(string $name, $default = null)
    {
        return $this->def[$name] ?? $default;
    }

    /** Whether this user may view, create, edit or delete; an ability that is not described is not there. */
    public function allows(string $ability): bool
    {
        $permissions = $this->def[$ability] ?? null;
        if ($permissions === null || $permissions === false) {
            return false;
        }
        if (! empty($this->def['needs']) && ! in_array($this->def['needs'], (array) session('business.enabled_modules'))) {
            return false;
        }
        if (isset($this->def['on']) && ! ($this->def['on'])()) {
            return false;
        }

        // true: open to everyone once its module is on, as the portal's kitchen screen is
        return $permissions === true || collect((array) $permissions)->contains(fn ($p) => auth()->user()->can($p));
    }

    public function allowsOn(string $ability, $model): bool
    {
        $check = $this->def[$ability.'_if'] ?? null;

        return $this->allows($ability) && ($check === null || $check($model));
    }

    public function query()
    {
        return ($this->def['query'])();
    }

    /** The record, only through the module's own query: its business, its locations, what the user may see. */
    public function find($id)
    {
        $query = $this->query();

        return $query->where($query->getModel()->getTable().'.id', $id)->firstOrFail();
    }

    public function row($m): array
    {
        $row = isset($this->def['row']) ? ($this->def['row'])($m) : ['title' => $m->name, 'subtitle' => $m->description];

        return ['id' => $m->id] + $row + ['subtitle' => null, 'amount' => null, 'status' => null, 'icon' => $this->get('icon')];
    }

    /** The form's fields, filled from the record when there is one. */
    public function fields($m = null): array
    {
        $fields = array_values(array_filter(isset($this->def['fields']) ? ($this->def['fields'])($m) : []));

        return array_map(fn ($f) => self::fill($f, $m), $fields);
    }

    public static function fill(array $f, $m = null): array
    {
        if (isset($f['options'])) {
            $f['options'] = self::options($f['options']);
        }
        if (! array_key_exists('value', $f)) {
            $f['value'] = $m === null ? ($f['default'] ?? null) : $m->{$f['key']};
        }
        unset($f['default']);
        if (! empty($f['help'])) {
            $f['help'] = trim(preg_replace('/\s+/u', ' ', strip_tags(str_replace('<br', ' <br', $f['help']))));
        }
        $v = $f['value'];
        $f['value'] = match (true) {
            $v === null || $v === '' => $f['type'] === 'switch' ? false : null,
            $f['type'] === 'number' => (float) $v,
            $f['type'] === 'switch' => (bool) $v,
            $f['type'] === 'date' => Carbon::parse($v)->format('Y-m-d'),
            $f['type'] === 'datetime' => Carbon::parse($v)->format('Y-m-d H:i'),
            $f['type'] === 'time' => substr((string) $v, 0, 5),
            default => $v,
        };

        return $f;
    }

    private static function options($options): array
    {
        $options = collect($options);
        if ($options->isEmpty() || is_array($options->first())) {
            return $options->values()->all();
        }

        return $options->map(fn ($name, $id) => ['id' => $id, 'name' => (string) $name])->values()->all();
    }

    /**
     * What the app sent for these fields, checked: required ones are there,
     * numbers are numbers, and a choice is one the form offered, so an id of
     * another business never gets through.
     */
    public static function read(array $fields, array $input): array
    {
        $values = [];
        $wrong = [];
        foreach ($fields as $f) {
            $key = $f['key'];
            $v = $input[$key] ?? null;
            $v = is_string($v) ? trim($v) : $v;
            $empty = $v === null || $v === '' || $v === [];
            $shown = empty($f['when']) || in_array((string) self::plain($input[$f['when'][0]] ?? null), array_map('strval', (array) $f['when'][1]), true);
            if (! empty($f['readonly'])) {
                $values[$key] = $f['value'];
                continue;
            }
            if ($empty || ! $shown) {
                if ($shown && ! empty($f['required'])) {
                    $wrong[$key] = __('validation.required', ['attribute' => $f['label']]);
                }
                $values[$key] = $f['type'] === 'switch' ? false : (in_array($f['type'], ['lines', 'texts', 'choices']) ? [] : null);
                continue;
            }
            [$ok, $values[$key]] = self::cast($f, $v);
            if (! $ok) {
                $wrong[$key] = __('validation.'.($f['type'] === 'number' ? 'numeric' : (in_array($f['type'], ['date', 'datetime']) ? 'date' : 'in')), ['attribute' => $f['label']]);
            }
        }
        if (! empty($wrong)) {
            throw \Illuminate\Validation\ValidationException::withMessages($wrong);
        }

        return $values;
    }

    private static function plain($v)
    {
        return is_bool($v) ? (int) $v : (is_array($v) ? '' : $v);
    }

    /** @return array{0: bool, 1: mixed} */
    private static function cast(array $f, $v): array
    {
        switch ($f['type']) {
            case 'number':
                return [is_numeric($v) && ! ((float) $v < ($f['min'] ?? 0)), (float) (is_numeric($v) ? $v : 0)];
            case 'switch':
                return [true, filter_var($v, FILTER_VALIDATE_BOOLEAN)];
            case 'select':
                $found = is_scalar($v) ? collect($f['options'] ?? [])->first(fn ($o) => (string) $o['id'] === (string) $v) : null;

                return [$found !== null, $found['id'] ?? null];
            case 'choices':
                $ids = array_map('strval', array_filter((array) $v, 'is_scalar'));
                $found = collect($f['options'] ?? [])->filter(fn ($o) => in_array((string) $o['id'], $ids, true));

                return [$found->count() === count(array_unique($ids)), $found->pluck('id')->values()->all()];
            case 'date':
            case 'datetime':
                $time = is_string($v) ? strtotime($v) : false;

                return [$time !== false, $time === false ? null : date($f['type'] === 'date' ? 'Y-m-d' : 'Y-m-d H:i', $time)];
            case 'time':
                return [is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) === 1, $v];
            case 'contact':
                $id = is_numeric($v) ? (int) $v : 0;

                return [\App\Contact::where('business_id', auth()->user()->business_id)->whereKey($id)->exists(), $id];
            case 'texts':
                $rows = collect((array) $v)->map(fn ($r) => is_array($r) ? ['id' => $r['id'] ?? null, 'text' => trim((string) ($r['text'] ?? ''))] : ['id' => null, 'text' => trim((string) $r)]);

                return [true, $rows->filter(fn ($r) => $r['text'] !== '')->values()->all()];
            case 'lines':
                return [is_array($v), self::lines($f, (array) $v)];
            default:
                return [is_scalar($v), is_scalar($v) ? (string) $v : null];
        }
    }

    /** Rows of a table field; products must be the business's own. */
    private static function lines(array $f, array $rows): array
    {
        $rows = array_values(array_filter($rows, 'is_array'));
        $out = [];
        foreach ($rows as $row) {
            $line = self::read(array_map(fn ($c) => self::fill($c + ['value' => null]), $f['columns']), $row);
            $line['line_id'] = isset($row['line_id']) && is_numeric($row['line_id']) ? (int) $row['line_id'] : null;
            if (! empty($f['products'])) {
                $line['variation_id'] = (int) ($row['variation_id'] ?? 0);
            }
            $out[] = $line;
        }
        if (! empty($f['products']) && $out) {
            $ids = collect($out)->pluck('variation_id')->unique();
            $variations = \App\Variation::join('products as p', 'p.id', '=', 'variations.product_id')
                ->where('p.business_id', auth()->user()->business_id)->whereIn('variations.id', $ids)
                ->select('variations.*', 'p.enable_stock', 'p.unit_id', 'p.name as product_name', 'p.type as product_type', 'p.tax as tax_id')->get()->keyBy('id');
            if ($variations->count() !== $ids->count()) {
                throw new \App\Exceptions\CrossBusinessReferenceException();
            }
            $out = array_map(fn ($l) => $l + ['variation' => $variations[$l['variation_id']]], $out);
        }

        return $out;
    }

    /** The detail page's sections; without a description of their own, the form's fields read back. */
    public function sections($m): array
    {
        if (isset($this->def['detail'])) {
            $sections = ($this->def['detail'])($m);
        } else {
            $sections = [Area::facts(null, collect($this->fields($m))->map(fn ($f) => [$f['label'], self::shown($f), self::shownAs($f)])->all())];
        }

        return array_values(array_filter($sections, fn ($s) => ! empty($s['rows']) || ! empty($s['lines'])));
    }

    private static function shownAs(array $f): string
    {
        return in_array($f['type'], ['number', 'date', 'datetime', 'switch']) ? ($f['as'] ?? $f['type']) : 'text';
    }

    private static function shown(array $f)
    {
        $v = $f['value'];
        if (array_key_exists('display', $f)) {
            return $f['display'];
        }

        return match ($f['type']) {
            'select' => collect($f['options'])->first(fn ($o) => (string) $o['id'] === (string) self::plain($v))['name'] ?? null,
            'choices' => collect($f['options'])->whereIn('id', (array) $v)->pluck('name')->implode(', '),
            'texts' => collect((array) $v)->pluck('text')->implode(', '),
            'contact' => $f['name'] ?? null,
            'lines' => null,
            default => $v,
        };
    }

    public function actions($m): array
    {
        $actions = isset($this->def['actions']) ? array_values(array_filter(($this->def['actions'])($m))) : [];

        return array_map(function ($a) use ($m) {
            $a['fields'] = array_map(fn ($f) => self::fill($f), array_values(array_filter($a['fields'] ?? [])));

            return $a + ['style' => 'normal', 'icon' => null, 'confirm' => null, 'route' => null];
        }, $actions);
    }
}
