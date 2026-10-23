<?php
/**
 * WooCommerce en mode fichier (lot W3) : un instantané `/wc/v3` embarqué dans
 * le fichier d'export, servi au moteur WPMVC_Woo comme s'il interrogeait la
 * source.
 *
 * Le moteur n'a donc qu'une logique pour les trois modes — pull, push, fichier :
 * à l'export, snapshot() relève sur CE site exactement les réponses qu'il lira
 * (produit, variations, avis, attributs et leurs termes, catégories) ; à
 * l'import, send() les lui rend par route. Ce que l'instantané ne contient pas
 * répond 404, comme une source qui n'aurait pas l'objet.
 *
 * Lecture seule : un fichier ne s'écrit pas.
 *
 * @package WPMoveConnector
 */

defined( 'ABSPATH' ) || exit;

class WPMVC_Woo_File_Client extends WPMVC_Woo_Client {

	/** @var array<string,mixed> Instantané (clé `woo` du fichier). */
	private array $snap;

	public function __construct( array $snapshot ) {
		parent::__construct();
		$this->snap = $snapshot;
	}

	/** Pas le site local : le moteur ne doit jamais écrire « à la source » d'un fichier. */
	public function is_local(): bool {
		return false;
	}

	public function available(): bool {
		return ! empty( $this->snap['products'] );
	}

	/**
	 * Relève, sur CE site, ce que le moteur lira pour ces produits.
	 *
	 * @param int[] $product_ids ID des produits exportés.
	 * @return array<string,mixed> Vide si WooCommerce n'est pas lisible ici.
	 */
	public static function snapshot( array $product_ids ): array {
		$local = new WPMVC_Woo_Client();
		if ( ! $product_ids || ! $local->available() ) {
			return array();
		}
		$all = static function ( string $route, array $query = array() ) use ( $local ): array {
			$out = array();
			for ( $page = 1; $page <= 50; $page++ ) {
				$r = $local->get(
					$route,
					$query + array(
						'per_page' => 100,
						'page'     => $page,
					)
				);
				if ( 200 !== $r['code'] || ! is_array( $r['body'] ) || ! $r['body'] ) {
					break;
				}
				$out = array_merge( $out, $r['body'] );
				if ( count( $r['body'] ) < 100 ) {
					break;
				}
			}
			return $out;
		};

		$snap = array(
			'products'   => array(),
			'featured'   => array(),
			'variations' => array(),
			'reviews'    => array(),
			'attributes' => array(),
			'terms'      => array(),
			'categories' => $all( '/wc/v3/products/categories', array( 'context' => 'edit' ) ),
		);
		foreach ( array_map( 'intval', $product_ids ) as $id ) {
			$p = $local->get( "/wc/v3/products/{$id}", array( 'context' => 'edit' ) );
			if ( 200 !== $p['code'] || ! is_array( $p['body'] ) ) {
				continue;
			}
			$snap['products'][ $id ] = $p['body'];
			$snap['featured'][ $id ] = (int) get_post_thumbnail_id( $id );
			if ( 'variable' === ( $p['body']['type'] ?? '' ) ) {
				$snap['variations'][ $id ] = $all( "/wc/v3/products/{$id}/variations", array( 'context' => 'edit' ) );
			}
			$reviews = array_values(
				array_filter(
					$all(
						'/wc/v3/products/reviews',
						array(
							'product' => $id,
							'status'  => 'all',
						)
					),
					static fn( $r ) => in_array( (string) ( $r['status'] ?? '' ), array( 'approved', 'hold' ), true )
				)
			);
			if ( $reviews ) {
				$snap['reviews'][ $id ] = $reviews;
			}
		}
		$attributes = $local->get( '/wc/v3/products/attributes' );
		if ( 200 === $attributes['code'] && is_array( $attributes['body'] ) ) {
			$snap['attributes'] = $attributes['body'];
			foreach ( $attributes['body'] as $a ) {
				$snap['terms'][ (int) $a['id'] ] = $all( '/wc/v3/products/attributes/' . (int) $a['id'] . '/terms' );
			}
		}
		return $snap['products'] ? $snap : array();
	}

	/**
	 * Les seules routes que le moteur lit à la source, servies depuis l'instantané.
	 * Une collection ne rend sa liste qu'en page 1 (le moteur pagine).
	 */
	public function send( string $method, string $route, array $body = array(), array $query = array() ): array {
		$found = null;
		if ( 'GET' === $method ) {
			$first = (int) ( $query['page'] ?? 1 ) <= 1;
			if ( preg_match( '#^/wc/v3/products/(\d+)$#', $route, $m ) ) {
				$found = $this->snap['products'][ (int) $m[1] ] ?? null;
			} elseif ( preg_match( '#^/wp/v2/product/(\d+)$#', $route, $m ) && isset( $this->snap['products'][ (int) $m[1] ] ) ) {
				$found = array( 'featured_media' => (int) ( $this->snap['featured'][ (int) $m[1] ] ?? 0 ) );
			} elseif ( preg_match( '#^/wc/v3/products/(\d+)/variations$#', $route, $m ) ) {
				$found = $first ? ( $this->snap['variations'][ (int) $m[1] ] ?? array() ) : array();
			} elseif ( '/wc/v3/products' === $route ) {
				// Collection (rapport pré-import) : filtrée par type si demandé.
				$type  = (string) ( $query['type'] ?? '' );
				$found = $first ? array_values( array_filter( (array) $this->snap['products'], static fn( $p ) => '' === $type || $type === ( $p['type'] ?? '' ) ) ) : array();
			} elseif ( '/wc/v3/products/reviews' === $route && ! isset( $query['product'] ) ) {
				// Tous les avis du fichier, filtrés par statut (rapport pré-import).
				$status = (string) ( $query['status'] ?? 'approved' );
				$found  = array();
				foreach ( (array) ( $this->snap['reviews'] ?? array() ) as $list ) {
					foreach ( (array) $list as $r ) {
						if ( 'all' === $status || $status === ( $r['status'] ?? '' ) ) {
							$found[] = $r;
						}
					}
				}
				$found = $first ? $found : array();
			} elseif ( '/wc/v3/products/reviews' === $route ) {
				$found = $first ? ( $this->snap['reviews'][ (int) ( $query['product'] ?? 0 ) ] ?? array() ) : array();
			} elseif ( '/wc/v3/products/attributes' === $route ) {
				$found = (array) ( $this->snap['attributes'] ?? array() );
			} elseif ( preg_match( '#^/wc/v3/products/attributes/(\d+)/terms$#', $route, $m ) ) {
				$found = $first ? ( $this->snap['terms'][ (int) $m[1] ] ?? array() ) : array();
			} elseif ( '/wc/v3/products/categories' === $route ) {
				$found = $first ? (array) ( $this->snap['categories'] ?? array() ) : array();
			}
		}
		return array(
			'code'  => null === $found ? 404 : 200,
			'body'  => $found,
			'error' => null === $found ? 'wpmvc_not_in_file' : '',
			'total' => is_array( $found ) ? count( $found ) : 0,
		);
	}
}
