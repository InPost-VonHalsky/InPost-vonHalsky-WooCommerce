<?php
/**
 * Smoke-test PHP-Scoper's generated SDK using anonymized API response bodies.
 *
 * Usage: php bin/smoke-scoped-sdk.php [autoload.php] [fixture-directory]
 *
 * @package Inpost\VonHalsky
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$autoload = $argv[1] ?? $root . '/vendor-prefixed/autoload.php';
$fixtureDirectory = $argv[2] ?? $root . '/tests/fixtures/scoped-sdk';

function fail_smoke(string $message): never
{
    fwrite(STDERR, "Scoped SDK smoke failed: {$message}\n");
    exit(1);
}

if (!is_file($autoload)) {
    fail_smoke("scoped autoloader not found: {$autoload}");
}

$fixtureFiles = [
    'categories' => 'categories.json',
    'attributes' => 'attribute-definitions.json',
    'orders' => 'orders.json',
];
$payloads = [];

foreach ($fixtureFiles as $key => $file) {
    $path = $fixtureDirectory . '/' . $file;
    if (!is_file($path) || !is_readable($path)) {
        fail_smoke("response fixture not found or unreadable: {$path}");
    }

    try {
        $payloads[$key] = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        fail_smoke("invalid JSON in {$file}: {$exception->getMessage()}");
    }
}

if (!is_array($payloads['categories']) || !array_is_list($payloads['categories']) || $payloads['categories'] === []) {
    fail_smoke('categories.json must contain a non-empty JSON list');
}
if (!is_array($payloads['attributes']) || !array_is_list($payloads['attributes']) || $payloads['attributes'] === []) {
    fail_smoke('attribute-definitions.json must contain a non-empty JSON list');
}
if (!is_array($payloads['orders']) || array_is_list($payloads['orders'])) {
    fail_smoke('orders.json must contain the API Orders response object');
}

require $autoload;

$sdk = 'Inpost\\VonHalsky\\Vendor\\InpostApi\\';
$serializer = $sdk . 'ObjectSerializer';
$categoryType = '\\' . $sdk . 'Model\\Category[]';
$attributeType = '\\' . $sdk . 'Model\\AttributeDefinition[]';
$orderType = '\\' . $sdk . 'Model\\Orders';

try {
    $categories = $serializer::deserialize($payloads['categories'], $categoryType);
    $attributes = $serializer::deserialize($payloads['attributes'], $attributeType);
    $orders = $serializer::deserialize($payloads['orders'], $orderType);
} catch (Throwable $exception) {
    fail_smoke('response deserialization threw ' . get_class($exception));
}

$categoryClass = $sdk . 'Model\\Category';
$attributeClass = $sdk . 'Model\\AttributeDefinition';
$orderClass = $sdk . 'Model\\Order';
$ordersClass = $sdk . 'Model\\Orders';

if (!is_array($categories) || $categories === []) {
    fail_smoke('Category[] did not deserialize to a non-empty list');
}
foreach ($categories as $category) {
    if (!$category instanceof $categoryClass) {
        fail_smoke('Category[] contains a non-Category value');
    }
}
if (!is_array($attributes) || $attributes === []) {
    fail_smoke('AttributeDefinition[] did not deserialize to a non-empty list');
}
foreach ($attributes as $attribute) {
    if (!$attribute instanceof $attributeClass) {
        fail_smoke('AttributeDefinition[] contains a non-AttributeDefinition value');
    }
}
if (!$orders instanceof $ordersClass || !is_array($orders->getData()) || $orders->getData() === []) {
    fail_smoke('orders response did not deserialize to Orders with a non-empty data list');
}
foreach ($orders->getData() as $order) {
    if (!$order instanceof $orderClass) {
        fail_smoke('Orders.data contains a non-Order value');
    }
}

echo sprintf(
    "Scoped SDK smoke passed: %d categories, %d attribute definitions, %d orders.\n",
    count($categories),
    count($attributes),
    count($orders->getData())
);
