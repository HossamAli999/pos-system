<?php

namespace Tests\Feature;

use App\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * The spreadsheet imports (opening stock, products, sales) keep the rules of
 * the forms they stand in for: no negative quantities or prices, only the
 * user's own locations, only this business's locations and files.
 */
class ImportsTest extends TestCase
{
    use UsesDemoBusiness;

    private int $other_location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
        $this->other_location = DB::table('business_locations')->insertGetId([
            'business_id' => $this->business_id, 'name' => 'Second branch', 'country' => 'EG', 'state' => 'C', 'city' => 'C',
            'zip_code' => '1', 'invoice_scheme_id' => 1, 'invoice_layout_id' => 1, 'sale_invoice_layout_id' => 1,
            'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        Permission::findOrCreate('location.'.$this->other_location, 'web');
    }

    private function sheet(array $rows, string $name = 'import.xlsx'): UploadedFile
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray($rows, null, 'A1', true);
        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, $name, null, null, true);
    }

    /** A user with the import permissions, limited to the business's first location. */
    private function limitedUser(): User
    {
        $role = Role::create(['name' => 'Importer#'.$this->business_id, 'business_id' => $this->business_id, 'guard_name' => 'web']);
        $role->givePermissionTo(['product.create', 'product.opening_stock', 'product.view', 'sell.create', 'sell.view']);
        $user = User::create(['surname' => '', 'first_name' => 'imp', 'last_name' => '', 'username' => 'importer_test',
            'email' => 'importer@example.invalid', 'password' => bcrypt('x'), 'business_id' => $this->business_id, 'language' => 'en',
            'allow_login' => 1, 'status' => 'active', 'user_type' => 'user']);
        $user->assignRole($role);
        $user->givePermissionTo(Permission::findOrCreate('location.'.$this->location_id, 'web'));
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function openingStockRows(string $location, $quantity, $cost = 10): array
    {
        return [['PRODUCT SKU', 'LOCATION NAME', 'QUANTITY', 'UNIT COST (BEFORE TAX)', 'LOT NUMBER', 'EXPIRY DATE'],
            ['AS0001', $location, $quantity, $cost, '', '']];
    }

    private function openingStockCount(): int
    {
        return DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'opening_stock')->count();
    }

    public function test_opening_stock_import_refuses_negative_numbers_and_other_locations()
    {
        $before = $this->openingStockCount();
        $shop = DB::table('business_locations')->where('id', $this->location_id)->value('name');

        foreach ([[$shop, -5, 10], [$shop, 5, -10], [$shop, 5, 'abc']] as [$location, $qty, $cost]) {
            $this->post('/import-opening-stock/store', ['products_csv' => $this->sheet($this->openingStockRows($location, $qty, $cost))]);
            $this->assertSame($before, $this->openingStockCount(), "refused: quantity $qty, cost $cost");
        }

        // a user limited to the first location may not stock the second
        $this->actingAs($this->limitedUser());
        $this->post('/import-opening-stock/store', ['products_csv' => $this->sheet($this->openingStockRows('Second branch', 5))]);
        $this->assertSame($before, $this->openingStockCount(), 'refused: a location the user may not use');
        $this->post('/import-opening-stock/store', ['products_csv' => $this->sheet($this->openingStockRows($shop, 5))]);
        $this->assertSame($before + 1, $this->openingStockCount(), 'their own location is fine');
    }

    public function test_product_import_refuses_negative_prices_and_other_locations()
    {
        $header = ['NAME', 'BRAND', 'UNIT', 'CATEGORY', 'SUB-CATEGORY', 'SKU', 'BARCODE TYPE', 'MANAGE STOCK', 'ALERT QUANTITY', 'EXPIRES IN',
            'EXPIRY PERIOD UNIT', 'APPLICABLE TAX', 'Selling Price Tax Type', 'PRODUCT TYPE', 'VARIATION NAME', 'VARIATION VALUES', 'VARIATION SKUs',
            'PURCHASE PRICE (Including tax)', 'PURCHASE PRICE (Excluding tax)', 'PROFIT MARGIN', 'SELLING PRICE', 'OPENING STOCK', 'LOCATION'];
        $header = array_pad($header, 37, '');
        $unit = DB::table('units')->where('business_id', $this->business_id)->value('actual_name');
        $row = fn ($sku, $price, $stock, $location, $image = '') => ['Imported '.$sku, '', $unit, '', '', $sku, 'C128', 1, '', '', '', '', 'exclusive', 'single',
            '', '', '', '', 10, 25, $price, $stock, $location, '', 0, '', '', '', '', $image, '', '', '', '', '', '', ''];
        $count = fn ($sku) => DB::table('products')->where('business_id', $this->business_id)->where('sku', $sku)->count();

        $this->post('/import-products/store', ['products_csv' => $this->sheet([$header, $row('IMPNEG1', -20, '', '')])]);
        $this->assertSame(0, $count('IMPNEG1'), 'refused: a negative selling price');
        $this->post('/import-products/store', ['products_csv' => $this->sheet([$header, $row('IMPNEG2', 20, -3, '')])]);
        $this->assertSame(0, $count('IMPNEG2'), 'refused: negative opening stock');

        // the image: a picture name or a public picture link, never a path out of the folder or an internal address
        foreach (['IMPIMG1' => 'http://127.0.0.1/shell.php', 'IMPIMG2' => 'http://169.254.169.254/latest/x.png', 'IMPIMG3' => '../../../.env'] as $sku => $image) {
            $this->post('/import-products/store', ['products_csv' => $this->sheet([$header, $row($sku, 20, '', '', $image)])]);
            $this->assertSame(0, $count($sku), "refused image: $image");
        }
        $this->post('/import-products/store', ['products_csv' => $this->sheet([$header, $row('IMPIMG4', 20, '', '', '../photos/item.png')])]);
        $this->assertSame('item.png', DB::table('products')->where('business_id', $this->business_id)->where('sku', 'IMPIMG4')->value('image'));

        $this->actingAs($this->limitedUser());
        $this->post('/import-products/store', ['products_csv' => $this->sheet([$header, $row('IMPLOC1', 20, 3, 'Second branch')])]);
        $this->assertSame(0, $count('IMPLOC1'), 'refused: opening stock at a location the user may not use');
        $this->post('/import-products/store', ['products_csv' => $this->sheet([$header, $row('IMPOK1', 20, 3, '')])]);
        $this->assertSame(1, $count('IMPOK1'), 'a valid row is imported');
        $this->assertSame((string) $this->location_id, (string) DB::table('transactions')->where('type', 'opening_stock')
            ->where('opening_stock_product_id', DB::table('products')->where('sku', 'IMPOK1')->value('id'))->value('location_id'),
            'with no location given, the stock goes to a location the user may use');
    }

    private function salesFile(): string
    {
        $rows = [['Invoice No.', 'Customer name', 'Customer Phone number', 'Customer Email', 'Sale Date', 'Product name', 'Product SKU', 'Quantity', 'Unit Price'],
            ['IMP-1', 'Walk-In Customer', '0100000001', '', now()->format('Y-m-d H:i:s'), '', 'AS0028', 1, 15]];
        $html = $this->post('/import-sales/preview', ['sales' => $this->sheet($rows, 'sales.xlsx')])->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="file_name" type="hidden" value="([^"]+)"/', $html);
        preg_match('/name="file_name" type="hidden" value="([^"]+)"/', $html, $m);

        return html_entity_decode($m[1]);
    }

    private function importSales(string $file, $location): void
    {
        $this->post('/import-sales', ['file_name' => $file, 'location_id' => $location, 'group_by' => 0,
            'import_fields' => ['invoice_no', 'customer_name', 'customer_phone_number', 'customer_email', 'date', 'product', 'sku', 'quantity', 'unit_price']]);
    }

    private function importedSales(): int
    {
        return DB::table('transactions')->where('type', 'sell')->whereNotNull('import_batch')->where('invoice_no', 'IMP-1')->count();
    }

    public function test_sales_import_takes_only_this_business_locations_and_its_own_files()
    {
        $file = $this->salesFile();
        $foreign = DB::table('business_locations')->where('business_id', '!=', $this->business_id)->value('id');

        $this->importSales($file, $foreign);
        $this->assertSame(0, $this->importedSales(), "refused: another business's location");
        $this->assertSame(0, DB::table('transactions')->where('location_id', $foreign)->where('invoice_no', 'IMP-1')->count());

        // a file that this preview did not upload: neither read nor deleted (a failed
        // import removes its file, so a name outside uploads/temp could delete any file)
        $decoy = public_path('uploads/import_decoy_test.xlsx');
        copy(public_path('files/import_sales_template.xlsx'), $decoy);
        try {
            foreach (['../import_decoy_test.xlsx', '../../uploads/import_decoy_test.xlsx'] as $name) {
                $this->importSales($name, $this->location_id);
                $this->assertSame(0, $this->importedSales(), "refused: $name");
                $this->assertFileExists($decoy, "not deleted: $name");
            }
        } finally {
            @unlink($decoy);
        }

        $this->importSales($this->salesFile(), $this->location_id);
        $this->assertSame(1, $this->importedSales(), 'the uploaded file at an own location is imported');
    }

    private function contactRows(array ...$rows): array
    {
        $header = ['CONTACT TYPE', 'PREFIX', 'FIRST NAME', 'MIDDLE NAME', 'LAST NAME', 'BUSINESS NAME', 'CONTACT ID', 'TAX NUMBER', 'OPENING BALANCE',
            'PAY TERM', 'PAY TERM PERIOD', 'CREDIT LIMIT', 'EMAIL', 'MOBILE', 'ALT', 'LANDLINE', 'CITY', 'STATE', 'COUNTRY', 'ADDRESS 1', 'ADDRESS 2',
            'ZIP', 'DOB', 'CF1', 'CF2', 'CF3', 'CF4'];
        $out = [$header];
        foreach ($rows as $row) {
            // type, name, contact id, opening balance, credit limit, dob
            [$type, $name, $code, $opening, $credit, $dob] = $row + ['', '', '', '', '', ''];
            $out[] = [$type, '', $name, '', '', '', $code, '', $opening, 30, 'days', $credit, '', '0100'.rand(1000000, 9999999),
                '', '', '', '', '', '', '', '', $dob, '', '', '', ''];
        }

        return $out;
    }

    private function contactCount(string $name): int
    {
        return DB::table('contacts')->where('business_id', $this->business_id)->where('first_name', $name)->count();
    }

    public function test_contact_import_checks_numbers_dates_codes_and_the_type_the_user_may_add()
    {
        foreach ([
            'a text opening balance' => ['customer', 'ImpBal', '', 'abc'],
            'a text credit limit' => ['customer', 'ImpCredit', '', '', 'lots'],
            'a negative credit limit' => ['customer', 'ImpCreditNeg', '', '', -5],
            'an invalid birth date' => ['customer', 'ImpDob', '', '', '', 'not-a-date'],
        ] as $case => $row) {
            $response = $this->post('/contacts/import', ['contacts_csv' => $this->sheet($this->contactRows($row))]);
            $this->assertSame(0, $this->contactCount($row[1]), "refused: $case");
            $this->assertStringNotContainsString('SQLSTATE', (string) json_encode(session('notification')), "no database error shown: $case");
        }

        // one code twice in the same file
        $this->post('/contacts/import', ['contacts_csv' => $this->sheet($this->contactRows(['customer', 'ImpDup', 'IMPDUP-1'], ['customer', 'ImpDup', 'IMPDUP-1']))]);
        $this->assertSame(0, $this->contactCount('ImpDup'), 'refused: a contact code repeated in the file');

        // a user who may add customers only does not add suppliers, by import or by form
        $role = Role::create(['name' => 'CustomersOnly#'.$this->business_id, 'business_id' => $this->business_id, 'guard_name' => 'web']);
        $role->givePermissionTo(['customer.create', 'customer.view']);
        $user = User::create(['surname' => '', 'first_name' => 'co', 'last_name' => '', 'username' => 'customers_only_test',
            'email' => 'co@example.invalid', 'password' => bcrypt('x'), 'business_id' => $this->business_id, 'language' => 'en',
            'allow_login' => 1, 'status' => 'active', 'user_type' => 'user']);
        $user->assignRole($role);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($user);

        $this->post('/contacts/import', ['contacts_csv' => $this->sheet($this->contactRows(['supplier', 'ImpSupplier']))]);
        $this->assertSame(0, $this->contactCount('ImpSupplier'), 'refused: importing a supplier');
        $this->post('/contacts', ['type' => 'supplier', 'first_name' => 'FormSupplier', 'mobile' => '01000000009', 'pay_term_number' => 30, 'pay_term_type' => 'days'])
            ->assertForbidden();
        $this->assertSame(0, $this->contactCount('FormSupplier'), 'refused: adding a supplier by form');

        $this->post('/contacts/import', ['contacts_csv' => $this->sheet($this->contactRows(['customer', 'ImpCustomer', '', 100, 500, '1990-05-01']))]);
        $this->assertSame(1, $this->contactCount('ImpCustomer'), 'a customer is imported');
    }

    public function test_purchase_product_import_needs_the_permission_and_finds_this_business_sku()
    {
        // a product of this business whose SKU another business also uses (with an older variation)
        $foreign_sku = DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('p.business_id', '!=', $this->business_id)->orderBy('v.id')->value('v.sub_sku');
        $unit = DB::table('units')->where('business_id', $this->business_id)->value('id');
        $product = DB::table('products')->insertGetId(['name' => 'Shared SKU product', 'business_id' => $this->business_id, 'type' => 'single',
            'unit_id' => $unit, 'tax_type' => 'exclusive', 'enable_stock' => 1, 'sku' => $foreign_sku, 'barcode_type' => 'C128',
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $pv = DB::table('product_variations')->insertGetId(['name' => 'DUMMY', 'product_id' => $product, 'is_dummy' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('variations')->insert(['name' => 'DUMMY', 'product_id' => $product, 'sub_sku' => $foreign_sku, 'product_variation_id' => $pv,
            'default_purchase_price' => 7, 'dpp_inc_tax' => 7, 'profit_percent' => 0, 'default_sell_price' => 9, 'sell_price_inc_tax' => 9,
            'created_at' => now(), 'updated_at' => now()]);

        $file = fn () => $this->sheet([['SKU', 'PURCHASE QUANTITY', 'UNIT COST', 'DISCOUNT', 'TAX', 'LOT', 'MFG', 'EXP'], [$foreign_sku, 3, 7, '', '', '', '', '']]);
        $response = $this->post('/import-purchase-products', ['file' => $file(), 'location_id' => $this->location_id, 'row_count' => 0])->json();
        $this->assertTrue($response['success'], 'found: '.($response['msg'] ?? ''));
        $this->assertStringContainsString('Shared SKU product', $response['html']);
        $this->assertSame(__('lang_v1.imported'), $response['msg']);

        $this->post('/import-purchase-products', ['file' => $this->sheet([['SKU', 'QTY'], [$foreign_sku, '']]), 'location_id' => $this->location_id, 'row_count' => 0])
            ->assertJson(['success' => false]);

        $this->actingAs($this->limitedUser()); // no purchase permission
        $this->post('/import-purchase-products', ['file' => $file(), 'location_id' => $this->location_id, 'row_count' => 0])->assertForbidden();
    }
}
