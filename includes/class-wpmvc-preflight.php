<?php
/**
 * Rapport pré-migration — le moteur d'analyse LOCAL, partagé par la Lite et le
 * Premium (fichier identique, comme WPMVC_Receiver).
 *
 * Trois usages, un seul code :
 *  - le récepteur (`GET|POST /wpmvc/v1/preflight`) rend l'analyse de CE site à un
 *    WPMove distant — le SaaS ou un Premium — qui ne peut pas la déduire par REST
 *    sans une cascade de requêtes lentes, et inexacte pour les builders ;
 *  - le Premium analyse son côté local (source en push, cible en pull) ;
 *  - la Lite analyse un fichier d'export avant son import (`analyze_export()`).
 *
 * Tout ce que ce fichier calcule est LU, jamais écrit : un rapport ne doit rien
 * changer sur le site qu'il décrit.
 *
 * @package WPMoveConnector
 */

defined( 'ABSPATH' ) || exit;

class WPMVC_Preflight {

	/** Slugs renvoyés par type : au-delà, la détection de conflits est partielle. */
	const SLUG_CAP = 1500;

	/** Statuts d'une demande « any » : ni corbeille, ni auto-draft, ni révisions. */
	const STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	/**
	 * Page builders reconnus, par la meta qui les trahit.
	 *
	 * @var array<string,array{key:string,value:?string,label:string}>
	 */
	const BUILDERS = array(
		'elementor' => array(
			'key'   => '_elementor_data',
			'value' => null,
			'label' => 'Elementor',
		),
		'divi'      => array(
			'key'   => '_et_pb_use_builder',
			'value' => 'on',
			'label' => 'Divi',
		),
		'beaver'    => array(
			'key'   => '_fl_builder_enabled',
			'value' => '1',
			'label' => 'Beaver Builder',
		),
	);

	/**
	 * Analyse de CE site, pour les types demandés.
	 *
	 * @param string[] $types         Types de contenu concernés.
	 * @param string   $status        `any` ou un statut précis.
	 * @param bool     $include_slugs Joindre les slugs (pour la détection de conflits
	 *                                par l'autre site).
	 * @return array<string,mixed>
	 */
	public static function analyze_site( array $types, string $status = 'any', bool $include_slugs = false ): array {
		$types    = self::existing_types( $types );
		$statuses = self::statuses( $status );

		$out = array(
			'site'          => untrailingslashit( home_url() ),
			'counts'        => array(),
			'media'         => self::count_media(),
			'comments'      => self::count_comments( $types, $statuses ),
			'builders'      => self::count_builders( $types, $statuses ),
			'reusable_refs' => self::count_reusable_refs( $types, $statuses ),
			'types'         => self::describe_types(),
			'unexposed'     => self::unexposed( $types ),
			'builders_here' => self::builders_available(),
		);

		foreach ( $types as $type ) {
			$out['counts'][ $type ] = self::count_type( $type, $statuses );
		}

		if ( $include_slugs ) {
			$out['slugs']           = array();
			$out['slugs_truncated'] = array();
			foreach ( $types as $type ) {
				$slugs                           = self::slugs_of( $type, $statuses );
				$out['slugs'][ $type ]           = $slugs['slugs'];
				$out['slugs_truncated'][ $type ] = $slugs['truncated'];
			}
		}

		return $out;
	}

	/**
	 * Parmi les slugs proposés par l'AUTRE site, ceux qui existent déjà ici.
	 *
	 * @param array<string,string[]> $slugs_by_type Type => slugs.
	 * @return array<string,array{count:int,samples:string[],type_missing:bool}>
	 */
	public static function conflicts( array $slugs_by_type ): array {
		global $wpdb;
		$out = array();
		foreach ( $slugs_by_type as $type => $slugs ) {
			$type  = sanitize_key( (string) $type );
			$slugs = array_values( array_unique( array_filter( array_map( 'sanitize_title', (array) $slugs ) ) ) );
			if ( '' === $type || ! $slugs ) {
				continue;
			}
			if ( ! post_type_exists( $type ) ) {
				$out[ $type ] = array(
					'count'        => 0,
					'samples'      => array(),
					'type_missing' => true,
				);
				continue;
			}
			$found = array();
			foreach ( array_chunk( $slugs, 200 ) as $chunk ) {
				$ph = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above, read-only.
				$rows = $wpdb->get_col( $wpdb->prepare( "SELECT post_name FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'trash' AND post_name IN ($ph)", array_merge( array( $type ), $chunk ) ) );
				foreach ( (array) $rows as $name ) {
					$found[ (string) $name ] = true;
				}
			}
			$out[ $type ] = array(
				'count'        => count( $found ),
				'samples'      => array_slice( array_keys( $found ), 0, 5 ),
				'type_missing' => false,
			);
		}
		return $out;
	}

	/**
	 * Analyse d'un fichier d'export AVANT son import (Lite) : ce qu'il contient, et
	 * ce que l'import — qui n'écrase jamais, il AJOUTE — ferait sur ce site.
	 *
	 * @param array<string,mixed> $data Charge décodée du fichier.
	 * @return array<string,mixed>
	 */
	public static function analyze_export( array $data ): array {
		$items = isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array();

		$counts   = array();
		$builders = array();
		$slugs    = array();
		$taxes    = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$type            = sanitize_key( (string) ( $item['type'] ?? 'post' ) );
			$counts[ $type ] = ( $counts[ $type ] ?? 0 ) + 1;
			if ( ! empty( $item['slug'] ) ) {
				$slugs[ $type ][] = (string) $item['slug'];
			}
			$meta = isset( $item['meta'] ) && is_array( $item['meta'] ) ? $item['meta'] : array();
			foreach ( self::BUILDERS as $id => $b ) {
				if ( ! array_key_exists( $b['key'], $meta ) ) {
					continue;
				}
				if ( null !== $b['value'] ) {
					$first = is_array( $meta[ $b['key'] ] ) ? ( $meta[ $b['key'] ][0] ?? '' ) : $meta[ $b['key'] ];
					if ( (string) $first !== $b['value'] ) {
						continue;
					}
				}
				$builders[ $id ] = ( $builders[ $id ] ?? 0 ) + 1;
			}
			foreach ( array_keys( (array) ( $item['terms'] ?? array() ) ) as $tax ) {
				$taxes[ sanitize_key( (string) $tax ) ] = true;
			}
		}
		// Structure des taxonomies : une LISTE de termes `{taxonomy, slug, name…}`
		// (WPMVC_Portable::export_taxonomies()), jamais un tableau indexé par
		// taxonomie — en lire les clés signalait « 0, 1, 2… » comme absentes.
		foreach ( (array) ( $data['taxonomies'] ?? array() ) as $entry ) {
			if ( is_array( $entry ) && ! empty( $entry['taxonomy'] ) ) {
				$taxes[ sanitize_key( (string) $entry['taxonomy'] ) ] = true;
			}
		}

		$missing_types = array();
		foreach ( array_keys( $counts ) as $type ) {
			if ( ! post_type_exists( $type ) ) {
				$missing_types[] = $type;
			}
		}
		$missing_taxes = array();
		foreach ( array_keys( $taxes ) as $tax ) {
			if ( '' !== $tax && ! taxonomy_exists( $tax ) ) {
				$missing_taxes[] = $tax;
			}
		}

		return array(
			'source'        => (string) ( $data['source_url'] ?? '' ),
			'counts'        => $counts,
			'builders'      => $builders,
			'blocks'        => isset( $data['blocks'] ) && is_array( $data['blocks'] ) ? count( $data['blocks'] ) : 0,
			'conflicts'     => self::conflicts( $slugs ),
			'missing_types' => $missing_types,
			'missing_taxes' => $missing_taxes,
			'builders_here' => self::builders_available(),
		);
	}

	/**
	 * Ce que l'analyse d'un fichier DIT, en phrases : le rapport que lit l'humain.
	 *
	 * Chaque ligne est `info` (ce qui sera fait), `warn` (ce qui mérite un coup
	 * d'œil avant de cliquer) ou `ok`. Rien ne bloque : le rapport informe, la
	 * décision reste à l'utilisateur.
	 *
	 * @param array<string,mixed> $a Résultat de analyze_export().
	 * @return array<int,array{level:string,text:string}>
	 */
	public static function export_findings( array $a ): array {
		$out = array();

		$parts = array();
		foreach ( (array) $a['counts'] as $type => $n ) {
			$parts[] = sprintf( '%d %s', $n, self::type_label( (string) $type ) );
		}
		if ( $parts ) {
			$out[] = array(
				'level' => 'info',
				/* translators: %s: list such as "12 Posts, 3 Pages". */
				'text'  => sprintf( __( 'The file contains %s.', 'wpmove-migration-connector' ), implode( ', ', $parts ) ),
			);
		}
		if ( ! empty( $a['blocks'] ) ) {
			$out[] = array(
				'level' => 'info',
				/* translators: %d: number of reusable blocks. */
				'text'  => sprintf( _n( '%d reusable block will be created, and the contents that use it re-linked to it.', '%d reusable blocks will be created, and the contents that use them re-linked to them.', (int) $a['blocks'], 'wpmove-migration-connector' ), (int) $a['blocks'] ),
			);
		}

		$dups = 0;
		foreach ( (array) $a['conflicts'] as $c ) {
			$dups += (int) $c['count'];
		}
		if ( $dups > 0 ) {
			$samples = array();
			foreach ( (array) $a['conflicts'] as $c ) {
				$samples = array_merge( $samples, (array) $c['samples'] );
			}
			$out[] = array(
				'level' => 'warn',
				/* translators: 1: number of contents, 2: example addresses. */
				'text'  => sprintf( _n( '%1$d item has the same address as content already on this site (%2$s). The import only adds: it will be created again as a duplicate.', '%1$d items have the same address as content already on this site (%2$s). The import only adds: they will be created again as duplicates.', $dups, 'wpmove-migration-connector' ), $dups, implode( ', ', array_slice( $samples, 0, 3 ) ) ),
			);
		}
		if ( ! empty( $a['missing_types'] ) ) {
			$out[] = array(
				'level' => 'warn',
				/* translators: %s: list of content type slugs. */
				'text'  => sprintf( __( 'Content type(s) not registered on this site: %s. Their items will be imported as ordinary posts.', 'wpmove-migration-connector' ), implode( ', ', (array) $a['missing_types'] ) ),
			);
		}
		if ( ! empty( $a['missing_taxes'] ) ) {
			$out[] = array(
				'level' => 'warn',
				/* translators: %s: list of taxonomy slugs. */
				'text'  => sprintf( __( 'Taxonomy not registered on this site: %s. Its terms will not be assigned.', 'wpmove-migration-connector' ), implode( ', ', (array) $a['missing_taxes'] ) ),
			);
		}
		foreach ( (array) $a['builders'] as $id => $n ) {
			$label = self::BUILDERS[ $id ]['label'] ?? $id;
			if ( empty( $a['builders_here'][ $id ] ) ) {
				$out[] = array(
					'level' => 'warn',
					/* translators: 1: number of contents, 2: page builder name. */
					'text'  => sprintf( __( '%1$d item(s) are built with %2$s, which is not active on this site: the layout will be imported but not displayed until it is.', 'wpmove-migration-connector' ), (int) $n, $label ),
				);
			} else {
				$out[] = array(
					'level' => 'ok',
					/* translators: 1: number of contents, 2: page builder name. */
					'text'  => sprintf( __( '%1$d item(s) are built with %2$s — active here, their layout will be kept.', 'wpmove-migration-connector' ), (int) $n, $label ),
				);
			}
		}
		if ( 0 === $dups && empty( $a['missing_types'] ) && empty( $a['missing_taxes'] ) ) {
			$out[] = array(
				'level' => 'ok',
				'text'  => __( 'No conflict detected with the content already on this site.', 'wpmove-migration-connector' ),
			);
		}
		return $out;
	}

	/**
	 * Libellé lisible d'un type, ou son slug s'il n'existe pas ici.
	 */
	public static function type_label( string $type ): string {
		$obj = get_post_type_object( $type );
		return $obj ? (string) $obj->label : $type;
	}

	/**
	 * Quels builders ce site sait-il rendre ? Un layout Elementor importé sur un
	 * site où Elementor n'est pas ACTIF est perdu sans un mot (piège n°3 de
	 * CLAUDE.md § Connector — `is-installed` ne dit pas « actif »).
	 *
	 * @return array<string,bool>
	 */
	public static function builders_available(): array {
		return array(
			'elementor' => defined( 'ELEMENTOR_VERSION' ),
			'divi'      => defined( 'ET_BUILDER_VERSION' ) || 'Divi' === get_template() || function_exists( 'et_setup_theme' ),
			'beaver'    => class_exists( 'FLBuilder' ),
		);
	}

	/**
	 * Types réels du site, avec ce qui décide s'ils sont lisibles par REST.
	 *
	 * @return array<string,array{label:string,show_in_rest:bool,rest_base:string}>
	 */
	public static function describe_types(): array {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			$out[ $type->name ] = array(
				'label'        => (string) $type->label,
				'show_in_rest' => ! empty( $type->show_in_rest ),
				'rest_base'    => (string) ( $type->rest_base ?: $type->name ),
			);
		}
		return $out;
	}

	/**
	 * Types et taxonomies publics sans `show_in_rest`, et dont la migration par
	 * REST est donc impossible sans l'opt-in de WPMVC_Rest_Exposure.
	 *
	 * @param string[] $selected Types choisis : une taxonomie n'est signalée que
	 *                           si elle s'applique à l'un d'eux.
	 * @return array{post_types:string[],taxonomies:string[]}
	 */
	private static function unexposed( array $selected ): array {
		$out = array(
			'post_types' => array(),
			'taxonomies' => array(),
		);
		if ( ! class_exists( 'WPMVC_Rest_Exposure' ) ) {
			return $out;
		}
		foreach ( array_keys( WPMVC_Rest_Exposure::discover_post_types() ) as $type ) {
			// Déjà coché = exposé (le filtre s'applique à l'enregistrement) : plus un
			// problème, même si la carte le garde listé pour pouvoir le décocher.
			if ( ! in_array( $type, WPMVC_Rest_Exposure::get_opted_in_types(), true ) ) {
				$out['post_types'][] = $type;
			}
		}
		foreach ( WPMVC_Rest_Exposure::discover() as $tax ) {
			if ( in_array( $tax['name'], WPMVC_Rest_Exposure::get_opted_in(), true ) ) {
				continue;
			}
			if ( array_intersect( (array) $tax['object_type'], $selected ) ) {
				$out['taxonomies'][] = $tax['name'];
			}
		}
		return $out;
	}

	/**
	 * @param string[] $types Types demandés.
	 * @return string[] Ceux qui existent ici.
	 */
	private static function existing_types( array $types ): array {
		$out = array();
		foreach ( $types as $type ) {
			$type = sanitize_key( (string) $type );
			if ( '' !== $type && 'attachment' !== $type && post_type_exists( $type ) ) {
				$out[ $type ] = $type;
			}
		}
		return array_values( $out );
	}

	/**
	 * @return string[]
	 */
	private static function statuses( string $status ): array {
		$status = sanitize_key( $status );
		if ( '' === $status || 'any' === $status ) {
			return self::STATUSES;
		}
		return array( $status );
	}

	private static function count_type( string $type, array $statuses ): int {
		global $wpdb;
		$ph = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above, read-only.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ($ph)", array_merge( array( $type ), $statuses ) ) );
	}

	private static function count_media(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only count.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status = 'inherit'" );
	}

	/**
	 * @param string[] $types    Types concernés.
	 * @param string[] $statuses Statuts retenus.
	 */
	private static function count_comments( array $types, array $statuses ): int {
		global $wpdb;
		if ( ! $types ) {
			return 0;
		}
		$tph = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$sph = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		// Approuvés et en attente seulement : ce que la migration transporte (spam et corbeille restent).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above, read-only.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} c INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE c.comment_approved IN ('0','1') AND c.comment_type IN ('comment','') AND p.post_type IN ($tph) AND p.post_status IN ($sph)", array_merge( $types, $statuses ) ) );
	}

	/**
	 * @param string[] $types    Types concernés.
	 * @param string[] $statuses Statuts retenus.
	 * @return array<string,int>
	 */
	private static function count_builders( array $types, array $statuses ): array {
		global $wpdb;
		$out = array();
		if ( ! $types ) {
			return $out;
		}
		$tph = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$sph = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		foreach ( self::BUILDERS as $id => $b ) {
			$sql  = "SELECT COUNT(DISTINCT pm.post_id) FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_type IN ($tph) AND p.post_status IN ($sph)";
			$args = array_merge( array( $b['key'] ), $types, $statuses );
			if ( null !== $b['value'] ) {
				$sql   .= ' AND pm.meta_value = %s';
				$args[] = $b['value'];
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above, read-only.
			$n = (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
			if ( $n > 0 ) {
				$out[ $id ] = $n;
			}
		}
		return $out;
	}

	/**
	 * Contenus qui référencent un bloc réutilisable (`<!-- wp:block {"ref":N} -->`).
	 *
	 * @param string[] $types    Types concernés.
	 * @param string[] $statuses Statuts retenus.
	 */
	private static function count_reusable_refs( array $types, array $statuses ): int {
		global $wpdb;
		if ( ! $types ) {
			return 0;
		}
		$tph  = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$sph  = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$like = '%' . $wpdb->esc_like( '<!-- wp:block {"ref":' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders built above, read-only.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_content LIKE %s AND post_type IN ($tph) AND post_status IN ($sph)", array_merge( array( $like ), $types, $statuses ) ) );
	}

	/**
	 * @param string[] $statuses Statuts retenus.
	 * @return array{slugs:string[],truncated:bool}
	 */
	private static function slugs_of( string $type, array $statuses ): array {
		global $wpdb;
		$ph = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders built above, read-only.
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT post_name FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ($ph) AND post_name <> '' ORDER BY ID ASC LIMIT %d", array_merge( array( $type ), $statuses, array( self::SLUG_CAP + 1 ) ) ) );
		$rows = array_map( 'strval', (array) $rows );
		return array(
			'slugs'     => array_slice( $rows, 0, self::SLUG_CAP ),
			'truncated' => count( $rows ) > self::SLUG_CAP,
		);
	}

	/**
	 * Rapport pré-import d'un fichier d'export : ce qu'il contient et ce que
	 * l'import ferait ICI. Partagé par l'écran (AJAX) et `wp wpmove import --dry-run`.
	 *
	 * @param array<string,mixed> $data        Fichier décodé.
	 * @param bool                $keep_admins Case « Garder le rôle administrateur » (auteurs).
	 * @return array<int,array{level:string,text:string}>
	 */
	public static function file_findings( array $data, bool $keep_admins = false ): array {
		$findings = self::export_findings( self::analyze_export( $data ) );
		if ( ! empty( $data['settings']['values'] ) ) {
			$title      = (string) ( $data['settings']['values']['title'] ?? '' );
			$home       = (string) ( $data['settings']['refs']['page_on_front']['title'] ?? '' );
			$findings[] = array(
				'level' => 'info',
				'text'  => '' !== $home
					/* translators: 1: site title in the file, 2: homepage title in the file. */
					? sprintf( __( 'The file also carries the site settings of “%1$s” (homepage: “%2$s”). Tick “Site settings” below to apply them here — off by default.', 'wpmove-migration-connector' ), $title, $home )
					/* translators: %s: site title in the file. */
					: sprintf( __( 'The file also carries the site settings of “%s”. Tick “Site settings” below to apply them here — off by default.', 'wpmove-migration-connector' ), $title ),
			);
		}
		$menus = isset( $data['menus'] ) && is_array( $data['menus'] ) ? $data['menus'] : array();
		$n_nav = count( (array) ( $menus['navigations'] ?? array() ) );
		$n_cls = count( (array) ( $menus['classic'] ?? array() ) );
		if ( $n_nav + $n_cls > 0 ) {
			$findings[] = array(
				'level' => 'info',
				/* translators: 1: number of navigation menus, 2: number of classic menus. */
				'text'  => sprintf( __( 'The file also carries %1$d navigation menu(s) and %2$d classic menu(s). Tick “Menus” below to import them — off by default.', 'wpmove-migration-connector' ), $n_nav, $n_cls ),
			);
		}
		// Widgets (lot D4) : ce que le fichier porte, puis le même plan que l'import, sur CE site.
		$wgt = isset( $data['widgets'] ) && is_array( $data['widgets'] ) ? $data['widgets'] : array();
		if ( ! empty( $wgt['zones'] ) && class_exists( 'WPMVC_Widgets' ) ) {
			$findings[] = array(
				'level' => 'info',
				/* translators: 1: number of widgets, 2: number of widget areas. */
				'text'  => sprintf( __( 'The file also carries %1$d widget(s) in %2$d widget area(s). Tick “Widgets” below to import them — off by default.', 'wpmove-migration-connector' ), count( (array) ( $wgt['widgets'] ?? array() ) ), count( (array) $wgt['zones'] ) ),
			);
			WPMVC_Widgets::preflight_findings(
				null,
				WPMVC_Rest::local(),
				static function ( string $level, string $text ) use ( &$findings ): void {
					$findings[] = array(
						'level' => $level,
						'text'  => $text,
					);
				},
				$wgt
			);
		}

		// WooCommerce (lot W3) : le même diagnostic que pull et push, la source
		// étant l'instantané du fichier. Un fichier ne transporte aucun fichier.
		$has_products = false;
		foreach ( (array) ( $data['items'] ?? array() ) as $item ) {
			if ( 'product' === ( $item['type'] ?? '' ) ) {
				$has_products = true;
				break;
			}
		}
		if ( $has_products && ! empty( $data['woo'] ) && class_exists( 'WPMVC_Woo' ) && class_exists( 'WPMVC_Woo_File_Client' ) ) {
			$findings   = array_merge( $findings, WPMVC_Woo::preflight( new WPMVC_Woo_File_Client( (array) $data['woo'] ), new WPMVC_Woo_Client(), true, true ) );
			$findings[] = array(
				'level' => 'info',
				'text'  => __( 'Product images and downloadable files are not inside the file: they are used if this site\'s media library already holds them (same path under uploads/), otherwise they are left out and the import log says so.', 'wpmove-migration-connector' ),
			);
		} elseif ( $has_products && empty( $data['woo'] ) ) {
			$findings[] = array(
				'level' => 'warn',
				'text'  => WPMVC_Meta::WOO_NOTICE,
			);
		}

		// Auteurs (lot A2) : le fichier porte leurs comptes s'il a été exporté avec
		// l'option ; même lecture que pull et push, les comptes cherchés sur CE site.
		$authors = isset( $data['authors'] ) && is_array( $data['authors'] ) ? $data['authors'] : array();
		if ( $authors && class_exists( 'WPMVC_Authors' ) ) {
			$findings[] = array(
				'level' => 'info',
				/* translators: %d: number of authors in the file. */
				'text'  => sprintf( __( 'The file also carries %d author(s) of its contents. Tick “Keep the authors” below to give each imported item its author — off by default.', 'wpmove-migration-connector' ), count( $authors ) ),
			);
			$findings   = array_merge( $findings, self::authors_findings( array_values( $authors ), new WPMVC_Authors( WPMVC_Authors::local_rest(), $keep_admins ), $keep_admins, false ) );
		}
		return $findings;
	}

	/**
	 * Auteurs dans l'analyse (lots A1 et A2) : retrouvés sur la cible, à créer, et
	 * les administrateurs à créer NOMMÉS — la ligne `authors_admins` fait apparaître
	 * la case « Garder le rôle administrateur ». Même lecture en push, en pull et à
	 * l'import d'un fichier ; rien n'est créé (WPMVC_Authors::preview()).
	 *
	 * @param array[]       $refs           Comptes de la source, forme portable de WPMVC_Authors.
	 * @param WPMVC_Authors $authors        Résolveur branché sur les comptes de la cible.
	 * @param bool          $keep_admins    Case « Garder le rôle administrateur ».
	 * @param bool          $published_only Les comptes viennent de `has_published_posts` (un
	 *                                      auteur de brouillons seulement n'y est pas).
	 * @return array<int,array{level:string,text:string,action?:string}>
	 */
	public static function authors_findings( array $refs, WPMVC_Authors $authors, bool $keep_admins, bool $published_only ): array {
		$found  = 0;
		$create = 0;
		$admins = array();
		foreach ( $refs as $ref ) {
			$ref = (array) $ref;
			$p   = $authors->preview( $ref );
			if ( 'lookup_failed' === $p['status'] ) {
				return array(
					array(
						'level' => 'warn',
						'text'  => __( 'Authors: the accounts of the target cannot be searched (an administrator account is required there) — contents will stay under the migrating account.', 'wpmove-migration-connector' ),
					),
				);
			}
			if ( 'found' === $p['status'] ) {
				++$found;
			} elseif ( 'create' === $p['status'] ) {
				++$create;
				if ( '' !== $p['note'] ) {
					// « Nom (adresse) » : des chevrons seraient pris pour une balise et retirés.
					$admins[] = (string) ( $ref['name'] ?? '' ) . ' (' . (string) ( $ref['email'] ?? '' ) . ')';
				}
			}
		}
		/* translators: 1: authors found on the target, 2: authors to create. */
		$text = sprintf( __( 'Authors of the migrated content: %1$d already on the target (matched by email), %2$d to create there — no email is sent to them.', 'wpmove-migration-connector' ), $found, $create );
		if ( $published_only ) {
			$text .= ' ' . __( 'Authors of drafts only are matched during the migration.', 'wpmove-migration-connector' );
		}
		$rows = array(
			array(
				'level' => 'info',
				'text'  => $text,
			),
		);
		if ( $admins ) {
			$rows[] = array(
				'level'  => 'warn',
				'text'   => $keep_admins
					/* translators: %s: names and emails. */
					? sprintf( __( 'Administrators of the source who will be created as ADMINISTRATORS of the target: %s.', 'wpmove-migration-connector' ), implode( ', ', $admins ) )
					/* translators: %s: names and emails. */
					: sprintf( __( 'Administrators of the source who will be created as editors (tick "Keep the administrator role" to make them administrators): %s.', 'wpmove-migration-connector' ), implode( ', ', $admins ) ),
				'action' => 'authors_admins',
			);
		}
		return $rows;
	}
}
