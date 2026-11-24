/**
 * DK Post Sync for Google Docs: settings page.
 *
 * Copy button and confirmations on every tab; on the Sync tab, live counts
 * and a browser-driven sync loop. Every control stays disabled until the
 * server reports the Google connection is ready (state.ready).
 */
( function () {
	'use strict';

	var cfg = window.DKNM_GDOCS || {};
	var t = cfg.i18n || {};

	function $( sel ) { return document.querySelector( sel ); }

	// Copy buttons.
	document.querySelectorAll( '.dknm-gdocs-copy-btn' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var input = $( btn.getAttribute( 'data-copy' ) );
			if ( ! input ) { return; }
			var done = function () {
				btn.textContent = t.copied || 'Copied';
				setTimeout( function () { btn.textContent = t.copy || 'Copy'; }, 2000 );
			};
			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( input.value ).then( done, function () { input.select(); } );
			} else {
				input.select();
				try { document.execCommand( 'copy' ); done(); } catch ( e ) {}
			}
		} );
	} );

	// Confirmations.
	document.querySelectorAll( 'form.dknm-gdocs-confirm' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function ( ev ) {
			var key = form.getAttribute( 'data-confirm' ) === 'reset' ? 'confirmReset' : 'confirmDisc';
			if ( ! window.confirm( t[ key ] || 'Are you sure?' ) ) { ev.preventDefault(); }
		} );
	} );

	if ( cfg.tab !== 'sync' || ! $( '#dknm-gdocs-sync' ) ) {
		return;
	}

	var state = cfg.state || {};
	var looping = false;

	function fmt( n ) { return ( n || 0 ).toLocaleString(); }
	function esc( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}
	function safeUrl( u ) { return /^https?:\/\//i.test( String( u || '' ) ) ? esc( u ) : ''; }
	function when( ts ) {
		if ( ! ts ) { return '—'; }
		return new Date( ts * 1000 ).toLocaleString( undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' } );
	}
	function ago( ts ) {
		if ( ! ts ) { return '—'; }
		var s = Math.max( 0, Math.round( Date.now() / 1000 - ts ) );
		if ( s < 60 ) { return s + 's'; }
		if ( s < 3600 ) { return Math.round( s / 60 ) + 'm'; }
		if ( s < 86400 ) { return Math.round( s / 3600 ) + 'h'; }
		return when( ts );
	}

	function post( action, data ) {
		var body = new URLSearchParams( Object.assign( { action: 'dknm_gdocs_' + action, nonce: cfg.nonce }, data || {} ) );
		return fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) {
				if ( j && j.data && j.data.state ) {
					state = j.data.state;
					render();
				}
				if ( ! j || ! j.success ) {
					throw new Error( ( j && j.data && j.data.message ) || t.failed || 'Request failed.' );
				}
				return j.data;
			} );
	}

	function setStatus( text, kind ) {
		var el = $( '#dknm-gdocs-status' );
		el.textContent = text || '';
		el.className = 'dknm-gdocs-status' + ( kind ? ' is-' + kind : '' );
	}

	function postCell( r ) {
		var title = esc( r.title ) + ' <span class="dknm-gdocs-id">#' + esc( r.id ) + '</span>';
		var href = safeUrl( r.edit );
		return href ? '<a href="' + href + '">' + title + '</a>' : title;
	}

	function docLink( u, label ) {
		var href = safeUrl( u );
		return href ? '<a href="' + href + '" target="_blank" rel="noopener noreferrer">' + esc( label ) + '</a>' : '';
	}

	function render() {
		var c = state.counts || {};
		var ready = !! state.ready;
		document.querySelectorAll( '[data-count]' ).forEach( function ( el ) {
			el.textContent = fmt( c[ el.getAttribute( 'data-count' ) ] );
		} );
		$( '.dknm-gdocs-card-failed' ).classList.toggle( 'is-alert', ( c.failed || 0 ) > 0 );

		var meta = [];
		meta.push( esc( t.lastDoc ) + ' ' + ( c.last_sync ? ago( c.last_sync ) : esc( t.never ) ) );
		if ( c.trashed ) { meta.push( fmt( c.trashed ) + ' ' + esc( t.inTrash ) ); }
		if ( ready && state.next_cron ) {
			meta.push( esc( t.nextRun ) + ' ' + ( state.next_cron <= state.now ? esc( t.dueNow ) : Math.max( 1, Math.round( ( state.next_cron - state.now ) / 60 ) ) + 'm' ) );
		}
		if ( state.paused ) { meta.push( '<strong>' + esc( t.paused ) + '</strong>' ); }
		$( '#dknm-gdocs-meta' ).innerHTML = meta.join( ' · ' );

		var run = state.run;
		var prog = $( '#dknm-gdocs-progress' );
		if ( run && run.total ) {
			var done = Math.max( 0, run.total - ( c.queued || 0 ) );
			var pct = Math.min( 100, Math.round( 100 * done / run.total ) );
			prog.hidden = false;
			prog.querySelector( '.dknm-gdocs-bar span' ).style.width = pct + '%';
			prog.querySelector( 'p' ).textContent = fmt( done ) + ' ' + t.of + ' ' + fmt( run.total ) + ' ' + t.processed + ' (' + pct + '%)' +
				( run.finished ? ' — ' + t.finished + ' ' + when( run.finished ) : ' — ' + t.started + ' ' + when( run.started ) );
		} else {
			prog.hidden = true;
		}

		// Gate: nothing is clickable until the connection is ready.
		$( '#dknm-gdocs-sync' ).disabled = ! ready || looping;
		$( '#dknm-gdocs-pause' ).disabled = ! ready || !! state.paused;
		$( '#dknm-gdocs-resume' ).disabled = ! ready || ( ! state.paused && ( looping || ! c.queued ) );
		$( '#dknm-gdocs-retry' ).disabled = ! ready || ! c.failed;
		$( '#dknm-gdocs-clear' ).disabled = ! ready || ! c.queued;

		var q = state.queue || [];
		$( '#dknm-gdocs-queue-count' ).textContent = c.queued ? '(' + fmt( c.queued ) + ( c.queued > q.length ? ', ' + String( t.shown ).replace( '%d', q.length ) : '' ) + ')' : '';
		$( '#dknm-gdocs-queue' ).innerHTML = q.length ? q.map( function ( r ) {
			return '<tr><td>' + postCell( r ) + '</td><td>' + esc( r.status ) + '</td><td>' + esc( r.action ) + ' ' + docLink( r.doc, t.doc ) +
				'</td><td>' + ago( r.queued ) + '</td><td>' + esc( r.attempts || '' ) + '</td><td class="dknm-gdocs-err">' + esc( r.error ) + '</td></tr>';
		} ).join( '' ) : '<tr><td colspan="6">' + esc( t.queueEmpty ) + '</td></tr>';

		var f = state.failed || [];
		$( '#dknm-gdocs-failed-panel' ).hidden = ! f.length;
		$( '#dknm-gdocs-failed' ).innerHTML = f.map( function ( r ) {
			return '<tr><td>' + postCell( r ) + '</td><td>' + esc( r.status ) + '</td><td>' + ( docLink( r.doc, t.doc ) || '—' ) + '</td><td class="dknm-gdocs-err">' + esc( r.error ) + '</td></tr>';
		} ).join( '' );

		var log = state.log || [];
		$( '#dknm-gdocs-log' ).innerHTML = log.length ? log.map( function ( e ) {
			return '<tr class="dknm-gdocs-ev-' + esc( e.action ) + '"><td>' + when( e.t ) + '</td><td>' + esc( e.action ) + '</td><td>' + esc( e.msg ) +
				( e.post_id ? ' <span class="dknm-gdocs-id">#' + esc( e.post_id ) + '</span>' : '' ) + '</td><td>' + docLink( e.doc_url, t.open ) + '</td><td>' + esc( e.via ) + '</td></tr>';
		} ).join( '' ) : '<tr><td colspan="5">' + esc( t.nothingYet ) + '</td></tr>';
	}

	function loop() {
		if ( ! looping ) { return; }
		post( 'step' ).then( function ( d ) {
			var r = d.result || {};
			if ( r.status === 'blocked' || r.status === 'paused' || r.status === 'error' ) {
				looping = false;
				setStatus( r.message, r.status === 'paused' ? '' : 'error' );
				render();
				return;
			}
			if ( r.status === 'busy' ) {
				setStatus( t.busy );
				setTimeout( loop, 5000 );
				return;
			}
			if ( ( state.counts || {} ).queued > 0 ) {
				setStatus( String( t.syncing ).replace( '%d', fmt( state.counts.queued ) ) );
				setTimeout( loop, 250 );
			} else {
				looping = false;
				setStatus( t.done, 'ok' );
				render();
			}
		} ).catch( function ( e ) {
			if ( ! state.ready ) {
				looping = false;
				setStatus( e.message, 'error' );
				render();
				return;
			}
			setStatus( String( t.retrying ).replace( '%s', e.message ), 'error' );
			setTimeout( loop, 15000 );
		} );
	}

	function start() {
		looping = true;
		render();
		loop();
	}

	function bind( id, fn ) {
		$( id ).addEventListener( 'click', function ( ev ) {
			ev.preventDefault();
			if ( ! state.ready ) { return; }
			fn();
		} );
	}

	bind( '#dknm-gdocs-sync', function () {
		setStatus( t.queueing );
		post( 'sync_all' ).then( start ).catch( function ( e ) { setStatus( e.message, 'error' ); } );
	} );
	bind( '#dknm-gdocs-pause', function () {
		looping = false;
		post( 'pause' ).then( function () { setStatus( t.pausedMsg ); } ).catch( function ( e ) { setStatus( e.message, 'error' ); } );
	} );
	bind( '#dknm-gdocs-resume', function () {
		post( 'resume' ).then( start ).catch( function ( e ) { setStatus( e.message, 'error' ); } );
	} );
	bind( '#dknm-gdocs-retry', function () {
		post( 'retry_failed' ).then( start ).catch( function ( e ) { setStatus( e.message, 'error' ); } );
	} );
	bind( '#dknm-gdocs-clear', function () {
		if ( ! window.confirm( t.confirmClear ) ) { return; }
		looping = false;
		post( 'clear_queue' ).then( function () { setStatus( t.cleared ); } ).catch( function ( e ) { setStatus( e.message, 'error' ); } );
	} );

	// Keep counts and the queue current (local database only).
	setInterval( function () {
		if ( ! looping && ! document.hidden ) {
			post( 'state' ).catch( function () {} );
		}
	}, 10000 );

	render();
} )();
