<?php
/**
 * Site settings migration (lot A) for the connector — same rules as the SaaS
 * (WPMove_Site_Settings), re-implemented because this plugin is standalone.
 *
 * Read and written through the core route /wp/v2/settings on BOTH sides: over
 * HTTP for the remote site, through rest_do_request() for this one. The local
 * side therefore runs exactly the same validation as a remote target — one
 * behaviour, whichever way the migration goes.
 *
 * Two opt-in groups, off by default: identity (front page, posts page,
 * "homepage displays", icon, logo — IDs translated to the target's, never
 * copied) and general (title, tagline, language, timezone, formats, week
 * start, posts per page). Never `url` nor `email`.
 *
 * @package WPMoveConnector
 */

defined( 'ABSPATH' ) || exit;

class WPMVC_Site_Settings {

	// `show_on_front` after the pages: whether the front page was skipped must be
	// known before switching the target to "a static page".
	const IDENTITY = array( 'page_on_front', 'page_for_posts', 'show_on_front', 'site_icon', 'site_logo' );
	const GENERAL  = array( 'title', 'description', 'language', 'timezone', 'date_format', 'time_format', 'start_of_week', 'posts_per_page' );

	/** Fields holding a SOURCE ID, and what they point to. */
	const ID_FIELDS = array(
		'page_on_front'  => 'post',
		'page_for_posts' => 'post',
		'site_icon'      => 'media',
		'site_logo'      => 'media',
	);

	/**
	 * What would change on the target. Pure — shared by the run and its tests.
	 *
	 * @param callable $resolve fn( string $kind, int $source_id ): ?int — target ID, null if absent.
	 * @param array    $want    {identity:bool, general:bool}
	 * @return array{changes:array<string,array{from:mixed,to:mixed,source:mixed}>, skipped:array<string,string>}
	 */
	public static function plan( array $src, array $tgt, callable $resolve, array $want ): array {
		$changes = array();
		$skipped = array();
		$fields  = array_merge( empty( $want['identity'] ) ? array() : self::IDENTITY, empty( $want['general'] ) ? array() : self::GENERAL );

		foreach ( $fields as $field ) {
			if ( ! array_key_exists( $field, $src ) ) {
				continue;
			}
			$value = $src[ $field ];
			if ( isset( self::ID_FIELDS[ $field ] ) ) {
				$source_id = (int) $value;
				if ( 0 === $source_id ) {
					if ( 'site_icon' === $field || 'site_logo' === $field ) {
						continue; // No icon/logo on the source: keep the target's.
					}
					$value = 0;
				} else {
					$mapped = $resolve( self::ID_FIELDS[ $field ], $source_id );
					if ( ! $mapped ) {
						$skipped[ $field ] = 'not-migrated';
						continue;
					}
					$value = (int) $mapped;
				}
			}
			// 🔴 Le cœur ne valide PAS cette valeur : /wp/v2/settings a accepté et
			// écrit `show_on_front = bogus` (mesuré, 18/10) — la page d'accueil de la
			// cible n'affiche alors plus rien de cohérent. Seules deux valeurs existent.
			if ( 'show_on_front' === $field && ! in_array( $value, array( 'posts', 'page' ), true ) ) {
				$skipped[ $field ] = 'invalid-value';
				continue;
			}
			if ( 'show_on_front' === $field && 'page' === $value && isset( $skipped['page_on_front'] ) ) {
				$skipped[ $field ] = 'front-page-missing';
				continue;
			}
			$current = $tgt[ $field ] ?? null;
			if ( (string) $current === (string) $value ) {
				continue;
			}
			$changes[ $field ] = array(
				'from'   => $current,
				'to'     => $value,
				'source' => $src[ $field ],
			);
		}
		return array(
			'changes' => $changes,
			'skipped' => $skipped,
		);
	}

	/**
	 * Write through /wp/v2/settings, wherever it lives.
	 *
	 * The route rejects the whole request on one invalid field (400 +
	 * `data.params`): the refused fields are dropped and the rest sent again,
	 * once. And a 200 does not prove the write — a language not installed on the
	 * target is silently IGNORED (measured on the SaaS side, same core route):
	 * every sent field is compared with the value the response returns.
	 *
	 * @param callable $send fn( array $values ): array{code:int, body:?array, error:string}
	 * @return array{ok:bool, written:array<string,mixed>, dropped:array<string,string>, message:string}
	 */
	public static function write( callable $send, array $values ): array {
		$dropped = array();
		for ( $attempt = 0; $attempt < 2 && $values; $attempt++ ) {
			$r = $send( $values );
			if ( '' !== $r['error'] ) {
				return array(
					'ok'      => false,
					'written' => array(),
					'dropped' => $dropped,
					'message' => $r['error'],
				);
			}
			$body = is_array( $r['body'] ) ? $r['body'] : array();
			if ( $r['code'] >= 200 && $r['code'] < 300 ) {
				$written = array();
				foreach ( $values as $field => $value ) {
					if ( array_key_exists( $field, $body ) && (string) $body[ $field ] !== (string) $value ) {
						$dropped[ $field ] = 'ignored by the target';
						continue;
					}
					$written[ $field ] = $value;
				}
				return array(
					'ok'      => true,
					'written' => $written,
					'dropped' => $dropped,
					'message' => '',
				);
			}
			$params = (array) ( $body['data']['params'] ?? array() );
			if ( 0 === $attempt && $params ) {
				foreach ( $params as $field => $why ) {
					if ( array_key_exists( $field, $values ) ) {
						$dropped[ $field ] = (string) $why;
						unset( $values[ $field ] );
					}
				}
				continue;
			}
			return array(
				'ok'      => false,
				'written' => array(),
				'dropped' => $dropped,
				'message' => (string) ( $body['message'] ?? 'HTTP ' . $r['code'] ),
			);
		}
		return array(
			'ok'      => true,
			'written' => array(),
			'dropped' => $dropped,
			'message' => '',
		);
	}

	/** This site's settings, through the same route as a remote site. */
	public static function read_local(): ?array {
		$resp = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/settings' ) );
		return $resp->is_error() ? null : (array) $resp->get_data();
	}

	/** Sender for write(), on this site. */
	public static function send_local( array $values ): array {
		$req = new WP_REST_Request( 'POST', '/wp/v2/settings' );
		foreach ( $values as $field => $value ) {
			$req->set_param( $field, $value );
		}
		$resp = rest_do_request( $req );
		$data = $resp->is_error() ? rest_get_server()->response_to_data( $resp, false ) : $resp->get_data();
		return array(
			'code'  => (int) $resp->get_status(),
			'body'  => is_array( $data ) ? $data : null,
			'error' => '',
		);
	}

	/** Human label of a setting (log). */
	public static function label( string $field ): string {
		$labels = array(
			'show_on_front'  => __( 'Homepage displays', 'wpmove-migration-connector' ),
			'page_on_front'  => __( 'Homepage', 'wpmove-migration-connector' ),
			'page_for_posts' => __( 'Posts page', 'wpmove-migration-connector' ),
			'site_icon'      => __( 'Site icon', 'wpmove-migration-connector' ),
			'site_logo'      => __( 'Site logo', 'wpmove-migration-connector' ),
			'title'          => __( 'Site title', 'wpmove-migration-connector' ),
			'description'    => __( 'Tagline', 'wpmove-migration-connector' ),
			'language'       => __( 'Site language', 'wpmove-migration-connector' ),
			'timezone'       => __( 'Timezone', 'wpmove-migration-connector' ),
			'date_format'    => __( 'Date format', 'wpmove-migration-connector' ),
			'time_format'    => __( 'Time format', 'wpmove-migration-connector' ),
			'start_of_week'  => __( 'Week starts on', 'wpmove-migration-connector' ),
			'posts_per_page' => __( 'Posts per page', 'wpmove-migration-connector' ),
		);
		return $labels[ $field ] ?? $field;
	}
}
