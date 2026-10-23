/**
 * WPMove Migration Connector — app shell (same file in the Lite and the Premium).
 *
 * Progressive layer over the existing screen, modelled on the wpmove.app app:
 * a step sidebar on the left, a summary rail with the main action on the right.
 * It never owns state — it READS the form and PROXIES clicks to the real
 * buttons, so wpmvc-admin.js stays the only place where anything happens.
 * Without this file (or without JS) the page works exactly as before.
 */
/* global jQuery, WPMVCShell */
( function ( $ ) {
	'use strict';

	var cfg  = window.WPMVCShell || {};
	var t    = cfg.i18n || {};
	var $wrap = $( '.wpmvc-wrap' ).first();
	if ( ! $wrap.length || $wrap.hasClass( 'wpmvc-app' ) ) {
		return;
	}

	var MARK = '<svg viewBox="0 0 34 34" width="30" height="30" fill="none" aria-hidden="true"><rect width="34" height="34" rx="9" fill="#4F46E5"/><path d="M9 12h11l-3-3M25 22H14l3 3" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>';
	var ICON = {
		help: '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6V14M12 17h.01"/></svg>',
		user: '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg>',
		arrow: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>'
	};

	function esc( s ) {
		return String( null == s ? '' : s ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}

	function host( url ) {
		var m = String( url || '' ).trim().match( /^(?:https?:\/\/)?([^\/?#]+)/i );
		return m ? m[ 1 ].replace( /^www\./, '' ) : '';
	}

	function visible( $el ) {
		return $el.length && ! $el.hasClass( 'wpmvc-hidden' ) && ! $el.closest( '.wpmvc-hidden' ).length;
	}

	function mode() {
		return $( 'input[name="wpmvc_mode"]:checked' ).val() || 'import';
	}

	/* ── Build the frame ─────────────────────────────────────────────── */

	var $main = $( '<div class="wpmvc-main"></div>' );
	$wrap.children().appendTo( $main );

	var $side = $(
		'<aside class="wpmvc-side" aria-label="' + esc( t.steps ) + '">' +
			'<div class="wpmvc-side__brand">' + MARK + '<span>WPMove<small>' + esc( t.product ) + '</small></span></div>' +
			'<span class="wpmvc-side__label">' + esc( t.steps ) + '</span>' +
			'<nav class="wpmvc-side__nav"></nav>' +
			'<div class="wpmvc-plan">' +
				'<div class="wpmvc-plan__head"><strong></strong><span class="wpmvc-pill"></span></div>' +
				'<p class="wpmvc-plan__text"></p>' +
			'</div>' +
			'<div class="wpmvc-side__foot">' +
				'<a class="wpmvc-side__small" href="' + esc( cfg.account_url ) + '" target="_blank" rel="noopener">' + ICON.user + esc( t.account ) + '</a>' +
				'<a class="wpmvc-side__small" href="' + esc( cfg.help_url ) + '" target="_blank" rel="noopener">' + ICON.help + esc( t.help ) + '</a>' +
			'</div>' +
		'</aside>'
	);

	var $rail = $(
		'<aside class="wpmvc-rail" aria-label="' + esc( t.summary ) + '">' +
			'<h2 class="wpmvc-rail__title">' + esc( t.summary ) + '</h2>' +
			'<div class="wpmvc-recap"></div>' +
			'<div class="wpmvc-rail__actions"></div>' +
			'<p class="wpmvc-rail__note"></p>' +
		'</aside>'
	);

	$wrap.addClass( 'wpmvc-app' ).append( $side, $main, $rail );

	/* ── Sidebar: one step per visible card ──────────────────────────── */

	function cardTitle( $card ) {
		var $h = $card.children( 'h2' ).first().clone();
		$h.find( '.wpmvc-step, .wpmvc-badge, .wpmvc-lock' ).remove();
		return $.trim( $h.text() );
	}

	function steps() {
		return $main.find( '.wpmvc-card' ).filter( function () {
			return visible( $( this ) ) && $( this ).children( 'h2' ).length;
		} );
	}

	function isDone( $card ) {
		var m = mode();
		if ( $card.find( 'input[name="wpmvc_mode"]' ).length ) {
			return true;
		}
		if ( $card.find( '#wpmvc_api_key' ).length ) {
			return $( '#wpmvc-premium-modes' ).hasClass( 'wpmvc-unlocked' );
		}
		if ( $card.find( '#wpmvc_remote_url' ).length ) {
			return '' !== $.trim( $( '#wpmvc_remote_url' ).val() ) && '' !== $.trim( $( '#wpmvc_remote_user' ).val() ) &&
				'' !== $.trim( $( '#wpmvc-remote-info' ).text() ) && ! $( '#wpmvc-remote-info' ).hasClass( 'wpmvc-key-info--error' );
		}
		if ( $card.is( '#wpmvc-card-import' ) ) {
			var f = $( '#wpmvc_import_file' )[ 0 ];
			return !! ( f && f.files && f.files.length );
		}
		return 'pull' === m || 'push' === m ? $card.find( '.wpmvc-ptype:checked' ).length > 0 && $card.find( '.wpmvc-ptype' ).length > 0 : false;
	}

	var current = null;

	function renderNav() {
		var $nav = $side.find( '.wpmvc-side__nav' ).empty();
		steps().each( function ( i ) {
			var $card = $( this );
			if ( ! this.id ) {
				this.id = 'wpmvc-step-' + i + '-' + Math.random().toString( 36 ).slice( 2, 7 );
			}
			var done = isDone( $card );
			$( '<button type="button" class="wpmvc-side__link"></button>' )
				.toggleClass( 'is-done', done )
				.toggleClass( 'is-on', current === this.id )
				.attr( 'data-target', this.id )
				.append( $( '<span class="wpmvc-side__dot"></span>' ).text( done ? '✓' : i + 1 ) )
				.append( $( '<span class="wpmvc-side__text"></span>' ).text( cardTitle( $card ) ) )
				.appendTo( $nav );
		} );
	}

	$side.on( 'click', '.wpmvc-side__link', function () {
		var el = document.getElementById( $( this ).attr( 'data-target' ) );
		if ( ! el ) {
			return;
		}
		var top = el.getBoundingClientRect().top + window.pageYOffset - 48;
		window.scrollTo( { top: top, behavior: 'smooth' } );
		$( el ).removeClass( 'wpmvc-flash' );
		void el.offsetWidth;
		$( el ).addClass( 'wpmvc-flash' );
	} );

	/* Current step = the last card whose top has passed the upper third. */
	function spy() {
		var line = window.innerHeight / 3;
		var id   = null;
		steps().each( function () {
			if ( this.getBoundingClientRect().top <= line ) {
				id = this.id;
			}
		} );
		if ( ! id ) {
			var $first = steps().first();
			id = $first.length ? $first[ 0 ].id : null;
		}
		if ( id !== current ) {
			current = id;
			$side.find( '.wpmvc-side__link' ).each( function () {
				$( this ).toggleClass( 'is-on', $( this ).attr( 'data-target' ) === current );
			} );
		}
	}

	/* ── Plan box ────────────────────────────────────────────────────── */

	function renderPlan() {
		var $p = $side.find( '.wpmvc-plan' );
		var unlocked = $( '#wpmvc-premium-modes' ).hasClass( 'wpmvc-unlocked' );
		var info = $.trim( $( '#wpmvc-key-info' ).text() );
		if ( cfg.premium ) {
			$p.find( 'strong' ).text( t.premium );
			$p.find( '.wpmvc-pill' ).text( unlocked ? t.active : t.file_only ).toggleClass( 'is-ok', unlocked );
			$p.find( '.wpmvc-plan__text' ).text( unlocked ? ( info || t.direct_on ) : t.need_key );
		} else {
			$p.find( 'strong' ).text( t.free );
			$p.find( '.wpmvc-pill' ).text( t.file_only );
			$p.find( '.wpmvc-plan__text' ).html( esc( t.lite_text ) + ' <a href="#" class="wpmvc-upsell-trigger">' + esc( t.upgrade ) + '</a>' );
		}
	}

	/* ── Summary rail ────────────────────────────────────────────────── */

	function chips( list ) {
		if ( ! list.length ) {
			return '<span class="wpmvc-recap__empty">' + esc( t.not_set ) + '</span>';
		}
		return '<span class="wpmvc-recap__chips">' + $.map( list, function ( c ) {
			return '<span class="wpmvc-chip">' + esc( c ) + '</span>';
		} ).join( '' ) + '</span>';
	}

	function row( key, html ) {
		return '<div class="wpmvc-recap__row"><span class="wpmvc-recap__k">' + esc( key ) + '</span><div class="wpmvc-recap__v">' + html + '</div></div>';
	}

	function labelsOf( selector ) {
		return $( selector ).filter( ':checked' ).map( function () {
			return $.trim( $( this ).closest( 'label' ).text() );
		} ).get();
	}

	function proxy( $real, cls ) {
		if ( ! $real.length || ! visible( $real ) ) {
			return null;
		}
		return $( '<button type="button" class="wpmvc-btn"></button>' )
			.addClass( cls )
			.text( $.trim( $real.text() ) )
			.prop( 'disabled', $real.prop( 'disabled' ) )
			.on( 'click', function () {
				$real.trigger( 'click' );
			} );
	}

	function renderRail() {
		var m       = mode();
		// Le formulaire reste masqué APRÈS la fin, jusqu'au clic sur « Retour » :
		// c'est ce bouton, affiché seulement en fin de run, qui distingue « en
		// cours » de « terminé » — sinon le récapitulatif annonçait une migration
		// en cours alors qu'elle était finie.
		var hidden   = ! visible( $( '#wpmvc-config' ) );
		var finished = hidden && visible( $( '#wpmvc-back' ) );
		var running  = hidden && ! finished;
		var self    = host( cfg.home_url );
		var remote  = host( $( '#wpmvc_remote_url' ).val() );
		var remoteV = remote ? esc( remote ) : '<span class="wpmvc-recap__empty">' + esc( t.not_set ) + '</span>';
		// Sans l'étiquette « Pull »/« Push », réservée aux cartes.
		var title   = $.trim( $( 'input[name="wpmvc_mode"]:checked' ).closest( 'label' ).find( '.wpmvc-mode__title' ).clone().children( '.wpmvc-mode__tag' ).remove().end().text() );
		var premium = 'pull' === m || 'push' === m;
		var from, to, types, opts = [];

		if ( 'export' === m ) {
			from = esc( self );
			to   = esc( t.file );
			types = labelsOf( '.wpmvc-exp-ptype' );
			if ( $( '#wpmvc_exp_taxonomies' ).is( ':checked' ) ) {
				opts.push( t.taxonomies );
			}
			opts.push( t.status + ': ' +$.trim( $( '#wpmvc_exp_status option:selected' ).text() ) );
		} else if ( 'import' === m ) {
			var f = $( '#wpmvc_import_file' )[ 0 ];
			from  = f && f.files && f.files.length ? esc( f.files[ 0 ].name ) : esc( t.file );
			to    = esc( self );
			types = labelsOf( '.wpmvc-imp-ptype' );
		} else {
			from = 'pull' === m ? remoteV : esc( self );
			to   = 'pull' === m ? esc( self ) : remoteV;
			types = labelsOf( '.wpmvc-ptype' );
			var ids = $.trim( $( '#wpmvc-target-ids' ).val() );
			if ( ids ) {
				types = [ ( window.WPMVCAdmin && WPMVCAdmin.i18n && WPMVCAdmin.i18n.selected_n ? WPMVCAdmin.i18n.selected_n : '%d' ).replace( '%d', ids.split( ',' ).length ) ];
			}
			opts.push( t.status + ': ' +$.trim( $( '#wpmvc_status option:selected' ).text() ) );
			if ( $( '#wpmvc_skip_existing' ).is( ':checked' ) ) {
				opts.push( t.skip_existing );
			}
			if ( $( '#wpmvc_import_taxonomies' ).is( ':checked' ) ) {
				opts.push( t.taxonomies );
			}
			if ( $( '#wpmvc_import_comments' ).is( ':checked' ) ) {
				opts.push( t.comments );
			}
			if ( $( '#wpmvc_delta_mode' ).is( ':checked' ) ) {
				opts.push( t.sync );
			}
			if ( $( '#wpmvc_import_media' ).is( ':checked' ) && ! $( '#wpmvc_import_media' ).prop( 'disabled' ) ) {
				opts.push( $( '#wpmvc_skip_media' ).is( ':checked' ) ? t.media_reuse : t.media_replace );
			}
		}

		var html = row( t.mode, '<span class="wpmvc-recap__strong">' + esc( title ) + '</span> <span class="wpmvc-pill' + ( premium ? ' is-premium' : '' ) + '">' + esc( premium ? t.premium : t.free ) + '</span>' );
		html += row( t.route, '<span class="wpmvc-route"><span>' + from + '</span>' + ICON.arrow + '<span>' + to + '</span></span>' );
		html += row( t.content, chips( types ) );
		if ( opts.length ) {
			html += row( t.options, chips( opts ) );
		}
		// Réglages du site (lot A, Premium) : ils modifient la cible elle-même —
		// ligne à part, en ambre, comme dans l'app wpmove.app.
		if ( premium ) {
			var site = [];
			if ( $( '#wpmvc_site_identity' ).is( ':checked' ) ) {
				site.push( t.site_identity );
			}
			if ( $( '#wpmvc_site_general' ).is( ':checked' ) ) {
				site.push( t.site_general );
			}
			if ( $( '#wpmvc_site_menus' ).is( ':checked' ) ) {
				site.push( t.site_menus );
			}
			if ( site.length ) {
				html += row( t.site, chips( site ).replace( /wpmvc-chip"/g, 'wpmvc-chip wpmvc-chip--warn"' ) );
			}
		}
		$rail.find( '.wpmvc-recap' ).html( html );

		var $actions = $rail.find( '.wpmvc-rail__actions' ).empty();
		var note = '';
		if ( running ) {
			note = t.running;
		} else if ( finished ) {
			note = ''; // Le bilan est dans la carte Progression ; rien à lancer d'ici.
		} else if ( 'export' === m ) {
			$actions.append( proxy( $( '#wpmvc-export' ), 'wpmvc-btn--primary wpmvc-btn--block' ) );
			note = t.note_export;
		} else if ( 'import' === m ) {
			$actions.append( proxy( $( '#wpmvc-import' ), 'wpmvc-btn--primary wpmvc-btn--block' ) );
			note = t.note_import;
		} else {
			$actions.append( proxy( $( '#wpmvc-start' ), 'wpmvc-btn--primary wpmvc-btn--block' ) );
			$actions.append( proxy( $( '#wpmvc-preflight' ), 'wpmvc-btn--ghost wpmvc-btn--block' ) );
			note = t.note_direct;
		}
		$rail.find( '.wpmvc-rail__note' ).text( note ).toggleClass( 'wpmvc-hidden', ! note );
	}

	/* ── Refresh loop: inputs, class toggles, text updates ───────────── */

	var queued = false;
	function refresh() {
		if ( queued ) {
			return;
		}
		queued = true;
		window.requestAnimationFrame( function () {
			queued = false;
			renderNav();
			renderPlan();
			renderRail();
			spy();
		} );
	}

	$main.on( 'change input', 'input, select', refresh );
	if ( window.MutationObserver ) {
		new MutationObserver( function ( records ) {
			for ( var i = 0; i < records.length; i++ ) {
				var target = records[ i ].target;
				var el     = 1 === target.nodeType ? target : target.parentElement;
				// Ignore the live log: it changes every batch and says nothing to the frame.
				if ( el && el.closest( '#wpmvc-log-output, #wpmvc-free-log, .wpmvc-preflight' ) ) {
					continue;
				}
				refresh();
				return;
			}
		} ).observe( $main[ 0 ], { attributes: true, attributeFilter: [ 'class', 'disabled' ], subtree: true, childList: true, characterData: true } );
	}
	$( window ).on( 'scroll resize', function () {
		window.requestAnimationFrame( spy );
	} );

	refresh();
}( jQuery ) );
