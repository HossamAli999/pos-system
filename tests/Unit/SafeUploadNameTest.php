<?php

namespace Tests\Unit;

use App\Utils\Util;
use Tests\TestCase;

/**
 * Uploads land under public/uploads, which the web server serves directly:
 * nothing it could execute or render as a page may get through.
 */
class SafeUploadNameTest extends TestCase
{
    public function rejected(): array
    {
        return [['shell.php'], ['x.PHP'], ['a.phtml'], ['a.phar'], ['page.html'], ['x.svg'], ['x.js'], ['.htaccess'], ['noext'], ['a.php5']];
    }

    /** @dataProvider rejected */
    public function test_executable_or_page_types_are_rejected($name)
    {
        $this->expectException(\Exception::class);
        Util::safeUploadName($name);
    }

    public function test_safe_names_keep_their_text_and_lose_dangerous_parts()
    {
        $this->assertSame('photo.jpg', Util::safeUploadName('photo.JPG'));
        $this->assertSame('a_php.png', Util::safeUploadName('a.php.png'));
        $this->assertSame('evil.png', Util::safeUploadName('../../evil.png'));
        $this->assertSame('فاتورة مارس.pdf', Util::safeUploadName('فاتورة مارس.pdf'));
    }

    public function test_a_caller_can_narrow_the_allowed_list()
    {
        $this->assertSame('sales.xlsx', Util::safeUploadName('sales.xlsx', ['xlsx', 'csv']));
        $this->expectException(\Exception::class);
        Util::safeUploadName('photo.png', ['xlsx', 'csv']);
    }
}
