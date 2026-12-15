/**
 * InPost VonHalsky — "Change category…" on the offer form (GOKINT-1136).
 *
 * Searches every active leaf category, shows what the change does to the offer's attributes and keeps the
 * choice in a hidden field; the change itself happens when the form is saved.
 *
 * @package Inpost\VonHalsky
 */

( function () {
	'use strict';

	var config = window.inpostVhOfferCategory || {};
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
		Object.keys( params ).forEach( function ( key ) {
			body.append( key, params[ key ] );
		} );

		return fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( response ) {
			return response.json();
		} );
	}

	function list( title, items, render ) {
		var wrap = el( 'div' );
		if ( ! items.length ) {
			return wrap;
		}
		wrap.appendChild( el( 'strong', title ) );
		var ul = el( 'ul', '', 'ul-disc' );
		items.forEach( function ( item ) {
			ul.appendChild( el( 'li', render( item ) ) );
		} );
		wrap.appendChild( ul );
		return wrap;
	}

	function init() {
		var open = document.getElementById( 'inpost-vh-category-change-open' );
		var panel = document.getElementById( 'inpost-vh-category-change' );
		if ( ! open || ! panel ) {
			return;
		}

		var search = document.getElementById( 'inpost-vh-category-search' );
		var message = document.getElementById( 'inpost-vh-category-search-message' );
		var results = document.getElementById( 'inpost-vh-category-results' );
		var preview = document.getElementById( 'inpost-vh-category-preview' );
		var options = document.getElementById( 'inpost-vh-category-options' );
		var siblingsLabel = document.getElementById( 'inpost-vh-category-siblings-label' );
		var target = document.getElementById( 'inpost-vh-category-target' );
		var timer = null;
		var sequence = 0;

		open.addEventListener( 'click', function () {
			var hidden = panel.hasAttribute( 'hidden' );
			panel.toggleAttribute( 'hidden', ! hidden );
			open.setAttribute( 'aria-expanded', hidden ? 'true' : 'false' );
			if ( hidden ) {
				search.focus();
			}
		} );

		search.addEventListener( 'input', function () {
			clearTimeout( timer );
			timer = setTimeout( runSearch, 300 );
		} );

		search.addEventListener( 'keydown', function ( event ) {
			// Enter would submit the whole offer form.
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				clearTimeout( timer );
				runSearch();
			}
		} );

		function runSearch() {
			var query = search.value.trim();
			var mine = ++sequence;
			results.textContent = '';

			if ( query.length < 2 ) {
				message.textContent = i18n.minChars || '';
				return;
			}

			message.textContent = i18n.searching || '';

			request( 'inpost_vh_category_search', { q: query } ).then( function ( json ) {
				if ( mine !== sequence ) {
					return;
				}
				var data = ( json && json.data ) || {};
				var found = data.results || [];
				message.textContent = data.message || '';

				found.forEach( function ( category ) {
					var li = el( 'li' );
					var button = el( 'button', category.path || category.name, 'button-link' );
					button.type = 'button';
					button.addEventListener( 'click', function () {
						choose( category );
					} );
					li.appendChild( button );
					results.appendChild( li );
				} );
			} ).catch( function () {
				message.textContent = i18n.error || '';
			} );
		}

		function choose( category ) {
			preview.textContent = i18n.loading || '';
			options.setAttribute( 'hidden', '' );
			target.value = '';

			request( 'inpost_vh_offer_category_preview', { offer: config.offerId, category: category.inpost_category_id } ).then( function ( json ) {
				preview.textContent = '';

				if ( ! json || ! json.success ) {
					preview.appendChild( el( 'p', ( json && json.data && json.data.message ) || i18n.error, 'notice notice-error inline' ) );
					return;
				}

				var data = json.data;
				var box = el( 'div', '', 'notice notice-info inline' );
				box.appendChild( el( 'p', ( i18n.selected || '' ).replace( '%s', data.category.path || data.category.name ) ) );

				if ( ! data.synced ) {
					box.appendChild( el( 'p', i18n.noAttributes ) );
				}

				box.appendChild( list( i18n.kept, data.kept, function ( item ) {
					return item.name + ': ' + item.values.join( ', ' );
				} ) );
				box.appendChild( list( i18n.removed, data.removed, function ( item ) {
					return item.name + ': ' + item.values.join( ', ' );
				} ) );
				box.appendChild( list( i18n.added, data.added, function ( item ) {
					return item.name + ( item.required ? ' *' : '' ) + ( item.filled ? ' — ' + i18n.fromProduct : '' );
				} ) );

				if ( data.missing_required.length ) {
					box.appendChild( el( 'p', ( i18n.missing || '' ).replace( '%s', data.missing_required.join( ', ' ) ) ) );
				}

				box.appendChild( el( 'p', i18n.saveToApply ) );
				preview.appendChild( box );

				siblingsLabel.textContent = ( i18n.siblings || '' ).replace( '%d', String( data.siblings ) );
				siblingsLabel.parentNode.toggleAttribute( 'hidden', data.siblings < 1 );
				options.removeAttribute( 'hidden' );
				target.value = data.category.id;
			} ).catch( function () {
				preview.textContent = i18n.error || '';
			} );
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
