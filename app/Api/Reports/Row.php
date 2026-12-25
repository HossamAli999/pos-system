<?php

namespace App\Api\Reports;

/** One row of a portal table: its cells are HTML made for the page, read here as text and numbers. */
class Row
{
    public function __construct(private array $cells)
    {
    }

    public function raw(string $key)
    {
        return $this->cells[$key] ?? null;
    }

    public function text(string $key): ?string
    {
        $value = $this->raw($key);
        if (! is_scalar($value)) {
            return null;
        }
        $value = preg_replace('/<br\s*\/?>/i', ' ', html_entity_decode((string) $value, ENT_QUOTES));
        $value = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($value), ENT_QUOTES)));

        $value = trim(str_replace('()', '', $value));

        return $value === '' || $value === '--' ? null : $value;
    }

    /** The number behind a formatted amount. */
    public function number(string $key): float
    {
        $value = (string) (is_scalar($this->raw($key)) ? $this->raw($key) : '');
        if (preg_match('/data-orig-value\s*=\s*"([^"]*)"/', $value, $m)) {
            return (float) $m[1];
        }
        if (is_numeric($value)) {
            return (float) $value;
        }
        if (str_contains($value, 'display_currency')) {
            return (float) trim(strip_tags($value));
        }
        $decimal = session('currency')['decimal_separator'] ?? '.';
        $digits = preg_replace('/[^0-9\-'.preg_quote($decimal, '/').']/', '', strip_tags($value));

        return (float) str_replace($decimal, '.', $digits);
    }

    /** A quantity with its unit, as the page shows it. */
    public function quantity(string $key): string
    {
        preg_match('/data-unit\s*=\s*"([^"]*)"/', (string) $this->raw($key), $m);

        return trim(app(\App\Utils\Util::class)->num_f($this->number($key), false, null, true).' '.html_entity_decode($m[1] ?? '', ENT_QUOTES));
    }
}
