<?php

namespace Tests\Feature;

use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * Every main page renders for the demo admin: no 500s, no missing views or
 * translation keys blowing up a page. The list (fixtures/pages.txt) is the
 * one the visual review crawls; add a page there when you add one to the menu.
 */
class PagesSmokeTest extends TestCase
{
    use UsesDemoBusiness;

    /**
     * Pages that answer 403 by design: the Dominican "607" sale report is off
     * unless constants.show_report_607 is set (and is not in the menu then).
     * The backup page is tested for real: phpunit.xml makes admin an
     * installation administrator (ADMINISTRATOR_USERNAMES).
     */
    private const ALLOWED_403 = ['reports/sale-report'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
        // POS redirects to "open a register" without one
        $this->openCashRegister();
    }

    public function test_every_main_page_renders()
    {
        $pages = array_filter(array_map('trim', file(__DIR__.'/fixtures/pages.txt')));
        $failures = [];

        foreach ($pages as $page) {
            $response = $this->get('/'.$page);
            $status = $response->getStatusCode();
            $ok = $status == 200 || ($status == 403 && in_array($page, self::ALLOWED_403));
            if (! $ok) {
                $detail = $response->exception ? ' '.get_class($response->exception).': '.mb_substr($response->exception->getMessage(), 0, 200) : '';
                if ($status >= 300 && $status < 400) {
                    $detail = ' -> '.$response->headers->get('Location');
                }
                $failures[] = "/$page: $status$detail";
            }
        }

        $this->assertSame([], $failures, count($failures).' of '.count($pages).' pages failed');
    }
}
