<?php

namespace Nosh\OmniConnect\Tests;

use Illuminate\Support\Facades\Log;
use Nosh\OmniConnect\Contracts\IncomingOrderHandler;
use Nosh\OmniConnect\Contracts\ResolvesOrderAlias;
use Nosh\OmniConnect\Data\Order;
use Nosh\OmniConnect\Models\OmniConnectOrder;

/** A handler that also names its orders differently (its own order number). */
class AliasingHandler implements IncomingOrderHandler, ResolvesOrderAlias
{
    /** @var array<string, string> our order number => order token */
    public static array $aliases = [];
    public static int $cancelled = 0;
    public static ?string $cancelledToken = null;
    /** @var array<int, array> what the package asked */
    public static array $asked = [];

    public function handle(Order $order): ?string
    {
        return null;
    }

    public function cancelled(Order $order): void
    {
        self::$cancelled++;
        self::$cancelledToken = $order->orderToken;
    }

    public function orderTokenForAlias(string $remoteOrderId, string $remoteId, ?string $tenantId): ?string
    {
        self::$asked[] = [$remoteOrderId, $remoteId, $tenantId];

        return self::$aliases[$remoteOrderId] ?? null;
    }
}

/**
 * After we accept an order under our own order number, the platform addresses
 * later updates to that number (seen live: a cancel for ORD-… was answered 200
 * and dropped). The handler maps it back; nothing else may.
 */
class AliasStatusTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        AliasingHandler::$aliases = [];
        AliasingHandler::$cancelled = 0;
        AliasingHandler::$cancelledToken = null;
        AliasingHandler::$asked = [];
        $this->app->bind(IncomingOrderHandler::class, AliasingHandler::class);
    }

    private function payload(string $token = 'T-1'): array
    {
        return [
            'token'          => $token,
            'code'           => 'AB12',
            'expeditionType' => 'delivery',
            'preOrder'       => true,
            'platformRestaurant' => ['id' => 'fp-vendor-9'],
            'customer'       => ['firstName' => 'Sara', 'lastName' => 'Khan', 'mobilePhone' => '+92 300 1111111'],
            'delivery'       => [
                'address' => [
                    'flatNumber' => 'Flat 4', 'building' => 'Rose Heights', 'number' => '12', 'street' => 'MM Alam Rd',
                    'city' => 'Lahore', 'latitude' => 31.51, 'longitude' => 74.35, 'deliveryInstructions' => 'Ring twice',
                ],
                'expectedDeliveryTime' => '2026-10-08T15:40:00Z',
                'riderPickupTime'      => '2026-10-08T15:20:00Z',
            ],
            'products' => [
                ['id' => 'FP-111', 'remoteCode' => '', 'name' => 'Zinger', 'quantity' => 2, 'paidPrice' => '650.00',
                    'discountAmount' => '50.00', 'variation' => ['name' => 'Large'],
                    'selectedToppings' => [['id' => 'FP-T1', 'name' => 'Cheese', 'quantity' => 1, 'price' => '60.00']]],
            ],
            'discounts' => [
                ['name' => 'Panda Pro', 'amount' => '100.00', 'type' => 'PERCENTAGE', 'sponsor' => 'PLATFORM'],
                ['name' => 'House deal', 'amount' => '50.00', 'sponsor' => 'VENDOR'],
            ],
            'price' => [
                'subTotal' => '1360.00', 'totalNet' => '1180.00', 'grandTotal' => '1310.00',
                'containerCharge' => '20.00', 'riderTip' => '30.00', 'collectFromCustomer' => '1310.00', 'payRestaurant' => '1000.00',
            ],
            'payment' => ['status' => 'pending', 'type' => 'cash'],
        ];
    }

    private function dispatch(string $remoteId = 'POS1', string $token = 'T-1')
    {
        return $this->withHeaders($this->middlewareAuth())
            ->postJson("omniconnect/webhooks/order/{$remoteId}", $this->payload($token));
    }

    private function sendStatus(string $remoteId, string $remoteOrderId, array $body = ['status' => 'ORDER_CANCELLED'])
    {
        return $this->withHeaders($this->middlewareAuth())
            ->putJson("omniconnect/webhooks/remoteId/{$remoteId}/remoteOrder/{$remoteOrderId}/posOrderStatus", $body);
    }

    public function test_a_cancel_addressed_to_our_order_number_cancels_the_order(): void
    {
        $this->dispatch('POS1', 'T-1')->assertStatus(202);
        AliasingHandler::$aliases['ORD-20261217-HAGFPL'] = 'T-1';

        $this->sendStatus('POS1', 'ORD-20261217-HAGFPL')->assertOk();

        $row = OmniConnectOrder::first();
        $this->assertSame('cancelled', $row->status);
        $this->assertNotNull($row->cancelled_at);
        $this->assertSame(1, AliasingHandler::$cancelled);
        $this->assertSame('T-1', AliasingHandler::$cancelledToken);
        $this->assertSame([['ORD-20261217-HAGFPL', 'POS1', null]], AliasingHandler::$asked);
    }

    public function test_our_own_remote_order_id_still_works_and_never_asks_the_app(): void
    {
        $id = $this->dispatch('POS1')->json('remoteResponse.remoteOrderId');

        $this->sendStatus('POS1', $id)->assertOk();

        $this->assertSame('cancelled', OmniConnectOrder::first()->status);
        $this->assertSame(1, AliasingHandler::$cancelled);
        $this->assertSame([], AliasingHandler::$asked);
    }

    public function test_an_alias_cannot_reach_another_vendors_order(): void
    {
        $this->dispatch('POS1', 'T-1')->assertStatus(202);
        // A wrong or hostile mapping: the order exists, but under POS1.
        AliasingHandler::$aliases['ORD-X'] = 'T-1';

        $this->sendStatus('POS2', 'ORD-X')->assertOk();

        $this->assertSame('received', OmniConnectOrder::first()->status);
        $this->assertSame(0, AliasingHandler::$cancelled);
    }

    public function test_a_pickup_addressed_to_our_order_number_is_recorded(): void
    {
        $this->dispatch('POS1', 'T-1')->assertStatus(202);
        AliasingHandler::$aliases['ORD-1'] = 'T-1';

        $this->sendStatus('POS1', 'ORD-1', ['status' => 'ORDER_PICKED_UP'])->assertOk();

        $this->assertSame('picked_up', OmniConnectOrder::first()->status);
        $this->assertSame(0, AliasingHandler::$cancelled);
    }

    public function test_an_update_we_cannot_place_is_logged_with_its_body_and_still_answered_ok(): void
    {
        $this->dispatch('POS1', 'T-1')->assertStatus(202);
        Log::shouldReceive('channel')->andReturnSelf();
        Log::shouldReceive('log')->once()->withArgs(fn ($level, $msg, $ctx) => $level === 'warning'
            && $ctx['remote_order_id'] === 'ORD-UNKNOWN' && $ctx['remote_id'] === 'POS1'
            && ($ctx['body']['status'] ?? null) === 'ORDER_CANCELLED' && ($ctx['body']['message'] ?? null) === 'test cancel');

        $this->sendStatus('POS1', 'ORD-UNKNOWN', ['status' => 'ORDER_CANCELLED', 'message' => 'test cancel'])->assertOk();

        $this->assertSame('received', OmniConnectOrder::first()->status);
        $this->assertSame(0, AliasingHandler::$cancelled);
    }
}
