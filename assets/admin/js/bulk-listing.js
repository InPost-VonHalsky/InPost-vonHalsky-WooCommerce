/**
 * InPost VonHalsky — bulk-listing interstitial (F11).
 *
 * One button per blocked-for-no-category row, asking InPost whether it already knows the product. Each
 * click is its own request: the whole point of doing this in the browser rather than on page render is
 * that a 300-product selection never fires 300 hint lookups just to draw the table.
 *
 * Vanilla JS, no build step.
 *
 * @package Inpost\VonHalsky
 */

( function () {
	'use strict';

	var cfg = window.inpostVhBulkListing || {};
	var i18n = cfg.i18n || {};

	/**
	 * POST to admin-ajax.
	 *
	 * @param {string} action Action name.
	 * @param {Object} params Extra parameters.
	 * @return {Promise<Object>} Parsed data payload.
	 */
	function request( action, params ) {
		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( 'nonce', cfg.nonce || '' );

		Object.keys( params || {} ).forEach( function ( key ) {
			body.append( key, params[ key ] );
		} );

		return window.fetch( cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( payload ) {
				if ( ! payload || ! payload.success ) {
					throw new Error( 'request failed' );
				}

				return payload.data || {};
			} );
	}

	/**
	 * Render the outcome of a suggestion request into its row's hint box.
	 *
	 * @param {HTMLElement} box  The (hidden) hint container for this row.
	 * @param {Object}      data Response payload.
	 */
	function render( box, data ) {
		box.innerHTML = '';
		box.hidden = false;

		if ( ! data.available ) {
			var reason = document.createElement( 'span' );
			reason.className = 'description';
			reason.textContent = data.message || i18n.error || '';
			box.appendChild( reason );

			return;
		}

		var name = document.createElement( 'strong' );
		name.textContent = data.categoryName;
		box.appendChild( name );

		if ( data.categoryPath ) {
			box.appendChild( document.createElement( 'br' ) );
			var path = document.createElement( 'span' );
			path.className = 'description';
			path.textContent = data.categoryPath;
			box.appendChild( path );
		}

		if ( data.attributeCount > 0 && i18n.attributes ) {
			box.appendChild( document.createElement( 'br' ) );
			var attrs = document.createElement( 'span' );
			attrs.className = 'description';
			attrs.textContent = i18n.attributes.replace( '%d', String( data.attributeCount ) );
			box.appendChild( attrs );
		}

		if ( data.mappingUrl ) {
			box.appendChild( document.createElement( 'br' ) );
			var link = document.createElement( 'a' );
			link.href = data.mappingUrl;
			link.target = '_blank';
			link.rel = 'noopener';
			link.textContent = i18n.mapIt || data.mappingUrl;
			box.appendChild( link );
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.inpost-vh-suggest' );

		if ( ! button ) {
			return;
		}

		var productId = button.getAttribute( 'data-product' );
		var box = document.querySelector( '.inpost-vh-hint[data-product="' + productId + '"]' );

		if ( ! box ) {
			return;
		}

		button.disabled = true;
		button.textContent = i18n.checking || button.textContent;

		request( 'inpost_vh_product_hint', { product_id: productId } )
			.then( function ( data ) {
				render( box, data );
			} )
			.catch( function () {
				box.hidden = false;
				box.textContent = i18n.error || '';
			} )
			.finally( function () {
				button.remove();
			} );
	} );
}() );
