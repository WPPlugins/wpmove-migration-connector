<?php
/**
 * Récepteur — routes REST servies à un WPMove distant.
 *
 * Raison d'être : le schéma REST du cœur n'accepte, dans `post['meta']`, que les
 * clés déclarées `show_in_rest`. Une extension qui ne les déclare pas (ACF par
 * défaut, la plupart des meta custom) voit ses champs disparaître silencieusement
 * en migration. Et sa route `/comments` traite chaque commentaire migré comme un
 * commentaire NOUVEAU (modération, anti-doublon, courriel à l'auteur). Ces routes
 * contournent le schéma et ces automatismes — jamais l'authentification.
 *
 * @package WPMove_Migration_Connector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Expose les routes du récepteur sous `wpmvc/v1`.
 */
class WPMVC_Receiver {

	const NAMESPACE_REST = 'wpmvc/v1';

	/**
	 * Ce que ce récepteur sait faire. Le client s'en sert pour décider s'il peut
	 * se passer du repli REST ; la Lite n'annoncera qu'un sous-ensemble.
	 */
	// `orders.update` (31/10) : la route des commandes sait aussi rendre une commande déjà migrée
	// identique à la source (`order.update`), voir WPMVC_Order_Writer::update().
	const CAPABILITIES = array( 'meta.read', 'meta.write', 'comments.write', 'reviews.write', 'preflight', 'origin', 'widgets.write', 'orders.write', 'orders.update', 'theme' );

	/**
	 * Réglages de personnalisation jamais exposés par `/wpmvc/v1/theme` (lot T) : migrés par
	 * d'autres étapes (logo : réglages du site ; emplacements de menus : menus), propres à ce site
	 * (ID de la feuille CSS, ID de fichiers) ou internes.
	 */
	const THEME_MODS_EXCLUDED = array( 'nav_menu_locations', 'custom_logo', 'custom_css_post_id', 'sidebars_widgets', 'header_image_data', 'background_image_thumb' );

	/**
	 * Provenance d'un contenu migré : « identité-de-la-source#ID-source », posée sur
	 * la cible après chaque écriture (Lite 2.1.18 / Premium 2.6.28, SaaS). Seule
	 * correspondance EXACTE d'un run à l'autre côté connector, dont la table de
	 * correspondance est vidée à chaque fin de run — le slug et le titre ne sont
	 * que des approximations (un slug change, deux brouillons partagent un titre).
	 * Jamais relue comme une meta à migrer (WPMVC_Meta::collect()) : une chaîne
	 * A → B → C ne doit pas faire croire à C qu'il vient de A.
	 */
	const ORIGIN_KEY = '_wpmove_origin';

	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE_REST,
			'/ping',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle_ping' ),
				'permission_callback' => array( $this, 'can_use_receiver' ),
			)
		);

		register_rest_route(
			self::NAMESPACE_REST,
			'/meta',
			array(
				'methods'             => array( WP_REST_Server::READABLE, WP_REST_Server::CREATABLE ),
				'callback'            => array( $this, 'handle_meta' ),
				'permission_callback' => array( $this, 'can_access_post_meta' ),
				'args'                => array(
					'post_id'  => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'meta'     => array(
						'type' => 'object',
					),
					'resolved' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_REST,
			'/preflight',
			array(
				'methods'             => array( WP_REST_Server::READABLE, WP_REST_Server::CREATABLE ),
				'callback'            => array( $this, 'handle_preflight' ),
				'permission_callback' => array( $this, 'can_run_preflight' ),
				'args'                => array(
					'types'         => array(
						'type'    => 'array',
						'default' => array( 'post', 'page' ),
					),
					'status'        => array(
						'type'    => 'string',
						'default' => 'any',
					),
					'include_slugs' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'slugs'         => array(
						'type' => 'object',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_REST,
			'/origins',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_origins' ),
				'permission_callback' => array( $this, 'can_use_receiver' ),
				'args'                => array(
					'origins' => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_REST,
			'/origin',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_set_origin' ),
				'permission_callback' => array( $this, 'can_access_post_meta' ),
				'args'                => array(
					'post_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'origin'  => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_REST,
			'/widgets',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_write_widget' ),
				'permission_callback' => array( $this, 'can_write_widgets' ),
				'args'                => array(
					'id_base'  => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					),
					'instance' => array(
						'required' => true,
						'type'     => 'object',
					),
				),
			)
		);

		// Réglages du thème classique (lot T, capacité `theme`) : personnalisation et CSS additionnel,
		// que l'API REST du cœur n'expose pas. GET lit, POST écrit — même thème actif exigé.
		register_rest_route(
			self::NAMESPACE_REST,
			'/theme',
			array(
				'methods'             => array( WP_REST_Server::READABLE, WP_REST_Server::CREATABLE ),
				'callback'            => array( $this, 'handle_theme' ),
				'permission_callback' => array( $this, 'can_write_widgets' ),
				'args'                => array(
					'stylesheet' => array( 'type' => 'string' ),
					'mods'       => array( 'type' => 'object' ),
					'css'        => array( 'type' => array( 'string', 'null' ) ),
				),
			)
		);

		// Commandes WooCommerce (lot C2, capacité `orders.write`) : voir WPMVC_Order_Writer.
		register_rest_route(
			self::NAMESPACE_REST,
			'/orders',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_write_order' ),
				'permission_callback' => array( $this, 'can_write_orders' ),
				'args'                => array(
					'order' => array(
						'required' => true,
						'type'     => 'object',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_REST,
			'/comments',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_write_comment' ),
				'permission_callback' => array( $this, 'can_access_post_meta' ),
				'args'                => array(
					'post_id'      => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'content'      => array(
						'type'    => 'string',
						'default' => '',
					),
					'author_name'  => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'author_email' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_email',
					),
					'author_url'   => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'esc_url_raw',
					),
					'date_gmt'     => array(
						'type'    => 'string',
						'default' => '',
					),
					'status'       => array(
						'type'    => 'string',
						'default' => 'approved',
						'enum'    => array( 'approved', 'hold' ),
					),
					// Avis WooCommerce (capacité `reviews.write`) : type, note, acheteur vérifié.
					'type'         => array(
						'type'    => 'string',
						'default' => 'comment',
						'enum'    => array( 'comment', 'review' ),
					),
					'rating'       => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
						'maximum' => 5,
					),
					'verified'     => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'parent'       => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Au droit général s'ajoute le droit d'éditer CE post — en lecture comme en
	 * écriture. En lecture ce n'est pas excessif : les meta protégées d'un contenu
	 * ne regardent pas un simple auteur tiers.
	 */
	public function can_access_post_meta( WP_REST_Request $request ) {
		$allowed = $this->can_use_receiver();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		$post_id = absint( $request->get_param( 'post_id' ) );
		if ( ! $post_id || ! get_post( $post_id ) ) {
			return new WP_Error(
				'wpmvc_unknown_post',
				__( 'Unknown post.', 'wpmove-migration-connector' ),
				array( 'status' => 404 )
			);
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error(
				'wpmvc_forbidden',
				__( 'This account cannot edit this post.', 'wpmove-migration-connector' ),
				array( 'status' => 403 )
			);
		}
		// Writing goes past every gate the core puts on meta (protected keys,
		// register_meta auth callbacks, unfiltered_html): a contributor with an
		// application password could otherwise plant arbitrary HTML in a page
		// builder's data on their own draft. Only an administrator writes here —
		// which is what a migration account is anyway.
		// Reading is administrator-only too: the endpoint returns EVERY meta of
		// the post, protected keys included, which the core never shows a
		// contributor. Only a migration account ever calls it.
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'wpmvc_forbidden',
				__( 'Reading or writing meta through the connector requires an administrator account.', 'wpmove-migration-connector' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Applique les meta reçues hors schéma REST.
	 *
	 * Les exclusions sont rejouées ICI, côté récepteur : c'est le seul point que
	 * l'émetteur ne peut pas contourner, quelle que soit sa version.
	 */
	/**
	 * Une seule route pour les deux sens : GET lit, POST écrit. Le pull et le push
	 * consomment ainsi le même contrat, ce qui évite qu'ils divergent.
	 */
	public function handle_meta( WP_REST_Request $request ): WP_REST_Response {
		if ( WP_REST_Server::READABLE === $request->get_method() || 'GET' === $request->get_method() ) {
			return $this->handle_read_meta( $request );
		}
		return $this->handle_write_meta( $request );
	}

	/**
	 * Renvoie les meta complètes du post, hors schéma REST.
	 *
	 * Les références média sont exprimées en **URL** et non en ID : un ID n'a de
	 * sens que dans cette base. C'est le pendant exact de ce que produit
	 * `WPMVC_Source_Local` en push, pour que le migrateur traite les deux modes
	 * avec le même code.
	 */
	public function handle_read_meta( WP_REST_Request $request ): WP_REST_Response {
		$post_id = absint( $request->get_param( 'post_id' ) );

		return new WP_REST_Response(
			array(
				'ok'        => true,
				'post_id'   => $post_id,
				'meta'      => WPMVC_Meta::collect( $post_id ),
				'meta_refs' => WPMVC_Meta::collect_references( $post_id ),
			),
			200
		);
	}

	public function handle_write_meta( WP_REST_Request $request ): WP_REST_Response {
		$post_id = absint( $request->get_param( 'post_id' ) );
		$meta    = (array) $request->get_param( 'meta' );

		$resolved = (bool) $request->get_param( 'resolved' );
		$skipped  = array();
		foreach ( array_keys( $meta ) as $key ) {
			if ( ! $resolved && WPMVC_Meta::is_excluded( (string) $key, $post_id ) ) {
				$skipped[] = (string) $key;
			}
		}

		$written = WPMVC_Meta::apply( $post_id, $meta, (bool) $request->get_param( 'resolved' ) );

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'post_id' => $post_id,
				'written' => $written,
				'skipped' => $skipped,
			),
			200
		);
	}

	/**
	 * Administrateur seulement : le rapport décrit tout le contenu du site, brouillons
	 * et contenus privés compris — rien qu'un simple éditeur ait à connaître.
	 */
	public function can_run_preflight() {
		$allowed = $this->can_use_receiver();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'wpmvc_forbidden',
				__( 'The pre-migration report requires an administrator account.', 'wpmove-migration-connector' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Rapport pré-migration de CE site (lecture seule).
	 *
	 * GET : l'analyse, avec ou sans la liste des slugs (`include_slugs`).
	 * POST : la même, plus `conflicts` — parmi les `slugs` fournis par l'autre site,
	 * ceux qui existent déjà ici. C'est la seule façon d'avoir des conflits EXACTS
	 * sans une requête REST par contenu.
	 */
	public function handle_preflight( WP_REST_Request $request ): WP_REST_Response {
		$types  = array_map( 'sanitize_key', (array) $request->get_param( 'types' ) );
		$status = sanitize_key( (string) $request->get_param( 'status' ) );
		$report = WPMVC_Preflight::analyze_site( $types, '' === $status ? 'any' : $status, (bool) $request->get_param( 'include_slugs' ) );

		$slugs = $request->get_param( 'slugs' );
		if ( is_array( $slugs ) && $slugs ) {
			$report['conflicts'] = WPMVC_Preflight::conflicts( $slugs );
		}

		$report['ok'] = true;
		return new WP_REST_Response( $report, 200 );
	}

	/**
	 * Mêmes droits que la gestion des widgets dans l'administration
	 * (`edit_theme_options`), plus l'administrateur : l'instance d'un widget
	 * d'extension contient souvent du HTML que seul un administrateur saisit.
	 */
	public function can_write_widgets() {
		$allowed = $this->can_use_receiver();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( ! current_user_can( 'edit_theme_options' ) || ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'wpmvc_forbidden',
				__( 'Writing widgets through the connector requires an administrator account.', 'wpmove-migration-connector' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Crée un widget d'extension « fermé » (sans `show_instance_in_rest`), rangé
	 * dans les widgets inactifs — le client le place ensuite par
	 * `POST /wp/v2/sidebars/{id}`, comme les autres (lot D2).
	 *
	 * Raison d'être (mesuré le 23/10/2026) : la route du cœur refuse `raw` pour
	 * un tel widget, et sa forme `encoded` + `hash` est signée avec les clés du
	 * site qui l'a produite — inécrivable sur un autre site. Ici l'instance arrive
	 * en JSON (tableaux et scalaires seulement, jamais d'objet), est signée avec
	 * les clés de CE site, puis passe par la route du cœur elle-même : même
	 * chemin que l'enregistrement du formulaire (`update()` du widget, donc sa
	 * propre validation), même rangement. Rien n'est écrit à la main dans les
	 * options.
	 */
	public function handle_write_widget( WP_REST_Request $request ) {
		global $wp_widget_factory;
		$id_base = (string) $request->get_param( 'id_base' );
		if ( ! $wp_widget_factory || ! $wp_widget_factory->get_widget_object( $id_base ) ) {
			return new WP_Error(
				'wpmvc_unknown_widget',
				__( 'This widget type does not exist on this site.', 'wpmove-migration-connector' ),
				array( 'status' => 400 )
			);
		}

		$serialized = serialize( (array) $request->get_param( 'instance' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- format attendu par la route du cœur.
		$inner      = new WP_REST_Request( 'POST', '/wp/v2/widgets' );
		$inner->set_body_params(
			array(
				'id_base'  => $id_base,
				'sidebar'  => 'wp_inactive_widgets',
				'instance' => array(
					'encoded' => base64_encode( $serialized ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- format de la route du cœur.
					'hash'    => wp_hash( $serialized ),
				),
			)
		);
		$response = rest_do_request( $inner );
		if ( $response->is_error() ) {
			return $response->as_error();
		}
		return new WP_REST_Response( $response->get_data(), 201 );
	}

	/**
	 * Réglages du thème actif (lot T). GET : `{stylesheet, mods, css}` — réglages de
	 * personnalisation (sans THEME_MODS_EXCLUDED ni objet) et CSS additionnel. POST : les écrit,
	 * seulement si `stylesheet` est le thème actif ici ; rend `{mods: n, css: bool}`.
	 */
	public function handle_theme( WP_REST_Request $request ) {
		$here = get_stylesheet();
		if ( 'GET' === $request->get_method() ) {
			$mods = array();
			foreach ( (array) get_theme_mods() as $k => $v ) {
				if ( ! in_array( (string) $k, self::THEME_MODS_EXCLUDED, true ) && ! is_object( $v ) ) {
					$mods[ (string) $k ] = $v;
				}
			}
			return new WP_REST_Response(
				array(
					'stylesheet' => $here,
					'mods'       => (object) $mods,
					'css'        => wp_get_custom_css( $here ),
				),
				200
			);
		}
		if ( (string) $request->get_param( 'stylesheet' ) !== $here ) {
			return new WP_Error( 'wpmvc_theme_mismatch', __( 'The active theme of this site is not the one these settings were made for.', 'wpmove-migration-connector' ), array( 'status' => 409 ) );
		}
		$written  = 0;
		$filtered = ! current_user_can( 'unfiltered_html' );
		foreach ( (array) $request->get_param( 'mods' ) as $k => $v ) {
			$k = sanitize_key( (string) $k );
			// Tableaux et scalaires seulement : jamais d'objet venu d'ailleurs.
			if ( '' === $k || in_array( $k, self::THEME_MODS_EXCLUDED, true ) || is_object( $v ) ) {
				continue;
			}
			// Même règle que le cœur pour un contenu : filtré sans `unfiltered_html` (sous-site
			// d'un réseau). 🔴 Jusque dans les tableaux : une chaîne nichée échappait au filtre
			// (revue du 30/10) — `map_deep()` parcourt toutes les valeurs.
			if ( $filtered ) {
				$v = map_deep(
					$v,
					static function ( $s ) {
						return is_string( $s ) ? wp_kses_post( $s ) : ( is_object( $s ) ? null : $s );
					}
				);
			}
			set_theme_mod( $k, $v );
			++$written;
		}
		$css = $request->get_param( 'css' );
		$ok  = false;
		if ( is_string( $css ) && '' !== trim( $css ) ) {
			$r  = wp_update_custom_css_post( wp_strip_all_tags( $css ), array( 'stylesheet' => $here ) );
			$ok = ! is_wp_error( $r );
		}
		return new WP_REST_Response(
			array(
				'mods' => $written,
				'css'  => $ok,
			),
			200
		);
	}

	/**
	 * Une commande touche aux ventes, aux clients et aux codes promo : administrateur
	 * ET gestionnaire de la boutique.
	 */
	public function can_write_orders() {
		$allowed = $this->can_use_receiver();
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- capacité déclarée par WooCommerce.
			return new WP_Error(
				'wpmvc_forbidden',
				__( 'Writing orders through the connector requires an administrator account that can manage WooCommerce.', 'wpmove-migration-connector' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Crée une commande migrée (lot C2) : sans courriel, sans mouvement de stock, à ses
	 * dates d'origine. 201 créée, 200 déjà présente (même provenance) — `status` du corps :
	 * `found`, ou avec `order.update` `updated` / `kept` (modifiée ici, laissée) —, 409 sans
	 * WooCommerce, 400 sinon.
	 */
	public function handle_write_order( WP_REST_Request $request ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return new WP_Error( 'wpmvc_no_woocommerce', __( 'WooCommerce is not active on this site.', 'wpmove-migration-connector' ), array( 'status' => 409 ) );
		}
		$res = WPMVC_Order_Writer::write( (array) $request->get_param( 'order' ) );
		if ( 'error' === $res['status'] ) {
			return new WP_Error( 'wpmvc_order_failed', '' !== $res['message'] ? $res['message'] : __( 'The order could not be written.', 'wpmove-migration-connector' ), array( 'status' => 400 ) );
		}
		return new WP_REST_Response( $res, 'created' === $res['status'] ? 201 : 200 );
	}

	/**
	 * Écrit un commentaire migré directement en base, par wp_insert_comment().
	 *
	 * Raison d'être (mesuré le 12/09/2026) : `POST /wp/v2/comments` du cœur passe
	 * par wp_allow_comment() — modération, détection de doublon en 409, liste de
	 * mots interdits, tous conçus pour un VISITEUR — puis, pour un commentaire
	 * approuvé, par wp_set_comment_status(), qui accroche lui-même la
	 * notification à l'auteur de l'article : un courriel par commentaire migré,
	 * que l'émetteur ne peut pas empêcher de l'extérieur. wp_insert_comment()
	 * n'appelle ni l'un ni l'autre — c'est le chemin qu'emprunte déjà le
	 * Connector en pull. Un commentaire migré n'est pas un commentaire nouveau :
	 * il a déjà été modéré, à la source, par la personne qui migre.
	 *
	 * Le parent est vérifié ici, ce que le cœur ne fait pas : un parent d'un
	 * autre article donnerait un fil silencieusement cassé.
	 */
	public function handle_write_comment( WP_REST_Request $request ) {
		$post_id = absint( $request->get_param( 'post_id' ) );
		$parent  = absint( $request->get_param( 'parent' ) );

		if ( $parent > 0 ) {
			$parent_comment = get_comment( $parent );
			if ( ! $parent_comment || (int) $parent_comment->comment_post_ID !== $post_id ) {
				return new WP_Error(
					'wpmvc_bad_parent',
					__( 'The parent comment does not belong to this post.', 'wpmove-migration-connector' ),
					array( 'status' => 400 )
				);
			}
		}

		$id = self::insert_comment(
			array(
				'post'         => $post_id,
				'content'      => (string) $request->get_param( 'content' ),
				'author_name'  => (string) $request->get_param( 'author_name' ),
				'author_email' => (string) $request->get_param( 'author_email' ),
				'author_url'   => (string) $request->get_param( 'author_url' ),
				'date_gmt'     => (string) $request->get_param( 'date_gmt' ),
				'status'       => (string) $request->get_param( 'status' ),
				'parent'       => $parent,
				'type'         => (string) $request->get_param( 'type' ),
				'rating'       => (int) $request->get_param( 'rating' ),
				'verified'     => (bool) $request->get_param( 'verified' ),
			)
		);

		if ( ! $id ) {
			return new WP_Error(
				'wpmvc_comment_failed',
				__( 'The comment could not be written.', 'wpmove-migration-connector' ),
				array( 'status' => 500 )
			);
		}

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'id'      => $id,
				'post_id' => $post_id,
			),
			201
		);
	}

	/**
	 * Insertion locale d'un commentaire au format portable (post, content,
	 * author_name, author_email, author_url, date_gmt, status, parent).
	 *
	 * Partagée par le récepteur (SaaS direct, push) et par la cible locale du
	 * Premium (pull) : un seul endroit décide de ce qu'un commentaire migré
	 * devient en base. `date_gmt` seule fait foi — la date locale en est
	 * dérivée dans le fuseau de CE site ; l'identifiant utilisateur de la source
	 * ne voyage jamais (il ne désigne personne ici, ou pire, quelqu'un d'autre).
	 *
	 * wp_insert_comment() n'applique AUCUN filtre (c'est wp_new_comment() qui
	 * le fait) : le contenu passe donc ici par wp_kses_post() dès que le compte
	 * n'a pas `unfiltered_html` — administrateur d'un site de réseau, ou
	 * DISALLOW_UNFILTERED_HTML — exactement la règle que le cœur applique à un
	 * article. Auteur, courriel et URL sont assainis dans tous les cas.
	 *
	 * Avis WooCommerce (`type` = `review`, capacité `reviews.write`) : la route de
	 * WooCommerce applique la modération à l'AUTEUR de l'avis (un invité), puis
	 * notre statut « approuvé » le fait changer de statut — et
	 * wp_set_comment_status() notifie l'auteur du produit, un courriel par avis
	 * (mesuré). Ici : même insertion silencieuse que les commentaires, note et
	 * « acheteur vérifié » passés en meta DANS l'insertion, puis WooCommerce
	 * recalcule moyenne et comptes du produit (ce qu'il ne fait pas tout seul :
	 * son recalcul est accroché à des étapes que wp_insert_comment() ne franchit pas).
	 */
	public static function insert_comment( array $comment ): ?int {
		$review = 'review' === ( $comment['type'] ?? 'comment' );
		$gmt    = str_replace( 'T', ' ', (string) ( $comment['date_gmt'] ?? '' ) );
		$local  = '' !== $gmt ? get_date_from_gmt( $gmt ) : current_time( 'mysql' );

		$content = (string) ( $comment['content'] ?? '' );
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			$content = wp_kses_post( $content );
		}

		$id = wp_insert_comment(
			// wp_insert_comment() retire un niveau d'antislashs : « C:\dossier » les perdait.
			wp_slash(
                array(
					'comment_post_ID'      => (int) ( $comment['post'] ?? 0 ),
					'comment_content'      => $content,
					'comment_author'       => sanitize_text_field( (string) ( $comment['author_name'] ?? '' ) ),
					'comment_author_email' => sanitize_email( (string) ( $comment['author_email'] ?? '' ) ),
					'comment_author_url'   => esc_url_raw( (string) ( $comment['author_url'] ?? '' ) ),
					'comment_parent'       => (int) ( $comment['parent'] ?? 0 ),
					'comment_date'         => $local,
					'comment_date_gmt'     => '' !== $gmt ? $gmt : get_gmt_from_date( $local ),
					'comment_approved'     => 'hold' === ( $comment['status'] ?? 'approved' ) ? 0 : 1,
					'user_id'              => 0,
					'comment_type'         => $review ? 'review' : 'comment',
					'comment_meta'         => $review
						? array_filter(
							array(
								'rating'   => max( 0, min( 5, (int) ( $comment['rating'] ?? 0 ) ) ),
								'verified' => empty( $comment['verified'] ) ? 0 : 1,
							)
						)
						: array(),
                )
			)
		);

		if ( $id && $review && class_exists( 'WC_Comments' ) ) {
			WC_Comments::clear_transients( (int) ( $comment['post'] ?? 0 ) );
		}

		return $id ? (int) $id : null;
	}

	/**
	 * Un simple « êtes-vous authentifié » ne suffit pas : le récepteur écrit des
	 * meta arbitraires, on exige donc le droit d'éditer du contenu. La sonde
	 * distante ne teste que le code HTTP — 401/403 valent « pas de récepteur ».
	 */
	public function can_use_receiver() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'wpmvc_not_authenticated',
				__( 'Authentication required.', 'wpmove-migration-connector' ),
				array( 'status' => 401 )
			);
		}
		if ( ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error(
				'wpmvc_forbidden',
				__( 'This account cannot edit content on this site.', 'wpmove-migration-connector' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Annonce la présence du récepteur. La sonde (`WPMVC_Http::has_meta_receiver()`
	 * côté connector, `WPMove_Http::has_meta_receiver()` côté SaaS) ne regarde que
	 * le code 200 : le corps sert au diagnostic et aux évolutions de contrat.
	 */
	public function handle_ping(): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'ok'            => true,
				'receiver'      => true,
				'version'       => defined( 'WPMVC_VERSION' ) ? WPMVC_VERSION : '',
				'premium'       => defined( 'WPMVC_PREMIUM' ),
				'capabilities'  => self::CAPABILITIES,
				'network_paths' => self::network_paths(),
			),
			200
		);
	}

	/**
	 * Quels contenus de CE site portent ces provenances ? (`/origins`, POST)
	 *
	 * @return WP_REST_Response `{ "origins": { "<provenance>": <ID ici> } }` — seules
	 *                          les provenances trouvées y figurent.
	 */
	public function handle_origins( WP_REST_Request $request ): WP_REST_Response {
		$asked = array_slice( array_values( array_filter( array_map( 'strval', (array) $request->get_param( 'origins' ) ) ) ), 0, 200 );
		return new WP_REST_Response( array( 'origins' => (object) self::find_by_origins( $asked ) ), 200 );
	}

	/**
	 * Pose la provenance d'un contenu de CE site (`/origin`, POST). Route à part :
	 * `/meta` applique la liste d'exclusion, où figure justement cette clé.
	 */
	public function handle_set_origin( WP_REST_Request $request ): WP_REST_Response {
		$post_id = (int) $request->get_param( 'post_id' );
		$origin  = self::sanitize_origin( (string) $request->get_param( 'origin' ) );
		if ( ! get_post( $post_id ) || '' === $origin ) {
			return new WP_REST_Response( array( 'ok' => false ), 400 );
		}
		update_post_meta( $post_id, self::ORIGIN_KEY, $origin );
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/** `identité#ID` : hôte et chemin d'un site, un dièse, un entier positif. */
	public static function sanitize_origin( string $origin ): string {
		return preg_match( '~^[a-z0-9.\-:/_%]+#[1-9][0-9]*$~', $origin ) ? $origin : '';
	}

	/**
	 * Contenus de CE site par provenance, toutes publications confondues (sauf la
	 * corbeille et les révisions). Partagée avec la cible locale du pull.
	 *
	 * @param string[] $origins
	 * @return array<string,int> Provenance => ID, seulement pour celles trouvées.
	 */
	public static function find_by_origins( array $origins ): array {
		global $wpdb;
		$origins = array_values( array_unique( array_filter( array_map( 'strval', $origins ) ) ) );
		if ( ! $origins ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $origins ), '%s' ) );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
				"SELECT pm.meta_value AS origin, MAX(pm.post_id) AS id FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value IN ($marks) AND p.post_status NOT IN ('trash','auto-draft','inherit') GROUP BY pm.meta_value",
				array_merge( array( self::ORIGIN_KEY ), $origins )
			)
		);
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row->origin ] = (int) $row->id;
		}
		return $out;
	}

	/**
	 * The OTHER sites of this multisite network that live UNDER this site's
	 * address (subdirectory install), as paths relative to it: `sub2` for a
	 * root at `/` and a subsite at `/sub2/`. A migration whose source is a
	 * network root would otherwise swap their links and media to the target,
	 * every one of their URLs starting with the root's (measured 21/10/2026).
	 * Empty on a single site, on a subdomain network and on a subsite.
	 *
	 * @return string[]
	 */
	public static function network_paths(): array {
		if ( ! is_multisite() || ( defined( 'SUBDOMAIN_INSTALL' ) && SUBDOMAIN_INSTALL ) ) {
			return array();
		}
		$here  = get_site();
		$paths = array();
		$sites = get_sites(
			array(
				'domain' => $here->domain,
				'number' => 1000,
			)
		);
		foreach ( $sites as $site ) {
			if ( (int) $site->blog_id === (int) $here->blog_id || 0 !== strpos( $site->path, $here->path ) ) {
				continue;
			}
			$rest = trim( substr( $site->path, strlen( $here->path ) ), '/' );
			if ( '' !== $rest ) {
				$paths[] = $rest;
			}
		}
		return $paths;
	}
}
