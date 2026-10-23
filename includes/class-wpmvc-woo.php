<?php
/**
 * Produits WooCommerce (lot W1) : ce que `/wp/v2` ne sait pas transporter.
 *
 * Le contenu du produit (titre, description, termes, image à la une, meta) a
 * déjà été écrit par le chemin commun. Ici on complète par l'API de WooCommerce,
 * qui connaît le modèle : type, prix, stock, visibilité, attributs globaux
 * (définitions et termes créés sur la cible), galerie, téléchargements,
 * variations — et qui recalcule elle-même tables de recherche et visibilité.
 *
 * Les ID ne voyagent jamais tels quels (cf. lot W0) : attributs appariés par
 * slug, images par le pipeline média, variations par leur combinaison
 * d'attributs, produits liés par la table du run puis par slug.
 *
 * @package WPMoveConnector
 */

defined( 'ABSPATH' ) || exit;

class WPMVC_Woo {

	/**
	 * Meta que WooCommerce gère lui-même et que ce moteur écrit par son API. Les
	 * recopier AVANT par le chemin commun est pire qu'inutile : WooCommerce ne
	 * voit alors aucune valeur changer et ne recalcule pas sa table de recherche
	 * (prix et stock faux dans la boutique, mesuré). Retirées seulement quand
	 * l'API est disponible des deux côtés — sinon elles restent le seul transport.
	 */
	public const MANAGED_META = array(
		'_sku',
		'_price',
		'_regular_price',
		'_sale_price',
		'_sale_price_dates_from',
		'_sale_price_dates_to',
		'_tax_status',
		'_tax_class',
		'_manage_stock',
		'_stock',
		'_stock_status',
		'_backorders',
		'_low_stock_amount',
		'_sold_individually',
		'_weight',
		'_length',
		'_width',
		'_height',
		'_virtual',
		'_downloadable',
		'_download_limit',
		'_download_expiry',
		'_downloadable_files',
		'_product_url',
		'_button_text',
		'_purchase_note',
		'_product_attributes',
		'_default_attributes',
		'_product_version',
		// Agrégats d'avis : recalculés par WooCommerce à partir des avis migrés.
		// Copiés, ils s'additionnaient au recalcul (2 avis comptés pour 1, mesuré).
		'_wc_average_rating',
		'_wc_rating_count',
		'_wc_review_count',
	);

	/** Champs du produit recopiés tels quels : aucun n'est une référence. */
	private const PRODUCT_FIELDS = array(
		'type',
		'featured',
		'catalog_visibility',
		'sku',
		'regular_price',
		'sale_price',
		'date_on_sale_from_gmt',
		'date_on_sale_to_gmt',
		'virtual',
		'downloadable',
		'download_limit',
		'download_expiry',
		'external_url',
		'button_text',
		'tax_status',
		'tax_class',
		'manage_stock',
		'stock_quantity',
		'backorders',
		'low_stock_amount',
		'sold_individually',
		'weight',
		'dimensions',
		'shipping_class',
		'reviews_allowed',
		'purchase_note',
		'menu_order',
	);

	/** Idem pour une variation. `stock_status` n'a de sens qu'à stock non géré. */
	private const VARIATION_FIELDS = array(
		'description',
		'sku',
		'regular_price',
		'sale_price',
		'date_on_sale_from_gmt',
		'date_on_sale_to_gmt',
		'status',
		'virtual',
		'downloadable',
		'download_limit',
		'download_expiry',
		'tax_status',
		'tax_class',
		'manage_stock',
		'stock_quantity',
		'stock_status',
		'backorders',
		'low_stock_amount',
		'weight',
		'dimensions',
		'shipping_class',
		'menu_order',
	);

	private WPMVC_Woo_Client $src;
	private WPMVC_Woo_Client $tgt;

	/** @var callable(string):int URL source → ID média cible (0 = non résolu). */
	private $media;

	/** @var string[] */
	private array $lines = array();

	private string $title = '';

	/** @var array<int,array>|null Attributs globaux de la source, par ID. */
	private ?array $src_attrs = null;

	/** @var array<string,int>|null Attributs globaux de la cible : slug → ID. */
	private ?array $tgt_attrs = null;

	/** @var array<int,int> ID attribut source → ID attribut cible. */
	private array $attr_map = array();

	/** @var array<int,array<string,array>> Termes d'attribut par ID d'attribut (source). */
	private array $src_terms = array();

	/** @var array<int,array<string,bool>> Slugs des termes présents sur la cible, par ID d'attribut cible. */
	private array $tgt_terms = array();

	/** @var bool Avis migrés (lot W2) : suit « Importer les commentaires ». */
	private bool $reviews = false;

	/** @var bool|null La cible distante écrit-elle les avis en silence (récepteur `reviews.write`) ? */
	private ?bool $silent_reviews = null;

	/** @var array<int,array>|null Catégories de produits de la source, par ID. */
	private ?array $src_cats = null;

	/** @var array<string,array> Catégories de la cible déjà lues, par slug. */
	private array $tgt_cats = array();

	/** @var array<string,bool> Vignettes de catégorie déjà traitées pendant ce run (par slug). */
	private array $cats_done = array();

	public function __construct( WPMVC_Woo_Client $src, WPMVC_Woo_Client $tgt, callable $media ) {
		$this->src   = $src;
		$this->tgt   = $tgt;
		$this->media = $media;
	}

	/**
	 * Rapport pré-migration (lot W2) : ce que la boutique contient et ce qui en
	 * passera, AVANT de lancer. Rien ne bloque — le rapport informe. Comptes de
	 * site entier, comme le reste du rapport (le récepteur compte le SITE).
	 *
	 * @param bool $silent La cible écrit les avis sans courriel (pull, ou récepteur `reviews.write`).
	 * @return array<int,array{level:string,text:string}>
	 */
	public static function preflight( WPMVC_Woo_Client $src, WPMVC_Woo_Client $tgt, bool $comments, bool $silent ): array {
		$out = array();
		if ( ! $src->available() ) {
			$out[] = array(
				'level' => 'warn',
				'text'  => __( "WooCommerce's data cannot be read on the source (WooCommerce inactive, or the account lacks the manage_woocommerce capability): products would migrate as plain content, without their type, prices, variations or attributes.", 'wpmove-migration-connector' ),
			);
			return $out;
		}
		$count    = static function ( string $route, array $query ) use ( $src ): int {
			return (int) $src->get( $route, $query + array( 'per_page' => 1 ) )['total'];
		};
		$products = $count( '/wc/v3/products', array( 'status' => 'any' ) );
		$variable = $count(
			'/wc/v3/products',
			array(
				'status' => 'any',
				'type'   => 'variable',
			)
		);
		$grouped  = $count(
			'/wc/v3/products',
			array(
				'status' => 'any',
				'type'   => 'grouped',
			)
		);
		$reviews  = $count( '/wc/v3/products/reviews', array( 'status' => 'approved' ) ) + $count( '/wc/v3/products/reviews', array( 'status' => 'hold' ) );

		if ( ! $tgt->available() ) {
			$out[] = array(
				'level' => 'warn',
				/* translators: %d: number of products. */
				'text'  => sprintf( __( 'WooCommerce is not active on the target (or the account lacks the manage_woocommerce capability): the %d product(s) would arrive as plain content that the shop does not list. Activate WooCommerce on the target before migrating.', 'wpmove-migration-connector' ), $products ),
			);
			return $out;
		}
		$out[] = array(
			'level' => 'ok',
			/* translators: 1: number of products, 2: number of variable products, 3: number of grouped products. */
			'text'  => sprintf( __( '%1$d product(s), including %2$d variable and %3$d grouped, will be migrated through WooCommerce: type, prices, stock, attributes, variations, gallery, downloadable files and linked products. Global attributes missing on the target are created there.', 'wpmove-migration-connector' ), $products, $variable, $grouped ),
		);
		if ( $reviews > 0 ) {
			if ( ! $comments ) {
				$out[] = array(
					'level' => 'info',
					/* translators: %d: number of product reviews. */
					'text'  => sprintf( __( '%d product review(s) will not be copied: "Import comments" is off.', 'wpmove-migration-connector' ), $reviews ),
				);
			} else {
				$out[] = array(
					'level' => $silent ? 'info' : 'warn',
					'text'  => $silent
						/* translators: %d: number of product reviews. */
						? sprintf( __( '%d product review(s) will be copied with their rating, silently (no email to the product author).', 'wpmove-migration-connector' ), $reviews )
						/* translators: %d: number of product reviews. */
						: sprintf( __( '%d product review(s) will be copied, but WooCommerce on the target may email the product author for each one — install or update the connector on the target (2.1.21 or later) to avoid it.', 'wpmove-migration-connector' ), $reviews ),
				);
			}
		}
		return $out;
	}

	/** Les avis suivent la case « Importer les commentaires » : ce sont des commentaires. */
	public function set_reviews( bool $on ): void {
		$this->reviews = $on;
	}

	/** @return string[] Lignes de journal accumulées depuis le dernier appel. */
	public function take_lines(): array {
		$lines       = $this->lines;
		$this->lines = array();
		return $lines;
	}

	/**
	 * Complète un produit déjà écrit sur la cible.
	 *
	 * @return array{ok:bool,links:bool} `links` : le produit a des produits liés
	 *         à traduire en fin de run (apply_links()).
	 */
	public function sync_product( int $source_id, int $target_id, string $title ): array {
		$this->title = $title;
		$s           = $this->src->get( "/wc/v3/products/{$source_id}", array( 'context' => 'edit' ) );
		if ( 200 !== $s['code'] || ! is_array( $s['body'] ) ) {
			$this->line( 'ERROR', 'could not read the product from the source WooCommerce API' . $this->why( $s ) );
			return array(
				'ok'    => false,
				'links' => false,
			);
		}
		$product = $s['body'];

		$payload = $this->copy_fields( $product, self::PRODUCT_FIELDS );
		if ( '' === (string) ( $payload['sku'] ?? '' ) ) {
			unset( $payload['sku'] );
		}
		$payload['attributes']         = $this->map_attributes( (array) ( $product['attributes'] ?? array() ) );
		$payload['default_attributes'] = $this->map_option_list( (array) ( $product['default_attributes'] ?? array() ) );
		$images                        = $this->map_images( $product, $target_id );
		if ( null !== $images ) {
			$payload['images'] = $images;
		}
		if ( ! empty( $product['downloads'] ) ) {
			$payload['downloads'] = $this->map_downloads( (array) $product['downloads'], $target_id );
		}

		$w = $this->write_product( $target_id, $payload );
		if ( ! $w ) {
			return array(
				'ok'    => false,
				'links' => false,
			);
		}

		$variations = 0;
		if ( 'variable' === ( $product['type'] ?? '' ) ) {
			$variations = $this->sync_variations( $source_id, $target_id );
		}
		// Lot W2 : vignettes des catégories du produit (et de leurs parents), avis.
		$this->sync_category_images( (array) ( $product['categories'] ?? array() ) );
		$reviews = $this->sync_reviews( $source_id, $target_id );

		$this->line(
			'SUCCESS',
			sprintf(
				'%s product%s%s',
				(string) ( $product['type'] ?? 'simple' ),
				$payload['attributes'] ? ', ' . count( $payload['attributes'] ) . ' attribute(s)' : '',
				'variable' === ( $product['type'] ?? '' ) ? ', ' . $variations . ' variation(s)' : ''
			) . ( $reviews ? ", {$reviews} review(s)" : '' )
		);

		return array(
			'ok'    => true,
			'links' => ! empty( $product['upsell_ids'] ) || ! empty( $product['cross_sell_ids'] ) || ! empty( $product['grouped_products'] ),
		);
	}

	/**
	 * Produits liés (ventes incitatives, croisées, enfants d'un groupé) : en fin
	 * de run, quand tous les produits du run existent sur la cible.
	 *
	 * @param callable(int):int $in_run ID source → ID cible écrit pendant CE run (0 sinon).
	 */
	public function apply_links( int $source_id, int $target_id, string $title, callable $in_run ): void {
		$this->title = $title;
		$s           = $this->src->get( "/wc/v3/products/{$source_id}" );
		if ( 200 !== $s['code'] || ! is_array( $s['body'] ) ) {
			$this->line( 'ERROR', 'linked products not translated: the source product could not be read' . $this->why( $s ) );
			return;
		}
		$payload = array();
		$missing = 0;
		foreach ( array( 'upsell_ids', 'cross_sell_ids', 'grouped_products' ) as $field ) {
			$ids = array();
			foreach ( (array) ( $s['body'][ $field ] ?? array() ) as $linked ) {
				$id = $this->resolve_product( (int) $linked, $in_run );
				if ( $id ) {
					$ids[] = $id;
				} else {
					++$missing;
				}
			}
			if ( 'grouped_products' !== $field || 'grouped' === ( $s['body']['type'] ?? '' ) ) {
				$payload[ $field ] = $ids;
			}
		}
		$w = $this->tgt->send( 'PUT', "/wc/v3/products/{$target_id}", $payload );
		if ( 200 !== $w['code'] ) {
			$this->line( 'ERROR', 'linked products not written' . $this->why( $w ) );
			return;
		}
		$this->line(
			$missing ? 'SKIPPED' : 'SUCCESS',
			'linked products translated' . ( $missing ? " — {$missing} not found on the target (not migrated), left out" : '' )
		);
	}

	/**
	 * Produit source → produit cible : table du run d'abord, puis slug (vérité
	 * d'un run à l'autre, la table étant vidée à chaque fin de run).
	 */
	private function resolve_product( int $source_id, callable $in_run ): int {
		$id = (int) $in_run( $source_id );
		if ( $id ) {
			return $id;
		}
		$s    = $this->src->get( "/wc/v3/products/{$source_id}", array( '_fields' => 'slug' ) );
		$slug = is_array( $s['body'] ) ? (string) ( $s['body']['slug'] ?? '' ) : '';
		if ( '' === $slug ) {
			return 0;
		}
		$t = $this->tgt->get(
			'/wc/v3/products',
			array(
				'slug'    => $slug,
				'status'  => 'any',
				'_fields' => 'id',
			)
		);
		return is_array( $t['body'] ) && ! empty( $t['body'][0]['id'] ) ? (int) $t['body'][0]['id'] : 0;
	}

	/**
	 * Écrit le produit ; un SKU déjà pris sur la cible ou un fichier refusé ne
	 * doivent pas coûter tout le reste — on réessaie sans le champ fautif et on
	 * le dit. Le CODE d'erreur décide, jamais le libellé.
	 */
	private function write_product( int $target_id, array $payload ): bool {
		$w = $this->tgt->send( 'PUT', "/wc/v3/products/{$target_id}", $payload );
		if ( 200 !== $w['code'] && 'product_invalid_sku' === $w['error'] && isset( $payload['sku'] ) ) {
			$this->line( 'SKIPPED', 'SKU "' . $payload['sku'] . '" is already used by another product on the target — product written without it' );
			unset( $payload['sku'] );
			$w = $this->tgt->send( 'PUT', "/wc/v3/products/{$target_id}", $payload );
		}
		if ( 200 !== $w['code'] && isset( $payload['downloads'] ) && false !== strpos( $w['error'], 'download' ) ) {
			$this->line( 'SKIPPED', 'downloadable files refused by the target' . $this->why( $w ) . ' — product written without them (check WooCommerce > Settings > Products > Approved download directories on the target)' );
			unset( $payload['downloads'] );
			$w = $this->tgt->send( 'PUT', "/wc/v3/products/{$target_id}", $payload );
		}
		if ( 200 !== $w['code'] ) {
			$this->line( 'ERROR', 'WooCommerce data not written' . $this->why( $w ) );
			return false;
		}
		return true;
	}

	/**
	 * Variations : appariées par leur combinaison d'attributs, la seule identité
	 * qui ait un sens des deux côtés — une deuxième migration met à jour au lieu
	 * de dupliquer. Rien n'est supprimé sur la cible (comme partout ailleurs).
	 */
	private function sync_variations( int $source_id, int $target_id ): int {
		$source   = $this->all( $this->src, "/wc/v3/products/{$source_id}/variations", array( 'context' => 'edit' ) );
		$existing = array();
		foreach ( $this->all( $this->tgt, "/wc/v3/products/{$target_id}/variations" ) as $v ) {
			$existing[ $this->signature( (array) ( $v['attributes'] ?? array() ) ) ] = (int) $v['id'];
		}

		$create = array();
		$update = array();
		$lost   = 0;
		foreach ( $source as $v ) {
			$item = $this->copy_fields( $v, self::VARIATION_FIELDS );
			if ( '' === (string) ( $item['sku'] ?? '' ) ) {
				unset( $item['sku'] );
			}
			$item['attributes'] = $this->map_option_list( (array) ( $v['attributes'] ?? array() ) );
			$image_url          = (string) ( $v['image']['src'] ?? '' );
			if ( '' !== $image_url ) {
				$image_id = (int) ( $this->media )( $image_url );
				if ( $image_id ) {
					$item['image'] = array( 'id' => $image_id );
				} else {
					++$lost;
				}
			}
			if ( ! empty( $v['downloads'] ) ) {
				$item['downloads'] = $this->map_downloads( (array) $v['downloads'], $target_id );
			}
			$sig = $this->signature( (array) ( $v['attributes'] ?? array() ) );
			if ( isset( $existing[ $sig ] ) ) {
				$item['id'] = $existing[ $sig ];
				$update[]   = $item;
			} else {
				$create[] = $item;
			}
		}

		if ( $lost ) {
			$this->line( 'SKIPPED', "{$lost} variation image(s) not transferred (media import off, quota reached, download failed — or, from a file, not found in this site's media library)" );
		}

		$done = 0;
		foreach ( array_chunk( array_merge( $create, $update ), 50 ) as $chunk ) {
			$batch = array(
				'create' => array_values( array_filter( $chunk, static fn( $i ) => ! isset( $i['id'] ) ) ),
				'update' => array_values( array_filter( $chunk, static fn( $i ) => isset( $i['id'] ) ) ),
			);
			$r     = $this->tgt->send( 'POST', "/wc/v3/products/{$target_id}/variations/batch", $batch );
			if ( 200 !== $r['code'] || ! is_array( $r['body'] ) ) {
				$this->line( 'ERROR', 'variations not written' . $this->why( $r ) );
				continue;
			}
			foreach ( array( 'create', 'update' ) as $op ) {
				foreach ( (array) ( $r['body'][ $op ] ?? array() ) as $i => $res ) {
					if ( empty( $res['error'] ) ) {
						++$done;
						continue;
					}
					// SKU déjà pris : la variation compte plus que son SKU.
					$sent = $batch[ $op ][ $i ] ?? array();
					if ( 'product_invalid_sku' === ( $res['error']['code'] ?? '' ) && isset( $sent['sku'] ) ) {
						unset( $sent['sku'] );
						$retry = isset( $sent['id'] )
							? $this->tgt->send( 'PUT', "/wc/v3/products/{$target_id}/variations/" . (int) $sent['id'], $sent )
							: $this->tgt->send( 'POST', "/wc/v3/products/{$target_id}/variations", $sent );
						if ( in_array( $retry['code'], array( 200, 201 ), true ) ) {
							++$done;
							$this->line( 'SKIPPED', 'a variation SKU is already used on the target — variation written without it' );
							continue;
						}
					}
					$this->line( 'ERROR', 'a variation was not written — ' . (string) ( $res['error']['message'] ?? $res['error']['code'] ?? '' ) );
				}
			}
		}
		return $done;
	}

	/**
	 * Avis (lot W2) : des commentaires de type `review`, que la migration des
	 * commentaires écarte — ils passent ici, par `/wc/v3/products/reviews`, qui
	 * pose la note et « acheteur vérifié » et laisse WooCommerce recalculer la
	 * moyenne. Dédup par la clé naturelle auteur|date (comme les commentaires) :
	 * une deuxième migration n'ajoute que les nouveaux. Approuvés et en attente
	 * seulement, jamais indésirables ni corbeille.
	 *
	 * Notification : la route passe par wp_allow_comment() puis, si le statut
	 * CHANGE, par wp_set_comment_status() — pour un compte administrateur l'avis
	 * est approuvé d'emblée, « approved » ne change rien, aucun courriel ne part.
	 *
	 * @return int Avis créés.
	 */
	private function sync_reviews( int $source_id, int $target_id ): int {
		$source = array_values(
			array_filter(
				$this->all(
					$this->src,
					'/wc/v3/products/reviews',
					array(
						'product' => $source_id,
						'status'  => 'all',
					)
				),
				static fn( $r ) => in_array( (string) ( $r['status'] ?? '' ), array( 'approved', 'hold' ), true )
			)
		);
		if ( ! $source ) {
			return 0;
		}
		if ( ! $this->reviews ) {
			$this->line( 'SKIPPED', count( $source ) . ' review(s) not migrated — "Import comments" is off' );
			return 0;
		}
		$existing = array();
		foreach ( $this->all(
			$this->tgt,
			'/wc/v3/products/reviews',
			array(
				'product' => $target_id,
				'status'  => 'all',
			)
		) as $r ) {
			$existing[ $this->review_key( $r ) ] = true;
		}

		$created = 0;
		foreach ( $source as $r ) {
			if ( isset( $existing[ $this->review_key( $r ) ] ) ) {
				continue;
			}
			$c = $this->write_review( $target_id, $r );
			if ( in_array( $c['code'], array( 200, 201 ), true ) ) {
				++$created;
			} elseif ( 409 !== $c['code'] ) { // 409 : doublon déjà présent, rien à faire.
				$this->line( 'ERROR', 'a review was not migrated' . $this->why( $c ) );
			}
		}
		return $created;
	}

	/**
	 * Écrit un avis par la voie SILENCIEUSE quand elle existe : la route de
	 * WooCommerce modère l'auteur de l'avis (un invité), puis notre statut
	 * « approuvé » le fait changer — wp_set_comment_status() notifie alors
	 * l'auteur du produit, un courriel par avis migré (mesuré). Le récepteur du
	 * connector insère par wp_insert_comment(), sans modération ni courriel.
	 *
	 * @return array{code:int,body:mixed,error:string}
	 */
	private function write_review( int $target_id, array $r ): array {
		$review = array(
			'post'         => $target_id,
			'content'      => (string) ( $r['review'] ?? '' ),
			'author_name'  => (string) ( $r['reviewer'] ?? '' ),
			'author_email' => (string) ( $r['reviewer_email'] ?? '' ),
			'date_gmt'     => (string) ( $r['date_created_gmt'] ?? '' ),
			'status'       => (string) $r['status'],
			'type'         => 'review',
			'rating'       => (int) ( $r['rating'] ?? 0 ),
			'verified'     => (bool) ( $r['verified'] ?? false ),
		);
		if ( $this->tgt->is_local() ) {
			$id = WPMVC_Receiver::insert_comment( $review );
			return array(
				'code'  => $id ? 201 : 500,
				'body'  => null,
				'error' => $id ? '' : 'wpmvc_comment_failed',
			);
		}
		if ( null === $this->silent_reviews ) {
			$ping                 = $this->tgt->get( '/wpmvc/v1/ping' );
			$this->silent_reviews = 200 === $ping['code'] && is_array( $ping['body'] )
				&& in_array( 'reviews.write', (array) ( $ping['body']['capabilities'] ?? array() ), true );
			if ( ! $this->silent_reviews ) {
				$this->line( 'SKIPPED', 'the target has no up-to-date WPMove connector: reviews go through WooCommerce, which may email the product author for each one — install or update the connector on the target to migrate them silently' );
			}
		}
		if ( $this->silent_reviews ) {
			$review['post_id'] = $target_id;
			unset( $review['post'] );
			return $this->tgt->send( 'POST', '/wpmvc/v1/comments', $review );
		}
		$c = $this->tgt->send(
			'POST',
			'/wc/v3/products/reviews',
			array(
				'product_id'       => $target_id,
				'review'           => $review['content'],
				'reviewer'         => $review['author_name'],
				'reviewer_email'   => $review['author_email'],
				'rating'           => $review['rating'],
				'verified'         => $review['verified'],
				'status'           => $review['status'],
				'date_created_gmt' => $review['date_gmt'],
			)
		);
		// La route recalcule la moyenne du produit AVANT d'enregistrer la note
		// (moyenne 0, mesuré) : une mise à jour de l'avis, note déjà en place,
		// relance le recalcul sur des données complètes.
		if ( in_array( $c['code'], array( 200, 201 ), true ) && is_array( $c['body'] ) && ! empty( $c['body']['id'] ) ) {
			$this->tgt->send( 'PUT', '/wc/v3/products/reviews/' . (int) $c['body']['id'], array( 'rating' => $review['rating'] ) );
		}
		return $c;
	}

	/** Clé naturelle d'un avis : courriel de l'auteur | date GMT (cf. WPMVC_Comments::natural_key()). */
	private function review_key( array $r ): string {
		return strtolower( trim( (string) ( $r['reviewer_email'] ?? '' ) ) ) . '|' . substr( (string) ( $r['date_created_gmt'] ?? '' ), 0, 19 );
	}

	/**
	 * Vignettes de catégorie (lot W2) — la meta de terme `thumbnail_id` est un ID
	 * de média, que la migration des termes ne sait pas traduire. Catégories du
	 * produit ET leurs parents (un parent n'arrive souvent que par la chaîne).
	 * Posée seulement si la catégorie de la cible n'en a pas : on ne remplace
	 * jamais une vignette choisie sur la cible. Une fois par catégorie et par run.
	 */
	private function sync_category_images( array $categories ): void {
		if ( null === $this->src_cats ) {
			$this->src_cats = array();
			foreach ( $this->all( $this->src, '/wc/v3/products/categories', array( 'context' => 'edit' ) ) as $c ) {
				$this->src_cats[ (int) $c['id'] ] = $c;
			}
		}
		$ids = array();
		foreach ( $categories as $c ) {
			$id    = (int) ( $c['id'] ?? 0 );
			$guard = 0;
			while ( $id && ! isset( $ids[ $id ] ) && ++$guard < 20 ) {
				$ids[ $id ] = true;
				$id         = (int) ( $this->src_cats[ $id ]['parent'] ?? 0 );
			}
		}
		foreach ( array_keys( $ids ) as $id ) {
			$cat   = $this->src_cats[ $id ] ?? null;
			$image = is_array( $cat ) ? ( $cat['image'] ?? null ) : null;
			$slug  = is_array( $cat ) ? (string) $cat['slug'] : '';
			if ( ! is_array( $image ) || empty( $image['src'] ) || '' === $slug || isset( $this->cats_done[ $slug ] ) ) {
				continue;
			}
			$this->cats_done[ $slug ] = true;
			if ( ! isset( $this->tgt_cats[ $slug ] ) ) {
				$t = $this->tgt->get( '/wc/v3/products/categories', array( 'slug' => $slug ) );
				if ( ! is_array( $t['body'] ) || empty( $t['body'][0]['id'] ) ) {
					continue; // Catégorie absente de la cible : la migration des termes l'a dit.
				}
				$this->tgt_cats[ $slug ] = $t['body'][0];
			}
			if ( ! empty( $this->tgt_cats[ $slug ]['image'] ) ) {
				continue;
			}
			$media = (int) ( $this->media )( (string) $image['src'] );
			if ( ! $media ) {
				$this->line( 'SKIPPED', 'image of category "' . (string) $cat['name'] . "\" not transferred (media import off, quota reached, download failed — or, from a file, not found in this site's media library)" );
				continue;
			}
			$w = $this->tgt->send( 'PUT', '/wc/v3/products/categories/' . (int) $this->tgt_cats[ $slug ]['id'], array( 'image' => array( 'id' => $media ) ) );
			if ( 200 === $w['code'] ) {
				$this->tgt_cats[ $slug ]['image'] = array( 'id' => $media );
				$this->line( 'SUCCESS', 'image of category "' . (string) $cat['name'] . '" set' );
			} else {
				$this->line( 'ERROR', 'image of category "' . (string) $cat['name'] . '" not set' . $this->why( $w ) );
			}
		}
	}

	/** Combinaison d'attributs d'une variation, indépendante des ID et de l'ordre. */
	private function signature( array $attributes ): string {
		$parts = array();
		foreach ( $attributes as $a ) {
			$parts[] = strtolower( (string) ( $a['name'] ?? '' ) ) . '=' . strtolower( (string) ( $a['option'] ?? '' ) );
		}
		sort( $parts );
		return implode( '|', $parts );
	}

	/**
	 * Attributs du produit : un attribut global (ID > 0) est créé sur la cible
	 * s'il manque, avec ses termes — WooCommerce n'associe les options qu'à des
	 * termes EXISTANTS (recherche par nom), une option sans terme disparaîtrait.
	 * Un attribut propre au produit (ID 0) voyage tel quel.
	 */
	private function map_attributes( array $attributes ): array {
		$out = array();
		foreach ( $attributes as $a ) {
			$item = array(
				'position'  => (int) ( $a['position'] ?? 0 ),
				'visible'   => (bool) ( $a['visible'] ?? false ),
				'variation' => (bool) ( $a['variation'] ?? false ),
				'options'   => array_values( (array) ( $a['options'] ?? array() ) ),
			);
			$sid  = (int) ( $a['id'] ?? 0 );
			if ( $sid ) {
				$tid = $this->target_attribute( $sid );
				if ( ! $tid ) {
					$this->line( 'SKIPPED', 'global attribute "' . (string) ( $a['name'] ?? $sid ) . '" could not be created on the target — left out' );
					continue;
				}
				$this->ensure_terms( $sid, $tid, $item['options'] );
				$item['id'] = $tid;
			} else {
				$item['name'] = (string) ( $a['name'] ?? '' );
			}
			$out[] = $item;
		}
		return $out;
	}

	/** Attributs par défaut d'un produit, attributs d'une variation : `{id|name, option}`. */
	private function map_option_list( array $options ): array {
		$out = array();
		foreach ( $options as $a ) {
			$sid = (int) ( $a['id'] ?? 0 );
			if ( $sid ) {
				$tid = $this->target_attribute( $sid );
				if ( $tid ) {
					$out[] = array(
						'id'     => $tid,
						'option' => (string) ( $a['option'] ?? '' ),
					);
				}
			} else {
				$out[] = array(
					'name'   => (string) ( $a['name'] ?? '' ),
					'option' => (string) ( $a['option'] ?? '' ),
				);
			}
		}
		return $out;
	}

	/** Attribut global source → ID sur la cible, créé au besoin (apparié par slug). */
	private function target_attribute( int $source_attr_id ): int {
		if ( isset( $this->attr_map[ $source_attr_id ] ) ) {
			return $this->attr_map[ $source_attr_id ];
		}
		if ( null === $this->src_attrs ) {
			$this->src_attrs = array();
			foreach ( (array) $this->src->get( '/wc/v3/products/attributes' )['body'] as $a ) {
				if ( is_array( $a ) && ! empty( $a['id'] ) ) {
					$this->src_attrs[ (int) $a['id'] ] = $a;
				}
			}
		}
		if ( null === $this->tgt_attrs ) {
			$this->tgt_attrs = array();
			foreach ( (array) $this->tgt->get( '/wc/v3/products/attributes' )['body'] as $a ) {
				if ( is_array( $a ) && ! empty( $a['id'] ) ) {
					$this->tgt_attrs[ (string) $a['slug'] ] = (int) $a['id'];
				}
			}
		}
		$source = $this->src_attrs[ $source_attr_id ] ?? null;
		if ( ! $source ) {
			return $this->attr_map[ $source_attr_id ] = 0;
		}
		$slug = (string) $source['slug'];
		if ( isset( $this->tgt_attrs[ $slug ] ) ) {
			return $this->attr_map[ $source_attr_id ] = $this->tgt_attrs[ $slug ];
		}

		$c  = $this->tgt->send(
			'POST',
			'/wc/v3/products/attributes',
			array(
				'name'         => (string) $source['name'],
				'slug'         => preg_replace( '/^pa_/', '', $slug ),
				'type'         => (string) ( $source['type'] ?? 'select' ),
				'order_by'     => (string) ( $source['order_by'] ?? 'menu_order' ),
				'has_archives' => (bool) ( $source['has_archives'] ?? false ),
			)
		);
		$id = is_array( $c['body'] ) ? (int) ( $c['body']['id'] ?? 0 ) : 0;
		if ( ! $id ) {
			$this->line( 'ERROR', 'global attribute "' . (string) $source['name'] . '" not created' . $this->why( $c ) );
			return $this->attr_map[ $source_attr_id ] = 0;
		}
		// Cible locale : WooCommerce n'enregistre un attribut qu'au chargement
		// suivant — taxonomie ET registre global `$wc_product_attributes`, où ses
		// classes le cherchent (sans lui : avertissements « attribute_label on
		// null » à chaque lecture, mesuré). Dans CE processus, on fait les deux
		// comme WooCommerce les fera (WC_Post_Types::register_taxonomies()).
		if ( $this->tgt->is_local() ) {
			if ( ! taxonomy_exists( $slug ) ) {
				register_taxonomy(
					$slug,
					array( 'product' ),
					array(
						'hierarchical' => false,
						'show_ui'      => false,
						'query_var'    => true,
						'rewrite'      => false,
					)
				);
			}
			global $wc_product_attributes;
			if ( is_array( $wc_product_attributes ) && ! isset( $wc_product_attributes[ $slug ] ) ) {
				$wc_product_attributes[ $slug ] = (object) array(
					'attribute_id'      => $id,
					'attribute_name'    => preg_replace( '/^pa_/', '', $slug ),
					'attribute_label'   => (string) $source['name'],
					'attribute_type'    => (string) ( $source['type'] ?? 'select' ),
					'attribute_orderby' => (string) ( $source['order_by'] ?? 'menu_order' ),
					'attribute_public'  => (int) (bool) ( $source['has_archives'] ?? false ),
				);
			}
		}
		$this->tgt_attrs[ $slug ] = $id;
		$this->line( 'SUCCESS', 'global attribute "' . (string) $source['name'] . '" created on the target' );
		return $this->attr_map[ $source_attr_id ] = $id;
	}

	/** Crée sur la cible les termes d'attribut que ce produit utilise et qui y manquent. */
	private function ensure_terms( int $source_attr_id, int $target_attr_id, array $names ): void {
		if ( ! isset( $this->src_terms[ $source_attr_id ] ) ) {
			$this->src_terms[ $source_attr_id ] = array();
			foreach ( $this->all( $this->src, "/wc/v3/products/attributes/{$source_attr_id}/terms" ) as $t ) {
				$this->src_terms[ $source_attr_id ][ (string) $t['name'] ] = $t;
			}
		}
		if ( ! isset( $this->tgt_terms[ $target_attr_id ] ) ) {
			$this->tgt_terms[ $target_attr_id ] = array();
			foreach ( $this->all( $this->tgt, "/wc/v3/products/attributes/{$target_attr_id}/terms" ) as $t ) {
				$this->tgt_terms[ $target_attr_id ][ (string) $t['slug'] ]           = true;
				$this->tgt_terms[ $target_attr_id ][ 'name:' . (string) $t['name'] ] = true;
			}
		}
		foreach ( $names as $name ) {
			$name = (string) $name;
			$term = $this->src_terms[ $source_attr_id ][ $name ] ?? array(
				'name' => $name,
				'slug' => sanitize_title( $name ),
			);
			if ( isset( $this->tgt_terms[ $target_attr_id ][ (string) $term['slug'] ] ) || isset( $this->tgt_terms[ $target_attr_id ][ 'name:' . $name ] ) ) {
				continue;
			}
			$c = $this->tgt->send(
				'POST',
				"/wc/v3/products/attributes/{$target_attr_id}/terms",
				array(
					'name'        => $name,
					'slug'        => (string) $term['slug'],
					'description' => (string) ( $term['description'] ?? '' ),
					'menu_order'  => (int) ( $term['menu_order'] ?? 0 ),
				)
			);
			if ( in_array( $c['code'], array( 200, 201 ), true ) ) {
				$this->tgt_terms[ $target_attr_id ][ (string) $term['slug'] ] = true;
				$this->tgt_terms[ $target_attr_id ][ 'name:' . $name ]        = true;
			} else {
				$this->line( 'ERROR', 'attribute term "' . $name . '" not created' . $this->why( $c ) );
			}
		}
	}

	/**
	 * Galerie : image à la une (déjà posée par le chemin commun) puis images de
	 * galerie, chacune passée par le pipeline média (déduplication, quota).
	 * `null` = ne rien envoyer : une liste vide retirerait aussi l'image à la une.
	 */
	private function map_images( array $product, int $target_id ): ?array {
		$f        = $this->tgt->get( "/wp/v2/product/{$target_id}", array( '_fields' => 'featured_media' ) );
		$featured = is_array( $f['body'] ) ? (int) ( $f['body']['featured_media'] ?? 0 ) : 0;
		$s        = $this->src->get( '/wp/v2/product/' . (int) $product['id'], array( '_fields' => 'featured_media' ) );
		$has_main = is_array( $s['body'] ) && ! empty( $s['body']['featured_media'] );

		$gallery = (array) ( $product['images'] ?? array() );
		$main    = $has_main ? array_shift( $gallery ) : null; // La première image rendue est l'image à la une.
		// 🔴 Pour WooCommerce, la PREMIÈRE image envoyée devient l'image principale.
		// Sans image à la une sur la cible (mode fichier : `_thumbnail_id` ne voyage
		// pas), la première image de galerie serait promue à tort : on cherche
		// l'image principale de la source comme les autres, et si elle reste
		// introuvable la galerie n'est pas envoyée — absente plutôt que fausse.
		if ( ! $featured && is_array( $main ) ) {
			$featured = (int) ( $this->media )( (string) ( $main['src'] ?? '' ) );
			if ( ! $featured ) {
				if ( $gallery ) {
					$this->line( 'SKIPPED', 'main image not found on the target — gallery not set, so that a gallery image does not become the main image' );
				}
				return null;
			}
		}
		$images = $featured ? array( array( 'id' => $featured ) ) : array();
		$lost   = 0;
		foreach ( $gallery as $img ) {
			$id = (int) ( $this->media )( (string) ( $img['src'] ?? '' ) );
			if ( $id ) {
				$images[] = array( 'id' => $id );
			} else {
				++$lost;
			}
		}
		if ( $lost ) {
			$this->line( 'SKIPPED', "{$lost} gallery image(s) not transferred (media import off, quota reached, download failed — or, from a file, not found in this site's media library)" );
		}
		return $images ? $images : null;
	}

	/**
	 * Fichiers téléchargeables : un fichier de la médiathèque source est transféré
	 * et désigné par son adresse SUR LA CIBLE ; une adresse externe reste telle quelle.
	 */
	private function map_downloads( array $downloads, int $target_id ): array {
		$out = array();
		foreach ( $downloads as $d ) {
			$file = (string) ( $d['file'] ?? '' );
			if ( false !== strpos( $file, '/wp-content/uploads/' ) ) {
				$id  = (int) ( $this->media )( $file );
				$url = '';
				if ( $id ) {
					$m   = $this->tgt->get( "/wp/v2/media/{$id}", array( '_fields' => 'source_url' ) );
					$url = is_array( $m['body'] ) ? (string) ( $m['body']['source_url'] ?? '' ) : '';
				}
				if ( '' === $url ) {
					$this->line( 'SKIPPED', 'downloadable file "' . basename( $file ) . '" not transferred — it still points to the source site' );
				} else {
					$file = $url;
				}
			}
			$out[] = array(
				'name' => (string) ( $d['name'] ?? '' ),
				'file' => $file,
			);
		}
		return $out;
	}

	private function copy_fields( array $from, array $fields ): array {
		$out = array();
		foreach ( $fields as $field ) {
			if ( array_key_exists( $field, $from ) && null !== $from[ $field ] ) {
				$out[ $field ] = $from[ $field ];
			}
		}
		return $out;
	}

	/** Toutes les pages d'une collection `/wc/v3`. */
	private function all( WPMVC_Woo_Client $client, string $route, array $query = array() ): array {
		$out = array();
		for ( $page = 1; $page <= 50; $page++ ) {
			$r = $client->get(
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
	}

	private function why( array $r ): string {
		$msg = is_array( $r['body'] ) ? (string) ( $r['body']['message'] ?? '' ) : '';
		return ' (' . ( $r['code'] ? 'HTTP ' . $r['code'] : 'no response' ) . ( '' !== $r['error'] ? ', ' . $r['error'] : '' ) . ( '' !== $msg ? ': ' . wp_strip_all_tags( $msg ) : '' ) . ')';
	}

	private function line( string $status, string $message ): void {
		$this->lines[] = '[' . gmdate( 'Y-m-d H:i:s' ) . "] [WOO] [{$status}] {$this->title} — {$message}";
	}
}
