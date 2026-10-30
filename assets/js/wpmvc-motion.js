/**
 * WPMove Connector — états de chargement des requêtes AJAX (Premium 2.6.48), repris de
 * l'application wpmove.app (thème v3, app-motion.js).
 *
 * Pendant une requête, le cadre concerné passe en opacité réduite avec une roue ; au
 * retour, son contenu apparaît en fondu. Rien n'est touché dans wpmvc-admin.js : on
 * écoute les événements AJAX globaux de jQuery (ajaxSend / ajaxComplete), et le cadre
 * est retrouvé d'après l'action WordPress envoyée.
 *
 * - Le grisage n'apparaît qu'au-delà de 150 ms : une réponse rapide ne clignote pas.
 * - Les lots de migration (wpmvc_run_batch) ne sont jamais concernés : ils s'enchaînent.
 * - Les rapports (analyse, pré-import) reçoivent un squelette animé, retiré quand le
 *   rapport arrive (renderFindings() vide la zone avant d'écrire).
 */
( function ( $ ) {
	'use strict';

	if ( ! $ ) {
		return;
	}

	var reduce = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

	/* Action → cadre à griser. `fade` : contenu remplacé, apparition en fondu. */
	var TARGETS = {
		wpmvc_test_key: { el: function () { return $( '#wpmvc_api_key' ).closest( '.wpmvc-field' ); } },
		wpmvc_save_key: { el: function () { return $( '#wpmvc_api_key' ).closest( '.wpmvc-field' ); } },
		wpmvc_test_remote: { el: function () { return $( '#wpmvc_remote_url' ).closest( '.wpmvc-card' ); } },
		wpmvc_connector_install: { el: function () { return $( '.wpmvc-meta-warning' ); } },
		wpmvc_connector_uninstall: { el: function () { return $( '.wpmvc-meta-warning' ); } },
		wpmvc_type_counts: { el: function () { return $( '#wpmvc-ptypes' ); }, fade: true },
		wpmvc_preflight: { el: function () { return $( '#wpmvc-preflight-report' ); }, fade: true, skeleton: true },
		wpmvc_import_preflight: { el: function () { return $( '#wpmvc-import-report' ); }, fade: true, skeleton: true },
		wpmvc_woo_install: { el: function () { return $( '.wpmvc-woo-install' ).closest( '.wpmvc-finding' ); } },
		wpmvc_search_posts: { el: function () { return $( '#wpmvc-picker-results' ); }, fade: true },
		wpmvc_fetch_posts_info: { el: function () { return $( '#wpmvc-selected-posts' ); }, fade: true },
		wpmvc_list_profiles: { el: function () { return $( '#wpmvc-profiles-list' ); }, fade: true },
		wpmvc_load_profile: { el: function () { return $( '#wpmvc-profiles-card' ); } },
		wpmvc_save_profile: { el: function () { return $( '#wpmvc-profiles-card' ); } },
		wpmvc_rename_profile: { el: function () { return $( '#wpmvc-profiles-card' ); } },
		wpmvc_delete_profile: { el: function () { return $( '#wpmvc-profiles-card' ); } },
		wpmvc_save_rest_exposure: { el: function () { return $( '#wpmvc-card-rest-exposure' ); } },
		wpmvc_start: { el: function () { return $( '#wpmvc-card-analyze .wpmvc-actions' ); } },
		wpmvc_export: { el: function () { return $( '#wpmvc-card-export' ); } },
		wpmvc_import: { el: function () { return $( '#wpmvc-card-import' ); } }
	};

	function actionOf( settings ) {
		var data = settings ? settings.data : '';
		// L'import de fichier part en FormData (wpmvc_import_preflight, wpmvc_import).
		if ( window.FormData && data instanceof window.FormData ) {
			return String( data.get( 'action' ) || '' );
		}
		var src = ( 'string' === typeof data ? data : '' ) + '&' + ( settings && settings.url ? settings.url : '' );
		var m   = src.match( /(?:^|[?&])action=(wpmvc_[a-z_]+)/ );
		return m ? m[ 1 ] : '';
	}

	var pending = new WeakMap();

	/*
	 * Deux signes qui ne dépendent ni de la durée ni de l'étape affichée (2.6.49 — retour :
	 * « je ne vois pas les loaders dans les premiers onglets ») : le bouton cliqué tourne tout
	 * de suite, et une fine barre d'activité court en haut de la colonne tant qu'une requête
	 * est en cours — y compris un test relancé pour une étape qui n'est pas à l'écran (changer
	 * de sens reteste le site distant depuis l'étape 1).
	 */
	var lastClick = { el: null, at: 0 };
	var inflight  = 0;

	// Phase de CAPTURE : les boutons ont leurs propres gestionnaires (wpmvc-admin.js), qui
	// envoient la requête avant qu'un gestionnaire délégué sur `document` ne voie le clic.
	document.addEventListener( 'click', function ( e ) {
		var el = e.target && e.target.closest ? e.target.closest( '.wpmvc-wrap button, .wpmvc-wrap .wpmvc-btn' ) : null;
		if ( el ) {
			lastClick = { el: el, at: Date.now() };
		}
	}, true );

	function setBusy( on ) {
		inflight = Math.max( 0, inflight + ( on ? 1 : -1 ) );
		$( '.wpmvc-wrap' ).toggleClass( 'wpmvc-busy', inflight > 0 );
	}

	$( document ).ajaxSend( function ( event, xhr, settings ) {
		var action = actionOf( settings );
		// Les lots de migration ont leur barre de progression ; le suivi n'est pas une attente.
		if ( 0 !== action.indexOf( 'wpmvc_' ) || 'wpmvc_run_batch' === action ) {
			return;
		}
		var btn = lastClick.el && Date.now() - lastClick.at < 400 && document.body.contains( lastClick.el ) ? lastClick.el : null;
		lastClick = { el: null, at: 0 };
		if ( btn ) {
			$( btn ).addClass( 'wpmvc-btn--busy' ).attr( 'aria-busy', 'true' );
		}
		setBusy( true );
		var rule  = TARGETS[ action ];
		var state = { $el: $(), rule: rule || {}, timer: 0, skel: null, btn: btn };
		pending.set( xhr, state );
		if ( ! rule ) {
			return;
		}
		var $el = rule.el().filter( function () {
			return this.offsetParent !== null || rule.skeleton; // Un cadre invisible n'a rien à griser.
		} ).first();
		if ( ! $el.length ) {
			return;
		}
		state.$el = $el;

		if ( rule.skeleton ) {
			// Le plugin vient de vider et de masquer la zone : on la montre avec un squelette.
			state.skel = $( '<div class="wpmvc-skel" aria-hidden="true"><span></span><span></span><span></span><span></span></div>' );
			$el.append( state.skel ).removeClass( 'wpmvc-hidden' );
		} else {
			state.timer = window.setTimeout( function () {
				$el.addClass( 'wpmvc-loading' ).attr( 'aria-busy', 'true' );
			}, 150 );
		}
	} );

	$( document ).ajaxComplete( function ( event, xhr ) {
		var state = pending.get( xhr );
		if ( ! state ) {
			return;
		}
		pending.delete( xhr );
		setBusy( false );
		if ( state.btn ) {
			$( state.btn ).removeClass( 'wpmvc-btn--busy' ).removeAttr( 'aria-busy' );
		}
		window.clearTimeout( state.timer );
		state.$el.removeClass( 'wpmvc-loading' ).removeAttr( 'aria-busy' );

		if ( state.skel ) {
			state.skel.remove();
			// Échec : rien n'a été écrit, la zone retourne à son état masqué.
			if ( ! state.$el.children().length ) {
				state.$el.addClass( 'wpmvc-hidden' );
			}
		}

		if ( state.rule.fade && ! reduce && state.$el[ 0 ] ) {
			state.$el.removeClass( 'wpmvc-loaded' );
			void state.$el[ 0 ].offsetWidth; // Relance l'animation si elle vient de jouer.
			state.$el.addClass( 'wpmvc-loaded' );
			window.setTimeout( function () {
				state.$el.removeClass( 'wpmvc-loaded' );
			}, 450 );
		}
	} );
}( window.jQuery ) );
