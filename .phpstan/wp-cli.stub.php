<?php
/**
 * WP-CLI class declaration for static analysis only.
 *
 * WP-CLI is not a Composer dependency of this plugin: it is only present when the site is driven from the
 * command line, and Cli\AttributeSyncCommand is written to be loaded exclusively in that context. Without a
 * declaration PHPStan reports every call as "unknown class WP_CLI", which drowns out real findings. This
 * stub states the small part of the API the plugin actually calls; it is never loaded at runtime.
 *
 * error() is declared as returning void rather than never on purpose. WP-CLI does exit by default, but the
 * command still writes an explicit `return;` after every error() call so the control flow is obvious to a
 * reader; typing it as never would turn those returns into "unreachable statement" errors.
 *
 * @package Inpost\VonHalsky
 */

/**
 * The WP-CLI runner.
 */
class WP_CLI {

	/**
	 * Write an informational line to STDOUT.
	 *
	 * @param string $message Message.
	 */
	public static function log( $message ) {}

	/**
	 * Write a success line to STDOUT.
	 *
	 * @param string $message Message.
	 */
	public static function success( $message ) {}

	/**
	 * Write an error to STDERR and, unless told otherwise, halt.
	 *
	 * @param string|\WP_Error $message Message.
	 * @param bool|int         $exit    Whether to halt, or the exit code to halt with.
	 */
	public static function error( $message, $exit = true ) {}

	/**
	 * Write a warning line to STDERR.
	 *
	 * @param string $message Message.
	 */
	public static function warning( $message ) {}

	/**
	 * Ask the user to confirm an action, halting if they decline.
	 *
	 * @param string               $question   Question to display.
	 * @param array<string, mixed> $assoc_args Skips the prompt when it carries a truthy `yes`.
	 */
	public static function confirm( $question, $assoc_args = array() ) {}

	/**
	 * Register a command or command class with the runner.
	 *
	 * @param string $name     Command name.
	 * @param mixed  $callable Command callable, invokable object, or class name.
	 * @param array<string, mixed> $args Optional command arguments.
	 */
	public static function add_command( $name, $callable, $args = array() ) {}
}
