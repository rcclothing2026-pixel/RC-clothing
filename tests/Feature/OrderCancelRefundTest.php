<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ReturnRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\StockKeeping\OrderCancel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Cancelling, refunding and taking back an order: the money goes back once, each piece returns to
 * stock once, and what a gateway did not answer is never guessed.
 */
class OrderCancelRefundTest extends TestCase
{
    use RefreshDatabase;

    private const SNAPP = 'https://snap.test/api/online/payment/v1/';

    protected function setUp(): void
    {
        parent::setUp();
        config(['stockkeeping.enabled' => true, 'stockkeeping.base_url' => 'https://stoqs.test', 'stockkeeping.api_key' => 'k', 'scout.driver' => null]);
        Http::preventStrayRequests();
        Setting::put('stockkeeping.features', ['sale_returns']);
        Cache::flush();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    /** A paid order of $qty pieces; the shop has 10 left. */
    private function order(int $qty = 1): Order
    {
        $p = Product::create(['name' => 'کت', 'slug' => 'coat', 'price' => 1000, 'stockkeeping_id' => '11', 'is_active' => true]);
        $v = ProductVariant::create(['product_id' => $p->id, 'sku' => '1001', 'size' => 'M', 'stock_qty' => 10, 'is_active' => true, 'stockkeeping_variant_id' => 11]);
        $o = Order::create(['number' => 'T-1', 'status' => 'paid', 'subtotal' => 1, 'shipping_cost' => 0, 'discount' => 0, 'total' => 1,
            'customer_name' => 'x', 'customer_phone' => '09120000000', 'paid_at' => now()]);
        OrderItem::create(['order_id' => $o->id, 'product_id' => $p->id, 'product_variant_id' => $v->id, 'name' => 'x', 'size' => 'M', 'sku' => '1001',
            'stockkeeping_variant_id' => 11, 'unit_price' => 1, 'quantity' => $qty, 'line_total' => $qty]);
        PaymentMethod::updateOrCreate(['key' => 'snapppay'], ['label' => 'snapp', 'is_active' => true,
            'config' => ['base_url' => 'https://snap.test', 'client_id' => 'c', 'client_secret' => 's', 'username' => 'u', 'password' => 'p']]);
        Payment::create(['order_id' => $o->id, 'gateway' => 'snapppay', 'amount' => 1, 'authority' => 'TOK', 'status' => 'paid']);

        return $o->fresh();
    }

    /** The gateway answers each refund with the next of $answers; StoqS takes everything. */
    private function gateway(array $answers): \ArrayObject
    {
        $asked = new \ArrayObject;
        Http::fake([
            self::SNAPP.'revert' => function () use (&$answers, $asked) {
                $asked[] = 1;
                $a = array_shift($answers);

                return $a instanceof \Closure ? $a() : $a;
            },
            'https://snap.test/*' => Http::response(['access_token' => 't']),
            // Racket Club asks StoqS for its features now and then on a page view.
            '*' => Http::response(['ok' => true, 'features' => ['sale_returns']], 201),
        ]);

        return $asked;
    }

    private function refund(Order $o, array $with = []): \Illuminate\Testing\TestResponse
    {
        session()->forget(['success', 'error']);

        return $this->post(route('admin.orders.refund', $o), $with);
    }

    private function setStatus(Order $o, string $status): \Illuminate\Testing\TestResponse
    {
        session()->forget(['success', 'error']);

        return $this->patch(route('admin.orders.status', $o), ['status' => $status]);
    }

    private function state(Order $o): array
    {
        return [$o->fresh()->status, $o->payment()->first()->status, (int) ProductVariant::where('sku', '1001')->value('stock_qty')];
    }

    private function returnsSent(): int
    {
        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), 'sales/returns'))->count();
    }

    public function test_a_refund_cancels_the_order_whatever_it_became_meanwhile(): void
    {
        $o = $this->order();
        $this->gateway([function () use ($o) {
            Order::whereKey($o->id)->update(['status' => 'shipped']);

            return Http::response(['successful' => true]);
        }]);
        $this->refund($o)->assertSessionHas('success');

        $this->assertSame(['canceled', 'refunded', 11], $this->state($o));
        $this->assertSame(1, $this->returnsSent());
    }

    public function test_the_money_goes_back_once(): void
    {
        $o = $this->order();
        $asked = $this->gateway([Http::response(['successful' => true]), Http::response(['successful' => true])]);
        $this->refund($o)->assertSessionHas('success');
        $this->setStatus($o, 'processing')->assertSessionHas('error');
        $this->refund($o)->assertSessionHas('error');
        Order::whereKey($o->id)->update(['status' => 'processing']);   // brought back some other way
        $this->refund($o)->assertSessionHas('error');

        $this->assertCount(1, $asked);
    }

    public function test_no_answer_is_not_a_refusal_and_staff_say_what_the_panel_shows(): void
    {
        $o = $this->order();
        $asked = $this->gateway([fn () => throw new ConnectionException('timed out'), Http::response('', 502), Http::response(['successful' => false])]);
        $this->refund($o)->assertSessionHas('error');
        $this->assertSame(['paid', 'paid', 10], $this->state($o));
        $this->get(route('admin.orders.show', $o))->assertOk()->assertSee('مبلغ برگشته است؛ ثبت شود')->assertDontSee('بازپرداخت و لغو</button>', false);

        $this->refund($o)->assertSessionHas('error');
        $this->assertCount(1, $asked, 'not asked again without looking');
        $this->refund($o, ['checked' => 'not_returned'])->assertSessionHas('error');
        $this->assertCount(2, $asked);
        $this->refund($o, ['checked' => 'not_returned'])->assertSessionHas('error');
        $this->get(route('admin.orders.show', $o))->assertSee('بازپرداخت و لغو</button>', false);   // a plain refusal: the usual button again

        $this->assertSame(['paid', 'paid', 10], $this->state($o));
    }

    public function test_a_refund_seen_in_the_panel_is_recorded_without_asking_again(): void
    {
        $o = $this->order();
        $asked = $this->gateway([fn () => throw new ConnectionException('timed out')]);
        $this->refund($o)->assertSessionHas('error');
        $this->refund($o, ['checked' => 'returned'])->assertSessionHas('success');

        $this->assertCount(1, $asked);
        $this->assertSame(['canceled', 'refunded', 11], $this->state($o));
        $this->assertArrayNotHasKey('refund_unclear_at', $o->payment()->first()->meta);
    }

    public function test_returned_from_an_old_page_never_asks_the_gateway(): void
    {
        $o = $this->order();
        $asked = $this->gateway([fn () => throw new ConnectionException('timed out'), Http::response(['successful' => false]), Http::response(['successful' => true])]);
        $this->refund($o);
        $this->refund($o, ['checked' => 'not_returned'])->assertSessionHas('error');   // refused: no longer unclear
        $this->refund($o, ['checked' => 'returned'])->assertSessionHas('success');     // a page opened before that

        $this->assertCount(2, $asked);
        $this->assertSame(['canceled', 'refunded', 11], $this->state($o));
    }

    public function test_an_order_cancelled_first_can_still_be_refunded_and_its_stock_returns_once(): void
    {
        $o = $this->order();
        $asked = $this->gateway([Http::response(['successful' => true])]);
        $this->setStatus($o, 'canceled')->assertSessionHas('success');
        $this->get(route('admin.orders.show', $o))->assertOk()->assertSee('برگشت مبلغ آن اینجا ثبت نشده است')->assertDontSee('بازپرداخت و لغو</button>', false);
        $this->refund($o)->assertSessionHas('error');   // staff may have given it back in the panel: look first
        $this->assertCount(0, $asked);
        $this->refund($o, ['checked' => 'not_returned'])->assertSessionHas('success');

        $this->assertCount(1, $asked);
        $this->assertSame(['canceled', 'refunded', 11], $this->state($o));
        $this->assertSame(1, $this->returnsSent());
    }

    public function test_a_refund_made_by_hand_after_a_refusal_is_recorded_not_paid_again(): void
    {
        $o = $this->order();
        $asked = $this->gateway([Http::response(['successful' => false]), Http::response(['successful' => true])]);
        $this->refund($o)->assertSessionHas('error');
        $this->setStatus($o, 'canceled')->assertSessionHas('success');
        $this->refund($o, ['checked' => 'returned'])->assertSessionHas('success');
        $this->refund($o, ['checked' => 'not_returned'])->assertSessionHas('error');

        $this->assertCount(1, $asked);
        $this->assertSame(['canceled', 'refunded', 11], $this->state($o));
    }

    public function test_a_gateway_without_refunds_is_never_reported_as_done(): void
    {
        $o = $this->order();
        $asked = $this->gateway([]);
        $o->payment->update(['gateway' => 'zarinpal']);
        PaymentMethod::updateOrCreate(['key' => 'zarinpal'], ['label' => 'z', 'is_active' => true, 'config' => ['merchant_id' => 'm']]);
        $this->setStatus($o, 'canceled');
        $this->refund($o, ['checked' => 'not_returned'])->assertSessionHas('error');
        $this->assertSame(['canceled', 'paid', 11], $this->state($o));
        $this->refund($o, ['checked' => 'returned'])->assertSessionHas('success');
        $this->assertSame(['canceled', 'refunded', 11], $this->state($o));
        $this->assertCount(0, $asked);
    }

    public function test_an_order_with_money_in_does_not_go_back_to_unpaid(): void
    {
        $o = $this->order();
        $this->gateway([]);
        foreach (['pending', 'failed'] as $to) {
            $this->setStatus($o, $to)->assertSessionHas('error');
        }
        $this->setStatus($o, 'canceled')->assertSessionHas('success');
        $this->assertSame(['canceled', 'paid', 11], $this->state($o));
        $this->assertSame(1, $this->returnsSent());
    }

    public function test_an_order_only_marked_paid_by_hand_adds_no_stock_when_cancelled(): void
    {
        $o = $this->order();
        $this->gateway([]);
        $o->update(['paid_at' => null, 'status' => 'pending']);
        foreach (['paid', 'pending', 'paid', 'canceled', 'paid', 'canceled'] as $to) {
            $this->setStatus($o, $to)->assertSessionHas('success');
        }
        $this->assertSame(10, $this->state($o)[2], 'nothing was taken, so nothing comes back');
    }

    public function test_a_cancelled_paid_order_stays_cancelled(): void
    {
        $o = $this->order();
        $this->gateway([]);
        $this->setStatus($o, 'canceled');
        $this->setStatus($o, 'processing')->assertSessionHas('error');
        $this->post(route('admin.orders.bulk'), ['status' => 'shipped', 'ids' => [$o->id]]);
        $this->setStatus($o, 'canceled')->assertSessionHas('success');

        $this->assertSame(['canceled', 'paid', 11], $this->state($o));
        $this->assertSame(1, $this->returnsSent());
    }

    public function test_a_cancelled_unpaid_order_can_be_opened_again(): void
    {
        $o = $this->order();
        $this->gateway([]);
        $o->update(['status' => 'canceled', 'paid_at' => null]);
        $this->setStatus($o, 'pending')->assertSessionHas('success');

        $this->assertSame('pending', $o->fresh()->status);
    }

    public function test_pieces_a_return_brought_back_are_not_returned_again(): void
    {
        $o = $this->order(3);
        $this->gateway([]);
        $return = fn (int $qty) => ReturnRequest::create(['order_id' => $o->id, 'status' => 'requested', 'reason' => 't',
            'items' => [['product_variant_id' => $o->items->first()->product_variant_id, 'sku' => '1001', 'stockkeeping_variant_id' => 11, 'quantity' => $qty, 'name' => 'x']]]);
        [$first, $late] = [$return(1), $return(1)];
        $this->patch(route('admin.returns.update', $first), ['status' => 'received']);
        $this->assertSame(11, $this->state($o)[2]);
        $this->setStatus($o, 'canceled');
        $this->assertSame(13, $this->state($o)[2], 'the two that were still out');
        $this->patch(route('admin.returns.update', $late), ['status' => 'received']);

        $this->assertSame(13, $this->state($o)[2], 'the cancel already put them back');
        $this->assertSame('received', $late->fresh()->status);
    }

    public function test_a_change_that_lost_to_another_says_so(): void
    {
        $o = $this->order();
        $this->gateway([]);
        Order::whereKey($o->id)->update(['status' => 'shipped']);

        $this->assertFalse(OrderCancel::move($o, 'processing'));   // this page was opened while it was «paid»
        $this->assertNotSame('', OrderCancel::refusal($o, 'processing'));
        $this->assertSame('shipped', $o->fresh()->status);
    }

    public function test_money_already_returned_is_recorded_without_the_gateway_being_set_up(): void
    {
        $o = $this->order();
        $asked = $this->gateway([]);
        $this->setStatus($o, 'canceled');
        PaymentMethod::query()->update(['config' => []]);
        $this->refund($o, ['checked' => 'returned'])->assertSessionHas('success');
        $this->assertSame(['canceled', 'refunded', 11], $this->state($o));
        $this->assertCount(0, $asked);
    }

    public function test_a_return_on_an_order_only_marked_paid_by_hand_adds_no_stock(): void
    {
        $o = $this->order();
        $this->gateway([]);
        $o->update(['paid_at' => null]);
        $it = $o->items()->first();
        $ret = \App\Models\ReturnRequest::create(['order_id' => $o->id, 'status' => 'requested', 'reason' => 't',
            'items' => [['product_variant_id' => $it->product_variant_id, 'sku' => $it->sku, 'quantity' => 1, 'name' => 'x']]]);
        $this->assertTrue(\App\Services\StockKeeping\OrderCancel::receive($ret));
        $this->assertSame(10, $this->state($o)[2]);
    }
}
