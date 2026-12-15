/**
 * InPost VonHalsky — "Fill from the InPost catalogue" on the offer form (GOKINT-1144).
 *
 * @package Inpost\VonHalsky
 */

( function () {
	'use strict';

	var config = window.inpostVhOfferHint || {};
	var i18n = config.i18n || {};

	function el( tag, text, className ) {
		var node = document.createElement( tag );
		if ( text ) {
			node.textContent = text;
		}
		if ( className ) {
			node.className = className;
		}
		return node;
	}

	function request( action, params ) {
		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( 'nonce', config.nonce || '' );
		body.append( 'offer', String( config.offerId || 0 ) );
		Object.keys( params ).forEach( function ( key ) {
			body.append( key, params[ key ] );
		} );

		return fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( response ) {
			return response.json();
		} );
	}

	function init() {
		var open = document.getElementById( 'inpost-vh-hint-open' );
		var panel = document.getElementById( 'inpost-vh-hint' );
		if ( ! open || ! panel ) {
			return;
		}

		var type = document.getElementById( 'inpost-vh-hint-type' );
		var query = document.getElementById( 'inpost-vh-hint-query' );
		var searchBtn = document.getElementById( 'inpost-vh-hint-search' );
		var message = document.getElementById( 'inpost-vh-hint-message' );
		var results = document.getElementById( 'inpost-vh-hint-results' );
		var actions = document.getElementById( 'inpost-vh-hint-actions' );
		var overwrite = document.getElementById( 'inpost-vh-hint-overwrite' );
		var applyBtn = document.getElementById( 'inpost-vh-hint-apply' );
		var last = null;

		open.addEventListener( 'click', function () {
			var hidden = panel.hasAttribute( 'hidden' );
			panel.toggleAttribute( 'hidden', ! hidden );
			open.setAttribute( 'aria-expanded', hidden ? 'true' : 'false' );
			if ( hidden && ! last ) {
				search();
			}
		} );

		searchBtn.addEventListener( 'click', search );
		query.addEventListener( 'keydown', function ( event ) {
			// Enter would submit the whole offer form.
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				search();
			}
		} );

		function search() {
			results.textContent = '';
			actions.setAttribute( 'hidden', '' );
			message.textContent = i18n.searching || '';

			request( 'inpost_vh_offer_hint_search', { type: type.value, query: query.value } ).then( function ( json ) {
				if ( ! json || ! json.success ) {
					message.textContent = ( json && json.data && json.data.message ) || i18n.error || '';
					return;
				}

				last = json.data;
				var list = json.data.candidates || [];
				message.textContent = list.length
					? ( i18n.found || '' ).replace( '%d', String( list.length ) ) + ( json.data.cached ? ' ' + ( i18n.cached || '' ) : '' )
					: json.data.message || '';

				list.forEach( function ( candidate, position ) {
					var li = el( 'li' );
					var label = el( 'label' );
					var radio = document.createElement( 'input' );
					radio.type = 'radio';
					radio.name = 'inpost_vh_hint_pick';
					radio.value = String( candidate.index );
					radio.dataset.productId = candidate.product_id;
					radio.checked = 0 === position;
					label.appendChild( radio );
					label.appendChild( document.createTextNode( ' ' + [ candidate.name, candidate.brand, candidate.ean ].filter( Boolean ).join( ' · ' ) ) );
					li.appendChild( label );
					li.appendChild( el( 'div', candidate.category + ' · ' + ( i18n.attributes || '' ).replace( '%d', String( candidate.attributes ) ), 'description' ) );
					results.appendChild( li );
				} );

				actions.toggleAttribute( 'hidden', 0 === list.length );
			} ).catch( function () {
				message.textContent = i18n.error || '';
			} );
		}

		applyBtn.addEventListener( 'click', function () {
			var picked = results.querySelector( 'input[name="inpost_vh_hint_pick"]:checked' );
			if ( ! picked || ! last ) {
				message.textContent = i18n.pick || '';
				return;
			}

			applyBtn.disabled = true;
			message.textContent = i18n.applying || '';

			request( 'inpost_vh_offer_hint_apply', {
				type: last.type,
				query: last.query,
				index: picked.value,
				product_id: picked.dataset.productId || '',
				overwrite: overwrite.checked ? '1' : ''
			} ).then( function ( json ) {
				if ( json && json.success ) {
					// The result is shown as an admin notice on the reloaded form.
					window.location.reload();
					return;
				}
				applyBtn.disabled = false;
				message.textContent = ( json && json.data && json.data.message ) || i18n.error || '';
			} ).catch( function () {
				applyBtn.disabled = false;
				message.textContent = i18n.error || '';
			} );
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
