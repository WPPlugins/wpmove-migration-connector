/* global WPMVCAdmin, jQuery */
( function ( $ ) {
	'use strict';

	var i18n = WPMVCAdmin.i18n;

	function ajax( action, data, cb ) {
		$.post( WPMVCAdmin.ajax_url, $.extend( { action: action, nonce: WPMVCAdmin.nonce }, data ), cb );
	}

	function msg( type, text ) {
		var $m = $( '#wpmvc-msg' )
			.removeClass( 'wpmvc-hidden notice-success notice-error notice-info' )
			.addClass( 'notice-' + type );
		$m.find( 'p' ).text( text );
		if ( $m[ 0 ] && $m[ 0 ].scrollIntoView ) {
			$m[ 0 ].scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
		}
	}

	function hideMsg() {
		$( '#wpmvc-msg' ).addClass( 'wpmvc-hidden' );
	}

	/* Fill %d / %1$d… placeholders in a translated string. */
	function fmt( str ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return String( str )
			.replace( /%(\d+)\$d/g, function ( m, n ) { return args[ n - 1 ]; } )
			.replace( /%d/g, function () { return args[ i++ ]; } );
	}

	function mode() {
		return $( 'input[name="wpmvc_mode"]:checked' ).val() || 'export';
	}

	function checkedValues( selector ) {
		var out = [];
		$( selector ).each( function () {
			out.push( $( this ).val() );
		} );
		return out;
	}

	function escHtml( s ) {
		return $( '<span>' ).text( null === s || undefined === s ? '' : String( s ) ).html();
	}

	/* Show only the cards that belong to the current free mode (export / import). */
	function applyMode() {
		var m = mode();
		$( '[data-modes]' ).each( function () {
			var modes = ( $( this ).attr( 'data-modes' ) || '' ).split( ' ' );
			$( this ).toggleClass( 'wpmvc-hidden', -1 === $.inArray( m, modes ) );
		} );
		$( '#wpmvc-free-log' ).empty().addClass( 'wpmvc-hidden' );
		hideMsg();
	}

	$( 'input[name="wpmvc_mode"]' ).on( 'change', applyMode );

	/* ── Free: export to a downloadable file ── */
	function download( filename, obj ) {
		var blob = new Blob( [ JSON.stringify( obj ) ], { type: 'application/json' } );
		var url  = URL.createObjectURL( blob );
		var a    = document.createElement( 'a' );
		a.href = url;
		a.download = filename;
		document.body.appendChild( a );
		a.click();
		document.body.removeChild( a );
		setTimeout( function () { URL.revokeObjectURL( url ); }, 1000 );
	}

	$( '#wpmvc-export' ).on( 'click', function () {
		hideMsg();
		var $btn = $( this );
		$btn.prop( 'disabled', true ).text( i18n.exporting );
		ajax( 'wpmvc_export', {
			'post_types[]':     checkedValues( '.wpmvc-exp-ptype:checked' ),
			post_status:        $( '#wpmvc_exp_status' ).val(),
			include_taxonomies: $( '#wpmvc_exp_taxonomies' ).is( ':checked' ) ? 1 : 0
		}, function ( resp ) {
			$btn.prop( 'disabled', false ).text( i18n.export );
			if ( ! resp.success ) {
				msg( 'error', resp.data.message );
				return;
			}
			download( resp.data.filename, resp.data.payload );
			msg( 'success', fmt( i18n.export_done, resp.data.count ) );
		} );
	} );

	/* ── Free: import from an uploaded file ── */
	$( '#wpmvc-import' ).on( 'click', function () {
		var file = $( '#wpmvc_import_file' )[ 0 ].files[ 0 ];
		if ( ! file ) {
			msg( 'error', i18n.pick_file );
			return;
		}
		hideMsg();
		var $btn = $( this );
		$btn.prop( 'disabled', true ).text( i18n.importing );
		$( '#wpmvc-free-log' ).empty().addClass( 'wpmvc-hidden' );

		var fd = new FormData();
		fd.append( 'action', 'wpmvc_import' );
		fd.append( 'nonce', WPMVCAdmin.nonce );
		fd.append( 'file', file );
		checkedValues( '.wpmvc-imp-ptype:checked' ).forEach( function ( t ) {
			fd.append( 'post_types[]', t );
		} );

		$.ajax( {
			url: WPMVCAdmin.ajax_url,
			method: 'POST',
			data: fd,
			processData: false,
			contentType: false
		} ).done( function ( resp ) {
			$btn.prop( 'disabled', false ).text( i18n.import );
			if ( ! resp.success ) {
				msg( 'error', resp.data.message );
				return;
			}
			var $flog  = $( '#wpmvc-free-log' ).empty().removeClass( 'wpmvc-hidden' );
			var ficons = { migrated: '✓', error: '✗' };
			var fmap   = { migrated: 'success', error: 'error' };
			( resp.data.log || [] ).forEach( function ( e ) {
				var txt = ( ficons[ e.status ] || '·' ) + ' ' + escHtml( e.title || '' );
				if ( 'error' === e.status && e.message ) {
					txt += ' — ' + escHtml( e.message );
				}
				$flog.append( '<div class="wpmvc-log-line wpmvc-log-line--' + ( fmap[ e.status ] || e.status ) + '">' + txt + '</div>' );
			} );
			msg( 'success', fmt( i18n.import_done, resp.data.created, resp.data.skipped, resp.data.errors ) );
		} ).fail( function () {
			$btn.prop( 'disabled', false ).text( i18n.import );
			msg( 'error', i18n.import );
		} );
	} );

	/* ── Premium upsell popin ── */
	function openUpsell() {
		$( '#wpmvc-upsell-modal' ).removeClass( 'wpmvc-hidden' );
	}
	function closeUpsell() {
		$( '#wpmvc-upsell-modal' ).addClass( 'wpmvc-hidden' );
	}

	$( document ).on( 'click', '.wpmvc-upsell-trigger', function ( e ) {
		e.preventDefault();
		openUpsell();
	} );
	$( '#wpmvc-upsell-close' ).on( 'click', closeUpsell );
	$( '#wpmvc-upsell-modal' ).on( 'click', function ( e ) {
		if ( e.target === this ) {
			closeUpsell();
		}
	} );
	$( document ).on( 'keydown', function ( e ) {
		if ( 'Escape' === e.key ) {
			closeUpsell();
		}
	} );

	$( function () {
		applyMode();
	} );

} )( jQuery );
