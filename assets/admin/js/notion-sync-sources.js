/**
 * Sources tab behaviour — per-source enable toggles, database routing, and the
 * webhook secret controls. Previously an inline <script> printed by
 * Integrations\SourcesScreen::renderScript().
 *
 * The nonce rides the container's data-nonce attribute (it is page-specific);
 * the ajax URL and the three action names arrive via wp_localize_script as
 * `gatherGroveNotionSyncSources`. User-facing text is translated through `wp.i18n`,
 * registered by wp_set_script_translations() in
 * Settings::enqueueAdminAssets(); `wp-i18n` is a declared dependency, and the
 * fallback below only matters if that dependency is ever dropped.
 */
( function () {
	'use strict';

	var i18n = ( window.wp && window.wp.i18n ) || {};
	var __ = i18n.__ || function ( text ) { return text; };

	var root = document.querySelector( '.gg-notion-sync-sources' );
	if ( ! root ) {
		return;
	}

	var cfg = window.gatherGroveNotionSyncSources || {};
	var ajaxUrl = cfg.ajaxUrl || '';
	var actions = cfg.actions || {};
	var nonce = root.getAttribute( 'data-nonce' );

	function post( action, data ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( '_wpnonce', nonce );
		Object.keys( data ).forEach( function ( key ) {
			body.append( key, data[ key ] );
		} );

		return fetch( ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} ).then( function ( response ) {
			return response.json();
		} );
	}

	function flash( el, message ) {
		if ( ! el ) {
			return;
		}
		el.textContent = message;
		setTimeout( function () {
			el.textContent = '';
		}, 2000 );
	}

	root.querySelectorAll( '.gg-notion-sync-source[data-source]' ).forEach( function ( card ) {
		var source = card.getAttribute( 'data-source' );
		var saved = card.querySelector( '.gg-notion-sync-source__saved' );

		var toggle = card.querySelector( '.gg-notion-sync-source__enabled' );
		if ( toggle ) {
			toggle.addEventListener( 'change', function () {
				post( actions.toggle, {
					source: source,
					enabled: toggle.checked ? '1' : '0'
				} ).then( function ( res ) {
					var ok = toggle.checked
						? __( 'On', 'gather-grove-notion-sync' )
						: __( 'Off', 'gather-grove-notion-sync' );
					flash( saved, res && res.success ? ok : __( 'Error', 'gather-grove-notion-sync' ) );
				} );
			} );
		}

		var db = card.querySelector( '.gg-notion-sync-source__db' );
		if ( db ) {
			db.addEventListener( 'change', function () {
				post( actions.route, {
					source: source,
					database: db.value
				} ).then( function ( res ) {
					flash( saved, res && res.success
						? __( 'Saved', 'gather-grove-notion-sync' )
						: __( 'Error', 'gather-grove-notion-sync' ) );
				} );
			} );
		}
	} );

	var gen = root.querySelector( '.gg-notion-sync-webhook-gen' );
	if ( gen ) {
		gen.addEventListener( 'click', function () {
			post( actions.secret, { op: 'generate' } ).then( function ( res ) {
				if ( res && res.success ) {
					var input = root.querySelector( '.gg-notion-sync-source__secret' );
					if ( input ) {
						input.value = res.data.secret;
						input.focus();
						input.select();
					}
				}
			} );
		} );
	}

	var clear = root.querySelector( '.gg-notion-sync-webhook-clear' );
	if ( clear ) {
		clear.addEventListener( 'click', function () {
			if ( ! window.confirm( __( 'Disable the webhook by clearing its secret?', 'gather-grove-notion-sync' ) ) ) {
				return;
			}
			post( actions.secret, { op: 'clear' } ).then( function () {
				window.location.reload();
			} );
		} );
	}
}() );
