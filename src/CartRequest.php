<?php

declare(strict_types=1);

final class CartRequest
{
    private function __construct(
        public readonly array $items,
        public readonly bool $registered,
        public readonly ?string $promoCode,
        public readonly string $delivery,
    ) {
    }

    public static function fromJson(string $body, array $products): self
    {
        $data = json_decode($body, false, 32, JSON_THROW_ON_ERROR);
        if (!$data instanceof stdClass) {
            throw new InvalidArgumentException('Request must be a JSON object.');
        }

        $items = $data->items ?? null;
        if (!is_array($items) || count($items) < 1 || count($items) > 100) {
            throw new InvalidArgumentException('items must be an array of 1 to 100 lines.');
        }

        $registered = $data->registered ?? null;
        if (!is_bool($registered)) {
            throw new InvalidArgumentException('registered must be a boolean.');
        }

        $delivery = $data->delivery ?? null;
        if (!in_array($delivery, ['standard', 'express'], true)) {
            throw new InvalidArgumentException('delivery must be standard or express.');
        }

        $promoCode = $data->promoCode ?? null;
        if ($promoCode !== null) {
            if (!is_string($promoCode) || !preg_match('/\A[A-Z0-9_-]{1,32}\z/i', trim($promoCode))) {
                throw new InvalidArgumentException('promoCode must contain 1 to 32 ASCII letters, digits, underscores or hyphens.');
            }
            $promoCode = strtoupper(trim($promoCode));
        }

        $quantities = [];
        foreach ($items as $index => $line) {
            if (!$line instanceof stdClass) {
                throw new InvalidArgumentException("items[$index] must be an object.");
            }
            $sku = $line->sku ?? null;
            if (!is_string($sku) || !isset($products[$sku])) {
                throw new InvalidArgumentException("items[$index].sku must be a known SKU.");
            }
            $quantity = $line->quantity ?? null;
            if (!is_int($quantity) || $quantity < 1 || $quantity > 999) {
                throw new InvalidArgumentException("items[$index].quantity must be an integer from 1 to 999.");
            }
            $quantities[$sku] = ($quantities[$sku] ?? 0) + $quantity;
            if ($quantities[$sku] > 999) {
                throw new InvalidArgumentException("Combined quantity for $sku must be at most 999.");
            }
        }

        return new self($quantities, $registered, $promoCode, $delivery);
    }
}
