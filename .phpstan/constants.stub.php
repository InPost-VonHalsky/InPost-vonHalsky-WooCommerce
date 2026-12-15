<?php
/**
 * Constant declarations for static analysis only.
 *
 * The plugin defines these with define() in its main file, after an early `return` guard against double
 * loading. PHPStan treats everything after that return as conditionally executed and therefore cannot prove
 * the constants exist. This stub states them; it is never loaded at runtime.
 *
 * @package Inpost\VonHalsky
 */

define( 'INPOST_VH_PATH', '' );
define( 'INPOST_VH_URL', '' );
define( 'INPOST_VH_BASENAME', '' );
define( 'INPOST_VH_BUILD', '' );
