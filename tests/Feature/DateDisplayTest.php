<?php

namespace Tests\Feature;

use App\Utils\Util;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Dates are shown in the business's own time zone: Carbon 3 reads a bare
 * timestamp as UTC, which moved every time on screen by the zone's offset.
 */
class DateDisplayTest extends TestCase
{
    private string $zone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->zone = date_default_timezone_get();
        date_default_timezone_set('America/Phoenix');   // UTC-7, no daylight saving
        session(['business' => ['date_format' => 'm/d/Y', 'time_format' => 24]]);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zone);
        parent::tearDown();
    }

    public function test_a_late_evening_time_stays_on_its_day()
    {
        $this->assertSame('07/01/2027 18:00', app(Util::class)->format_date('2027-07-01 18:00:00', true));
        $this->assertSame('07/01/2027', app(Util::class)->format_date('2027-07-01 18:00:00'));

        $d = '2027-07-01 18:00:00';
        $this->assertSame('07/01/2027', trim(Blade::render('{{ @format_date($d) }}', compact('d'))));
        $this->assertSame('18:00', trim(Blade::render('{{ @format_time($d) }}', compact('d'))));
        $this->assertSame('07/01/2027 18:00', trim(Blade::render('{{ @format_datetime($d) }}', compact('d'))));
    }
}
