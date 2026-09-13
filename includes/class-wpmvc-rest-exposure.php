<?php
/**
 * Expose une taxonomie manquant `show_in_rest` — en opt-in, jamais automatique.
 *
 * Une taxonomie personnalisée non enregistrée avec `show_in_rest => true` par le
 * plugin/thème qui la déclare est invisible en migration directe (SaaS) et en
 * pull/push (Premium, `WPMVC_Source_Local` filtre sur `$tax->show_in_rest`). Le
 * mode fichier (`WPMVC_Portable`) n'est pas concerné : il lit les taxonomies via
 * `get_object_taxonomies()`, sans passer par REST.
 *
 * Forcer `show_in_rest` rend les termes de la taxonomie lisibles via l'API REST
 * PUBLIQUE du site — pas seulement par WPMove. C'est pourquoi ce filtre ne
 * s'applique JAMAIS globalement : seules les taxonomies explicitement cochées
 * par le propriétaire du site dans l'admin du connector sont concernées.
 *
 * @package WPMoveConnector
 */

defined( 'ABSPATH' ) || exit;

class WPMVC_Rest_Exposure {

	const OPTION = 'wpmvc_rest_exposed_taxonomies';

	public function __construct() {
		add_filter( 'register_taxonomy_args', array( $this, 'force_show_in_rest' ), 10, 2 );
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
		$found = array();
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $tax ) {
			if ( ! empty( $tax->show_in_rest ) || ! empty( $tax->_builtin ) ) {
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
	 * Taxonomies que le propriétaire du site a explicitement choisi d'exposer.
	 *
	 * @return string[]
	 */
	public static function get_opted_in(): array {
		return (array) get_option( self::OPTION, array() );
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
}
