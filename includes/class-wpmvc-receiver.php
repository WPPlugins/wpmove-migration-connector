<?php
/**
 * Récepteur meta — routes REST servies à un WPMove distant.
 *
 * Raison d'être : le schéma REST du cœur n'accepte, dans `post['meta']`, que les
 * clés déclarées `show_in_rest`. Une extension qui ne les déclare pas (ACF par
 * défaut, la plupart des meta custom) voit ses champs disparaître silencieusement
 * en migration. Ces routes contournent le schéma — jamais l'authentification.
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
	const CAPABILITIES = array( 'meta.read', 'meta.write' );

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
				'ok'           => true,
				'receiver'     => true,
				'version'      => defined( 'WPMVC_VERSION' ) ? WPMVC_VERSION : '',
				'premium'      => defined( 'WPMVC_PREMIUM' ),
				'capabilities' => self::CAPABILITIES,
			),
			200
		);
	}
}
