/**
 * InPost VonHalsky — settings screen.
 *
 * Vanilla JS on purpose: no build step, no framework. Two jobs — drive the OAuth popup and run the two
 * connection tests.
 *
 * @package Inpost\VonHalsky
 */

( function () {
	'use strict';

	var cfg = window.inpostVhSettings || {};
	var i18n = cfg.i18n || {};

	/**
	 * Announce a message in the result line and to screen readers.
	 *
	 * @param {string}  message Text to show.
	 * @param {boolean} isError Whether to style it as a failure.
	 */
	function report( message, isError ) {
		var target = document.getElementById( 'inpost-vh-test-result' );

		if ( target ) {
			target.textContent = message;
			target.style.color = isError ? '#d63638' : '#008a20';
		}

		if ( window.wp && window.wp.a11y && window.wp.a11y.speak ) {
			window.wp.a11y.speak( message );
		}
	}

	/**
	 * Run one of the connection tests.
	 *
	 * @param {HTMLElement} button The button that was pressed.
	 */
	function runTest( button ) {
		var which = button.getAttribute( 'data-inpost-vh-test' );
		var action = 'api' === which ? 'inpost_vh_test_api' : 'inpost_vh_test_connection';
		var original = button.textContent;

		button.disabled = true;
		button.textContent = i18n.testing || 'Testing…';
		report( i18n.testing || 'Testing…', false );

		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( 'nonce', cfg.nonce || '' );

		window.fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( payload ) {
				var data = ( payload && payload.data ) || {};
				report( data.message || i18n.unknownError, ! data.connected );
			} )
			.catch( function () {
				report( i18n.unknownError || 'Unexpected error.', true );
			} )
			.finally( function () {
				button.disabled = false;
				button.textContent = original;
			} );
	}

	/**
	 * Open the authorisation flow in a popup, falling back to a normal navigation.
	 *
	 * @param {Event}       event Click event.
	 * @param {HTMLElement} link  The connect link.
	 */
	function openAuthPopup( event, link ) {
		var popup;

		try {
			popup = window.open(
				link.href,
				'inpost_vh_oauth',
				'width=560,height=760,menubar=no,toolbar=no'
			);
		} catch ( e ) {
			popup = null;
		}

		// Blocked, or opened in a tab we cannot observe: let the default navigation happen instead of
		// leaving the merchant on a page where nothing appears to occur.
		if ( ! popup || popup.closed || 'undefined' === typeof popup.closed ) {
			report( i18n.popupBlocked || '', true );

			return;
		}

		event.preventDefault();

		var settled = false;

		/**
		 * Handle the postMessage the callback page sends.
		 *
		 * @param {MessageEvent} message Incoming message.
		 */
		function onMessage( message ) {
			// Validate the origin AND that the message came from the window we opened. Accepting any
			// origin is what makes a postMessage handler a vulnerability.
			if ( cfg.adminOrigin && message.origin !== cfg.adminOrigin ) {
				return;
			}

			if ( message.source !== popup ) {
				return;
			}

			var data = message.data || {};

			if ( 'inpost_vh_oauth_success' === data.type ) {
				settled = true;
				report( i18n.connected || '', false );
				window.setTimeout( function () {
					window.location.reload();
				}, 600 );

				return;
			}

			if ( 'inpost_vh_oauth_error' === data.type ) {
				settled = true;
				report( i18n.failed || '', true );
			}
		}

		window.addEventListener( 'message', onMessage );

		// The popup may be closed by hand, or postMessage may be unavailable (opener severed). Either
		// way, repaint from the server rather than guessing at the outcome.
		var poll = window.setInterval( function () {
			if ( ! popup.closed ) {
				return;
			}

			window.clearInterval( poll );
			window.removeEventListener( 'message', onMessage );

			if ( ! settled ) {
				window.location.reload();
			}
		}, 500 );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		var buttons = document.querySelectorAll( '[data-inpost-vh-test]' );

		Array.prototype.forEach.call( buttons, function ( button ) {
			button.addEventListener( 'click', function () {
				runTest( button );
			} );
		} );

		var connect = document.querySelector( '[data-inpost-vh-connect]' );

		if ( connect ) {
			connect.addEventListener( 'click', function ( event ) {
				openAuthPopup( event, connect );
			} );
		}
	} );
}() );
