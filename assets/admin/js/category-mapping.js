/**
 * InPost VonHalsky — category mapping screen.
 *
 * Two ways to pick an InPost leaf category: type-to-search (fast when the name is known) and a lazily
 * expanded tree (for browsing). Both write into the same hidden mapping_id field.
 *
 * Vanilla JS, no build step. The catalogue is far too large to ship to the browser, so every expansion and
 * every search is a request.
 *
 * @package Inpost\VonHalsky
 */

( function () {
	'use strict';

	var cfg = window.inpostVhMapping || {};
	var i18n = cfg.i18n || {};

	var searchInput;
	var resultsBox;
	var treeBox;
	var selectedBox;
	var mappingField;
	var searchTimer = null;
	var searchSeq = 0;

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
	 * Record the chosen category.
	 *
	 * @param {number} id   Local category id.
	 * @param {string} name Category name.
	 * @param {string} path Full path.
	 */
	function select( id, name, path ) {
		mappingField.value = String( id );

		selectedBox.setAttribute( 'data-empty', '0' );
		selectedBox.innerHTML = '';

		var strong = document.createElement( 'strong' );
		strong.textContent = name;
		selectedBox.appendChild( strong );

		if ( path ) {
			selectedBox.appendChild( document.createElement( 'br' ) );
			var span = document.createElement( 'span' );
			span.className = 'description';
			span.textContent = path;
			selectedBox.appendChild( span );
		}

		if ( window.wp && window.wp.a11y && window.wp.a11y.speak ) {
			window.wp.a11y.speak( ( i18n.selected || '' ) + ' ' + name );
		}
		window.clearTimeout( searchTimer );
		++searchSeq;
		searchInput.value = '';
		resultsBox.innerHTML = '';
		resultsBox.hidden = true;
		searchInput.setAttribute( 'aria-expanded', 'false' );
	}

	/**
	 * Render search results.
	 *
	 * @param {Object} data Response payload.
	 */
	function renderResults( data ) {
		resultsBox.innerHTML = '';
		resultsBox.hidden = false;
		searchInput.setAttribute( 'aria-expanded', 'true' );

		var results = data.results || [];

		if ( ! results.length ) {
			var empty = document.createElement( 'p' );
			empty.className = 'description';
			empty.textContent = data.message || i18n.noResults;
			resultsBox.appendChild( empty );

			return;
		}

		var list = document.createElement( 'ul' );
		list.style.margin = '0';
		list.style.listStyle = 'none';

		results.forEach( function ( result ) {
			var item = document.createElement( 'li' );
			item.style.padding = '.25em 0';
			item.style.borderBottom = '1px solid #f0f0f1';

			var button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'button-link';
			button.style.textAlign = 'left';
			// textContent throughout: category names come from the API and are rendered as text, never markup.
			button.textContent = result.path || result.name;

			button.addEventListener( 'click', function () {
				select( result.entity_id, result.name, result.path );
			} );

			item.appendChild( button );

			if ( result.link_count > 0 ) {
				var badge = document.createElement( 'span' );
				badge.className = 'inpost-vh-pill inpost-vh-pill--ok';
				badge.style.marginLeft = '.5em';
				badge.textContent = String( result.link_count );
				item.appendChild( badge );
			}

			list.appendChild( item );
		} );

		resultsBox.appendChild( list );

		if ( data.capped ) {
			var note = document.createElement( 'p' );
			note.className = 'description';
			note.textContent = i18n.capped;
			resultsBox.appendChild( note );
		}

		if ( window.wp && window.wp.a11y && window.wp.a11y.speak ) {
			window.wp.a11y.speak( i18n.resultsFound || '' );
		}
	}

	/**
	 * Debounced search.
	 */
	function onSearchInput() {
		var query = searchInput.value.trim();

		window.clearTimeout( searchTimer );

		if ( query.length < ( cfg.minChars || 2 ) ) {
			resultsBox.innerHTML = '';
			resultsBox.hidden = true;
			searchInput.setAttribute( 'aria-expanded', 'false' );

			return;
		}

		searchTimer = window.setTimeout( function () {
			// Sequence guard: a slow earlier response must not overwrite a newer one.
			var seq = ++searchSeq;

			resultsBox.hidden = false;
			searchInput.setAttribute( 'aria-expanded', 'true' );

			resultsBox.textContent = i18n.searching || '';

			request( 'inpost_vh_category_search', { q: query } )
				.then( function ( data ) {
					if ( seq === searchSeq ) {
						renderResults( data );
					}
				} )
				.catch( function () {
					if ( seq === searchSeq ) {
						resultsBox.textContent = i18n.error || '';
					}
				} );
		}, 250 );
	}

	/**
	 * Build one tree level into a container.
	 *
	 * @param {HTMLElement} container Target.
	 * @param {number}      parentId  Parent id, 0 for roots.
	 */
	function loadLevel( container, parentId ) {
		container.textContent = i18n.loading || '';

		request( 'inpost_vh_category_tree', { parent: parentId } )
			.then( function ( data ) {
				container.innerHTML = '';

				var list = document.createElement( 'ul' );
				list.style.margin = '0 0 0 1em';
				list.style.listStyle = 'none';

				( data.nodes || [] ).forEach( function ( node ) {
					list.appendChild( buildNode( node ) );
				} );

				if ( ! ( data.nodes || [] ).length ) {
					var empty = document.createElement( 'p' );
					empty.className = 'description';
					empty.textContent = i18n.noResults || '';
					container.appendChild( empty );

					return;
				}

				container.appendChild( list );
			} )
			.catch( function () {
				container.textContent = i18n.error || '';
			} );
	}

	/**
	 * Build a single tree node.
	 *
	 * @param {Object} node Node payload.
	 * @return {HTMLElement} List item.
	 */
	function buildNode( node ) {
		var item = document.createElement( 'li' );
		item.style.padding = '.15em 0';

		var childrenBox = null;

		if ( node.hasChildren ) {
			var toggle = document.createElement( 'button' );
			toggle.type = 'button';
			toggle.className = 'button-link';
			toggle.setAttribute( 'aria-expanded', 'false' );
			toggle.textContent = '▸';
			toggle.style.marginRight = '.4em';

			toggle.addEventListener( 'click', function () {
				var expanded = 'true' === toggle.getAttribute( 'aria-expanded' );

				if ( expanded ) {
					toggle.setAttribute( 'aria-expanded', 'false' );
					toggle.textContent = '▸';
					childrenBox.hidden = true;

					return;
				}

				toggle.setAttribute( 'aria-expanded', 'true' );
				toggle.textContent = '▾';
				childrenBox.hidden = false;

				// Load once, on first expansion.
				if ( ! childrenBox.getAttribute( 'data-loaded' ) ) {
					childrenBox.setAttribute( 'data-loaded', '1' );
					loadLevel( childrenBox, node.id );
				}
			} );

			item.appendChild( toggle );
		} else {
			var spacer = document.createElement( 'span' );
			spacer.textContent = '　';
			item.appendChild( spacer );
		}

		if ( node.isLeaf ) {
			var pick = document.createElement( 'button' );
			pick.type = 'button';
			pick.className = 'button-link';
			pick.textContent = node.name;
			pick.addEventListener( 'click', function () {
				select( node.id, node.name, '' );
			} );
			item.appendChild( pick );
		} else {
			// Branches are shown for navigation but not selectable — the server refuses them anyway, and an
			// enabled-looking control that fails on submit is worse than a disabled one.
			var label = document.createElement( 'span' );
			label.textContent = node.name;
			label.className = 'inpost-vh-disabled';
			label.title = i18n.leafOnly || '';
			item.appendChild( label );
		}

		if ( node.linkCount > 0 ) {
			var badge = document.createElement( 'span' );
			badge.className = 'inpost-vh-pill inpost-vh-pill--ok';
			badge.style.marginLeft = '.5em';
			badge.textContent = String( node.linkCount );
			item.appendChild( badge );
		}

		if ( node.hasChildren ) {
			childrenBox = document.createElement( 'div' );
			childrenBox.hidden = true;
			item.appendChild( childrenBox );
		}

		return item;
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		searchInput  = document.getElementById( 'inpost-vh-category-search' );
		resultsBox   = document.getElementById( 'inpost-vh-search-results' );
		treeBox      = document.getElementById( 'inpost-vh-tree' );
		selectedBox  = document.getElementById( 'inpost-vh-selected' );
		mappingField = document.getElementById( 'inpost-vh-mapping-id' );

		if ( ! searchInput || ! resultsBox || ! mappingField || ! selectedBox ) {
			return;
		}

		searchInput.addEventListener( 'input', onSearchInput );

		var toggleTree = document.getElementById( 'inpost-vh-toggle-tree' );

		if ( toggleTree && treeBox ) {
			toggleTree.addEventListener( 'click', function () {
				var expanded = 'true' === toggleTree.getAttribute( 'aria-expanded' );

				toggleTree.setAttribute( 'aria-expanded', expanded ? 'false' : 'true' );
				treeBox.hidden = expanded;

				if ( ! expanded && ! treeBox.getAttribute( 'data-loaded' ) ) {
					treeBox.setAttribute( 'data-loaded', '1' );
					loadLevel( treeBox, 0 );
				}
			} );
		}

		// Refuse to submit without a category rather than letting the server reject it.
		var form = mappingField.closest( 'form' );

		if ( form ) {
			form.addEventListener( 'submit', function ( event ) {
				if ( ! mappingField.value || '0' === mappingField.value ) {
					event.preventDefault();
					searchInput.focus();

					if ( window.wp && window.wp.a11y && window.wp.a11y.speak ) {
						window.wp.a11y.speak( i18n.leafOnly || '' );
					}
				}
			} );
		}
	} );
}() );
