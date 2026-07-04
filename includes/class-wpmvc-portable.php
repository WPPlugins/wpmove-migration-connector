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
	 * Export file schema version.
	 */
	const FORMAT_VERSION = 2;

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
	 * @return array<string,mixed> Serialisable payload.
	 */
	public static function export( array $types, string $status, bool $include_taxonomies = false ): array {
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

		$items = array();
		foreach ( $query->posts as $post ) {
			$items[] = self::export_post( $post );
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

		if ( $include_taxonomies ) {
			$payload['taxonomies'] = self::export_taxonomies( $types );
		}

		return $payload;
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
			'type'    => $post->post_type,
			'title'   => $post->post_title,
			'content' => $post->post_content,
			'excerpt' => $post->post_excerpt,
			'status'  => $post->post_status,
			'slug'    => $post->post_name,
			'date'    => $post->post_date,
			'meta'    => self::collect_meta( $post->ID ),
			'terms'   => self::collect_terms( $post ),
		);
	}

	/**
	 * Collect non-protected post meta (keys starting with "_" are skipped: they
	 * reference internal IDs — attachments, revisions — that do not carry over).
	 *
	 * @return array<string,array<int,mixed>>
	 */
	private static function collect_meta( int $post_id ): array {
		$out = array();
		foreach ( get_post_meta( $post_id ) as $key => $values ) {
			if ( is_protected_meta( $key, 'post' ) ) {
				continue;
			}
			$out[ $key ] = array_map( 'maybe_unserialize', (array) $values );
		}
		return $out;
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
	public static function import( array $data, array $allowed ): array {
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

		$allowed    = self::sanitize_types( $allowed );
		$source_url = isset( $data['source_url'] ) ? untrailingslashit( esc_url_raw( (string) $data['source_url'] ) ) : '';
		$target_url = untrailingslashit( home_url() );
		$created    = 0;
		$skipped    = 0;
		$errors     = 0;
		$log        = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$type = sanitize_key( $item['type'] ?? 'post' );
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

			$result = self::import_post( $item, $type, $source_url, $target_url );
			if ( $result['ok'] ) {
				++$created;
				$log[] = array(
					'status' => 'migrated',
					'title'  => $result['title'],
				);
			} else {
				++$errors;
				$log[] = array(
					'status'  => 'error',
					'title'   => $result['title'],
					'message' => $result['message'],
				);
			}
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
				$name,
				$taxonomy,
				array(
					'slug'        => $slug,
					'description' => sanitize_text_field( $entry['description'] ?? '' ),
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
	 * Insert one exported item as a brand-new post and attach its meta and terms.
	 *
	 * @param array<string,mixed> $item       Exported post.
	 * @param string              $type       Resolved post type.
	 * @param string              $source_url Origin site base URL (for domain swap).
	 * @param string              $target_url This site base URL.
	 * @return array{ok:bool,title:string,message:string}
	 */
	private static function import_post( array $item, string $type, string $source_url, string $target_url ): array {
		$title   = isset( $item['title'] ) ? (string) $item['title'] : '';
		$content = isset( $item['content'] ) ? (string) $item['content'] : '';
		if ( '' !== $source_url ) {
			$content = WPMVC_Rewriter::swap_domain( $content, $source_url, $target_url );
		}

		$postarr = array(
			'post_type'    => $type,
			'post_title'   => $title,
			'post_content' => $content,
			'post_excerpt' => isset( $item['excerpt'] ) ? (string) $item['excerpt'] : '',
			'post_status'  => sanitize_key( $item['status'] ?? 'publish' ) ?: 'publish',
			'post_name'    => isset( $item['slug'] ) ? sanitize_title( (string) $item['slug'] ) : '',
		);
		if ( ! empty( $item['date'] ) ) {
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
		self::apply_meta( $post_id, $item['meta'] ?? array() );
		self::apply_terms( $post_id, $item['terms'] ?? array() );

		return array(
			'ok'      => true,
			'title'   => $title,
			'message' => '',
		);
	}

	/**
	 * Attach exported meta to a freshly created post.
	 *
	 * @param mixed $meta Exported meta map (key => list of values).
	 */
	private static function apply_meta( int $post_id, $meta ): void {
		if ( ! is_array( $meta ) ) {
			return;
		}
		foreach ( $meta as $key => $values ) {
			$key = (string) $key;
			// Defensive: never restore internal/protected meta from a file.
			if ( '' === $key || is_protected_meta( $key, 'post' ) ) {
				continue;
			}
			foreach ( (array) $values as $value ) {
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
