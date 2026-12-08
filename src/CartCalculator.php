<?php

declare(strict_types=1);

final class CartCalculator
{
    /** @param array $shop Trusted configuration from config/shop.json. */
    public function __construct(private readonly array $shop)
    {
    }

    /** @param array<string, int> $items SKU mapped to quantity, validated by the HTTP layer. */
    public function calculate(
        array $items,
        bool $registered,
        ?string $promoCode,
        string $deliveryMethod,
        DateTimeImmutable $now,
    ): array {
        $date = $now->setTimezone(new DateTimeZone('Europe/Moscow'))->format('Y-m-d');
        $registrationPercent = $registered ? $this->shop['registrationPercent'] : 0;
        $lines = [];
        $beforePromo = 0;
        foreach ($items as $sku => $quantity) {
            $product = $this->shop['products'][$sku];
            $categoryPercent = $this->categoryDiscount($product['categories'], $date);
            $unitBeforePromo = $this->discounted($product['price'], $categoryPercent, $registrationPercent);
            $beforePromo += $unitBeforePromo * $quantity;
            $lines[] = [
                'sku' => $sku,
                'name' => $product['name'],
                'seller' => $product['seller'],
                'quantity' => $quantity,
                'baseUnitPrice' => $product['price'],
                'discounts' => ['category' => $categoryPercent, 'registration' => $registrationPercent],
            ];
        }

        $promo = $this->evaluatePromo($promoCode, $date, $beforePromo);
        $payments = array_fill_keys(array_keys($this->shop['sellers']), 0);
        $subtotal = 0;
        foreach ($lines as &$line) {
            $line['discounts']['promo'] = $promo['percent'];
            $line['unitPrice'] = $this->discounted($line['baseUnitPrice'], ...array_values($line['discounts']));
            $line['total'] = $line['unitPrice'] * $line['quantity'];
            $subtotal += $line['total'];
            $payments[$line['seller']] += $line['total'];
        }
        unset($line);

        $gift = null;
        if ($subtotal >= $this->shop['gift']['minimum']) {
            $sku = $this->shop['gift']['sku'];
            $gift = ['sku' => $sku, 'name' => $this->shop['products'][$sku]['name'], 'quantity' => 1, 'total' => 0];
        }

        $delivery = $this->shop['delivery'];
        $fee = $deliveryMethod === 'standard' && $subtotal >= $delivery['freeFrom']
            ? 0
            : $delivery[$deliveryMethod];

        $deliverySeller = null;
        if ($fee > 0) {
            $deliverySeller = $delivery['preferredSeller'];
            $participating = array_column($lines, 'seller');
            if (!in_array($deliverySeller, $participating, true)) {
                $deliverySeller = $participating[0];
            }
            $payments[$deliverySeller] += $fee;
        }

        $paymentDetails = [];
        foreach ($payments as $seller => $amount) {
            $paymentDetails[] = ['seller' => $seller, 'name' => $this->shop['sellers'][$seller], 'amount' => $amount];
        }

        return [
            'currency' => 'RUB',
            'pricingDate' => $date,
            'lines' => $lines,
            'subtotalBeforePromo' => $beforePromo,
            'promo' => $promo,
            'subtotal' => $subtotal,
            'gift' => $gift,
            'delivery' => ['method' => $deliveryMethod, 'amount' => $fee, 'seller' => $deliverySeller],
            'total' => $subtotal + $fee,
            'payments' => $paymentDetails,
        ];
    }

    private function categoryDiscount(array $categories, string $date): int
    {
        $best = 0;
        $visited = [];
        foreach ($categories as $id) {
            while ($id !== null && !isset($visited[$id])) {
                $visited[$id] = true;
                $category = $this->shop['categories'][$id];
                $promotion = $category['promotion'] ?? null;
                if (!($category['hidden'] ?? false) && $promotion !== null && $this->active($promotion, $date)) {
                    $best = max($best, $promotion['percent']);
                }
                $id = $category['parent'] ?? null;
            }
        }

        return $best;
    }

    private function evaluatePromo(?string $code, string $date, int $beforePromo): array
    {
        $rule = $this->shop['promoCodes'][$code] ?? null;
        $status = match (true) {
            $code === null => 'not_provided',
            $rule === null => 'unknown',
            !$this->active($rule, $date) => 'inactive',
            $beforePromo < ($rule['minimum'] ?? 0) => 'minimum_not_met',
            default => 'applied',
        };

        return ['code' => $code, 'status' => $status, 'percent' => $status === 'applied' ? $rule['percent'] : 0];
    }

    private function active(array $rule, string $date): bool
    {
        return $rule['from'] <= $date && $date <= $rule['through'];
    }

    private function discounted(int $price, int ...$percentages): int
    {
        $numerator = $price;
        $denominator = 1;
        foreach ($percentages as $percent) {
            $numerator *= 100 - $percent;
            $denominator *= 100;
        }

        return intdiv($numerator + intdiv($denominator, 2), $denominator);
    }
}
