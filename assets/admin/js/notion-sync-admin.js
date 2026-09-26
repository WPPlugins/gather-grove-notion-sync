/**
 * Notion Sync admin behaviour.
 *
 * Every block below was previously printed as an inline <script> from the
 * matching Settings.php renderer. They are all guarded on their own DOM
 * anchors, so the whole file is enqueued once for the settings page and each
 * module quietly no-ops on the tabs where its markup is absent.
 *
 * PHP-injected values (ajax URL, nonces) arrive via wp_localize_script as
 * `gatherGroveNotionSyncAdmin`. User-facing text is translated through `wp.i18n`, whose
 * catalogue is registered by wp_set_script_translations() in
 * Settings::enqueueAdminAssets(). `wp-i18n` is a declared dependency so it is
 * always present; the fallbacks below only keep the page working if that
 * dependency is ever dropped.
 */
( function () {
	'use strict';

	var i18n = ( window.wp && window.wp.i18n ) || {};
	var __ = i18n.__ || function ( text ) { return text; };
	var sprintf = i18n.sprintf || function ( format ) { return format; };

	/** "unknown", used wherever the server gave us no error detail. */
	function unknown() {
		return __( 'unknown', 'gather-grove-notion-sync' );
	}

	/** Prefixes a failure detail with a translated "Error:" label. */
	function errorLine( detail ) {
		return sprintf(
			/* translators: %s: the error detail returned by the server. */
			__( 'Error: %s', 'gather-grove-notion-sync' ),
			detail
		);
	}

	var cfg = window.gatherGroveNotionSyncAdmin || {};
	var ajaxUrl = cfg.ajaxUrl || '';
	var nonces = cfg.nonces || {};

	/**
	 * POST to admin-ajax with a nonce, returning the decoded JSON envelope.
	 * Array values are sent as `key[]` repeats so PHP receives a real array.
	 */
	function post( action, nonce, extra ) {
		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( '_wpnonce', nonce );

		Object.keys( extra || {} ).forEach( function ( key ) {
			var value = extra[ key ];
			if ( Array.isArray( value ) ) {
				value.forEach( function ( item ) {
					body.append( key + '[]', item );
				} );
			} else {
				body.append( key, value );
			}
		} );

		return fetch( ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} ).then( function ( response ) {
			return response.json();
		} );
	}

	function errorText( error ) {
		return error && error.message ? error.message : String( error );
	}

	/** A scrollable, bordered result list shared by the page/database pickers. */
	function pickerList() {
		var list = document.createElement( 'div' );
		list.className = 'gg-notion-sync-picker__list';
		return list;
	}

	function pickerRow() {
		var row = document.createElement( 'label' );
		row.className = 'gg-notion-sync-picker__row';
		return row;
	}

	function setMessage( el, message, tone ) {
		el.innerHTML = '';
		var p = document.createElement( 'p' );
		if ( tone ) {
			p.className = 'gg-notion-sync-msg gg-notion-sync-msg--' + tone;
		}
		var em = document.createElement( 'em' );
		em.textContent = message;
		p.appendChild( em );
		el.appendChild( p );
	}

	/* ── Onboarding checklist dismiss ─────────────────────────────────── */
	( function onboarding() {
		var box = document.querySelector( '.gg-notion-sync-onboarding' );
		if ( ! box ) {
			return;
		}
		var btn = box.querySelector( '.gg-notion-sync-onboarding__dismiss' );
		if ( ! btn ) {
			return;
		}

		btn.addEventListener( 'click', function () {
			// The nonce rides the banner markup — the banner can render before
			// this script's localized payload is meaningful.
			post( 'gather_grove_notion_sync_dismiss_onboarding', box.getAttribute( 'data-nonce' ), {} );
			box.parentNode.removeChild( box );
		} );
	}() );

	/* ── Per-form "Create database" (Forms tab) ───────────────────────── */
	( function perFormDatabase() {
		var searchInput = document.getElementById( 'ns-form-page-search' );
		var searchBtn = document.getElementById( 'ns-form-page-search-btn' );
		var resultsEl = document.getElementById( 'ns-form-page-results' );
		var createBtns = Array.prototype.slice.call(
			document.querySelectorAll( '.ns-create-form-db' )
		);

		if ( ! searchBtn || ! resultsEl || ! createBtns.length ) {
			return;
		}

		var selectedPageId = null;

		function setButtonsEnabled( on ) {
			createBtns.forEach( function ( btn ) {
				if ( ! btn.dataset.done ) {
					btn.disabled = ! on;
				}
			} );
		}

		function statusFor( formId ) {
			return document.querySelector(
				'.ns-create-form-db-status[data-for="' + CSS.escape( formId ) + '"]'
			);
		}

		function renderResults( pages ) {
			resultsEl.innerHTML = '';
			if ( ! pages || ! pages.length ) {
				setMessage(
					resultsEl,
					__( 'No pages found. Make sure the integration is invited to the page in Notion (••• → Connections).', 'gather-grove-notion-sync' )
				);
				return;
			}
			pages.forEach( function ( page ) {
				var row = pickerRow();
				var radio = document.createElement( 'input' );
				radio.type = 'radio';
				radio.name = 'ns-form-parent-page';
				radio.value = page.id;
				radio.addEventListener( 'change', function () {
					selectedPageId = page.id;
					setButtonsEnabled( true );
				} );
				row.appendChild( radio );
				row.appendChild( document.createTextNode( ' ' + ( page.title || __( '(untitled)', 'gather-grove-notion-sync' ) ) ) );
				resultsEl.appendChild( row );
			} );
		}

		searchBtn.addEventListener( 'click', function () {
			setMessage( resultsEl, __( 'Searching…', 'gather-grove-notion-sync' ) );
			post( 'gather_grove_notion_sync_search_pages', nonces.createDb, {
				query: searchInput ? searchInput.value : ''
			} ).then( function ( res ) {
				if ( ! res || ! res.success ) {
					setMessage( resultsEl, ( res && res.data ) || __( 'Search failed.', 'gather-grove-notion-sync' ), 'error' );
					return;
				}
				renderResults( res.data && res.data.pages );
			} );
		} );

		createBtns.forEach( function ( btn ) {
			btn.addEventListener( 'click', function () {
				var formId = btn.dataset.formId;
				var input = document.getElementById( 'ns-override-' + formId );
				var status = statusFor( formId );

				if ( input && input.value.trim() !== '' ) {
					status.textContent = __( 'This form already has an override — clear it first.', 'gather-grove-notion-sync' );
					return;
				}
				if ( ! selectedPageId ) {
					status.textContent = __( 'Pick a parent page above first.', 'gather-grove-notion-sync' );
					return;
				}

				btn.disabled = true;
				status.textContent = __( 'Creating…', 'gather-grove-notion-sync' );

				post( 'gather_grove_notion_sync_create_form_database', nonces.createDb, {
					parent_id: selectedPageId,
					form_id: formId,
					title: btn.dataset.formName || formId
				} ).then( function ( res ) {
					if ( ! res.success ) {
						btn.disabled = false;
						status.textContent = res.data || __( 'Failed.', 'gather-grove-notion-sync' );
						status.classList.add( 'gg-notion-sync-msg--error' );
						return;
					}
					if ( input ) {
						input.value = res.data.database_id;
					}
					btn.dataset.done = '1';
					btn.textContent = __( 'Database created', 'gather-grove-notion-sync' );
					status.classList.add( 'gg-notion-sync-msg--ok' );
					status.textContent = __( 'Saved — routing is live.', 'gather-grove-notion-sync' );
				} ).catch( function () {
					btn.disabled = false;
					status.classList.add( 'gg-notion-sync-msg--error' );
					status.textContent = __( 'Request failed.', 'gather-grove-notion-sync' );
				} );
			} );
		} );
	}() );

	/* ── "Send test row" (Tools tab) ──────────────────────────────────── */
	( function testRow() {
		var btn = document.getElementById( 'ns-test-row-btn' );
		var statusEl = document.getElementById( 'ns-test-row-status' );
		if ( ! btn || ! statusEl ) {
			return;
		}

		btn.addEventListener( 'click', async function () {
			btn.disabled = true;
			statusEl.textContent = __( 'Sending…', 'gather-grove-notion-sync' );
			try {
				var extra = {};
				var formId = btn.getAttribute( 'data-form-id' ) || '';
				if ( formId ) {
					extra.form_id = formId;
				}

				var json = await post( 'gather_grove_notion_sync_test_row', nonces.testRow, extra );

				if ( ! json || ! json.success ) {
					statusEl.textContent = errorLine( json && json.data ? json.data : unknown() );
					statusEl.className = 'gg-notion-sync-msg--error';
				} else {
					var data = json.data;
					var verb;
					if ( data.action === 'created' ) {
						verb = __( 'Created new row', 'gather-grove-notion-sync' );
					} else if ( data.action === 'updated' ) {
						verb = __( 'Merged with existing test row (dedup is working)', 'gather-grove-notion-sync' );
					} else if ( data.action === 'failed' ) {
						verb = sprintf(
							/* translators: %s: the error returned by Notion. */
							__( 'Failed: %s', 'gather-grove-notion-sync' ),
							data.error || __( 'unknown error', 'gather-grove-notion-sync' )
						);
					} else {
						verb = sprintf(
							/* translators: %s: the sync action recorded, e.g. "skipped". */
							__( 'Result: %s', 'gather-grove-notion-sync' ),
							data.action
						);
					}

					statusEl.innerHTML = '';
					var span = document.createElement( 'span' );
					span.className = data.action === 'failed'
						? 'gg-notion-sync-msg--error'
						: 'gg-notion-sync-msg--ok';
					span.textContent = verb;
					statusEl.appendChild( span );

					if ( data.notion_url ) {
						statusEl.appendChild( document.createTextNode( ' — ' ) );
						var link = document.createElement( 'a' );
						link.href = data.notion_url;
						link.target = '_blank';
						link.rel = 'noopener';
						link.textContent = __( 'View in Notion ↗', 'gather-grove-notion-sync' );
						statusEl.appendChild( link );
					}
				}
			} catch ( e ) {
				statusEl.textContent = errorLine( errorText( e ) );
				statusEl.className = 'gg-notion-sync-msg--error';
			}
			btn.disabled = false;
		} );
	}() );

	/* ── "Pick from your Notion databases" (General tab) ──────────────── */
	( function databasePicker() {
		var btn = document.getElementById( 'ns-db-picker-btn' );
		var results = document.getElementById( 'ns-db-picker-results' );
		var input = document.getElementById( 'notion-db' );
		if ( ! btn || ! results || ! input ) {
			return;
		}

		function shortId( id ) {
			var clean = ( id || '' ).replace( /-/g, '' );
			return clean.length > 8 ? clean.slice( 0, 8 ) + '…' : clean;
		}

		function render( databases ) {
			results.innerHTML = '';
			if ( ! databases || ! databases.length ) {
				setMessage(
					results,
					__( 'No databases found. Make sure the integration has access (Notion ••• → Connections), or create one below.', 'gather-grove-notion-sync' )
				);
				return;
			}
			var list = pickerList();
			databases.forEach( function ( db ) {
				var row = pickerRow();

				var radio = document.createElement( 'input' );
				radio.type = 'radio';
				radio.name = 'ns-db-pick';
				radio.value = db.id;
				radio.addEventListener( 'change', function () {
					input.value = db.id;
				} );
				row.appendChild( radio );

				var strong = document.createElement( 'strong' );
				strong.textContent = db.title;
				row.appendChild( strong );

				var meta = document.createElement( 'span' );
				meta.className = 'description gg-notion-sync-picker__meta';
				meta.textContent = shortId( db.id );
				row.appendChild( meta );

				list.appendChild( row );
			} );
			results.appendChild( list );
		}

		btn.addEventListener( 'click', async function () {
			btn.disabled = true;
			setMessage( results, __( 'Loading your databases…', 'gather-grove-notion-sync' ) );
			try {
				var res = await post( 'gather_grove_notion_sync_search_databases', nonces.createDb, { query: '' } );
				if ( ! res || ! res.success ) {
					setMessage( results, errorLine( res && res.data ? res.data : unknown() ), 'error' );
				} else {
					render( res.data.databases );
				}
			} catch ( e ) {
				setMessage( results, errorLine( errorText( e ) ), 'error' );
			}
			btn.disabled = false;
		} );
	}() );

	/* ── "Create Database" section (General tab) ──────────────────────── */
	( function createDatabase() {
		var searchInput = document.getElementById( 'ns-page-search' );
		var searchBtn = document.getElementById( 'ns-page-search-btn' );
		var resultsEl = document.getElementById( 'ns-page-results' );
		var titleInput = document.getElementById( 'ns-new-db-title' );
		var createBtn = document.getElementById( 'ns-create-db-btn' );
		var statusEl = document.getElementById( 'ns-create-db-status' );
		var resultEl = document.getElementById( 'ns-create-db-result' );

		if ( ! searchBtn || ! resultsEl || ! createBtn ) {
			return;
		}

		var selectedPageId = null;

		function renderResults( pages ) {
			resultsEl.innerHTML = '';
			if ( ! pages || ! pages.length ) {
				setMessage(
					resultsEl,
					__( 'No pages found. Make sure the integration is invited to the page in Notion (••• → Connections).', 'gather-grove-notion-sync' )
				);
				return;
			}
			var list = pickerList();
			pages.forEach( function ( page ) {
				var label = pickerRow();

				var radio = document.createElement( 'input' );
				radio.type = 'radio';
				radio.name = 'ns-page-pick';
				radio.value = page.id;
				radio.addEventListener( 'change', function () {
					selectedPageId = page.id;
					createBtn.disabled = false;
					statusEl.textContent = sprintf(
						/* translators: %s: title of the Notion page the database will be created under. */
						__( 'Will create under: %s', 'gather-grove-notion-sync' ),
						page.title
					);
				} );
				label.appendChild( radio );

				var strong = document.createElement( 'strong' );
				strong.textContent = page.title;
				label.appendChild( strong );

				if ( page.url ) {
					var link = document.createElement( 'a' );
					link.href = page.url;
					link.target = '_blank';
					link.rel = 'noopener';
					link.textContent = ' ↗';
					link.className = 'gg-notion-sync-picker__external';
					link.addEventListener( 'click', function ( event ) {
						event.stopPropagation();
					} );
					label.appendChild( link );
				}

				list.appendChild( label );
			} );
			resultsEl.appendChild( list );
		}

		async function search() {
			searchBtn.disabled = true;
			setMessage( resultsEl, __( 'Searching…', 'gather-grove-notion-sync' ) );
			createBtn.disabled = true;
			selectedPageId = null;
			try {
				var res = await post( 'gather_grove_notion_sync_search_pages', nonces.createDb, {
					query: searchInput ? searchInput.value : ''
				} );
				if ( ! res || ! res.success ) {
					setMessage( resultsEl, errorLine( res && res.data ? res.data : unknown() ), 'error' );
				} else {
					renderResults( res.data.pages );
				}
			} catch ( e ) {
				setMessage( resultsEl, errorLine( errorText( e ) ), 'error' );
			}
			searchBtn.disabled = false;
		}

		function notice( tone, message, asCode ) {
			resultEl.innerHTML = '';
			var wrap = document.createElement( 'div' );
			wrap.className = 'notice notice-' + tone + ' inline';
			var p = document.createElement( 'p' );
			p.textContent = message;
			if ( asCode ) {
				var code = document.createElement( 'code' );
				code.textContent = asCode;
				p.appendChild( code );
			}
			wrap.appendChild( p );
			resultEl.appendChild( wrap );
		}

		async function createDb() {
			if ( ! selectedPageId ) {
				return;
			}
			createBtn.disabled = true;
			statusEl.textContent = __( 'Creating…', 'gather-grove-notion-sync' );
			resultEl.innerHTML = '';
			try {
				var res = await post( 'gather_grove_notion_sync_create_database', nonces.createDb, {
					parent_id: selectedPageId,
					title: titleInput ? titleInput.value : ''
				} );
				if ( ! res || ! res.success ) {
					statusEl.textContent = '';
					notice( 'error', errorLine( res && res.data ? res.data : unknown() ) );
					createBtn.disabled = false;
					return;
				}
				var data = res.data;
				if ( data.auto_set_as_default ) {
					notice(
						'success',
						__( '✓ Database created and set as the default. Reload the page to see it in the field above.', 'gather-grove-notion-sync' )
					);
				} else {
					notice(
						'success',
						__( '✓ Database created. ID: ', 'gather-grove-notion-sync' ),
						data.database_id
					);
				}
				statusEl.textContent = '';
			} catch ( e ) {
				statusEl.textContent = '';
				notice( 'error', errorLine( errorText( e ) ) );
				createBtn.disabled = false;
			}
		}

		searchBtn.addEventListener( 'click', search );
		if ( searchInput ) {
			searchInput.addEventListener( 'keydown', function ( event ) {
				if ( event.key === 'Enter' ) {
					event.preventDefault();
					search();
				}
			} );
		}
		createBtn.addEventListener( 'click', createDb );
	}() );

	/* ── Retry queue: clear dead letters (Tools tab) ──────────────────── */
	( function retryQueue() {
		var clearBtn = document.getElementById( 'ns-retry-clear' );
		var statusEl = document.getElementById( 'ns-retry-status' );
		if ( ! clearBtn || ! statusEl ) {
			return;
		}

		clearBtn.addEventListener( 'click', function () {
			if ( ! window.confirm( __( 'Clear all dead-lettered Notion writes? This cannot be undone.', 'gather-grove-notion-sync' ) ) ) {
				return;
			}
			clearBtn.disabled = true;
			statusEl.textContent = __( 'Working…', 'gather-grove-notion-sync' );

			post( 'gather_grove_notion_sync_retry_clear', nonces.retry, {} )
				.then( function ( res ) {
					statusEl.textContent = res && res.success
						? __( 'Done. Reload the page to see updated counts.', 'gather-grove-notion-sync' )
						: errorLine( res && res.data ? JSON.stringify( res.data ) : unknown() );
				} )
				.catch( function ( e ) {
					statusEl.textContent = errorLine( errorText( e ) );
				} )
				.finally( function () {
					clearBtn.disabled = false;
				} );
		} );
	}() );

	/* ── Activity log: clear (Activity tab) ───────────────────────────── */
	( function activityLog() {
		var btn = document.getElementById( 'ns-log-clear' );
		var statusEl = document.getElementById( 'ns-log-status' );
		if ( ! btn || ! statusEl ) {
			return;
		}

		btn.addEventListener( 'click', async function () {
			var proceed = window.confirm(
				__( 'Clear the entire activity log? This does not affect what is in Notion — only the local record of sync attempts.', 'gather-grove-notion-sync' )
			);
			if ( ! proceed ) {
				return;
			}
			btn.disabled = true;
			statusEl.textContent = __( 'Clearing…', 'gather-grove-notion-sync' );
			try {
				var json = await post( 'gather_grove_notion_sync_clear_log', nonces.log, {} );
				statusEl.textContent = json && json.success
					? __( 'Cleared. Reload the page.', 'gather-grove-notion-sync' )
					: __( 'Error.', 'gather-grove-notion-sync' );
			} catch ( e ) {
				statusEl.textContent = errorLine( errorText( e ) );
			}
			btn.disabled = false;
		} );
	}() );

	/* ── Backfill runner (Tools tab) ──────────────────────────────────── */
	( function backfill() {
		var startBtn = document.getElementById( 'ns-backfill-start' );
		var resetBtn = document.getElementById( 'ns-backfill-reset' );
		var statusEl = document.getElementById( 'ns-backfill-status' );
		var progressEl = document.getElementById( 'ns-backfill-progress' );
		var barEl = document.getElementById( 'ns-backfill-bar' );
		var countsEl = document.getElementById( 'ns-backfill-counts' );
		var errorsEl = document.getElementById( 'ns-backfill-errors' );
		var scopeEl = document.getElementById( 'ns-backfill-scope' );
		var onlyWrap = document.getElementById( 'ns-backfill-only-wrap' );
		var onlyEl = document.getElementById( 'ns-backfill-only' );

		if ( ! startBtn && ! resetBtn ) {
			return;
		}

		if ( scopeEl && onlyWrap ) {
			scopeEl.addEventListener( 'change', function () {
				onlyWrap.style.display = scopeEl.value === 'only' ? '' : 'none';
			} );
		}

		function selectedFormIds() {
			if ( ! scopeEl || scopeEl.value !== 'only' || ! onlyEl ) {
				return [];
			}
			var ids = [];
			for ( var i = 0; i < onlyEl.options.length; i++ ) {
				if ( onlyEl.options[ i ].selected ) {
					ids.push( onlyEl.options[ i ].value );
				}
			}
			return ids;
		}

		function renderCounts( totals, total ) {
			countsEl.textContent = sprintf(
				/* translators: 1: rows processed. 2: total rows, or "?" when not yet known. 3: created count. 4: updated count. 5: skipped count. 6: failed count. */
				__( 'Processed %1$s of %2$s: %3$s created, %4$s updated, %5$s skipped, %6$s failed', 'gather-grove-notion-sync' ),
				totals.processed,
				total || '?',
				totals.created,
				totals.updated,
				totals.skipped,
				totals.failed
			);
			var pct = total > 0 ? Math.min( 100, Math.round( ( totals.processed / total ) * 100 ) ) : 0;
			barEl.value = pct;
		}

		async function runBackfill() {
			var ids = selectedFormIds();
			if ( scopeEl && scopeEl.value === 'only' && ids.length === 0 ) {
				statusEl.textContent = __( 'Select at least one form, or switch scope to “All forms”.', 'gather-grove-notion-sync' );
				return;
			}
			startBtn.disabled = true;
			resetBtn.disabled = true;
			statusEl.textContent = __( 'Running…', 'gather-grove-notion-sync' );
			progressEl.style.display = '';
			errorsEl.innerHTML = '';

			var totals = { processed: 0, created: 0, updated: 0, skipped: 0, failed: 0 };
			var total = null;
			var offset = 0;

			try {
				while ( true ) {
					var payload = { offset: offset };
					if ( ids.length ) {
						payload.only_form_ids = ids;
					}
					var res = await post( 'gather_grove_notion_sync_backfill_chunk', nonces.backfill, payload );
					if ( ! res || ! res.success ) {
						statusEl.textContent = errorLine( res && res.data ? JSON.stringify( res.data ) : unknown() );
						break;
					}
					var data = res.data;
					if ( total === null ) {
						total = data.totalKnown || 0;
					}
					totals.processed += data.processed || 0;
					totals.created += data.created || 0;
					totals.updated += data.updated || 0;
					totals.skipped += data.skipped || 0;
					totals.failed += data.failed || 0;

					if ( data.errors && data.errors.length ) {
						data.errors.forEach( function ( msg ) {
							var li = document.createElement( 'li' );
							li.textContent = msg;
							errorsEl.appendChild( li );
						} );
					}
					renderCounts( totals, total );
					if ( data.done ) {
						statusEl.textContent = __( 'Done.', 'gather-grove-notion-sync' );
						break;
					}
					offset = data.nextOffset;
				}
			} catch ( e ) {
				statusEl.textContent = errorLine( errorText( e ) );
			}
			startBtn.disabled = false;
			resetBtn.disabled = false;
		}

		async function resetBackfill() {
			var proceed = window.confirm(
				__( 'This clears the record of which submissions have already been synced. Re-running the backfill afterwards will reprocess everything (the dedup setting decides whether duplicates merge or duplicate). Continue?', 'gather-grove-notion-sync' )
			);
			if ( ! proceed ) {
				return;
			}
			resetBtn.disabled = true;
			statusEl.textContent = __( 'Resetting…', 'gather-grove-notion-sync' );
			try {
				var res = await post( 'gather_grove_notion_sync_backfill_reset', nonces.backfill, {} );
				statusEl.textContent = res && res.success
					? __( 'Sync record cleared. Reload the page to see updated counts.', 'gather-grove-notion-sync' )
					: errorLine( res && res.data ? JSON.stringify( res.data ) : unknown() );
			} catch ( e ) {
				statusEl.textContent = errorLine( errorText( e ) );
			}
			resetBtn.disabled = false;
		}

		if ( startBtn ) {
			startBtn.addEventListener( 'click', runBackfill );
		}
		if ( resetBtn ) {
			resetBtn.addEventListener( 'click', resetBackfill );
		}
	}() );
}() );
