<?php

declare(strict_types=1);

require __DIR__ . '/../src/CartCalculator.php';
require __DIR__ . '/../src/CartRequest.php';

function same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

$shop = json_decode(file_get_contents(__DIR__ . '/../config/shop.json'), true, flags: JSON_THROW_ON_ERROR);
$calculator = new CartCalculator($shop);
$quote = static fn (
    array $items,
    bool $registered = false,
    ?string $promo = null,
    string $delivery = 'standard',
    string $time = '2026-12-15T12:00:00+03:00',
): array => $calculator->calculate($items, $registered, $promo, $delivery, new DateTimeImmutable($time));

$tests = [
    'Moscow midnight starts and ends an inherited promotion' => static function () use ($quote): void {
        foreach ([
            ['2026-11-30T20:59:59Z', '2026-11-30', 2499],
            ['2026-11-30T21:00:00Z', '2026-12-01', 2199],
            ['2026-12-31T20:59:59Z', '2026-12-31', 2199],
            ['2026-12-31T21:00:00Z', '2027-01-01', 2499],
        ] as [$time, $date, $price]) {
            $result = $quote(['whey' => 1], time: $time);
            same($date, $result['pricingDate']);
            same($price, $result['lines'][0]['unitPrice']);
        }
    },
    'A visible category competes with ancestors and other memberships' => static function () use ($shop): void {
        $shop['categories']['featured']['hidden'] = false;
        $shop['categories']['protein']['promotion'] = ['percent' => 18, 'from' => '2026-12-01', 'through' => '2026-12-31'];
        $result = (new CartCalculator($shop))->calculate(
            ['whey' => 1, 'bar' => 1], false, null, 'standard', new DateTimeImmutable('2026-12-15T12:00:00+03:00'),
        );
        same(30, $result['lines'][0]['discounts']['category']);
        same(18, $result['lines'][1]['discounts']['category']);
    },
    'All discounts multiply before rounding the unit price' => static function () use ($quote): void {
        $result = $quote(['whey' => 2, 'shirt' => 1], true, 'TEAM10');
        same(5631, $result['subtotalBeforePromo']);
        same(1880, $result['lines'][0]['unitPrice']);
        same(1307, $result['lines'][1]['unitPrice']);
        same(5067, $result['total']);
        same([3760, 1307], array_column($result['payments'], 'amount'));
        same('shaker', $result['gift']['sku']);
        same(0, $result['delivery']['amount']);
    },
    'Promo minimum is inclusive and uses the amount before promo' => static function () use ($shop): void {
        $shop['products']['whey']['price'] = 3500;
        $calculator = new CartCalculator($shop);
        $now = new DateTimeImmutable('2027-01-01T00:00:00+03:00');
        $result = $calculator->calculate(['whey' => 1], false, 'TEAM10', 'standard', $now);
        same('applied', $result['promo']['status']);
        same(3150, $result['subtotal']);
        same(null, $result['gift']);
        same(0, $result['delivery']['amount']);
        $result = $calculator->calculate(['whey' => 1], true, 'TEAM10', 'standard', $now);
        same('minimum_not_met', $result['promo']['status']);
    },
    'Promo dates are inclusive, and invalid codes leave an ordinary quote' => static function () use ($quote): void {
        same('applied', $quote(['bar' => 1], promo: 'START7', time: '2025-12-31T21:00:00Z')['promo']['status']);
        same('applied', $quote(['bar' => 1], promo: 'START7', time: '2027-12-31T20:59:59Z')['promo']['status']);
        same('inactive', $quote(['bar' => 1], promo: 'START7', time: '2027-12-31T21:00:00Z')['promo']['status']);
        same('unknown', $quote(['bar' => 1], promo: 'MISSING')['promo']['status']);
        same('not_provided', $quote(['bar' => 1])['promo']['status']);
    },
    'Gift and standard shipping qualify exactly at their thresholds' => static function () use ($shop): void {
        foreach ([2999, 3000, 3499, 3500] as $price) {
            $shop['products']['shaker']['price'] = $price;
            $result = (new CartCalculator($shop))->calculate(
                ['shaker' => 1], false, null, 'standard', new DateTimeImmutable('2026-12-15'),
            );
            same($price >= 3000 ? 0 : 350, $result['delivery']['amount']);
            same($price >= 3500, $result['gift'] !== null);
            same($result['total'], array_sum(array_column($result['payments'], 'amount')));
        }
    },
    'Express is paid and goes to a participating seller' => static function () use ($quote): void {
        $result = $quote(['shirt' => 1, 'whey' => 2], delivery: 'express');
        same('nutrition', $result['delivery']['seller']);
        same([5148, 1529], array_column($result['payments'], 'amount'));
        $result = $quote(['shirt' => 3], delivery: 'express');
        same('merch', $result['delivery']['seller']);
        same(750, $result['delivery']['amount']);
        same([0, $result['total']], array_column($result['payments'], 'amount'));
    },
    'Request merges repeated products and normalizes promo codes' => static function () use ($shop): void {
        $request = CartRequest::fromJson(
            '{"items":[{"sku":"bar","quantity":1},{"sku":"bar","quantity":2}],"registered":false,"promoCode":" start7 ","delivery":"standard"}',
            $shop['products'],
        );
        same(['bar' => 3], $request->items);
        same('START7', $request->promoCode);
    },
    'Invalid JSON and invalid request fields raise distinct errors' => static function () use ($shop): void {
        foreach ([
            ['{', JsonException::class],
            ['[]', InvalidArgumentException::class],
            ['{"items":[],"registered":false,"delivery":"standard"}', InvalidArgumentException::class],
            ['{"items":[{"sku":"unknown","quantity":1}],"registered":false,"delivery":"standard"}', InvalidArgumentException::class],
            ['{"items":[{"sku":"bar","quantity":"1"}],"registered":false,"delivery":"standard"}', InvalidArgumentException::class],
            ['{"items":[{"sku":"bar","quantity":999},{"sku":"bar","quantity":1}],"registered":false,"delivery":"standard"}', InvalidArgumentException::class],
        ] as [$body, $expected]) {
            $actual = null;
            try {
                CartRequest::fromJson($body, $shop['products']);
            } catch (JsonException | InvalidArgumentException $exception) {
                $actual = get_class($exception);
            }
            same($expected, $actual);
        }
    },
];

$failed = 0;
foreach ($tests as $name => $run) {
    try {
        $run();
        echo "PASS $name\n";
    } catch (Throwable $exception) {
        fwrite(STDERR, "FAIL $name\n" . $exception->getMessage() . "\n");
        $failed++;
    }
}
printf("%d/%d passed\n", count($tests) - $failed, count($tests));
exit($failed === 0 ? 0 : 1);
