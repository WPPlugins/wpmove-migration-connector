<?php
/**
 * Accès à l'API REST de WooCommerce (`/wc/v3`) d'un site, local ou distant.
 *
 * Un seul format pour les deux sens : le JSON de `/wc/v3`. Distant, il passe par
 * HTTP avec le mot de passe d'application déjà utilisé pour `/wp/v2` (mesuré :
 * WooCommerce l'accepte, pas besoin de clés « consumer ») ; local, par
 * `rest_do_request()` — mêmes contrôleurs, mêmes validations, mêmes effets de bord
 * (tables de recherche, visibilité recalculées par WooCommerce lui-même), sans
 * requête HTTP vers soi-même.
 *
 * @package WPMoveConnector
 */

defined( 'ABSPATH' ) || exit;

class WPMVC_Woo_Client {

	/** @var string Racine REST du site distant (`https://x/wp-json`), ou '' pour le site local. */
	private string $root;

	private string $auth_header;

	private ?bool $available = null;

	public function __construct( string $site_url = '', string $auth_header = '' ) {
		$this->root        = '' === $site_url ? '' : rtrim( $site_url, '/' ) . '/wp-json';
		$this->auth_header = $auth_header;
	}

	public function is_local(): bool {
		return '' === $this->root;
	}

	/**
	 * WooCommerce est-il actif ET son API lisible avec ce compte ? Une réponse
	 * autre que 200 (extension absente : 404 ; droits : 401/403) veut dire non :
	 * l'appelant retombe sur la migration `/wp/v2` et le dit.
	 */
	public function available(): bool {
		if ( null === $this->available ) {
			if ( $this->is_local() && ! class_exists( 'WooCommerce' ) ) {
				$this->available = false;
			} else {
				$this->available = 200 === $this->get( '/wc/v3/products', array( 'per_page' => 1 ) )['code'];
			}
		}
		return $this->available;
	}

	/**
	 * @param array<string,mixed> $query
	 * @return array{code:int,body:mixed,error:string}
	 */
	public function get( string $route, array $query = array() ): array {
		return $this->send( 'GET', $route, array(), $query );
	}

	/**
	 * @param array<string,mixed> $body
	 * @param array<string,mixed> $query
	 * @return array{code:int,body:mixed,error:string,total:int} `error` : code d'erreur REST
	 *         (`product_invalid_sku`…), seul critère fiable — jamais le libellé.
	 */
	public function send( string $method, string $route, array $body = array(), array $query = array() ): array {
		return $this->is_local()
			? $this->send_local( $method, $route, $body, $query )
			: $this->send_remote( $method, $route, $body, $query );
	}

	private function send_local( string $method, string $route, array $body, array $query ): array {
		$request = new WP_REST_Request( $method, $route );
		if ( $query ) {
			$request->set_query_params( $query );
		}
		if ( $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		$response = rest_do_request( $request );
		$data     = rest_get_server()->response_to_data( $response, false );

		$headers = $response->get_headers();
		return array(
			'code'  => (int) $response->get_status(),
			'body'  => $data,
			'error' => is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '',
			'total' => (int) ( $headers['X-WP-Total'] ?? 0 ),
		);
	}

	private function send_remote( string $method, string $route, array $body, array $query ): array {
		$url  = $this->root . $route . ( $query ? '?' . http_build_query( $query ) : '' );
		$args = array(
			'method'  => $method,
			'headers' => array(
				'Authorization' => $this->auth_header,
				'Accept'        => 'application/json',
			),
			'timeout' => 60,
		);
		if ( $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$resp = WPMVC_Http::request( $url, $args );
		if ( is_wp_error( $resp ) ) {
			return array(
				'code'  => 0,
				'body'  => null,
				'error' => $resp->get_error_code(),
				'total' => 0,
			);
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $resp ), true );

		return array(
			'code'  => (int) wp_remote_retrieve_response_code( $resp ),
			'body'  => $data,
			'error' => is_array( $data ) ? (string) ( $data['code'] ?? '' ) : '',
			// Nombre total d'éléments d'une collection (rapport pré-migration).
			'total' => (int) wp_remote_retrieve_header( $resp, 'x-wp-total' ),
		);
	}
}
