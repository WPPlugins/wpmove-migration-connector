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
		return $( 'input[name="wpmvc_mode"]:checked' ).val() || 'import';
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

	/* Never allow unchecking the very last checked post type within a group —
	 * the export/import list sent to the server must always have at least one
	 * entry (the server used to silently fall back to 'post' otherwise, hiding
	 * the fact that nothing meaningful had actually been selected). */
	function guardLastPostType( selector ) {
		$( document ).on( 'change', selector, function () {
			if ( ! $( this ).is( ':checked' ) && ! $( selector + ':checked' ).length ) {
				$( this ).prop( 'checked', true );
			}
		} );
	}
	guardLastPostType( '.wpmvc-exp-ptype' );
	guardLastPostType( '.wpmvc-imp-ptype' );

	$( '#wpmvc-export' ).on( 'click', function () {
		hideMsg();
		var $btn = $( this );
		$btn.prop( 'disabled', true ).text( i18n.exporting );
		ajax( 'wpmvc_export', {
			'post_types[]':     checkedValues( '.wpmvc-exp-ptype:checked' ),
			post_status:        $( '#wpmvc_exp_status' ).val(),
			include_taxonomies: $( '#wpmvc_exp_taxonomies' ).is( ':checked' ) ? 1 : 0,
			include_authors:    $( '#wpmvc_exp_authors' ).is( ':checked' ) ? 1 : 0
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

	/* Preview the export's own metadata (site, date, item count) as soon as a
	 * file is chosen, read entirely client-side — so the user isn't importing
	 * blind and can confirm this is the file they meant before committing. */
	$( '#wpmvc_import_file' ).on( 'change', function () {
		var $preview = $( '#wpmvc-import-preview' );
		var file     = this.files[ 0 ];
		if ( ! file ) {
			$preview.addClass( 'wpmvc-hidden' ).removeClass( 'wpmvc-key-info--error' ).text( '' );
			return;
		}
		var reader = new FileReader();
		reader.onload = function ( e ) {
			var data = null;
			try {
				data = JSON.parse( e.target.result );
			} catch ( err ) {
				data = null;
			}
			if ( ! data || 'wpmove-migration-connector-export' !== data.format ) {
				$preview.removeClass( 'wpmvc-hidden' ).addClass( 'wpmvc-key-info--error' ).text( i18n.import_preview_invalid );
				return;
			}
			var when = data.generated_at ? new Date( data.generated_at ).toLocaleString() : '';
			var text = i18n.import_preview_from + ' ' + ( data.site_name || data.source_url || '?' )
				+ ( when ? ' ' + i18n.import_preview_on + ' ' + when : '' )
				+ ' — ' + ( data.count || 0 ) + ' ' + i18n.import_preview_items;
			$preview.removeClass( 'wpmvc-hidden wpmvc-key-info--error' ).text( text );
		};
		reader.readAsText( file );
	} );

	/* ── Pre-migration report: what a file / a migration will do, in plain lines ── */
	function renderFindings( $box, findings ) {
		$box.empty().removeClass( 'wpmvc-hidden' );
		// Auteurs (lot A2) : « Garder le rôle administrateur » n'apparaît que quand le
		// rapport NOMME des administrateurs à créer — sinon cachée ET décochée.
		var admins = ( findings || [] ).some( function ( f ) {
			return 'authors_admins' === f.action;
		} );
		$( '#wpmvc-imp-keep-admins-row' ).toggleClass( 'wpmvc-hidden', ! admins );
		if ( ! admins ) {
			$( '#wpmvc_imp_keep_admins' ).prop( 'checked', false );
		}
		( findings || [] ).forEach( function ( f ) {
			$box.append( $( '<div class="wpmvc-finding"></div>' ).addClass( 'wpmvc-finding--' + f.level ).text( f.text ) );
		} );
	}

	/* Analyse the chosen export file against THIS site (read-only, nothing is created). */
	$( '#wpmvc_import_file' ).on( 'change', function () {
		var $box = $( '#wpmvc-import-report' ).addClass( 'wpmvc-hidden' ).empty();
		var file = this.files[ 0 ];
		if ( ! file ) {
			return;
		}
		var fd = new FormData();
		fd.append( 'action', 'wpmvc_import_preflight' );
		fd.append( 'nonce', WPMVCAdmin.nonce );
		fd.append( 'file', file );
		$.ajax( {
			url: WPMVCAdmin.ajax_url,
			method: 'POST',
			data: fd,
			processData: false,
			contentType: false
		} ).done( function ( resp ) {
			if ( resp.success ) {
				renderFindings( $box, resp.data.findings );
			}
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
		// Réglages du site (lot A) : décochés par défaut, envoyés seulement s'ils le
		// sont — une case absente d'ici serait lue comme décochée par le serveur.
		if ( $( '#wpmvc_imp_site_identity' ).is( ':checked' ) ) {
			fd.append( 'site_identity', '1' );
		}
		if ( $( '#wpmvc_imp_site_general' ).is( ':checked' ) ) {
			fd.append( 'site_general', '1' );
		}
		if ( $( '#wpmvc_imp_site_menus' ).is( ':checked' ) ) {
			fd.append( 'site_menus', '1' );
		}
		if ( $( '#wpmvc_imp_site_widgets' ).is( ':checked' ) ) {
			fd.append( 'site_widgets', '1' );
		}
		if ( $( '#wpmvc_imp_authors' ).is( ':checked' ) ) {
			fd.append( 'import_authors', '1' );
			// Seulement si le rapport l'a montrée : une case cachée ne compte pas.
			if ( ! $( '#wpmvc-imp-keep-admins-row' ).hasClass( 'wpmvc-hidden' ) && $( '#wpmvc_imp_keep_admins' ).is( ':checked' ) ) {
				fd.append( 'authors_keep_admins', '1' );
			}
		}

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
			var ficons = { migrated: '✓', error: '✗', skipped: '·' };
			var fmap   = { migrated: 'success', error: 'error', skipped: 'skip' };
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

	/* ── Taxonomy REST visibility (opt-in, standing site setting) ── */
	$( '#wpmvc-save-rest-exposure' ).on( 'click', function () {
		hideMsg();
		var $btn = $( this );
		$btn.prop( 'disabled', true );
		ajax( 'wpmvc_save_rest_exposure', {
			'taxonomies[]': checkedValues( '.wpmvc-rest-exposure-tax:checked' ),
			'post_types[]': checkedValues( '.wpmvc-rest-exposure-type:checked' )
		}, function ( resp ) {
			$btn.prop( 'disabled', false );
			if ( ! resp.success ) {
				msg( 'error', resp.data.message );
				return;
			}
			msg( 'success', resp.data.message );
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
