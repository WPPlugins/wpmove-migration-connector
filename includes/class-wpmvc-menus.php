<?php
/**
 * Menus migration (lot B) for the connector — same rules as the SaaS
 * (WPMove_Menus), re-implemented because this plugin is standalone, and
 * written once for both directions over WPMVC_Rest (HTTP for the remote
 * site, rest_do_request() for this one).
 *
 * - Block navigations (`wp_navigation`): every `core/navigation-link` gets the
 *   target's id AND address — the core hides a link whose id is not a
 *   published post there, and renders its href from `url`. A link that cannot
 *   be resolved becomes a custom link (still visible) and is named in the log.
 * - Classic menus: items rebuilt parents first, links translated the same
 *   way, theme locations taken only when the target declares them AND they are
 *   free.
 * - Header: a part whose `core/navigation` ref designates NO navigation on the
 *   target, but designates a source navigation migrated by this run (a clone,
 *   same theme), is pointed at the migrated one. A target showing a menu of
 *   its own is never touched.
 *
 * wpmvc_id_map is emptied at every finish(): a navigation is found again from
 * one run to the next by a slug derived from the source site and its id
 * (nav_slug()), never by its title — "Navigation" is everyone's default name.
 *
 * @package WPMoveConnector
 */

defined( 'ABSPATH' ) || exit;

class WPMVC_Menus {

	const LINK_BLOCKS = array( 'core/navigation-link', 'core/navigation-submenu' );

	/** @var WPMVC_Rest|null Source site over REST — null in file mode, where the file is the source. */
	private ?WPMVC_Rest $src;
	private WPMVC_Rest $tgt;
	private bool $overwrite;
	private string $source_url;
	/** @var callable fn( string $post_type, int $source_id ): int — this run's map, 0 when absent. */
	private $mapped;
	/** @var callable fn( string $title, bool $ok, string $note ) */
	private $log;
	/** @var array|null File mode: the `menus` block of an export file (navigations, classic, refs). */
	private ?array $file = null;
	/** @var array<int,int> source navigation id => target id, known once apply() ran. */
	private array $nav_map = array();

	private array $base_cache = array();
	private array $link_cache = array();
	private array $nav_exists = array();
	private array $counts     = array(
		'navigations' => 0,
		'menus'       => 0,
		'headers'     => 0,
		'issues'      => 0,
	);

	public function __construct( ?WPMVC_Rest $src, WPMVC_Rest $tgt, bool $overwrite, callable $mapped, callable $log ) {
		$this->src        = $src;
		$this->tgt        = $tgt;
		$this->overwrite  = $overwrite;
		$this->mapped     = $mapped;
		$this->log        = $log;
		$this->source_url = $src ? $src->site_url() : '';
	}

	/**
	 * File mode: the export file is the source. $mapped answers with the items
	 * THIS import created (source id → new id); anything else is looked up on
	 * this site by the slug or title the file carries for it (`refs`).
	 */
	public static function from_file( array $block, string $source_url, WPMVC_Rest $tgt, bool $overwrite, callable $mapped, callable $log ): self {
		$self             = new self( null, $tgt, $overwrite, $mapped, $log );
		$self->file       = $block;
		$self->source_url = untrailingslashit( $source_url );
		return $self;
	}

	/** @return array{navigations:int, menus:int, headers:int, issues:int} */
	public function apply(): array {
		if ( null !== $this->file ) {
			$navs  = (array) ( $this->file['navigations'] ?? array() );
			$menus = (array) ( $this->file['classic'] ?? array() );
		} else {
			$navs  = $this->src->collection( '/wp/v2/navigation?context=edit' );
			$menus = $this->src->collection( '/wp/v2/menus?context=edit' );
			if ( null === $navs ) {
				$this->fail( 'Navigation menus', 'cannot read /wp/v2/navigation on the source — an administrator account is required' );
			}
			if ( null === $menus ) {
				$this->fail( 'Classic menus', 'cannot read /wp/v2/menus on the source — an administrator account is required' );
			}
			foreach ( (array) $menus as $i => $menu ) {
				$menus[ $i ]['items'] = $this->src->collection( '/wp/v2/menu-items?menus=' . (int) ( $menu['id'] ?? 0 ) . '&context=edit' );
			}
		}
		$nav_map = $this->migrate_navigations( (array) $navs );
		$this->migrate_classic_menus( (array) $menus );
		if ( $nav_map ) {
			$this->point_headers( $nav_map );
		}
		$this->nav_map = $nav_map;
		return $this->counts;
	}

	/**
	 * A navigation placed INSIDE a content (not in the header) was copied with
	 * the SOURCE navigation id — menus are only migrated at the end of the run.
	 * Its `ref` designates the source's navigation by construction, so every
	 * mapped one is pointed at its migrated copy. Call after apply().
	 *
	 * @param array<int,string> $contents Target content id => post type, written by this run.
	 * @return int Contents updated.
	 */
	public function point_contents( array $contents ): int {
		$done = 0;
		if ( ! $this->nav_map ) {
			return 0;
		}
		foreach ( $contents as $id => $type ) {
			$base = $this->rest_base( $this->tgt, 'types', (string) $type );
			$item = null === $base ? null : $this->tgt->get( '/wp/v2/' . $base . '/' . (int) $id . '?context=edit' );
			if ( ! $item ) {
				continue;
			}
			$changes = array();
			$new     = self::rewrite_navigation_refs( (string) ( $item['content']['raw'] ?? '' ), $this->nav_map, static fn() => true, $changes );
			if ( ! $changes ) {
				continue;
			}
			$label = html_entity_decode( (string) ( $item['title']['raw'] ?? '#' . $id ), ENT_QUOTES );
			$res   = WPMVC_Rest::without_revisions( fn() => $this->tgt->send( '/wp/v2/' . $base . '/' . (int) $id, 'POST', array( 'content' => $new ) ) );
			if ( ! $res['ok'] ) {
				$this->fail( $label, 'its navigation block could not be pointed at the migrated menu — ' . $res['message'] );
				continue;
			}
			++$done;
			foreach ( $changes as $from => $to ) {
				$this->line( $label, true, sprintf( 'navigation block in the content now shows the migrated menu (#%d on the source → #%d)', $from, $to ) );
			}
		}
		return $done;
	}

	/**
	 * The `menus` block of an export file, read from THIS site: navigations and
	 * classic menus in the same shape as the REST answers the engine reads, plus
	 * `refs` — the slug (and title) of every content or term a link points to,
	 * since an id means nothing on another site.
	 */
	public static function export_block(): array {
		$rest  = WPMVC_Rest::local();
		$navs  = array();
		$menus = array();
		$refs  = array();
		$note  = static function ( string $kind, string $type, int $id ) use ( &$refs ): void {
			if ( ! $id || isset( $refs[ "$kind|$type|$id" ] ) ) {
				return;
			}
			if ( 'term' === $kind ) {
				$term = get_term( $id, $type );
				if ( $term && ! is_wp_error( $term ) ) {
					$refs[ "$kind|$type|$id" ] = array( 'slug' => $term->slug );
				}
				return;
			}
			$post = get_post( $id );
			if ( $post ) {
				$refs[ "$kind|$type|$id" ] = array(
					'slug'  => $post->post_name,
					'title' => $post->post_title,
				);
			}
		};
		foreach ( (array) $rest->collection( '/wp/v2/navigation?context=edit' ) as $nav ) {
			$navs[] = array(
				'id'       => (int) $nav['id'],
				'title'    => array( 'raw' => (string) ( $nav['title']['raw'] ?? '' ) ),
				'content'  => array( 'raw' => (string) ( $nav['content']['raw'] ?? '' ) ),
				'date_gmt' => (string) ( $nav['date_gmt'] ?? '' ),
			);
			self::walk_links(
				parse_blocks( (string) ( $nav['content']['raw'] ?? '' ) ),
				static function ( string $kind, string $type, int $id ) use ( $note ): void {
					$note( 'taxonomy' === $kind ? 'term' : 'post', $type, $id );
				}
			);
		}
		foreach ( (array) $rest->collection( '/wp/v2/menus?context=edit' ) as $menu ) {
			$items = array();
			foreach ( (array) $rest->collection( '/wp/v2/menu-items?menus=' . (int) $menu['id'] . '&context=edit' ) as $item ) {
				$type = (string) ( $item['type'] ?? '' );
				if ( 'post_type' === $type || 'taxonomy' === $type ) {
					$note( 'taxonomy' === $type ? 'term' : 'post', (string) ( $item['object'] ?? '' ), (int) ( $item['object_id'] ?? 0 ) );
				}
				$items[] = array_intersect_key( $item, array_flip( array( 'id', 'parent', 'menu_order', 'title', 'type', 'object', 'object_id', 'url', 'target', 'attr_title', 'description', 'classes', 'xfn' ) ) );
			}
			$menus[] = array(
				'id'          => (int) $menu['id'],
				'name'        => (string) ( $menu['name'] ?? '' ),
				'slug'        => (string) ( $menu['slug'] ?? '' ),
				'description' => (string) ( $menu['description'] ?? '' ),
				'auto_add'    => ! empty( $menu['auto_add'] ),
				'locations'   => array_values( (array) ( $menu['locations'] ?? array() ) ),
				'items'       => $items,
			);
		}
		return array(
			'navigations' => $navs,
			'classic'     => $menus,
			'refs'        => $refs,
		);
	}

	/** Calls $visit( kind, type, id ) for every link block that designates a content or a term. */
	private static function walk_links( array $blocks, callable $visit ): void {
		foreach ( $blocks as $block ) {
			if ( in_array( $block['blockName'] ?? '', self::LINK_BLOCKS, true ) ) {
				$kind = (string) ( $block['attrs']['kind'] ?? '' );
				$type = (string) ( $block['attrs']['type'] ?? '' );
				if ( '' === $kind && in_array( $type, array( 'post', 'page' ), true ) ) {
					$kind = 'post-type';
				}
				if ( ! empty( $block['attrs']['id'] ) && in_array( $kind, array( 'post-type', 'taxonomy' ), true ) ) {
					$visit( $kind, $type, (int) $block['attrs']['id'] );
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				self::walk_links( $block['innerBlocks'], $visit );
			}
		}
	}

	/** Slug a migrated navigation carries on the target: same source + id → same slug. */
	public static function nav_slug( string $source_url, int $source_id ): string {
		$host = (string) preg_replace( '#^https?://#i', '', untrailingslashit( $source_url ) );
		return 'wpmove-nav-' . substr( md5( strtolower( $host ) ), 0, 8 ) . '-' . $source_id;
	}

	// ── Block navigations ────────────────────────────────────────────────────

	/** @return array<int,int> source navigation id => target id. */
	private function migrate_navigations( array $navs ): array {
		if ( ! $navs ) {
			return array();
		}
		$newest = $this->tgt->get( '/wp/v2/navigation?per_page=1&orderby=date&order=desc&context=edit' );
		$newest = (string) ( $newest[0]['date_gmt'] ?? '' );

		$map = array();
		foreach ( $navs as $nav ) {
			$sid   = (int) ( $nav['id'] ?? 0 );
			$title = html_entity_decode( (string) ( $nav['title']['raw'] ?? $nav['title']['rendered'] ?? '' ), ENT_QUOTES );
			$label = '' !== $title ? $title : '#' . $sid;
			if ( ! $sid ) {
				continue;
			}
			$slug  = self::nav_slug( $this->source_url, $sid );
			$found = $this->tgt->get( '/wp/v2/navigation?slug=' . rawurlencode( $slug ) . '&status=publish,draft&context=edit' );
			if ( null === $found ) {
				$this->fail( $label, 'could not check whether it is already on the target — left unresolved' );
				continue;
			}
			$existing = (int) ( $found[0]['id'] ?? 0 );
			if ( $existing && ! $this->overwrite ) {
				$map[ $sid ] = $existing;
				$this->line( $label, true, 'already on the target — left as is' );
				continue;
			}

			$unresolved = array();
			$body       = array(
				'title'   => $title,
				'content' => self::rewrite_navigation( (string) ( $nav['content']['raw'] ?? '' ), array( $this, 'resolve_link' ), array( $this, 'swap_url' ), $unresolved ),
				'status'  => 'publish',
				'slug'    => $slug,
			);
			if ( ! $existing ) {
				$date = self::fallback_safe_date( (string) ( $nav['date_gmt'] ?? '' ), $newest );
				if ( '' !== $date ) {
					$body['date_gmt'] = $date;
				}
			}
			$res = $this->tgt->send( '/wp/v2/navigation' . ( $existing ? '/' . $existing : '' ), 'POST', $body );
			if ( ! $res['ok'] || ! $res['id'] ) {
				$this->fail( $label, $res['message'] );
				continue;
			}
			$map[ $sid ]                    = $res['id'];
			$this->nav_exists[ $res['id'] ] = true;
			++$this->counts['navigations'];
			$this->line( $label, true, sprintf( 'navigation #%d on the source → #%d on the target%s', $sid, $res['id'], $existing ? ' (replaced)' : '' ) );
			$this->report_unresolved( $label, $unresolved );
		}
		return $map;
	}

	/**
	 * Translate every link of a navigation's block content. Pure.
	 *
	 * @param callable $resolve fn( string $kind, string $type, int $id ): ?array{id:int, url:string}
	 * @param callable $swap    fn( string $url ): string
	 * @param string[] $unresolved Labels of links turned into custom links, by reference.
	 */
	public static function rewrite_navigation( string $content, callable $resolve, callable $swap, array &$unresolved ): string {
		if ( '' === trim( $content ) ) {
			return $content;
		}
		$changed = false;
		$blocks  = self::rewrite_link_blocks( parse_blocks( $content ), $resolve, $swap, $unresolved, $changed );
		return $changed ? serialize_blocks( $blocks ) : $content;
	}

	private static function rewrite_link_blocks( array $blocks, callable $resolve, callable $swap, array &$unresolved, bool &$changed ): array {
		foreach ( $blocks as &$block ) {
			if ( in_array( $block['blockName'] ?? '', self::LINK_BLOCKS, true ) ) {
				$attrs = (array) ( $block['attrs'] ?? array() );
				$kind  = (string) ( $attrs['kind'] ?? '' );
				$type  = (string) ( $attrs['type'] ?? '' );
				$id    = (int) ( $attrs['id'] ?? 0 );
				// Même règle que le cœur (item-should-render.php) : sans `kind`, un type
				// post/page désigne un contenu.
				if ( '' === $kind && in_array( $type, array( 'post', 'page' ), true ) ) {
					$kind = 'post-type';
				}
				if ( $id && in_array( $kind, array( 'post-type', 'taxonomy' ), true ) ) {
					$hit = $resolve( $kind, $type, $id );
					if ( $hit ) {
						$attrs['id'] = (int) $hit['id'];
						if ( '' !== (string) $hit['url'] ) {
							$attrs['url'] = (string) $hit['url'];
						} elseif ( isset( $attrs['url'] ) ) {
							$attrs['url'] = $swap( (string) $attrs['url'] );
						}
					} else {
						// Le cœur MASQUE un lien dont l'id ne désigne aucun contenu publié de la
						// cible : il devient un lien personnalisé, toujours visible.
						unset( $attrs['id'], $attrs['type'] );
						$attrs['kind'] = 'custom';
						if ( isset( $attrs['url'] ) ) {
							$attrs['url'] = $swap( (string) $attrs['url'] );
						}
						$unresolved[] = (string) ( $attrs['label'] ?? ( '#' . $id ) );
					}
				} elseif ( isset( $attrs['url'] ) ) {
					$attrs['url'] = $swap( (string) $attrs['url'] );
				}
				if ( $attrs !== (array) ( $block['attrs'] ?? array() ) ) {
					$block['attrs'] = $attrs;
					$changed        = true;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = self::rewrite_link_blocks( $block['innerBlocks'], $resolve, $swap, $unresolved, $changed );
			}
		}
		return $blocks;
	}

	/**
	 * Date for a navigation CREATED on the target: kept, but never newer than
	 * the target's newest one — a header with no `ref` shows the most recent
	 * navigation (WP_Navigation_Fallback), and a migrated one dated "now" would
	 * silently replace the menu the target displays.
	 */
	public static function fallback_safe_date( string $source_gmt, string $target_newest_gmt ): string {
		$src = $source_gmt ? strtotime( $source_gmt . ' UTC' ) : false;
		$new = $target_newest_gmt ? strtotime( $target_newest_gmt . ' UTC' ) : false;
		if ( false === $src ) {
			return false === $new ? '' : gmdate( 'Y-m-d\TH:i:s', $new - 1 );
		}
		if ( false !== $new && $src >= $new ) {
			$src = $new - 1;
		}
		return gmdate( 'Y-m-d\TH:i:s', $src );
	}

	// ── Classic menus ────────────────────────────────────────────────────────

	/** @param array $menus Classic menus, each with its `items` (null = unreadable). */
	private function migrate_classic_menus( array $menus ): void {
		if ( ! $menus ) {
			return;
		}
		$locations = $this->tgt->get( '/wp/v2/menu-locations?context=edit' );
		$locations = is_array( $locations ) ? $locations : array();

		foreach ( $menus as $menu ) {
			$sid   = (int) ( $menu['id'] ?? 0 );
			$name  = html_entity_decode( (string) ( $menu['name'] ?? '' ), ENT_QUOTES );
			$slug  = (string) ( $menu['slug'] ?? '' );
			$label = '' !== $name ? $name : '#' . $sid;

			$items = $menu['items'] ?? null;
			if ( ! is_array( $items ) ) {
				$this->fail( $label, 'cannot read its items on the source' );
				continue;
			}
			$found = '' !== $slug ? $this->tgt->get( '/wp/v2/menus?slug=' . rawurlencode( $slug ) . '&context=edit' ) : array();
			if ( null === $found ) {
				$this->fail( $label, 'could not check whether the menu already exists on the target — left unresolved' );
				continue;
			}
			$existing = (int) ( $found[0]['id'] ?? 0 );
			if ( $existing && ! $this->overwrite ) {
				$this->line( $label, true, 'already on the target — left as is' );
				continue;
			}

			$fields = array(
				'name'        => $name,
				'description' => (string) ( $menu['description'] ?? '' ),
				'auto_add'    => ! empty( $menu['auto_add'] ),
			);
			if ( $existing ) {
				// Remplacer = reconstruire, pas fusionner : fusionner doublerait chaque lien.
				foreach ( (array) $this->tgt->collection( '/wp/v2/menu-items?menus=' . $existing . '&context=edit' ) as $old ) {
					if ( ! empty( $old['id'] ) ) {
						$this->tgt->send( '/wp/v2/menu-items/' . (int) $old['id'] . '?force=true', 'DELETE' );
					}
				}
				$res = $this->tgt->send( '/wp/v2/menus/' . $existing, 'POST', $fields );
			} else {
				$res = $this->tgt->send( '/wp/v2/menus', 'POST', $fields + array( 'slug' => $slug ) );
			}
			if ( ! $res['ok'] ) {
				$this->fail( $label, $res['message'] );
				continue;
			}
			$tid = $existing ?: $res['id'];

			$item_map   = array();
			$unresolved = array();
			$written    = 0;
			foreach ( self::order_items( $items ) as $item ) {
				$body = $this->menu_item_body( $item, $item_map, $tid, $unresolved );
				$r    = $this->tgt->send( '/wp/v2/menu-items', 'POST', $body );
				if ( ! $r['ok'] || ! $r['id'] ) {
					$this->fail( $label . ' › ' . $body['title'], $r['message'] );
					continue;
				}
				$item_map[ (int) $item['id'] ] = $r['id'];
				++$written;
			}
			$placed = $this->assign_locations( $label, (array) ( $menu['locations'] ?? array() ), $tid, (array) ( $res['data']['locations'] ?? array() ), $locations );
			++$this->counts['menus'];
			$this->line( $label, true, sprintf( '%d of %d link(s)%s%s', $written, count( $items ), $placed ? ', location: ' . implode( ', ', $placed ) : '', $existing ? ' (replaced)' : '' ) );
			$this->report_unresolved( $label, $unresolved );
		}
	}

	/** Parents before children, menu order kept; an orphan goes to the root. Pure. */
	public static function order_items( array $items ): array {
		usort( $items, static fn( $a, $b ) => (int) ( $a['menu_order'] ?? 0 ) <=> (int) ( $b['menu_order'] ?? 0 ) );
		// Renumérotés 1, 2, 3… dans cet ordre : la route /menu-items refuse un ordre
		// inférieur à 1, et un élément créé par programme vaut souvent 0 (menu
		// alors copié VIDE, mesuré sur le banc le 24/10/2026).
		foreach ( array_keys( $items ) as $k ) {
			$items[ $k ]['menu_order'] = $k + 1;
		}
		$ids     = array_flip( array_map( static fn( $i ) => (int) ( $i['id'] ?? 0 ), $items ) );
		$done    = array();
		$ordered = array();
		$total   = count( $items );
		$placed  = 0;
		for ( $pass = 0; $pass < 50 && $placed < $total; $pass++ ) {
			foreach ( $items as $item ) {
				$id     = (int) ( $item['id'] ?? 0 );
				$parent = (int) ( $item['parent'] ?? 0 );
				if ( isset( $done[ $id ] ) ) {
					continue;
				}
				if ( 0 === $parent || ! isset( $ids[ $parent ] ) || isset( $done[ $parent ] ) ) {
					$ordered[]   = $item;
					$done[ $id ] = true;
					++$placed;
				}
			}
		}
		foreach ( $items as $item ) {
			if ( ! isset( $done[ (int) ( $item['id'] ?? 0 ) ] ) ) {
				$item['parent'] = 0;
				$ordered[]      = $item;
			}
		}
		return $ordered;
	}

	private function menu_item_body( array $item, array $item_map, int $menu_id, array &$unresolved ): array {
		$type      = (string) ( $item['type'] ?? 'custom' );
		$object    = (string) ( $item['object'] ?? '' );
		$object_id = (int) ( $item['object_id'] ?? 0 );
		$title     = html_entity_decode( (string) ( $item['title']['raw'] ?? $item['title']['rendered'] ?? '' ), ENT_QUOTES );
		$url       = (string) ( $item['url'] ?? '' );

		if ( 'post_type' === $type || 'taxonomy' === $type ) {
			$hit = $object_id ? $this->resolve_link( 'post_type' === $type ? 'post-type' : 'taxonomy', $object, $object_id ) : null;
			if ( $hit ) {
				$object_id = (int) $hit['id'];
			} else {
				$type         = 'custom';
				$object       = 'custom';
				$object_id    = 0;
				$unresolved[] = '' !== $title ? $title : $url;
			}
		}
		$body = array(
			'title'       => $title,
			'type'        => $type,
			'status'      => 'publish',
			'menus'       => $menu_id,
			'parent'      => (int) ( $item_map[ (int) ( $item['parent'] ?? 0 ) ] ?? 0 ),
			'menu_order'  => (int) ( $item['menu_order'] ?? 0 ),
			'object'      => $object,
			'object_id'   => $object_id,
			'target'      => (string) ( $item['target'] ?? '' ),
			'attr_title'  => (string) ( $item['attr_title'] ?? '' ),
			'description' => (string) ( $item['description'] ?? '' ),
			'classes'     => array_values( array_filter( (array) ( $item['classes'] ?? array() ) ) ),
			'xfn'         => array_values( array_filter( (array) ( $item['xfn'] ?? array() ) ) ),
		);
		if ( 'custom' === $type ) {
			$body['url'] = $this->swap_url( $url );
		}
		return $body;
	}

	/** Theme locations the target declares AND are free (or already this menu's). */
	private function assign_locations( string $label, array $wanted, int $menu_id, array $current, array &$target_loc ): array {
		$placed = array();
		foreach ( $wanted as $loc ) {
			$loc = (string) $loc;
			if ( ! isset( $target_loc[ $loc ] ) ) {
				$this->line( $label, false, sprintf( 'location "%s" does not exist in the target\'s theme — assign the menu by hand if needed', $loc ) );
				continue;
			}
			$holder = (int) ( $target_loc[ $loc ]['menu'] ?? 0 );
			if ( 0 !== $holder && $holder !== $menu_id ) {
				$this->line( $label, false, sprintf( 'location "%s" already shows another menu on the target — kept as is', $loc ) );
				continue;
			}
			$placed[] = $loc;
		}
		$new = array_values( array_diff( $placed, $current ) );
		if ( $new ) {
			$res = $this->tgt->send( '/wp/v2/menus/' . $menu_id, 'POST', array( 'locations' => array_values( array_unique( array_merge( $current, $placed ) ) ) ) );
			if ( ! $res['ok'] ) {
				$this->fail( $label, 'location not assigned — ' . $res['message'] );
				return array();
			}
			foreach ( $new as $loc ) {
				$target_loc[ $loc ]['menu'] = $menu_id;
			}
		}
		return $placed;
	}

	// ── Headers (block themes) ───────────────────────────────────────────────

	private function point_headers( array $nav_map ): void {
		foreach ( array(
			'template-parts' => 'template part',
			'templates'      => 'template',
		) as $route => $kind ) {
			$items = $this->tgt->get( '/wp/v2/' . $route . '?context=edit' );
			if ( null === $items ) {
				continue;
			}
			foreach ( $items as $item ) {
				$content = (string) ( $item['content']['raw'] ?? '' );
				if ( false === strpos( $content, 'wp:navigation' ) ) {
					continue;
				}
				$changes = array();
				$new     = self::rewrite_navigation_refs( $content, $nav_map, array( $this, 'target_lacks_navigation' ), $changes );
				if ( ! $changes ) {
					continue;
				}
				$name = (string) ( $item['title']['raw'] ?? $item['slug'] ?? $item['id'] );
				$res  = $this->tgt->send( '/wp/v2/' . $route . '/' . $item['id'], 'POST', array( 'content' => $new ) );
				if ( ! $res['ok'] ) {
					$this->fail( sprintf( '%s (%s)', $name, $kind ), 'could not point it at the migrated menu — ' . $res['message'] );
					continue;
				}
				++$this->counts['headers'];
				foreach ( $changes as $from => $to ) {
					$this->line( sprintf( '%s (%s)', $name, $kind ), true, sprintf( 'now shows the migrated menu (navigation #%d on the source → #%d) — revert from the site editor if unwanted', $from, $to ) );
				}
			}
		}
	}

	/**
	 * Rewrite `core/navigation` refs per $nav_map — only those designating NO
	 * navigation on the target ($absent). Pure.
	 */
	public static function rewrite_navigation_refs( string $content, array $nav_map, callable $absent, array &$changes ): string {
		$changed = false;
		$blocks  = self::apply_navigation_refs( parse_blocks( $content ), $nav_map, $absent, $changes, $changed );
		return $changed ? serialize_blocks( $blocks ) : $content;
	}

	private static function apply_navigation_refs( array $blocks, array $nav_map, callable $absent, array &$changes, bool &$changed ): array {
		foreach ( $blocks as &$block ) {
			if ( 'core/navigation' === ( $block['blockName'] ?? '' ) && ! empty( $block['attrs']['ref'] ) ) {
				$ref = (int) $block['attrs']['ref'];
				if ( isset( $nav_map[ $ref ] ) && $nav_map[ $ref ] !== $ref && $absent( $ref ) ) {
					$block['attrs']['ref'] = $nav_map[ $ref ];
					$changes[ $ref ]       = $nav_map[ $ref ];
					$changed               = true;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = self::apply_navigation_refs( $block['innerBlocks'], $nav_map, $absent, $changes, $changed );
			}
		}
		return $blocks;
	}

	/** @return int[] `ref` of every core/navigation block, 0 when none. Pure. */
	public static function navigation_refs( array $blocks ): array {
		$refs = array();
		foreach ( $blocks as $block ) {
			if ( 'core/navigation' === ( $block['blockName'] ?? '' ) ) {
				$refs[] = (int) ( $block['attrs']['ref'] ?? 0 );
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$refs = array_merge( $refs, self::navigation_refs( $block['innerBlocks'] ) );
			}
		}
		return $refs;
	}

	/** @internal Callback. */
	public function target_lacks_navigation( int $ref ): bool {
		if ( ! isset( $this->nav_exists[ $ref ] ) ) {
			$nav                      = $this->tgt->get( '/wp/v2/navigation/' . $ref . '?context=edit' );
			$this->nav_exists[ $ref ] = null !== $nav && 'wp_navigation' === ( $nav['type'] ?? '' );
		}
		return ! $this->nav_exists[ $ref ];
	}

	// ── Link resolution ──────────────────────────────────────────────────────

	/**
	 * Target id and address of what a source link points to: this run's map
	 * first, then the target itself by slug, then by exact title (drafts have
	 * no slug). Terms by slug.
	 *
	 * @internal Public only to be passed as a callback.
	 * @return array{id:int, url:string}|null
	 */
	public function resolve_link( string $kind, string $type, int $id ): ?array {
		$key = $kind . '|' . $type . '|' . $id;
		if ( ! array_key_exists( $key, $this->link_cache ) ) {
			$this->link_cache[ $key ] = 'taxonomy' === $kind ? $this->resolve_term( $type, $id ) : $this->resolve_post( '' !== $type ? $type : 'page', $id );
		}
		return $this->link_cache[ $key ];
	}

	/**
	 * Slug (and title) of what a source link points to: read on the source site,
	 * or — in file mode — in the `refs` the export recorded for it.
	 *
	 * @return array{slug:string, title:string}|null
	 */
	private function source_ref( string $kind, string $type, int $id ): ?array {
		if ( null !== $this->file ) {
			$ref = $this->file['refs'][ "$kind|$type|$id" ] ?? null;
			return is_array( $ref ) ? array(
				'slug'  => (string) ( $ref['slug'] ?? '' ),
				'title' => (string) ( $ref['title'] ?? '' ),
			) : null;
		}
		$base = $this->rest_base( $this->src, 'term' === $kind ? 'taxonomies' : 'types', $type );
		$item = null === $base ? null : $this->src->get( '/wp/v2/' . $base . '/' . $id . ( 'term' === $kind ? '' : '?context=edit' ) );
		if ( ! $item ) {
			return null;
		}
		return array(
			'slug'  => (string) ( $item['slug'] ?? '' ),
			'title' => html_entity_decode( (string) ( $item['title']['raw'] ?? '' ), ENT_QUOTES ),
		);
	}

	private function resolve_post( string $type, int $id ): ?array {
		$t_base = $this->rest_base( $this->tgt, 'types', $type );
		if ( null === $t_base ) {
			return null;
		}
		$target_id = (int) ( $this->mapped )( $type, $id );
		if ( ! $target_id ) {
			$item = $this->source_ref( 'post', $type, $id );
			if ( ! $item ) {
				return null;
			}
			$slug = $item['slug'];
			if ( '' !== $slug ) {
				$found     = $this->tgt->get( '/wp/v2/' . $t_base . '?slug=' . rawurlencode( $slug ) . '&status=any&context=edit' );
				$target_id = (int) ( $found[0]['id'] ?? 0 );
			}
			$title = $item['title'];
			if ( ! $target_id && '' !== $title ) {
				foreach ( (array) $this->tgt->get( '/wp/v2/' . $t_base . '?search=' . rawurlencode( $title ) . '&status=any&per_page=20&context=edit' ) as $cand ) {
					if ( (string) ( $cand['title']['raw'] ?? '' ) === $title ) {
						$target_id = (int) $cand['id'];
						break;
					}
				}
			}
			if ( ! $target_id ) {
				return null;
			}
		}
		$link = $this->tgt->get( '/wp/v2/' . $t_base . '/' . $target_id . '?_fields=link' );
		return array(
			'id'  => $target_id,
			'url' => (string) ( $link['link'] ?? '' ),
		);
	}

	private function resolve_term( string $taxonomy, int $id ): ?array {
		$t_base = $this->rest_base( $this->tgt, 'taxonomies', $taxonomy );
		if ( null === $t_base ) {
			return null;
		}
		$slug = (string) ( $this->source_ref( 'term', $taxonomy, $id )['slug'] ?? '' );
		if ( '' === $slug ) {
			return null;
		}
		$found = $this->tgt->get( '/wp/v2/' . $t_base . '?slug=' . rawurlencode( $slug ) );
		if ( empty( $found[0]['id'] ) ) {
			return null;
		}
		return array(
			'id'  => (int) $found[0]['id'],
			'url' => (string) ( $found[0]['link'] ?? '' ),
		);
	}

	/**
	 * REST base of a type or taxonomy on one side, read in the `view` context:
	 * in `edit`, /types omits every type the account cannot edit (piège n°10).
	 */
	private function rest_base( WPMVC_Rest $side, string $what, string $name ): ?string {
		$key = spl_object_id( $side ) . '|' . $what . '|' . $name;
		if ( ! array_key_exists( $key, $this->base_cache ) ) {
			$info                     = $side->get( '/wp/v2/' . $what . '/' . rawurlencode( $name ) );
			$this->base_cache[ $key ] = null === $info ? null : (string) ( $info['rest_base'] ?? $name );
		}
		return $this->base_cache[ $key ];
	}

	/**
	 * Source address → target address (custom links, unresolved contents).
	 *
	 * @internal Public only to be passed as a callback.
	 */
	public function swap_url( string $url ): string {
		$from = $this->source_url;
		$to   = $this->tgt->site_url();
		if ( '' === $from || $from === $to ) {
			return $url;
		}
		$bare = preg_replace( '#^https?://#i', '', $from );
		if ( preg_match( '#^(?:https?:)?//' . preg_quote( $bare, '#' ) . '(?=$|[/?\#])(.*)$#is', $url, $m ) ) {
			return $to . $m[1];
		}
		return $url;
	}

	// ── Pre-migration report ─────────────────────────────────────────────────

	/**
	 * What will be copied, and what the target's header will show. Read only.
	 *
	 * @param callable $add fn( string $level, string $text ).
	 */
	public static function preflight_findings( WPMVC_Rest $src, WPMVC_Rest $tgt, callable $add ): void {
		$navs  = $src->collection( '/wp/v2/navigation?context=edit' );
		$menus = $src->collection( '/wp/v2/menus?context=edit' );
		if ( null === $navs || null === $menus ) {
			$add( 'warn', __( 'Menus will be skipped: the account on the source cannot read them (an administrator account is required).', 'wpmove-migration-connector' ) );
			return;
		}
		if ( ! $navs && ! $menus ) {
			$add( 'info', __( 'Menus: the source has none to copy.', 'wpmove-migration-connector' ) );
			return;
		}
		if ( $navs ) {
			$by_id  = array();
			$titles = array();
			foreach ( $navs as $nav ) {
				$title                              = html_entity_decode( (string) ( $nav['title']['raw'] ?? $nav['title']['rendered'] ?? '' ), ENT_QUOTES );
				$by_id[ (int) ( $nav['id'] ?? 0 ) ] = $title;
				/* translators: %s: a menu name, quoted. */
				$titles[] = sprintf( _x( '“%s”', 'quoted title', 'wpmove-migration-connector' ), $title );
			}
			$add(
				'info',
				sprintf(
					/* translators: 1: number of menus, 2: their names. */
					_n( '%1$d navigation menu will be copied: %2$s.', '%1$d navigation menus will be copied: %2$s.', count( $navs ), 'wpmove-migration-connector' ),
					count( $navs ),
					implode( ', ', array_slice( $titles, 0, 5 ) ) . ( count( $titles ) > 5 ? '…' : '' )
				)
			);
			$parts = $tgt->get( '/wp/v2/template-parts?context=edit' );
			if ( is_array( $parts ) ) {
				$shown = array();
				$own   = false;
				$known = array();
				foreach ( $parts as $part ) {
					$content = (string) ( $part['content']['raw'] ?? '' );
					if ( false === strpos( $content, 'wp:navigation' ) ) {
						continue;
					}
					foreach ( self::navigation_refs( parse_blocks( $content ) ) as $ref ) {
						if ( ! isset( $known[ $ref ] ) ) {
							$nav           = $ref ? $tgt->get( '/wp/v2/navigation/' . $ref . '?context=edit' ) : null;
							$known[ $ref ] = null !== $nav && 'wp_navigation' === ( $nav['type'] ?? '' );
						}
						if ( $ref && isset( $by_id[ $ref ] ) && ! $known[ $ref ] ) {
							/* translators: 1: template part name, 2: menu name. */
							$shown[] = sprintf( __( 'The target’s “%1$s” will show the migrated menu “%2$s” (a customisation you can revert from the site editor).', 'wpmove-migration-connector' ), (string) ( $part['title']['raw'] ?? $part['slug'] ?? '' ), $by_id[ $ref ] );
						} else {
							$own = true;
						}
					}
				}
				foreach ( array_unique( $shown ) as $line ) {
					$add( 'info', $line );
				}
				if ( ! $shown && $own ) {
					$add( 'info', __( 'The target’s header keeps its own menu. To show a migrated one, pick it in Appearance → Editor → Navigation after the migration.', 'wpmove-migration-connector' ) );
				}
			}
		}
		if ( $menus ) {
			$locations = $tgt->get( '/wp/v2/menu-locations?context=edit' );
			$locations = is_array( $locations ) ? $locations : array();
			foreach ( $menus as $menu ) {
				$name = html_entity_decode( (string) ( $menu['name'] ?? '' ), ENT_QUOTES );
				/* translators: %s: menu name. */
				$add( 'info', sprintf( __( 'Menu “%s” will be copied.', 'wpmove-migration-connector' ), $name ) );
				foreach ( (array) ( $menu['locations'] ?? array() ) as $loc ) {
					if ( ! isset( $locations[ $loc ] ) ) {
						/* translators: 1: menu name, 2: theme location slug. */
						$add( 'warn', sprintf( __( 'Menu “%1$s”: the target’s theme has no “%2$s” location — the menu will be copied but not placed.', 'wpmove-migration-connector' ), $name, $loc ) );
					} elseif ( ! empty( $locations[ $loc ]['menu'] ) ) {
						/* translators: 1: menu name, 2: theme location slug. */
						$add( 'info', sprintf( __( 'Menu “%1$s”: the “%2$s” location already shows a menu on the target; that one stays in place.', 'wpmove-migration-connector' ), $name, $loc ) );
					}
				}
			}
		}
	}

	// ── Plumbing ─────────────────────────────────────────────────────────────

	private function report_unresolved( string $label, array $unresolved ): void {
		if ( $unresolved ) {
			$this->line( $label, false, sprintf( '%d link(s) point to content that is not on the target, kept as plain links to the new domain: %s', count( $unresolved ), implode( ', ', array_slice( array_unique( $unresolved ), 0, 8 ) ) ) );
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
