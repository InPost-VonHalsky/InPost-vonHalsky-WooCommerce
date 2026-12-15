<?php
/**
 * Plugin Name: Guzzle 7 Companion Fixture
 * Description: Loads the unprefixed Guzzle 7 dependency for coexistence tests.
 * Version: 1.0.0
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/vendor/autoload.php';

new \GuzzleHttp\Client();
