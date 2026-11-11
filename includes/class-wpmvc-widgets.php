<?php
/**
 * Widgets migration (lot D3) for the connector — same rules as the SaaS
 * (WPMove_Widgets, `todo-features/feature-widgets.md`), re-implemented because
 * this plugin is standalone, and written once for both directions over
 * WPMVC_Rest (HTTP for the remote site, rest_do_request() for this one).
 *
 * - 🔴 `POST /wp/v2/widgets` with `sidebar` ANSWERS that zone but files the
 *   widget under the inactive widgets: widgets are created there on purpose,
 *   then placed by `POST /wp/v2/sidebars/{id}` with the ordered list.
 * - 🔴 An unknown zone is accepted (201): only a target zone with the SAME id,
 *   `status: active` and EMPTY is written to — which also keeps a re-run from
 *   duplicating widgets (a widget has no identity from one site to another).
 * - A widget type the target lacks (`/widget-types`) is named, not attempted.
 * - A plugin widget closed to the REST API (no `raw`) is read from its
 *   `encoded` form (decode(), never an object) and written by the receiver
 *   (`/wpmvc/v1/widgets`, `widgets.write`) — remote in push, THIS site in pull.
 * - IDs are translated, never copied: menu by its slug (classic menus keep
 *   theirs, lot B), media by file URL (this run's map, then the target's
 *   library — files are not uploaded by this step), reusable blocks by this
 *   run's map then by slug. Addresses swapped to the target.
 *
 * Runs in finish(), AFTER the menus. Never fatal to the migration.
 *
 * File mode (lot D4, Lite and Premium): export_block() writes this site's
 * active zones and their widgets into the export file, with `refs` for what
 * an ID designates (menu slug, media file URL, reusable block slug) — an ID
 * means nothing on another site. from_file() then runs the SAME plan and
 * rules on the importing site, the file standing for the source.
 *
 * @package WPMoveConnector
 */

defined( 'ABSPATH' ) || exit;

class WPMVC_Widgets {

	/** Core widgets that point at media, and where (field => kind). */
	const MEDIA_FIELDS = array(
		'media_image'   => array( 'attachment_id' => 'id' ),
		'media_audio'   => array( 'attachment_id' => 'id' ),
		'media_video'   => array( 'attachment_id' => 'id' ),
		'media_gallery' => array( 'ids' => 'ids' ),
	);

	/** @var WPMVC_Rest|null Source site over REST — null in file mode, where the file is the source. */
	private ?WPMVC_Rest $src;
	private WPMVC_Rest $tgt;
	/** @var array|null File mode: the `widgets` block of an export file (zones, widgets, refs). */
	private ?array $file = null;
	/** @var callable fn( string $source_file_url ): ?array{id:int,url:string} — file already on the target. */
	private $media;
	/** @var callable fn( string $type, int $source_id ): int — this run's map, 0 when absent. */
	private $mapped;
	/** @var callable fn( string $text ): string — source addresses → target. */
	private $swap;
	/** @var callable fn( string $title, bool $ok, string $note ) */
	private $log;

	private array $media_cache = array();
	private array $counts      = array(
		'zones'   => 0,
		'widgets' => 0,
		'issues'  => 0,
	);

	public function __construct( ?WPMVC_Rest $src, WPMVC_Rest $tgt, callable $media, callable $mapped, callable $swap, callable $log ) {
		$this->src    = $src;
		$this->tgt    = $tgt;
		$this->media  = $media;
		$this->mapped = $mapped;
		$this->swap   = $swap;
		$this->log    = $log;
	}

	/**
	 * File mode: the export file's `widgets` block is the source. $mapped answers
	 * with what THIS import created (reusable blocks); menus and reusable blocks
	 * are otherwise found on this site by the slug the file carries, media by
	 * the file URL it carries.
	 */
	public static function from_file( array $block, WPMVC_Rest $tgt, callable $media, callable $mapped, callable $swap, callable $log ): self {
		$self       = new self( null, $tgt, $media, $mapped, $swap, $log );
		$self->file = $block;
		return $self;
	}

	/**
	 * What the run would do, zone by zone — shared by the run and the report.
	 * The source is a site over REST, or (file mode) an export file's block.
	 *
	 * @return array{error:string, block_theme:bool, receiver:bool, zones:array<int,array>}
	 */
	public static function plan( ?WPMVC_Rest $src, WPMVC_Rest $tgt, ?array $file = null ): array {
		$out           = array(
			'error'       => '',
			'block_theme' => false,
			'receiver'    => false,
			'zones'       => array(),
		);
		$src_zones     = null !== $file ? (array) ( $file['zones'] ?? array() ) : ( $src ? $src->get( '/wp/v2/sidebars?context=edit' ) : null );
		$src_widgets   = null !== $file ? (array) ( $file['widgets'] ?? array() ) : ( $src ? $src->get( '/wp/v2/widgets?context=edit' ) : null );
		$tgt_zones_raw = $tgt->get( '/wp/v2/sidebars?context=edit' );
		$tgt_types     = $tgt->get( '/wp/v2/widget-types?context=edit' );
		if ( null === $src_zones || null === $src_widgets ) {
			$out['error'] = 'source';
			return $out;
		}
		if ( null === $tgt_zones_raw || null === $tgt_types ) {
			$out['error'] = 'target';
			return $out;
		}

		$widgets = array();
		foreach ( $src_widgets as $w ) {
			$widgets[ (string) ( $w['id'] ?? '' ) ] = $w;
		}
		$tgt_zones = array();
		$active    = 0;
		foreach ( $tgt_zones_raw as $z ) {
			$tgt_zones[ (string) $z['id'] ] = $z;
			if ( 'active' === ( $z['status'] ?? '' ) && 'wp_inactive_widgets' !== $z['id'] ) {
				++$active;
			}
		}
		$out['block_theme'] = 0 === $active;
		$types              = array_flip( array_map( static fn( $t ) => (string) ( $t['id'] ?? '' ), $tgt_types ) );
		$closed             = false;

		foreach ( $src_zones as $z ) {
			$id = (string) ( $z['id'] ?? '' );
			if ( 'wp_inactive_widgets' === $id || 'active' !== ( $z['status'] ?? '' ) || empty( $z['widgets'] ) ) {
				continue;
			}
			$tz    = $tgt_zones[ $id ] ?? null;
			$state = 'fill';
			if ( ! $tz || 'active' !== ( $tz['status'] ?? '' ) ) {
				$state = 'missing';
			} elseif ( ! empty( $tz['widgets'] ) ) {
				$state = 'busy';
			}
			$list = array();
			foreach ( (array) $z['widgets'] as $wid ) {
				$w      = $widgets[ (string) $wid ] ?? null;
				$base   = (string) ( $w['id_base'] ?? '' );
				$raw    = is_array( $w['instance']['raw'] ?? null ) ? $w['instance']['raw'] : null;
				$list[] = array(
					'id'      => (string) $wid,
					'id_base' => $base,
					'raw'     => $raw,
					'closed'  => null === $raw ? self::decode( (string) ( $w['instance']['encoded'] ?? '' ) ) : null,
					'type_ok' => isset( $types[ $base ] ),
				);
				$closed = $closed || null === $raw;
			}
			$out['zones'][] = array(
				'id'           => $id,
				'name'         => html_entity_decode( (string) ( $z['name'] ?? $id ), ENT_QUOTES ),
				'state'        => $state,
				'widgets'      => $list,
				'target_count' => $tz ? count( (array) $tz['widgets'] ) : 0,
			);
		}
		if ( $closed ) {
			$ping            = $tgt->get( '/wpmvc/v1/ping' );
			$out['receiver'] = in_array( 'widgets.write', (array) ( $ping['capabilities'] ?? array() ), true );
		}
		return $out;
	}

	/**
	 * The instance behind a widget's `encoded` form (base64 of PHP-serialized
	 * data). Read with `allowed_classes => false`: a remote value never builds
	 * an object here. An instance that held objects is refused whole (null).
	 */
	public static function decode( string $encoded ): ?array {
		$serialized = '' !== $encoded ? base64_decode( $encoded, true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- format of the core REST route.
		if ( false === $serialized || strlen( $serialized ) > 1048576 ) {
			return null;
		}
		$value = @unserialize( $serialized, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged -- classes refused; malformed data reads as false.
		if ( ! is_array( $value ) ) {
			return null;
		}
		$has_object = false;
		array_walk_recursive(
			$value,
			static function ( $v ) use ( &$has_object ) {
				$has_object = $has_object || is_object( $v );
			}
		);
		return $has_object ? null : $value;
	}

	/** @return array{zones:int, widgets:int, issues:int} */
	public function apply(): array {
		$plan = self::plan( $this->src, $this->tgt, $this->file );
		if ( 'source' === $plan['error'] ) {
			$this->fail( 'Widgets', 'cannot read /wp/v2/sidebars or /wp/v2/widgets on the source — an administrator account is required' );
			return $this->counts;
		}
		if ( 'target' === $plan['error'] ) {
			$this->fail( 'Widgets', 'cannot read the widget areas of the target — an administrator account is required' );
			return $this->counts;
		}
		if ( ! $plan['zones'] ) {
			$this->line( 'Widgets', true, 'the source has none in an active widget area' );
			return $this->counts;
		}
		if ( $plan['block_theme'] ) {
			$this->fail( 'Widgets', 'the target’s theme has no widget area (block themes, and some classic themes such as Hello Elementor, have none): nothing copied' );
			return $this->counts;
		}
		foreach ( $plan['zones'] as $zone ) {
			$label = sprintf( 'Widget area “%s”', $zone['name'] );
			if ( 'missing' === $zone['state'] ) {
				$this->fail( $label, sprintf( 'the target’s theme has no active “%s” area — %d widget(s) not copied', $zone['id'], count( $zone['widgets'] ) ) );
				continue;
			}
			if ( 'busy' === $zone['state'] ) {
				$this->line( $label, true, sprintf( 'already holds %d widget(s) on the target — left as is', $zone['target_count'] ) );
				continue;
			}
			$this->fill_zone( $zone, $label, $plan['receiver'] );
		}
		return $this->counts;
	}

	/** Create each widget of a source zone, then place them all, in order. */
	private function fill_zone( array $zone, string $label, bool $receiver ): void {
		$created = array();
		foreach ( $zone['widgets'] as $w ) {
			$name = $w['id'] . ' (' . $w['id_base'] . ')';
			if ( ! $w['type_ok'] ) {
				$this->fail( $name, 'this widget type does not exist on the target (its plugin is not active there)' );
				continue;
			}
			if ( null === $w['raw'] && null === $w['closed'] ) {
				$this->fail( $name, 'its plugin keeps the widget closed to the REST API and its settings could not be read (they hold PHP objects) — not copied' );
				continue;
			}
			if ( null === $w['raw'] && ! $receiver ) {
				$this->fail( $name, 'its plugin keeps the widget closed to the REST API — install or update the WPMove Connector on the target (2.1.24+ / Premium 2.6.39+) to copy it' );
				continue;
			}
			$notes    = array();
			$instance = $this->translate( $w['id_base'], $w['raw'] ?? $w['closed'], $notes );
			$res      = null !== $w['raw']
				? $this->tgt->send(
					'/wp/v2/widgets',
					'POST',
					array(
						'id_base'  => $w['id_base'],
						'sidebar'  => 'wp_inactive_widgets',
						'instance' => array( 'raw' => $instance ),
					)
				)
				: $this->tgt->send(
					'/wpmvc/v1/widgets',
					'POST',
					array(
						'id_base'  => $w['id_base'],
						// An empty instance must travel as {}, never [] (the route wants an object).
						'instance' => (object) $instance,
					)
				);
			$new      = (string) ( $res['data']['id'] ?? '' );
			if ( ! $res['ok'] || '' === $new ) {
				$this->fail( $name, '' !== $res['message'] ? $res['message'] : 'write failed' );
				continue;
			}
			$created[] = $new;
			if ( null === $w['raw'] ) {
				$this->line( $name, true, 'copied through the WPMove Connector (its plugin keeps it closed to the REST API)' );
			}
			foreach ( $notes as $note ) {
				$this->line( $name, false, $note );
			}
		}
		if ( ! $created ) {
			return;
		}
		$res    = $this->tgt->send( '/wp/v2/sidebars/' . rawurlencode( $zone['id'] ), 'POST', array( 'widgets' => $created ) );
		$placed = array_map( 'strval', (array) ( $res['data']['widgets'] ?? array() ) );
		if ( ! $res['ok'] || $placed !== $created ) {
			$this->fail( $label, sprintf( '%d widget(s) created but not placed — find them under Inactive widgets on the target', count( $created ) ) );
			return;
		}
		++$this->counts['zones'];
		$this->counts['widgets'] += count( $created );
		$this->line( $label, true, sprintf( '%d widget(s) copied: %s', count( $created ), implode( ', ', $created ) ) );
	}

	/**
	 * A widget instance as the target must receive it: IDs translated, URLs
	 * swapped. Anything that cannot be translated is dropped and noted — never
	 * left pointing at the SOURCE's numbers.
	 *
	 * @param string[] $notes Filled with what could not be kept.
	 */
	public function translate( string $id_base, array $raw, array &$notes ): array {
		if ( 'block' === $id_base ) {
			$raw['content'] = $this->translate_blocks( (string) ( $raw['content'] ?? '' ), $notes );
			return $raw;
		}

		if ( 'nav_menu' === $id_base && ! empty( $raw['nav_menu'] ) ) {
			$menu = $this->resolve_menu( (int) $raw['nav_menu'] );
			if ( $menu ) {
				$raw['nav_menu'] = $menu;
			} else {
				$notes[] = sprintf( 'its menu (#%d on the source) is not on the target — tick “Menus” to copy it; the widget was copied without a menu', (int) $raw['nav_menu'] );
				unset( $raw['nav_menu'] );
			}
		}

		$keep = array();
		foreach ( self::MEDIA_FIELDS[ $id_base ] ?? array() as $field => $kind ) {
			if ( empty( $raw[ $field ] ) ) {
				continue;
			}
			$ids    = 'ids' === $kind ? array_map( 'intval', (array) $raw[ $field ] ) : array( (int) $raw[ $field ] );
			$mapped = array();
			$lost   = array();
			foreach ( $ids as $id ) {
				$found = $this->resolve_media_id( $id );
				if ( $found ) {
					$mapped[] = $found['id'];
				} else {
					$lost[] = $id;
				}
			}
			if ( $lost ) {
				$notes[] = sprintf( 'media not on the target (#%s) — not linked to its media library; migrate the media, then run again', implode( ', #', $lost ) );
			}
			if ( 'ids' === $kind ) {
				$raw[ $field ] = $mapped;
			} elseif ( $mapped ) {
				$raw[ $field ] = $mapped[0];
				// L'adresse affichée suit le fichier de la cible, pas une bascule de domaine.
				if ( isset( $raw['url'] ) ) {
					$keep['url'] = (string) ( $this->resolve_media_id( $ids[0] )['url'] ?? $raw['url'] );
				}
			} else {
				unset( $raw[ $field ] );
				// Fichier absent de la cible : l'adresse de la SOURCE (affichée tant
				// que la source existe) plutôt qu'une adresse de la cible qui ne mène à rien.
				if ( isset( $raw['url'] ) ) {
					$keep['url'] = $raw['url'];
				}
			}
		}

		return array_merge( $this->swap_deep( $raw ), $keep );
	}

	/** Block widget content: media (ids and URLs), reusable blocks, addresses. */
	private function translate_blocks( string $content, array &$notes ): string {
		$url_map   = array();
		$id_by_url = array();
		$missing   = array();
		foreach ( WPMVC_Rewriter::extract_media_urls( $content ) as $url ) {
			$found = $this->resolve_media_url( $url );
			if ( $found ) {
				$url_map[ $url ]   = $found['url'];
				$id_by_url[ $url ] = $found['id'];
			} else {
				$missing[] = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
			}
		}
		if ( $missing ) {
			$notes[] = sprintf( 'block refers to media not on the target (%s) — migrate the media, then run again', implode( ', ', $missing ) );
		}
		// Les `id` des blocs média d'abord : l'appariement se fait par l'URL SOURCE.
		// (La Lite n'a pas cette réécriture : son import garde les `id` source,
		// comme pour les contenus — l'image s'affiche par son adresse.)
		if ( method_exists( 'WPMVC_Rewriter', 'rewrite_media_ids' ) ) {
			$content = WPMVC_Rewriter::rewrite_media_ids( $content, $id_by_url );
		}
		$content = WPMVC_Rewriter::rewrite_media_urls( $content, $url_map );

		$refs = array();
		foreach ( WPMVC_Rewriter::extract_block_refs( $content ) as $ref ) {
			$target = $this->resolve_block( $ref );
			if ( $target ) {
				$refs[ $ref ] = $target;
			} else {
				$notes[] = sprintf( 'reusable block #%d is not on the target — migrate the content that uses it, then run again', $ref );
			}
		}
		if ( $refs ) {
			$content = WPMVC_Rewriter::rewrite_block_refs( $content, $refs );
		}
		return ( $this->swap )( $content );
	}

	/** Every string of the instance: source → target addresses. */
	private function swap_deep( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( $this, 'swap_deep' ), $value );
		}
		return is_string( $value ) ? ( $this->swap )( $value ) : $value;
	}

	/** Classic menu: by its slug, which lot B keeps on the target. */
	private function resolve_menu( int $source_id ): int {
		if ( null !== $this->file ) {
			$slug = (string) ( $this->file['refs'][ 'menu|' . $source_id ] ?? '' );
		} else {
			$menu = $this->src->get( '/wp/v2/menus/' . $source_id . '?context=edit' );
			$slug = (string) ( $menu['slug'] ?? '' );
		}
		if ( '' === $slug ) {
			return 0;
		}
		$found = $this->tgt->get( '/wp/v2/menus?slug=' . rawurlencode( $slug ) . '&context=edit' );
		return (int) ( $found[0]['id'] ?? 0 );
	}

	/** @return array{id:int,url:string}|null A source attachment, by its file, on the target. */
	private function resolve_media_id( int $source_id ): ?array {
		if ( null !== $this->file ) {
			$url = (string) ( $this->file['refs'][ 'media|' . $source_id ] ?? '' );
		} else {
			$item = $this->src->get( '/wp/v2/media/' . $source_id . '?context=edit' );
			$url  = (string) ( $item['source_url'] ?? '' );
		}
		return '' !== $url ? $this->resolve_media_url( $url ) : null;
	}

	/** @return array{id:int,url:string}|null */
	private function resolve_media_url( string $url ): ?array {
		if ( ! array_key_exists( $url, $this->media_cache ) ) {
			$found                     = ( $this->media )( $url );
			$this->media_cache[ $url ] = is_array( $found ) && ! empty( $found['id'] ) ? $found : null;
		}
		return $this->media_cache[ $url ];
	}

	/** Reusable block: this run's map, then the target by the source block's slug. */
	private function resolve_block( int $source_id ): int {
		$mapped = (int) ( $this->mapped )( 'wp_block', $source_id );
		if ( $mapped ) {
			return $mapped;
		}
		if ( null !== $this->file ) {
			$slug = (string) ( $this->file['refs'][ 'block|' . $source_id ] ?? '' );
		} else {
			$block = $this->src->get( '/wp/v2/blocks/' . $source_id . '?context=edit' );
			$slug  = (string) ( $block['slug'] ?? '' );
		}
		if ( '' === $slug ) {
			return 0;
		}
		$found = $this->tgt->get( '/wp/v2/blocks?slug=' . rawurlencode( $slug ) . '&status=any&context=edit' );
		return (int) ( $found[0]['id'] ?? 0 );
	}

	// ── File mode: export ────────────────────────────────────────────────────

	/**
	 * THIS site's widgets for an export file: active zones with widgets, each
	 * widget's instance (`raw` when open to REST, else `encoded` — read back by
	 * decode() at import, never as an object), and `refs` for what an ID
	 * designates. Read through the core routes, like the direct modes.
	 *
	 * @return array{zones:array, widgets:array, refs:array<string,string>} Empty zones when there is nothing to carry.
	 */
	public static function export_block(): array {
		$out   = array(
			'zones'   => array(),
			'widgets' => array(),
			'refs'    => array(),
		);
		$rest  = WPMVC_Rest::local();
		$zones = $rest->get( '/wp/v2/sidebars?context=edit' );
		$all   = $rest->get( '/wp/v2/widgets?context=edit' );
		if ( ! is_array( $zones ) || ! is_array( $all ) ) {
			return $out;
		}
		$by_id = array();
		foreach ( $all as $w ) {
			$by_id[ (string) ( $w['id'] ?? '' ) ] = $w;
		}
		foreach ( $zones as $z ) {
			$id = (string) ( $z['id'] ?? '' );
			if ( 'wp_inactive_widgets' === $id || 'active' !== ( $z['status'] ?? '' ) || empty( $z['widgets'] ) ) {
				continue;
			}
			$out['zones'][] = array(
				'id'      => $id,
				'name'    => (string) ( $z['name'] ?? $id ),
				'status'  => 'active',
				'widgets' => array_values( array_map( 'strval', (array) $z['widgets'] ) ),
			);
			foreach ( (array) $z['widgets'] as $wid ) {
				$w = $by_id[ (string) $wid ] ?? null;
				if ( ! $w ) {
					continue;
				}
				$instance = array_intersect_key( (array) ( $w['instance'] ?? array() ), array_flip( array( 'raw', 'encoded' ) ) );
				if ( isset( $instance['raw'] ) ) {
					unset( $instance['encoded'] );
				}
				$out['widgets'][] = array(
					'id'       => (string) $wid,
					'id_base'  => (string) ( $w['id_base'] ?? '' ),
					'instance' => $instance,
				);
				$values           = is_array( $instance['raw'] ?? null ) ? $instance['raw'] : self::decode( (string) ( $instance['encoded'] ?? '' ) );
				self::note_refs( (string) ( $w['id_base'] ?? '' ), (array) $values, $out['refs'] );
			}
		}
		return $out;
	}

	/**
	 * Content of the block widgets of an export block — for bundling the
	 * reusable blocks they reference with the file.
	 *
	 * @return string[]
	 */
	public static function block_contents( array $block ): array {
		$out = array();
		foreach ( (array) ( $block['widgets'] ?? array() ) as $w ) {
			if ( 'block' === ( $w['id_base'] ?? '' ) && isset( $w['instance']['raw']['content'] ) ) {
				$out[] = (string) $w['instance']['raw']['content'];
			}
		}
		return $out;
	}

	/** What an instance's IDs designate on THIS site, by what survives a move. */
	private static function note_refs( string $id_base, array $values, array &$refs ): void {
		if ( 'nav_menu' === $id_base && ! empty( $values['nav_menu'] ) ) {
			$term = get_term( (int) $values['nav_menu'], 'nav_menu' );
			if ( $term instanceof WP_Term ) {
				$refs[ 'menu|' . $term->term_id ] = $term->slug;
			}
		}
		foreach ( self::MEDIA_FIELDS[ $id_base ] ?? array() as $field => $kind ) {
			foreach ( 'ids' === $kind ? (array) ( $values[ $field ] ?? array() ) : array( $values[ $field ] ?? 0 ) as $id ) {
				$url = (int) $id ? wp_get_attachment_url( (int) $id ) : false;
				if ( $url ) {
					$refs[ 'media|' . (int) $id ] = (string) $url;
				}
			}
		}
		if ( 'block' === $id_base ) {
			foreach ( WPMVC_Rewriter::extract_block_refs( (string) ( $values['content'] ?? '' ) ) as $ref ) {
				$post = get_post( $ref );
				if ( $post && 'wp_block' === $post->post_type ) {
					$refs[ 'block|' . $ref ] = $post->post_name;
				}
			}
		}
	}

	// ── Pre-migration report ─────────────────────────────────────────────────

	/**
	 * Same plan as the run, read only. File mode: $src null, $file the block.
	 *
	 * @param callable $add fn( string $level, string $text ).
	 */
	public static function preflight_findings( ?WPMVC_Rest $src, WPMVC_Rest $tgt, callable $add, ?array $file = null ): void {
		$plan = self::plan( $src, $tgt, $file );
		if ( 'source' === $plan['error'] ) {
			$add( 'warn', __( 'Widgets will be skipped: the account on the source cannot read them (an administrator account is required).', 'wpmove-migration-connector' ) );
			return;
		}
		if ( 'target' === $plan['error'] ) {
			$add( 'warn', __( 'Widgets will be skipped: the account on the target cannot manage them (an administrator account is required).', 'wpmove-migration-connector' ) );
			return;
		}
		if ( ! $plan['zones'] ) {
			$add( 'info', __( 'Widgets: the source has none to copy.', 'wpmove-migration-connector' ) );
			return;
		}
		if ( $plan['block_theme'] ) {
			$add( 'warn', __( 'Widgets will be skipped: the target’s theme has no widget area (block themes, and some classic themes such as Hello Elementor, have none).', 'wpmove-migration-connector' ) );
			return;
		}
		foreach ( $plan['zones'] as $zone ) {
			$n = count( $zone['widgets'] );
			if ( 'missing' === $zone['state'] ) {
				/* translators: 1: widget area name, 2: number of widgets. */
				$add( 'warn', sprintf( _n( 'Widget area “%1$s”: the target’s theme has no such area — its %2$d widget will not be copied.', 'Widget area “%1$s”: the target’s theme has no such area — its %2$d widgets will not be copied.', $n, 'wpmove-migration-connector' ), $zone['name'], $n ) );
				continue;
			}
			if ( 'busy' === $zone['state'] ) {
				/* translators: %s: widget area name. */
				$add( 'info', sprintf( __( 'Widget area “%s” already has widgets on the target — it stays as it is.', 'wpmove-migration-connector' ), $zone['name'] ) );
				continue;
			}
			$receiver = $plan['receiver'];
			$ok       = array_filter( $zone['widgets'], static fn( $w ) => $w['type_ok'] && ( null !== $w['raw'] || ( $receiver && null !== $w['closed'] ) ) );
			$miss     = array_diff_key( $zone['widgets'], $ok );
			$via      = count( array_filter( $ok, static fn( $w ) => null === $w['raw'] ) );
			/* translators: 1: number of widgets, 2: widget area name. */
			$add( 'info', sprintf( _n( '%1$d widget will be copied to “%2$s”.', '%1$d widgets will be copied to “%2$s”.', count( $ok ), 'wpmove-migration-connector' ), count( $ok ), $zone['name'] ) );
			if ( $via ) {
				/* translators: %d: number of widgets. */
				$add( 'info', sprintf( _n( '%d of them is closed to the REST API by its plugin: the WPMove Connector on the target copies it.', '%d of them are closed to the REST API by their plugin: the WPMove Connector on the target copies them.', $via, 'wpmove-migration-connector' ), $via ) );
			}
			foreach ( $miss as $w ) {
				if ( ! $w['type_ok'] ) {
					/* translators: %s: widget type. */
					$text = sprintf( __( 'Widget “%s” cannot be copied: its plugin is not active on the target.', 'wpmove-migration-connector' ), $w['id_base'] );
				} elseif ( null === $w['closed'] ) {
					/* translators: %s: widget type. */
					$text = sprintf( __( 'Widget “%s” cannot be copied: its plugin keeps it closed to the REST API and its settings cannot be read.', 'wpmove-migration-connector' ), $w['id_base'] );
				} else {
					/* translators: %s: widget type. */
					$text = sprintf( __( 'Widget “%s” cannot be copied: its plugin keeps it closed to the REST API. Install or update the WPMove Connector on the target to copy it.', 'wpmove-migration-connector' ), $w['id_base'] );
				}
				$add( 'warn', $text );
			}
		}
	}

	private function line( string $title, bool $ok, string $note ): void {
		( $this->log )( $title, $ok, $note );
	}

	private function fail( string $title, string $note ): void {
		++$this->counts['issues'];
		$this->line( $title, false, $note );
	}
}
