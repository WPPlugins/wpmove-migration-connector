<?php
/**
 * Expose une taxonomie ou un type de contenu manquant `show_in_rest` — en
 * opt-in, jamais automatique.
 *
 * Une taxonomie ou un CPT non enregistré avec `show_in_rest => true` par le
 * plugin/thème qui le déclare est invisible pour le site qui le LIT par REST :
 * la source en migration directe (SaaS) et en pull, la cible en push (elle crée
 * les contenus et les termes par `/wp/v2/{rest_base}`). Le mode fichier
 * (`WPMVC_Portable`) n'est pas concerné : il lit tout en base.
 *
 * Forcer `show_in_rest` rend les contenus / les termes lisibles via l'API REST
 * PUBLIQUE du site — pas seulement par WPMove. C'est pourquoi ces filtres ne
 * s'appliquent JAMAIS globalement : seuls les éléments explicitement cochés par
 * le propriétaire du site dans l'admin du connector sont concernés.
 *
 * @package WPMoveConnector
 */

defined( 'ABSPATH' ) || exit;

class WPMVC_Rest_Exposure {

	const OPTION       = 'wpmvc_rest_exposed_taxonomies';
	const OPTION_TYPES = 'wpmvc_rest_exposed_post_types';

	public function __construct() {
		add_filter( 'register_taxonomy_args', array( $this, 'force_show_in_rest' ), 10, 2 );
		add_filter( 'register_post_type_args', array( $this, 'force_show_in_rest_type' ), 10, 2 );
	}

	/**
	 * Taxonomies publiques et NON natives de ce site qui n'ont pas `show_in_rest`
	 * — candidates à l'opt-in. `_builtin` écarte les taxonomies du cœur
	 * (`post_format` notamment : `public => true` mais volontairement sans route
	 * REST — ce n'est pas un oubli à corriger, constaté à l'exécution le
	 * 2026-09-13). Sans ce filtre, `public => true` seul les faisait apparaître
	 * comme si un plugin tiers les avait mal configurées.
	 *
	 * @return array<string, array{name: string, label: string, object_type: string[]}>
	 */
	public static function discover(): array {
		$found    = array();
		$opted_in = self::get_opted_in();
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
			// 🔴 Une taxonomie déjà cochée a `show_in_rest` à true PAR NOTRE
			// filtre : sans cette exception elle disparaîtrait de la liste dès
			// l'enregistrement suivant, et rien ne permettrait plus de la décocher
			// (vécu au premier test : la carte se vidait après « Save »).
			if ( ! empty( $tax->_builtin ) || ( ! empty( $tax->show_in_rest ) && ! in_array( $tax->name, $opted_in, true ) ) ) {
				continue;
			}
			$found[ $tax->name ] = array(
				'name'        => $tax->name,
				'label'       => (string) $tax->label,
				'object_type' => (array) $tax->object_type,
			);
		}
		return $found;
	}

	/**
	 * Même chose pour les types de contenu : publics, non natifs, sans
	 * `show_in_rest`. `attachment`, `page`, `post` sont `_builtin` ; les types
	 * internes (`wp_block`, `nav_menu_item`…) ne sont pas `public`.
	 *
	 * @return array<string, array{name: string, label: string}>
	 */
	public static function discover_post_types(): array {
		$found    = array();
		$opted_in = self::get_opted_in_types();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			// Même exception que discover() : un type déjà coché reste listé.
			if ( ! empty( $type->_builtin ) || ( ! empty( $type->show_in_rest ) && ! in_array( $type->name, $opted_in, true ) ) ) {
				continue;
			}
			$found[ $type->name ] = array(
				'name'  => $type->name,
				'label' => (string) $type->label,
			);
		}
		return $found;
	}

	/**
	 * Taxonomies que le propriétaire du site a explicitement choisi d'exposer.
	 *
	 * @return string[]
	 */
	public static function get_opted_in(): array {
		return (array) get_option( self::OPTION, array() );
	}

	/**
	 * @return string[]
	 */
	public static function get_opted_in_types(): array {
		return (array) get_option( self::OPTION_TYPES, array() );
	}

	/**
	 * Persiste la sélection. Un slug qui ne correspond plus à aucune taxonomie
	 * enregistrée (extension désactivée depuis) est silencieusement écarté plutôt
	 * que traîné indéfiniment dans l'option.
	 *
	 * @param string[] $slugs Slugs de taxonomies cochées côté admin.
	 */
	public static function save_opted_in( array $slugs ): void {
		$sanitized = array_values(
			array_filter(
				array_map( 'sanitize_key', $slugs ),
				static function ( $slug ) {
					return taxonomy_exists( $slug );
				}
			)
		);
		update_option( self::OPTION, $sanitized, false );
	}

	/**
	 * @param string[] $slugs Slugs de types de contenu cochés côté admin.
	 */
	public static function save_opted_in_types( array $slugs ): void {
		$sanitized = array_values(
			array_filter(
				array_map( 'sanitize_key', $slugs ),
				static function ( $slug ) {
					return post_type_exists( $slug );
				}
			)
		);
		update_option( self::OPTION_TYPES, $sanitized, false );
	}

	/**
	 * `register_taxonomy_args` : ne touche QUE `show_in_rest`, et seulement pour
	 * une taxonomie explicitement opt-in. `rest_base`/`rest_controller_class` se
	 * déduisent d'eux-mêmes de `show_in_rest` à l'enregistrement REST — inutile de
	 * les fixer à la main.
	 *
	 * @param array<string, mixed> $args     Arguments de `register_taxonomy()`.
	 * @param string               $taxonomy Nom de la taxonomie en cours d'enregistrement.
	 * @return array<string, mixed>
	 */
	public function force_show_in_rest( array $args, string $taxonomy ): array {
		if ( in_array( $taxonomy, self::get_opted_in(), true ) ) {
			$args['show_in_rest'] = true;
		}
		return $args;
	}

	/**
	 * `register_post_type_args` : pendant exact pour les types de contenu. Le
	 * cœur déduit `rest_base` (= nom) et le contrôleur par défaut ; un type
	 * ainsi exposé apparaît dans `/wp/v2/types` et gagne sa route de collection.
	 *
	 * @param array<string, mixed> $args      Arguments de `register_post_type()`.
	 * @param string               $post_type Nom du type en cours d'enregistrement.
	 * @return array<string, mixed>
	 */
	public function force_show_in_rest_type( array $args, string $post_type ): array {
		if ( in_array( $post_type, self::get_opted_in_types(), true ) ) {
			$args['show_in_rest'] = true;
		}
		return $args;
	}
}
