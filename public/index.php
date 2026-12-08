<?php

declare(strict_types=1);

require __DIR__ . '/../src/CartCalculator.php';
require __DIR__ . '/../src/CartRequest.php';

function respond(int $status, array $data): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(int $status, string $code, string $message): never
{
    respond($status, ['error' => ['code' => $code, 'message' => $message]]);
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$allowedMethod = match ($path) {
    '/', '/api/catalog' => 'GET',
    '/api/cart/calculate' => 'POST',
    default => fail(404, 'not_found', 'Route not found.'),
};
if ($_SERVER['REQUEST_METHOD'] !== $allowedMethod) {
    header('Allow: ' . $allowedMethod);
    fail(405, 'method_not_allowed', 'Use ' . $allowedMethod . '.');
}

if ($path === '/') {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/cart.html');
    exit;
}

if ($path === '/api/cart/calculate') {
    $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
    if ($contentType !== 'application/json') {
        fail(415, 'unsupported_media_type', 'Use application/json.');
    }
}

try {
    $shop = json_decode(file_get_contents(__DIR__ . '/../config/shop.json'), true, flags: JSON_THROW_ON_ERROR);
    if ($path === '/api/catalog') {
        $products = [];
        foreach ($shop['products'] as $sku => $product) {
            $products[] = ['sku' => $sku, 'name' => $product['name'], 'price' => $product['price']];
        }
        respond(200, ['products' => $products]);
    }

    $body = file_get_contents('php://input', length: 32769);
    if ($body === false) {
        throw new RuntimeException('Cannot read request body.');
    }
    if (strlen($body) > 32768) {
        fail(413, 'body_too_large', 'Request body must be at most 32768 bytes.');
    }

    try {
        $request = CartRequest::fromJson($body, $shop['products']);
    } catch (JsonException) {
        fail(400, 'invalid_json', 'Request body must be valid JSON with a maximum depth of 32.');
    } catch (InvalidArgumentException $exception) {
        fail(422, 'validation_failed', $exception->getMessage());
    }

    $calculator = new CartCalculator($shop);
    respond(200, $calculator->calculate(
        $request->items,
        $request->registered,
        $request->promoCode,
        $request->delivery,
        new DateTimeImmutable(),
    ));
} catch (Throwable $exception) {
    error_log((string) $exception);
    fail(500, 'internal_error', 'Could not calculate the cart.');
}
