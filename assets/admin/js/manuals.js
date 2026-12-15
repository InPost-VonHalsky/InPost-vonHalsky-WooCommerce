/**
 * InPost VonHalsky — offer manuals repeater.
 *
 * @package Inpost\VonHalsky
 */

( function () {
	'use strict';

	function init( container ) {
		var add = container.parentNode.querySelector( '[data-inpost-vh-manual-add]' );
		var prototype = container.firstElementChild ? container.firstElementChild.cloneNode( true ) : null;
		var max = parseInt( container.getAttribute( 'data-max-items' ) || '20', 10 );

		function reindex() {
			Array.prototype.forEach.call( container.querySelectorAll( '.inpost-vh-manual-row' ), function ( row, index ) {
				row.querySelectorAll( 'input' ).forEach( function ( input ) {
					input.name = input.name.replace( /manuals\[\d+\]/, 'manuals[' + index + ']' );
				} );
			} );
		}

		function updateAddState() {
			if ( add ) {
				add.disabled = container.querySelectorAll( '.inpost-vh-manual-row' ).length >= max;
			}
		}

		container.addEventListener( 'click', function ( event ) {
			var remove = event.target.closest( '[data-inpost-vh-manual-remove]' );

			if ( remove ) {
				event.preventDefault();
				remove.closest( '.inpost-vh-manual-row' ).remove();
				reindex();
				updateAddState();
			}
		} );

		if ( add ) {
			add.addEventListener( 'click', function () {
				if ( ! prototype || container.querySelectorAll( '.inpost-vh-manual-row' ).length >= max ) {
					return;
				}

				var row = prototype.cloneNode( true );
				row.querySelectorAll( 'input' ).forEach( function ( input ) {
					input.value = '';
				} );
				container.appendChild( row );
				reindex();
				updateAddState();
			} );
		}

		reindex();
		updateAddState();
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		document.querySelectorAll( '.inpost-vh-manuals' ).forEach( init );
	} );
}() );
