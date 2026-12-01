<?php

namespace Nosh\OmniConnect\Tests;

use Nosh\OmniConnect\Data\Credentials;
use Nosh\OmniConnect\Drivers\DeliveryHeroDriver;

/**
 * #920: a product's unit price is Delivery Hero's `unitPrice`; `paidPrice` is
 * the whole line (unitPrice x quantity, toppings priced on their own). Taken
 * from real foodpanda UAT orders on 2026-12-02 (f10g-2649-a83x, f10g-2649-kjbt).
 */
class UnitPriceTest extends TestCase
{
    private function parse(array $products)
    {
        $driver = new DeliveryHeroDriver(new Credentials('delivery_hero'), []);

        return $driver->parseIncomingOrder(['token' => 'T-920', 'code' => 'f10g-2649-a83x', 'products' => $products]);
    }

    public function test_a_line_of_two_with_toppings_is_priced_per_unit(): void
    {
        $order = $this->parse([[
            'name' => 'Loaded Cheese Fries - Regular', 'quantity' => 2, 'unitPrice' => '600', 'paidPrice' => '1200',
            'selectedToppings' => [
                ['name' => 'Jalapeños', 'quantity' => 1, 'price' => '80'],
                ['name' => 'Crispy Beef Bits', 'quantity' => 1, 'price' => '200'],
            ],
        ]]);

        $line = $order->items[0];
        $this->assertSame(2, $line->quantity);
        $this->assertSame(60000, $line->unitPrice, 'Rs 600 a unit, not the Rs 1,200 line');
        $this->assertSame(120000, $line->total, 'the line before toppings is paidPrice');
        $this->assertSame([8000, 20000], array_map(fn ($m) => $m->unitPrice, $line->modifiers), 'toppings per unit');
        // What foodpanda charges for the line: (600 + 80 + 200) x 2 = 1,760.
        $withToppings = ($line->unitPrice + array_sum(array_map(fn ($m) => $m->unitPrice * $m->quantity, $line->modifiers))) * $line->quantity;
        $this->assertSame(176000, $withToppings);
    }

    public function test_plain_lines_of_one_and_two(): void
    {
        $order = $this->parse([
            ['name' => 'Spring rolls', 'quantity' => 1, 'unitPrice' => '800', 'paidPrice' => '800'],
            ['name' => 'Chiken Tikka - Medium', 'quantity' => 2, 'unitPrice' => '2000', 'paidPrice' => '4000'],
            ['name' => 'Aloo Samosy', 'quantity' => 2, 'unitPrice' => '200', 'paidPrice' => '400'],
        ]);

        $this->assertSame([80000, 200000, 20000], array_map(fn ($i) => $i->unitPrice, $order->items));
        $this->assertSame([80000, 400000, 40000], array_map(fn ($i) => $i->total, $order->items));
    }

    public function test_an_older_payload_with_only_paid_price_keeps_reading_it_as_the_unit(): void
    {
        $order = $this->parse([['name' => 'Karahi', 'quantity' => 2, 'paidPrice' => '18.00', 'totalPrice' => '36.00']]);

        $this->assertSame(1800, $order->items[0]->unitPrice);
        $this->assertSame(3600, $order->items[0]->total);
    }
}
