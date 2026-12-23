<?php
/**
 * Local file export / import (no account required).
 *
 * This is the connector's fully-functional, offline core: it serialises the
 * selected post types of this site to a portable JSON file and imports such a
 * file back into a site, with no call to wpmove.app and no API key. Imports are
 * append-only — every item is created as a new post, so there is never an ID
 * conflict and nothing existing is deleted or overwritten.
 *
 * Media files are intentionally not handled here: importing media between live
 * sites is a premium feature driven by wpmove.app (the separate premium add-on).
 * Inline and featured image URLs are kept as references; the domain is swapped to
 * this site on import so internal links resolve.
 *
 * @package WPMoveConnector
 */

defined( 'ABSPATH' ) || exit;

class WPMVC_Portable {

	/**
	 * Marker stored in the file so an import can recognise a connector export.
	 */
	const FORMAT = 'wpmove-migration-connector-export';

	/**
	 * Export file schema version. 3 adds the optional 'blocks' key (bundled
	 * reusable Gutenberg blocks referenced by the exported items); 4 adds
	 * 'settings' (site settings, lot A) and each item's `source_id`; 5 adds
	 * 'menus' (navigation and classic menus, lot B); 6 adds 'woo' (WooCommerce
	 * snapshot of the exported products, lot W3 — see WPMVC_Woo_File_Client); 7
	 * adds 'widgets' (active widget areas and their widgets, lot D4 — see
	 * WPMVC_Widgets::export_block()); 8 adds 'authors' (accounts of the exported
	 * items' authors, keyed by source user ID) and each item's `author` — only
	 * when the export asks for them (lot A2, personal data).
	 */
	const FORMAT_VERSION = 8;

	/**
	 * Other sites of the source's multisite network living under its address
	 * (optional `network_paths` key of the file, 2.1.17+): their URLs are not
	 * swapped to this site — see WPMVC_Rewriter::swap_domain().
	 *
	 * @var string[]
	 */
	private static array $foreign_paths = array();

	/**
	 * Build the export payload for the given post types and status.
	 *
	 * When $include_taxonomies is true the payload includes a 'taxonomies' key
	 * with every term from the relevant taxonomies (name, slug, description,
	 * parent slug) so the hierarchy can be recreated on import even when the
	 * target site has no existing terms.
	 *
	 * @param string[] $types              Post types to export (falls back to 'post').
	 * @param string   $status             Post status, or 'any'.
	 * @param bool     $include_taxonomies Whether to include the full taxonomy structure.
	 * @param bool     $include_authors    Whether to carry the authors' accounts (name,
	 *                                     email, role…): opt-in, they are personal data.
	 * @return array<string,mixed> Serialisable payload.
	 */
	public static function export( array $types, string $status, bool $include_taxonomies = false, bool $include_authors = false ): array {
		$types = self::sanitize_types( $types );

		$query = new WP_Query(
			array(
				'post_type'              => $types,
				'post_status'            => 'any' === $status ? 'any' : $status,
				'posts_per_page'         => -1,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'ignore_sticky_posts'    => true,
				'no_found_rows'          => true,
				'update_post_term_cache' => true,
				'update_post_meta_cache' => true,
			)
		);

		$items   = array();
		$authors = array();
		foreach ( $query->posts as $post ) {
			$item = self::export_post( $post );
			// Auteurs (lot A2) : l'ID source sur le contenu, le compte une fois dans `authors`.
			if ( $include_authors && class_exists( 'WPMVC_Authors' ) && $post->post_author ) {
				$item['author'] = (int) $post->post_author;
				if ( ! isset( $authors[ $item['author'] ] ) ) {
					$authors[ $item['author'] ] = WPMVC_Authors::local_ref( $item['author'] );
				}
			}
			$items[] = $item;
		}

		$payload = array(
			'format'       => self::FORMAT,
			'version'      => self::FORMAT_VERSION,
			'generated_at' => gmdate( 'c' ),
			'source_url'   => untrailingslashit( home_url() ),
			'site_name'    => get_bloginfo( 'name' ),
			'count'        => count( $items ),
			'items'        => $items,
		);
		$network = class_exists( 'WPMVC_Receiver' ) ? WPMVC_Receiver::network_paths() : array();
		if ( $network ) {
			$payload['network_paths'] = $network;
		}

		if ( $include_taxonomies ) {
			$payload['taxonomies'] = self::export_taxonomies( $types );
		}
		$authors = array_filter( $authors );
		if ( $authors ) {
			// Indexé par ID source (jamais 0, donc toujours un objet JSON, jamais une liste).
			$payload['authors'] = $authors;
		}

		// Blocs réutilisables référencés par le contenu exporté : `wp_block`
		// n'est jamais lui-même sélectionnable (non public), mais son contenu
		// circule quand même, caché dans les articles qui le référencent — sans
		// ça, l'import recrée des articles dont le `ref` ne désigne rien sur le
		// site cible. Voir todo-features/retours-dareth-2026-09-10.md § 6.
		// Widgets (lot D4) : lus AVANT les blocs réutilisables, ceux qu'un widget de
		// blocs référence devant voyager avec le fichier comme ceux des contenus.
		$widgets = class_exists( 'WPMVC_Widgets' ) ? WPMVC_Widgets::export_block() : array( 'zones' => array() );
		$carried = $items;
		foreach ( $widgets['zones'] ? WPMVC_Widgets::block_contents( $widgets ) : array() as $content ) {
			$carried[] = array( 'content' => $content );
		}
		$blocks = self::export_referenced_blocks( $carried );
		if ( ! empty( $blocks ) ) {
			$payload['blocks'] = $blocks;
		}

		$settings = self::export_settings();
		if ( $settings ) {
			$payload['settings'] = $settings;
		}

		// WooCommerce (lot W3) : ce que `/wc/v3` dit des produits exportés — type,
		// variations, attributs, avis… — que les meta seules ne permettent pas de
		// reconstruire. Relu à l'import par le même moteur que pull et push.
		if ( class_exists( 'WPMVC_Woo_File_Client' ) ) {
			$product_ids = array();
			foreach ( $items as $item ) {
				if ( 'product' === $item['type'] ) {
					$product_ids[] = (int) $item['source_id'];
				}
			}
			$woo = WPMVC_Woo_File_Client::snapshot( $product_ids );
			if ( $woo ) {
				$payload['woo'] = $woo;
			}
		}

		// Menus (lot B) : toujours exportés quand le site en a — comme les réglages,
		// leur application est un choix fait à l'import. Les liens y désignent des
		// contenus par leur ID source : `refs` porte leur slug et leur titre.
		if ( class_exists( 'WPMVC_Menus' ) ) {
			$menus = WPMVC_Menus::export_block();
			if ( $menus['navigations'] || $menus['classic'] ) {
				$payload['menus'] = $menus;
			}
		}
		// Widgets (lot D4) : même principe, appliqués seulement si on le demande à l'import.
		if ( $widgets['zones'] ) {
			$payload['widgets'] = $widgets;
		}

		return $payload;
	}

	/**
	 * Site settings carried by the file (lot A). Always exported — a few values,
	 * no secret: never `url` nor `email`, which are not in the two groups. IDs
	 * mean nothing on another site, so the pages and media they point to are
	 * described by what survives a move: slug and title for a page, file name for
	 * a media. Applying them is opt-in, at import.
	 *
	 * @return array{values:array<string,mixed>, refs:array<string,array<string,string>>}|array{}
	 */
	private static function export_settings(): array {
		if ( ! class_exists( 'WPMVC_Site_Settings' ) ) {
			return array();
		}
		$all = WPMVC_Site_Settings::read_local();
		if ( ! $all ) {
			return array();
		}
		$values = array_intersect_key( $all, array_flip( array_merge( WPMVC_Site_Settings::IDENTITY, WPMVC_Site_Settings::GENERAL ) ) );
		$refs   = array();
		foreach ( WPMVC_Site_Settings::ID_FIELDS as $field => $kind ) {
			$id = (int) ( $values[ $field ] ?? 0 );
			if ( ! $id ) {
				continue;
			}
			if ( 'post' === $kind ) {
				$p = get_post( $id );
				if ( $p ) {
					$refs[ $field ] = array(
						'slug'  => $p->post_name,
						'title' => $p->post_title,
					);
				}
			} else {
				$url = wp_get_attachment_url( $id );
				if ( $url ) {
					$refs[ $field ] = array( 'file' => wp_basename( $url ) );
				}
			}
		}
		return array(
			'values' => $values,
			'refs'   => $refs,
		);
	}

	/**
	 * Apply the file's site settings here (lot A, opt-in). Same plan and same
	 * writer as the direct modes (WPMVC_Site_Settings). An ID is resolved by the
	 * page imported from this very file first, then by slug / title on this site;
	 * a media by file name — the file mode carries no media, so an icon whose
	 * file is not already here is skipped and said so.
	 *
	 * @param array<int,int> $id_map Source post ID → ID created by this import.
	 * @return array<int,array<string,string>> Import log entries.
	 */
	private static function import_settings( array $data, array $want, array $id_map ): array {
		$label = __( 'Site settings', 'wpmove-migration-connector' );
		$set   = isset( $data['settings']['values'] ) && is_array( $data['settings']['values'] ) ? $data['settings'] : null;
		if ( ! $set || ! class_exists( 'WPMVC_Site_Settings' ) ) {
			return array(
				array(
					'status'  => 'error',
					'title'   => $label,
					'message' => __( 'This file carries no site settings (it was exported by an older version of the connector).', 'wpmove-migration-connector' ),
				),
			);
		}
		$src  = (array) $set['values'];
		$refs = isset( $set['refs'] ) && is_array( $set['refs'] ) ? $set['refs'] : array();
		$tgt  = WPMVC_Site_Settings::read_local();
		if ( null === $tgt ) {
			return array(
				array(
					'status'  => 'error',
					'title'   => $label,
					'message' => __( 'This site’s settings cannot be read with this account.', 'wpmove-migration-connector' ),
				),
			);
		}

		$resolve = static function ( string $kind, int $source_id ) use ( $src, $refs, $id_map ): ?int {
			if ( 'post' === $kind && isset( $id_map[ $source_id ] ) ) {
				return (int) $id_map[ $source_id ];
			}
			$ref = null;
			foreach ( WPMVC_Site_Settings::ID_FIELDS as $field => $k ) {
				if ( $k === $kind && (int) ( $src[ $field ] ?? 0 ) === $source_id ) {
					$ref = $refs[ $field ] ?? null;
					break;
				}
			}
			if ( ! is_array( $ref ) ) {
				return null;
			}
			global $wpdb;
			if ( 'post' === $kind ) {
				// Requête sur `name`, jamais get_page_by_path() : il attend le chemin
				// COMPLET d'une page imbriquée (piège n°4).
				foreach ( array(
					'name'  => (string) ( $ref['slug'] ?? '' ),
					'title' => (string) ( $ref['title'] ?? '' ),
				) as $by => $value ) {
					if ( '' === $value ) {
						continue;
					}
					$found = get_posts(
						array(
							'post_type'      => 'page',
							'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
							'posts_per_page' => 1,
							'fields'         => 'ids',
							'name'           => 'name' === $by ? $value : '',
							'title'          => 'title' === $by ? $value : '',
						)
					);
					if ( $found ) {
						return (int) $found[0];
					}
				}
				return null;
			}
			$file = sanitize_file_name( (string) ( $ref['file'] ?? '' ) );
			if ( '' === $file ) {
				return null;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$id = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND ( meta_value = %s OR meta_value LIKE %s ) LIMIT 1",
					$file,
					'%/' . $wpdb->esc_like( $file )
				)
			);
			return $id ? (int) $id : null;
		};

		$plan = WPMVC_Site_Settings::plan( $src, $tgt, $resolve, $want );
		$log  = array();
		foreach ( $plan['skipped'] as $field => $why ) {
			$log[] = array(
				'status' => 'skipped',
				'title'  => sprintf(
					/* translators: 1: setting name, 2: reason. */
					__( 'Site setting — %1$s: %2$s', 'wpmove-migration-connector' ),
					WPMVC_Site_Settings::label( $field ),
					'not-migrated' === $why
						? __( 'skipped, the page or media it points to is not on this site (the file mode carries no media)', 'wpmove-migration-connector' )
						: __( 'skipped, it cannot be applied safely', 'wpmove-migration-connector' )
				),
			);
		}
		if ( ! $plan['changes'] ) {
			$log[] = array(
				'status' => 'skipped',
				'title'  => __( 'Site settings: already identical on this site, nothing changed.', 'wpmove-migration-connector' ),
			);
			return $log;
		}
		$res = WPMVC_Site_Settings::write( array( 'WPMVC_Site_Settings', 'send_local' ), array_map( static fn( $c ) => $c['to'], $plan['changes'] ) );
		foreach ( $res['dropped'] as $field => $why ) {
			$log[] = array(
				'status'  => 'error',
				'title'   => WPMVC_Site_Settings::label( $field ),
				'message' => __( 'refused by this site', 'wpmove-migration-connector' ) . ' — ' . $why,
			);
		}
		if ( ! $res['ok'] ) {
			$log[] = array(
				'status'  => 'error',
				'title'   => $label,
				'message' => $res['message'],
			);
			return $log;
		}
		foreach ( $res['written'] as $field => $value ) {
			if ( isset( WPMVC_Site_Settings::ID_FIELDS[ $field ] ) && $value ) {
				$shown = 'media' === WPMVC_Site_Settings::ID_FIELDS[ $field ] ? wp_basename( (string) get_attached_file( (int) $value ) ) : get_the_title( (int) $value );
			} else {
				$shown = (string) $value;
			}
			$log[] = array(
				'status' => 'migrated',
				/* translators: 1: setting name, 2: new value. */
				'title'  => sprintf( __( 'Site setting — %1$s: %2$s', 'wpmove-migration-connector' ), WPMVC_Site_Settings::label( $field ), $shown ),
			);
		}
		return $log;
	}

	/**
	 * Apply the file's menus here (lot B, opt-in), with the same engine as the
	 * direct modes (WPMVC_Menus) and the same rules: links translated to the
	 * contents THIS import created first, then to this site's by slug / title;
	 * an unresolved link kept as a custom link; theme locations only when free;
	 * the header pointed at a migrated navigation only when its own designates
	 * none here. Append-only like the rest of the file mode: a menu already
	 * imported from the same source is left as is.
	 *
	 * @param array<int,int>    $id_map    Source post ID → ID created by this import.
	 * @param array<int,string> $nav_posts Contents created here that embed a navigation block.
	 * @return array<int,array<string,string>> Import log entries.
	 */
	private static function import_menus( array $data, array $id_map, string $source_url, array $nav_posts = array() ): array {
		$label = __( 'Menus', 'wpmove-migration-connector' );
		if ( ! class_exists( 'WPMVC_Menus' ) || ! isset( $data['menus'] ) || ! is_array( $data['menus'] ) ) {
			return array(
				array(
					'status'  => 'error',
					'title'   => $label,
					'message' => __( 'This file carries no menus (the source had none, or it was exported by an older version of the connector).', 'wpmove-migration-connector' ),
				),
			);
		}
		$log   = array();
		$menus = WPMVC_Menus::from_file(
			$data['menus'],
			$source_url,
			WPMVC_Rest::local(),
			false,
			static fn( string $type, int $source_id ): int => (int) ( $id_map[ $source_id ] ?? 0 ),
			static function ( string $title, bool $ok, string $note ) use ( &$log ): void {
				$entry = array(
					'status' => $ok ? 'migrated' : 'error',
					'title'  => $title,
				);
				if ( '' !== $note ) {
					$entry['message'] = $note;
				}
				$log[] = $entry;
			}
		);
		$menus->apply();
		$menus->point_contents( $nav_posts );
		return $log;
	}

	/**
	 * Apply the file's widgets here (lot D4, opt-in), with the same engine as the
	 * direct modes (WPMVC_Widgets) and the same rules: only into widget areas that
	 * exist, are active and are EMPTY here (a second import of the same file
	 * duplicates nothing); menus and reusable blocks found by the slug the file
	 * carries (or the blocks this import created), media by file — used when this
	 * site's library already holds them (same path under uploads/), never
	 * invented. Closed plugin widgets go through this site's receiver.
	 *
	 * @param array<int,int> $block_id_map Source reusable block ID → ID created by this import.
	 * @return array<int,array<string,string>> Import log entries.
	 */
	private static function import_widgets( array $data, array $block_id_map, string $source_url, string $target_url ): array {
		$label = __( 'Widgets', 'wpmove-migration-connector' );
		if ( ! class_exists( 'WPMVC_Widgets' ) || empty( $data['widgets']['zones'] ) || ! is_array( $data['widgets'] ) ) {
			return array(
				array(
					'status'  => 'error',
					'title'   => $label,
					'message' => __( 'This file carries no widgets (the source had none in a widget area, or it was exported by an older version of the connector).', 'wpmove-migration-connector' ),
				),
			);
		}
		$log     = array();
		$foreign = self::$foreign_paths;
		$widgets = WPMVC_Widgets::from_file(
			$data['widgets'],
			WPMVC_Rest::local(),
			static function ( string $url ) use ( $source_url, $target_url, $foreign ): ?array {
				$here = '' !== $source_url ? WPMVC_Rewriter::swap_domain( $url, $source_url, $target_url, $foreign ) : $url;
				$id   = (int) attachment_url_to_postid( $here );
				return $id ? array(
					'id'  => $id,
					'url' => (string) wp_get_attachment_url( $id ),
				) : null;
			},
			static fn( string $type, int $source_id ): int => 'wp_block' === $type ? (int) ( $block_id_map[ $source_id ] ?? 0 ) : 0,
			static fn( string $text ): string => '' !== $source_url ? WPMVC_Rewriter::swap_domain( $text, $source_url, $target_url, $foreign ) : $text,
			static function ( string $title, bool $ok, string $note ) use ( &$log ): void {
				$entry = array(
					'status' => $ok ? 'migrated' : 'error',
					'title'  => $title,
				);
				if ( '' !== $note ) {
					$entry['message'] = $note;
				}
				$log[] = $entry;
			}
		);
		$widgets->apply();
		return $log;
	}

	/**
	 * Bundle every reusable Gutenberg block (<!-- wp:block {"ref":N} /-->)
	 * referenced, directly or through a chain, by $items's content — walked
	 * to a fixed point since a bundled block can itself reference another. A
	 * ref that doesn't resolve to an actual wp_block on THIS site (already an
	 * orphan reference before export) is simply skipped: there is nothing to
	 * bundle for it, and the file mode never invents content.
	 *
	 * @param array<int,array<string,mixed>> $items As built by export_post().
	 * @return array<int,array{source_id:int,title:string,content:string,slug:string,status:string}>
	 */
	private static function export_referenced_blocks( array $items ): array {
		$seen  = array();
		$queue = array();
		foreach ( $items as $item ) {
			foreach ( WPMVC_Rewriter::extract_block_refs( (string) ( $item['content'] ?? '' ) ) as $ref ) {
				$queue[ $ref ] = true;
			}
		}

		$out = array();
		while ( ! empty( $queue ) ) {
			$ref = array_key_first( $queue );
			unset( $queue[ $ref ] );
			if ( isset( $seen[ $ref ] ) ) {
				continue;
			}
			$seen[ $ref ] = true;

			$block = get_post( $ref );
			if ( ! $block || 'wp_block' !== $block->post_type ) {
				continue;
			}

			$out[] = array(
				'source_id' => $ref,
				'title'     => $block->post_title,
				'content'   => $block->post_content,
				'slug'      => $block->post_name,
				'status'    => $block->post_status,
			);

			foreach ( WPMVC_Rewriter::extract_block_refs( $block->post_content ) as $inner_ref ) {
				if ( ! isset( $seen[ $inner_ref ] ) ) {
					$queue[ $inner_ref ] = true;
				}
			}
		}

		return $out;
	}

	/**
	 * Export all terms from every public taxonomy attached to the given post
	 * types. Each entry includes name, slug, description and the slug of the
	 * parent term (null if top-level) so the hierarchy can be rebuilt on import.
	 *
	 * Terms are ordered so parents always appear before their children.
	 *
	 * @param string[] $types Post types whose taxonomies should be exported.
	 * @return array<int,array<string,mixed>>
	 */
	private static function export_taxonomies( array $types ): array {
		// Collect unique taxonomy names for the selected post types.
		$taxonomy_names = array();
		foreach ( $types as $type ) {
			foreach ( get_object_taxonomies( $type, 'names' ) as $tax ) {
				$taxonomy_names[ $tax ] = true;
			}
		}

		$out = array();
		foreach ( array_keys( $taxonomy_names ) as $taxonomy ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'orderby'    => 'parent',
					'order'      => 'ASC',
				)
			);
			if ( is_wp_error( $terms ) || empty( $terms ) ) {
				continue;
			}

			// Build a term-ID → slug map for parent resolution.
			$id_to_slug = array();
			foreach ( $terms as $term ) {
				$id_to_slug[ $term->term_id ] = $term->slug;
			}

			foreach ( $terms as $term ) {
				$out[] = array(
					'taxonomy'    => $taxonomy,
					'slug'        => $term->slug,
					'name'        => $term->name,
					'description' => $term->description,
					'parent'      => $term->parent ? ( $id_to_slug[ $term->parent ] ?? null ) : null,
				);
			}
		}

		return $out;
	}

	/**
	 * Serialise a single post with its public meta and taxonomy terms.
	 *
	 * @return array<string,mixed>
	 */
	private static function export_post( WP_Post $post ): array {
		return array(
			'source_id' => $post->ID,
			'type'      => $post->post_type,
			'title'     => $post->post_title,
			'content'   => $post->post_content,
			'excerpt'   => $post->post_excerpt,
			'status'    => $post->post_status,
			'slug'      => $post->post_name,
			'date'      => $post->post_date,
			'date_gmt'  => $post->post_date_gmt,
			'meta'      => self::collect_meta( $post->ID ),
			'terms'     => self::collect_terms( $post ),
		);
	}

	/**
	 * Collect non-protected post meta (keys starting with "_" are skipped: they
	 * reference internal IDs — attachments, revisions — that do not carry over).
	 *
	 * @return array<string,array<int,mixed>>
	 */
	/**
	 * Same rule as the direct modes and the receiver (WPMVC_Meta): everything
	 * except the EXCLUDED keys and ID references — the file has no way to remap
	 * an ID, so an ACF image field is left out rather than pointed at a random
	 * attachment. Protected keys ARE kept: `_elementor_data`, `_wp_page_template`
	 * and the like are the whole layout of a page, and skipping them made a
	 * file export lose it silently.
	 */
	private static function collect_meta( int $post_id ): array {
		return WPMVC_Meta::collect( $post_id );
	}

	/**
	 * Collect the post's terms grouped by public taxonomy, as name/slug pairs.
	 *
	 * @return array<string,array<int,array{name:string,slug:string}>>
	 */
	private static function collect_terms( WP_Post $post ): array {
		$out = array();
		foreach ( get_object_taxonomies( $post->post_type, 'names' ) as $taxonomy ) {
			$terms = get_the_terms( $post, $taxonomy );
			if ( ! $terms || is_wp_error( $terms ) ) {
				continue;
			}
			foreach ( $terms as $term ) {
				$out[ $taxonomy ][] = array(
					'name' => $term->name,
					'slug' => $term->slug,
				);
			}
		}
		return $out;
	}

	/**
	 * Import a previously exported payload. Append-only: each item becomes a new
	 * post (no ID is reused, nothing is deleted).
	 *
	 * When the payload contains a 'taxonomies' key (exported with the "Include
	 * full taxonomy structure" option) all terms are recreated — with their
	 * hierarchy and descriptions — before posts are imported.
	 *
	 * @param array<string,mixed> $data    Decoded export payload.
	 * @param string[]            $allowed Post types the user chose to import.
	 * @return array{ok:bool,created:int,skipped:int,errors:int,message?:string,log:array<int,array<string,mixed>>}
	 */
	public static function import( array $data, array $allowed, array $want_settings = array() ): array {
		$items = isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : null;
		if ( null === $items ) {
			return array(
				'ok'      => false,
				'created' => 0,
				'skipped' => 0,
				'errors'  => 0,
				'message' => __( 'The file does not contain any items to import.', 'wpmove-migration-connector' ),
				'log'     => array(),
			);
		}

		// Recreate taxonomy terms (with hierarchy) before importing posts so
		// that wp_set_object_terms() finds already-correct slugs and parents.
		self::import_taxonomies( $data );

		// Recreate any bundled reusable blocks (see export_referenced_blocks())
		// BEFORE the posts that reference them, so their `ref` can be rewritten
		// to the new local ID at import time — a source ID means nothing here.
		$block_id_map = self::import_referenced_blocks( $data );

		$allowed             = self::sanitize_types( $allowed );
		$source_url          = isset( $data['source_url'] ) ? untrailingslashit( esc_url_raw( (string) $data['source_url'] ) ) : '';
		$target_url          = untrailingslashit( home_url() );
		self::$foreign_paths = array_values( array_map( 'strval', (array) ( $data['network_paths'] ?? array() ) ) );
		$created             = 0;
		$skipped             = 0;
		$errors              = 0;
		$log                 = array();
		$id_map              = array(); // ID source → ID créé ici : la page d'accueil importée par CE fichier.
		$nav_posts           = array(); // ID créé ici → type : contenus qui embarquent une navigation (lot B).
		$woo_noted           = false;
		$woo                 = self::woo_engine( $data, $source_url, $target_url );
		$woo_links           = array(); // ID source → [ID créé ici, titre] : produits liés, traduits en fin d'import.
		// Auteurs (lot A2) : comptes du fichier retrouvés ou créés ICI, par la route REST
		// de ce site (WPMVC_Authors::local_rest()) — une fois par auteur et par import.
		$file_authors = ! empty( $want_settings['authors'] ) && class_exists( 'WPMVC_Authors' ) && ! empty( $data['authors'] ) && is_array( $data['authors'] ) ? $data['authors'] : array();
		$resolver     = $file_authors ? new WPMVC_Authors( WPMVC_Authors::local_rest(), ! empty( $want_settings['keep_admins'] ) ) : null;
		$author_ids   = array(); // ID source → compte d'ici (0 = compte qui importe).

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$type = sanitize_key( $item['type'] ?? 'post' );
			// 🔴 Un type inconnu ici devient un article ordinaire, juste en dessous :
			// un produit importé sans WooCommerce actif le deviendrait sans un mot.
			if ( 'product' === $type && ! post_type_exists( 'product' ) && ! $woo_noted ) {
				$woo_noted = true;
				$log[]     = array(
					'status' => 'info',
					'title'  => __( 'WooCommerce is not active on this site: products are imported as plain posts, without their type, prices, variations or attributes. Activate WooCommerce, delete these posts and import again.', 'wpmove-migration-connector' ),
				);
			}
			if ( ! post_type_exists( $type ) ) {
				$type = 'post';
			}
			if ( ! in_array( $type, $allowed, true ) ) {
				++$skipped;
				$log[] = array(
					'status' => 'skipped',
					'title'  => (string) ( $item['title'] ?? '' ),
				);
				continue;
			}

			if ( ! empty( $block_id_map ) && ! empty( $item['content'] ) ) {
				$item['content'] = WPMVC_Rewriter::rewrite_block_refs( (string) $item['content'], $block_id_map );
			}

			// Produit WooCommerce et moteur disponible : ses meta « métier » sont
			// écrites par l'API de WooCommerce juste après (WPMVC_Woo::MANAGED_META).
			$skip_meta = ( $woo && 'product' === $type ) ? WPMVC_Woo::MANAGED_META : array();
			$sid       = (int) ( $item['author'] ?? 0 );
			if ( $resolver && $sid && ! isset( $author_ids[ $sid ] ) ) {
				$ref                = (array) ( $file_authors[ $sid ] ?? array() );
				$res                = $resolver->resolve( $ref );
				$author_ids[ $sid ] = (int) $res['id'];
				$log[]              = array(
					'status' => 'info',
					'title'  => WPMVC_Authors::describe( (string) ( $ref['name'] ?? '' ), $res ),
				);
			}
			$item['author_id'] = $resolver && $sid ? (int) $author_ids[ $sid ] : 0;
			$result            = self::import_post( $item, $type, $source_url, $target_url, $skip_meta );
			if ( $result['ok'] ) {
				++$created;
				if ( ! empty( $item['source_id'] ) && ! empty( $result['id'] ) ) {
					$id_map[ (int) $item['source_id'] ] = (int) $result['id'];
				}
				if ( ! empty( $result['id'] ) && false !== strpos( (string) ( $item['content'] ?? '' ), '<!-- wp:navigation {' ) ) {
					$nav_posts[ (int) $result['id'] ] = $type;
				}
				$log[] = array(
					'status' => 'migrated',
					'title'  => $result['title'],
				);
				if ( 'product' === $type && $woo && ! empty( $result['id'] ) && ! empty( $item['source_id'] ) ) {
					$w = $woo->sync_product( (int) $item['source_id'], (int) $result['id'], (string) $result['title'] );
					if ( $w['links'] ) {
						$woo_links[ (int) $item['source_id'] ] = array( (int) $result['id'], (string) $result['title'] );
					}
					$log = array_merge( $log, self::woo_log( $woo->take_lines() ) );
				} elseif ( 'product' === $type && ! $woo_noted ) {
					// Une fois par import : sans données WooCommerce (fichier ancien) ou
					// sans WooCommerce ici, un produit n'arrive qu'en partie.
					$woo_noted = true;
					$log[]     = array(
						'status' => 'info',
						'title'  => empty( $data['woo'] ) ? WPMVC_Meta::WOO_NOTICE : __( "WooCommerce's API could not be used on this site: products are imported without their type, prices model, variations or attributes.", 'wpmove-migration-connector' ),
					);
				}
				if ( ! empty( $result['filtered'] ) ) {
					$log[] = array(
						'status'  => 'error',
						'title'   => $result['title'],
						'message' => sprintf(
							/* translators: %s: removed markup, e.g. "iframe, script". */
							__( 'this site removed %s from the content: your account cannot publish unfiltered HTML (on a multisite network, only super admins can) — import with a super-admin account to keep them', 'wpmove-migration-connector' ),
							implode( ', ', $result['filtered'] )
						),
					);
				}
			} else {
				++$errors;
				$log[] = array(
					'status'  => 'error',
					'title'   => $result['title'],
					'message' => $result['message'],
				);
			}
		}

		// Produits liés (ventes incitatives, croisées, groupés) : une fois tous les
		// produits du fichier créés — table de cet import, puis slug.
		if ( $woo && $woo_links ) {
			foreach ( $woo_links as $sid => $row ) {
				$woo->apply_links( (int) $sid, (int) $row[0], (string) $row[1], static fn( int $id ): int => (int) ( $id_map[ $id ] ?? 0 ) );
			}
			$log = array_merge( $log, self::woo_log( $woo->take_lines() ) );
		}

		// Menus (lot B) puis réglages du site (lot A) : APRÈS les contenus, leurs
		// liens et la page d'accueil pouvant désigner des pages que ce fichier vient
		// de créer.
		if ( ! empty( $want_settings['menus'] ) ) {
			$log = array_merge( $log, self::import_menus( $data, $id_map, $source_url, $nav_posts ) );
		}
		// Widgets (lot D4) : APRÈS les menus, que le widget « Menu de navigation » désigne.
		if ( ! empty( $want_settings['widgets'] ) ) {
			$log = array_merge( $log, self::import_widgets( $data, $block_id_map, $source_url, $target_url ) );
		}
		if ( ! empty( $want_settings['identity'] ) || ! empty( $want_settings['general'] ) ) {
			$log = array_merge( $log, self::import_settings( $data, $want_settings, $id_map ) );
		}

		return array(
			'ok'      => true,
			'created' => $created,
			'skipped' => $skipped,
			'errors'  => $errors,
			'log'     => $log,
		);
	}

	/**
	 * Le moteur WooCommerce de cet import (lot W3), ou null : fichier sans
	 * instantané (exporté avant le format 6, ou WooCommerce inactif à la source),
	 * WooCommerce inactif ici, ou classes absentes.
	 *
	 * Médias : un fichier ne transporte pas de fichiers. Une image de galerie, de
	 * variation ou de catégorie est retrouvée ici si la médiathèque a été copiée
	 * (même chemin dans `uploads/`, adresse basculée vers ce site) ; sinon le
	 * moteur le dit et n'invente rien.
	 */
	private static function woo_engine( array $data, string $source_url, string $target_url ): ?WPMVC_Woo {
		if ( empty( $data['woo'] ) || ! is_array( $data['woo'] ) || ! class_exists( 'WPMVC_Woo' ) || ! class_exists( 'WPMVC_Woo_File_Client' ) ) {
			return null;
		}
		$target = new WPMVC_Woo_Client();
		if ( ! $target->available() ) {
			return null;
		}
		$woo = new WPMVC_Woo(
			new WPMVC_Woo_File_Client( $data['woo'] ),
			$target,
			static function ( string $url ) use ( $source_url, $target_url ): int {
				if ( '' === $url ) {
					return 0;
				}
				$here = '' !== $source_url ? WPMVC_Rewriter::swap_domain( $url, $source_url, $target_url, self::$foreign_paths ) : $url;
				return (int) attachment_url_to_postid( $here );
			}
		);
		// Les avis font partie des données du produit dans le fichier.
		$woo->set_reviews( true );
		return $woo;
	}

	/**
	 * Lignes du moteur (`[ts] [WOO] [STATUT] titre — message`) au format du journal d'import.
	 *
	 * @param string[] $lines
	 * @return array<int,array<string,string>>
	 */
	private static function woo_log( array $lines ): array {
		$out = array();
		foreach ( $lines as $line ) {
			if ( ! preg_match( '/\[WOO\] \[(\w+)\] (.*?) — (.*)$/u', $line, $m ) ) {
				continue;
			}
			$out[] = 'ERROR' === $m[1]
				? array(
					'status'  => 'error',
					'title'   => $m[2],
					'message' => 'WooCommerce: ' . $m[3],
				)
				: array(
					'status' => 'info',
					'title'  => $m[2] . ' — WooCommerce: ' . $m[3],
				);
		}
		return $out;
	}

	/**
	 * Recreate taxonomy terms exported with the "Include full taxonomy structure"
	 * option. Skips terms that already exist (matched by slug). Two-pass
	 * approach: creates all terms first (without parents), then sets parents so
	 * parent/child order in the file does not matter.
	 *
	 * @param array<string,mixed> $data Decoded export payload.
	 */
	private static function import_taxonomies( array $data ): void {
		if ( empty( $data['taxonomies'] ) || ! is_array( $data['taxonomies'] ) ) {
			return;
		}

		// Pass 1: create every term (parent set to 0 for now).
		// Maps taxonomy => slug => term_id for parent resolution in pass 2.
		$created = array();
		foreach ( $data['taxonomies'] as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$taxonomy = sanitize_key( $entry['taxonomy'] ?? '' );
			$slug     = sanitize_title( $entry['slug'] ?? '' );
			$name     = sanitize_text_field( $entry['name'] ?? '' );

			if ( ! $taxonomy || ! $slug || ! $name || ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}

			$existing = get_term_by( 'slug', $slug, $taxonomy );
			if ( $existing instanceof WP_Term ) {
				$created[ $taxonomy ][ $slug ] = $existing->term_id;
				continue;
			}

			$result = wp_insert_term(
				wp_slash( $name ),
				$taxonomy,
				array(
					'slug'        => $slug,
					'description' => wp_slash( sanitize_text_field( $entry['description'] ?? '' ) ),
				)
			);
			if ( ! is_wp_error( $result ) ) {
				$created[ $taxonomy ][ $slug ] = (int) $result['term_id'];
			}
		}

		// Pass 2: set parent relationships now that all terms exist.
		foreach ( $data['taxonomies'] as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['parent'] ) ) {
				continue;
			}
			$taxonomy    = sanitize_key( $entry['taxonomy'] ?? '' );
			$slug        = sanitize_title( $entry['slug'] ?? '' );
			$parent_slug = sanitize_title( (string) $entry['parent'] );

			if (
				! isset( $created[ $taxonomy ][ $slug ] ) ||
				! isset( $created[ $taxonomy ][ $parent_slug ] )
			) {
				continue;
			}

			wp_update_term(
				$created[ $taxonomy ][ $slug ],
				$taxonomy,
				array( 'parent' => $created[ $taxonomy ][ $parent_slug ] )
			);
		}
	}

	/**
	 * Recreate every bundled reusable block (see export_referenced_blocks())
	 * as a brand-new `wp_block` post — append-only, exactly like every other
	 * item this import creates: no slug lookup, nothing is ever reused or
	 * overwritten, consistent with this file mode's own stated invariant.
	 *
	 * A block can itself reference another bundled block (a chain): both are
	 * inserted RAW first, in file order, then every block's own content is
	 * rewritten in a second pass once the complete id_map exists — this
	 * avoids depending on the file listing them in dependency order.
	 *
	 * @param array<string,mixed> $data Decoded export payload.
	 * @return array<int,int> source_id => newly created local ID.
	 */
	private static function import_referenced_blocks( array $data ): array {
		$blocks = isset( $data['blocks'] ) && is_array( $data['blocks'] ) ? $data['blocks'] : array();
		if ( empty( $blocks ) ) {
			return array();
		}

		$id_map = array();
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || empty( $block['source_id'] ) ) {
				continue;
			}
			$new_id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => 'wp_block',
						'post_title'   => (string) ( $block['title'] ?? '' ),
						'post_content' => (string) ( $block['content'] ?? '' ),
						'post_status'  => in_array( sanitize_key( $block['status'] ?? '' ), get_post_stati(), true ) ? sanitize_key( $block['status'] ) : 'publish',
						'post_name'    => isset( $block['slug'] ) ? sanitize_title( (string) $block['slug'] ) : '',
					)
				),
				true
			);
			if ( ! is_wp_error( $new_id ) ) {
				$id_map[ (int) $block['source_id'] ] = (int) $new_id;
			}
		}

		if ( empty( $id_map ) ) {
			return $id_map;
		}

		foreach ( $blocks as $block ) {
			if ( empty( $block['source_id'] ) || ! isset( $id_map[ (int) $block['source_id'] ] ) ) {
				continue;
			}
			$content   = (string) ( $block['content'] ?? '' );
			$rewritten = WPMVC_Rewriter::rewrite_block_refs( $content, $id_map );
			if ( $rewritten !== $content ) {
				wp_update_post(
					wp_slash(
						array(
							'ID'           => $id_map[ (int) $block['source_id'] ],
							'post_content' => $rewritten,
						)
					)
				);
			}
		}

		return $id_map;
	}

	/**
	 * Insert one exported item as a brand-new post and attach its meta and terms.
	 *
	 * @param array<string,mixed> $item       Exported post.
	 * @param string              $type       Resolved post type.
	 * @param string              $source_url Origin site base URL (for domain swap).
	 * @param string              $target_url This site base URL.
	 * @return array{ok:bool,title:string,message:string}
	 */
	private static function import_post( array $item, string $type, string $source_url, string $target_url, array $skip_meta = array() ): array {
		$title   = isset( $item['title'] ) ? (string) $item['title'] : '';
		$content = isset( $item['content'] ) ? (string) $item['content'] : '';
		if ( '' !== $source_url ) {
			$content = WPMVC_Rewriter::swap_domain( $content, $source_url, $target_url, self::$foreign_paths );
		}

		$postarr = array(
			'post_type'    => $type,
			'post_title'   => $title,
			'post_content' => $content,
			'post_excerpt' => isset( $item['excerpt'] ) ? (string) $item['excerpt'] : '',
			// A status the target does not know would be stored as-is and hide the
			// post from every listing; fall back to draft rather than lose it.
			'post_status'  => in_array( sanitize_key( $item['status'] ?? '' ), get_post_stati(), true ) ? sanitize_key( $item['status'] ) : 'draft',
			'post_name'    => isset( $item['slug'] ) ? sanitize_title( (string) $item['slug'] ) : '',
		);
		// Auteur résolu ici (lot A2) ; sans lui, le compte qui importe — comme avant.
		if ( ! empty( $item['author_id'] ) ) {
			$postarr['post_author'] = (int) $item['author_id'];
		}
		// 🔴 GMT first: a local date is re-read in the TARGET's timezone. Between
		// two sites in different zones a post published minutes ago lands in the
		// future and turns `publish` into `future` (piège n°2). Files written by
		// an older version only carry the local date — kept as a fallback.
		$date_gmt = sanitize_text_field( (string) ( $item['date_gmt'] ?? '' ) );
		if ( '' !== $date_gmt && 0 !== strpos( $date_gmt, '0000' ) ) {
			$postarr['post_date_gmt'] = $date_gmt;
			$postarr['post_date']     = get_date_from_gmt( $date_gmt );
		} elseif ( ! empty( $item['date'] ) ) {
			$postarr['post_date'] = sanitize_text_field( (string) $item['date'] );
		}

		$post_id = wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $post_id ) ) {
			return array(
				'ok'      => false,
				'title'   => $title,
				'message' => $post_id->get_error_message(),
			);
		}

		$post_id = (int) $post_id;
		self::apply_meta( $post_id, array_diff_key( (array) ( $item['meta'] ?? array() ), array_flip( $skip_meta ) ), $source_url, $target_url );
		self::apply_terms( $post_id, $item['terms'] ?? array() );
		// Provenance (WPMVC_Receiver::ORIGIN_KEY) : l'import reste append-only, mais
		// une migration directe ultérieure depuis la même source retrouvera ce
		// contenu exactement au lieu de le dupliquer.
		if ( '' !== $source_url && ! empty( $item['source_id'] ) && class_exists( 'WPMVC_Receiver' ) ) {
			$origin = WPMVC_Receiver::sanitize_origin( WPMVC_Rewriter::site_identity( $source_url ) . '#' . (int) $item['source_id'] );
			if ( '' !== $origin ) {
				update_post_meta( $post_id, WPMVC_Receiver::ORIGIN_KEY, $origin );
			}
		}

		// Without `unfiltered_html` (on a multisite network, every account but a
		// super admin) WordPress strips iframes, scripts and `on*` attributes from
		// the content — and the insert still succeeds. Say so.
		$lost = WPMVC_Rewriter::stripped_markup( $content, (string) get_post_field( 'post_content', $post_id, 'raw' ) );

		return array(
			'ok'       => true,
			'id'       => $post_id,
			'title'    => $title,
			'message'  => '',
			'filtered' => $lost,
		);
	}

	/**
	 * Attach exported meta to a freshly created post.
	 *
	 * @param mixed $meta Exported meta map (key => list of values).
	 */
	private static function apply_meta( int $post_id, $meta, string $source_url = '', string $target_url = '' ): void {
		if ( ! is_array( $meta ) ) {
			return;
		}
		foreach ( $meta as $key => $values ) {
			$key = (string) $key;
			// The export already dropped ID references; EXCLUDED still applies to a
			// file produced by an older version (or edited by hand).
			if ( '' === $key || WPMVC_Meta::is_excluded( $key ) ) {
				continue;
			}
			foreach ( (array) $values as $value ) {
				if ( '' !== $source_url ) {
					$value = WPMVC_Rewriter::swap_domain_deep( $value, $source_url, $target_url, self::$foreign_paths );
				}
				add_post_meta( $post_id, $key, wp_slash( $value ) );
			}
		}
	}

	/**
	 * Recreate the post's taxonomy terms by name (creating any that are missing).
	 *
	 * @param mixed $terms Exported terms grouped by taxonomy.
	 */
	private static function apply_terms( int $post_id, $terms ): void {
		if ( ! is_array( $terms ) ) {
			return;
		}
		foreach ( $terms as $taxonomy => $list ) {
			$taxonomy = sanitize_key( $taxonomy );
			if ( ! taxonomy_exists( $taxonomy ) || ! is_array( $list ) ) {
				continue;
			}
			$names = array();
			foreach ( $list as $term ) {
				if ( is_array( $term ) && ! empty( $term['name'] ) ) {
					$names[] = sanitize_text_field( (string) $term['name'] );
				}
			}
			if ( $names ) {
				wp_set_object_terms( $post_id, $names, $taxonomy, false );
			}
		}
	}

	/**
	 * Keep only existing, importable post types; fall back to 'post'.
	 *
	 * 'attachment' is always excluded: this class only ever moves post
	 * content/meta/terms, never the underlying file, so exporting or importing
	 * it as a "post type" would create a media item with no file attached.
	 *
	 * @param string[] $types Raw type list.
	 * @return string[]
	 */
	private static function sanitize_types( array $types ): array {
		$clean = array();
		foreach ( $types as $type ) {
			$type = sanitize_key( (string) $type );
			if ( '' !== $type && 'attachment' !== $type && post_type_exists( $type ) ) {
				$clean[] = $type;
			}
		}
		return $clean ?: array( 'post' );
	}
}
