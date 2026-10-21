<?php
/**
 * One way to call a core REST route, on this site or on a remote one.
 *
 * Remote: HTTP with the application password. Local: rest_do_request(), so
 * this site goes through exactly the same routes, validation and permission
 * checks as a remote one — the menus (lot B) are written by one code path,
 * whichever way the migration goes. Same choice as the site settings (lot A).
 *
 * Routes are full REST paths with their query string: `/wp/v2/navigation?context=edit`.
 *
 * @package WPMoveConnector
 */

defined( 'ABSPATH' ) || exit;

class WPMVC_Rest {

	/**
	 * Remote site root (no trailing slash), '' for this site.
	 *
	 * @var string
	 */
	private string $site_url;
	private string $auth_header;

	private function __construct( string $site_url, string $auth_header ) {
		$this->site_url    = $site_url;
		$this->auth_header = $auth_header;
	}

	public static function local(): self {
		return new self( '', '' );
	}

	public static function remote( string $url, string $user, string $app_password ): self {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic auth requires base64.
		return new self( untrailingslashit( $url ), 'Basic ' . base64_encode( $user . ':' . $app_password ) );
	}

	/**
	 * Runs $write with revisions off on THIS site, and gives back its result.
	 *
	 * For the follow-up writes of a migration only — URLs rewritten once the
	 * media are on the target, a navigation block pointed at the migrated menu:
	 * they adjust what the run has just written, and each would otherwise leave
	 * one more revision behind. The main write keeps its revision (in "replace"
	 * mode, the target's previous version is the user's way back). The core
	 * never creates a revision on insert, only on update. No effect on a remote
	 * site, whose revisions are its own business.
	 *
	 * @return mixed
	 */
	public static function without_revisions( callable $write ) {
		$off = static fn() => 0;
		add_filter( 'wp_revisions_to_keep', $off, PHP_INT_MAX );
		try {
			return $write();
		} finally {
			remove_filter( 'wp_revisions_to_keep', $off, PHP_INT_MAX );
		}
	}

	public function is_local(): bool {
		return '' === $this->site_url;
	}

	/** Public root of the site this transport talks to. */
	public function site_url(): string {
		return $this->is_local() ? untrailingslashit( home_url() ) : $this->site_url;
	}

	/** GET, decoded. `null` = unreadable (error, non-200) — never an empty array. */
	public function get( string $route ): ?array {
		$r = $this->call( 'GET', $route );
		return 200 === $r['code'] && is_array( $r['body'] ) ? $r['body'] : null;
	}

	/** Every page of a collection route. `null` as soon as one page cannot be read. */
	public function collection( string $route ): ?array {
		$items = array();
		$sep   = false === strpos( $route, '?' ) ? '?' : '&';
		for ( $page = 1; $page <= 20; $page++ ) {
			$r = $this->call( 'GET', $route . $sep . 'per_page=100&page=' . $page );
			if ( 200 !== $r['code'] || ! is_array( $r['body'] ) ) {
				return null;
			}
			$items = array_merge( $items, $r['body'] );
			if ( $page >= $r['pages'] ) {
				break;
			}
		}
		return $items;
	}

	/**
	 * POST / PUT / DELETE.
	 *
	 * @return array{ok:bool, id:int, data:array, message:string}
	 */
	public function send( string $route, string $method, array $body = array() ): array {
		$r  = $this->call( $method, $route, $body );
		$ok = $r['code'] >= 200 && $r['code'] < 300;
		return array(
			'ok'      => $ok,
			'id'      => $ok ? (int) ( $r['body']['id'] ?? 0 ) : 0,
			'data'    => is_array( $r['body'] ) ? $r['body'] : array(),
			'message' => $ok ? '' : ( '' !== $r['error'] ? $r['error'] : (string) ( $r['body']['message'] ?? 'HTTP ' . $r['code'] ) ),
		);
	}

	/** @return array{code:int, body:mixed, pages:int, error:string} */
	private function call( string $method, string $route, array $body = array() ): array {
		if ( $this->is_local() ) {
			$path  = (string) wp_parse_url( $route, PHP_URL_PATH );
			$query = array();
			wp_parse_str( (string) wp_parse_url( $route, PHP_URL_QUERY ), $query );
			$req = new WP_REST_Request( $method, $path );
			$req->set_query_params( $query );
			foreach ( $body as $key => $value ) {
				$req->set_param( $key, $value );
			}
			$resp = rest_do_request( $req );
			// Erreur comprise : response_to_data() rend le même { code, message, data }
			// qu'un site distant renverrait en JSON.
			$data = rest_get_server()->response_to_data( $resp, false );
			return array(
				'code'  => (int) $resp->get_status(),
				'body'  => $data,
				'pages' => (int) ( $resp->get_headers()['X-WP-TotalPages'] ?? 1 ),
				'error' => '',
			);
		}

		$args = array(
			'method'  => $method,
			'headers' => array(
				'Authorization' => $this->auth_header,
				'Accept'        => 'application/json',
			),
			'timeout' => 30,
		);
		if ( $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$resp = WPMVC_Http::request( $this->site_url . '/wp-json' . $route, $args );
		if ( is_wp_error( $resp ) ) {
			return array(
				'code'  => 0,
				'body'  => null,
				'pages' => 0,
				'error' => $resp->get_error_message(),
			);
		}
		return array(
			'code'  => (int) wp_remote_retrieve_response_code( $resp ),
			'body'  => json_decode( wp_remote_retrieve_body( $resp ), true ),
			'pages' => (int) ( wp_remote_retrieve_headers( $resp )['x-wp-totalpages'] ?? 1 ),
			'error' => '',
		);
	}
}
