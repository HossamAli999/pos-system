<?php

namespace Tests\Feature;

use App\Utils\Util;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\UsesDemoBusiness;
use Tests\TestCase;

/**
 * The pages a customer opens without logging in (invoice, quote, payment):
 * reached only with an unguessable token, and the payment step only for a
 * sale whose payment link is on.
 */
class PublicInvoiceTest extends TestCase
{
    use UsesDemoBusiness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDemoBusiness();
    }

    public function test_tokens_are_random_and_long()
    {
        $tokens = [];
        for ($i = 0; $i < 500; $i++) {
            $tokens[] = (new Util())->generateToken();
        }
        $this->assertCount(500, array_unique($tokens));
        foreach ($tokens as $token) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $token);
        }
    }

    public function test_an_unknown_token_is_a_plain_404()
    {
        auth()->logout();
        $this->get('/invoice/nope')->assertNotFound();
        $this->get('/quote/nope')->assertNotFound();
        $this->get('/pay/nope')->assertNotFound();
    }

    private function payments(int $transaction_id): int
    {
        return DB::table('transaction_payments')->where('transaction_id', $transaction_id)->count();
    }

    public function test_payment_confirmation_needs_the_token_of_a_payable_sale()
    {
        // a final sale with something left to pay
        $sale = DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'sell')->where('status', 'final')->value('id');
        DB::table('transactions')->where('id', $sale)->update(['final_total' => DB::raw('final_total + 50'), 'payment_status' => 'partial']);
        $purchase = DB::table('transactions')->where('business_id', $this->business_id)->where('type', 'purchase')
            ->where('payment_status', '!=', 'paid')->value('id');
        $this->assertNotNull($sale);
        $this->assertNotNull($purchase);

        // the payment link on, the sale shared
        $settings = json_decode(DB::table('business')->where('id', $this->business_id)->value('pos_settings') ?: '{}', true);
        DB::table('business')->where('id', $this->business_id)->update(['pos_settings' => json_encode(array_merge($settings, ['enable_payment_link' => 1, 'stripe_public_key' => 'pk_test_x', 'stripe_secret_key' => 'sk_test_x']))]);
        $link = (new \App\Utils\TransactionUtil())->getInvoicePaymentLink($sale, $this->business_id);
        $token = basename(parse_url($link, PHP_URL_PATH));
        auth()->logout();

        $this->get($link)->assertOk()->assertSee('name="token" value="'.$token.'"', false);

        // by id alone, with a wrong token, or for a purchase: refused before any gateway is called
        foreach ([[$sale, []], [$sale, ['token' => 'wrong']], [$purchase, ['token' => $token]]] as [$id, $extra]) {
            $before = $this->payments($id);
            $this->post("/confirm-payment/$id", ['gateway' => 'stripe', 'stripeToken' => 'tok_x'] + $extra)->assertNotFound();
            $this->assertSame($before, $this->payments($id));
        }
    }

    public function test_gateway_amounts_are_whole_minor_units()
    {
        $this->assertSame(1056, Util::gatewayAmount(10.555, 'EGP'));
        $this->assertSame(1999, Util::gatewayAmount(19.99, 'usd'));
        $this->assertSame(1000, Util::gatewayAmount(1000, 'JPY'), 'a currency without cents is sent as is');
    }
}
