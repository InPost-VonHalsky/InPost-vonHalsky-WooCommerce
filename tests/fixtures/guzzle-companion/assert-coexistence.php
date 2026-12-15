<?php

$globalClass = 'GuzzleHttp\\Client';
$scopedClass = 'Inpost\\VonHalsky\\Vendor\\GuzzleHttp\\Client';

if (!class_exists($globalClass) || !class_exists($scopedClass)) {
    WP_CLI::error('Both the global Guzzle 7 client and the scoped SDK client must load.');
}

$globalFile = (new ReflectionClass($globalClass))->getFileName();
$scopedFile = (new ReflectionClass($scopedClass))->getFileName();

if (strpos($globalFile, '/plugins/guzzle-companion/vendor/') === false) {
    WP_CLI::error('The global Guzzle client did not come from the companion plugin.');
}
if (strpos($scopedFile, '/plugins/inpost-vonhalsky/vendor-prefixed/') === false) {
    WP_CLI::error('The InPost SDK client did not come from its prefixed package.');
}
if (is_a($globalClass, $scopedClass, true) || is_a($scopedClass, $globalClass, true)) {
    WP_CLI::error('The Guzzle clients unexpectedly resolve to the same class hierarchy.');
}
// The companion's unprefixed symfony/deprecation-contracts loads first; the scoped copy must still load.
if (!function_exists('Inpost\\VonHalsky\\Vendor\\trigger_deprecation')) {
    WP_CLI::error('The scoped trigger_deprecation() is missing: an unprefixed autoload file shadowed it.');
}

WP_CLI::success('Unprefixed Guzzle 7 and the scoped InPost SDK coexist.');
