<?php
/**
 * Collecte et application des métadonnées de post.
 *
 * Étape intermédiaire avant l'endpoint récepteur (lot A) : jusqu'ici le Premium
 * ne transférait AUCUNE meta, ce qui le rendait moins fidèle que le SaaS direct.
 * Ce helper lui donne au minimum la parité — les meta que l'API REST accepte —
 * et servira de socle au récepteur complet.
 *
 * @package WPMoveConnector
 */

defined( 'ABSPATH' ) || exit;

class WPMVC_Meta {

	/**
	 * Clés à ne jamais transférer.
	 *
	 * Méthode retenue (détail : todo-features/feature-full-meta-migration.md) :
	 * on raisonne sur la VALEUR, pas sur le nom de la clé. Est exclu ce qui
	 * désigne quelque chose n'existant que sur la source.
	 *
	 * ⚠️ Surtout PAS d'heuristique « tout ce qui commence par _ » : elle perdrait
	 * les meta SEO (`_seopress_*`, `_yoast_*`) et Elementor (`_elementor_data`),
	 * qui sont précisément ce qu'on veut transférer.
	 */
	/**
	 * Types de champs ACF dont la VALEUR est une référence (ID d'attachement, de
	 * post, de terme, d'utilisateur) et non une donnée autonome.
	 *
	 * Un ID ne veut rien dire hors de sa base : recopié tel quel, il désigne un
	 * tout autre objet sur la cible. Tant que la résolution (lot G1) n'existe pas,
	 * ces champs sont exclus — mieux vaut une donnée absente qu'une donnée fausse.
	 */
	private const ACF_REFERENCE_TYPES = array(
		'image',
		'file',
		'gallery',
		'relationship',
		'post_object',
		'page_link',
		'taxonomy',
		'user',
	);

	/**
	 * Sous-ensemble des types de référence dont la valeur pointe vers un MÉDIA.
	 *
	 * Ceux-là seuls sont récupérables sans mapping persistant : un média a une URL,
	 * et une URL suffit à le retrouver ou à le re-téléverser sur la cible. Les
	 * autres types de référence (post, terme, utilisateur) n'ont pas d'équivalent
	 * et restent exclus — c'est le lot G2.
	 */
	private const ACF_MEDIA_TYPES = array( 'image', 'file', 'gallery' );

	/**
	 * Ligne de journal, une fois par run, dès qu'un produit WooCommerce est migré.
	 * Ce que WPMove ne transporte pas encore se dit, sinon la boutique paraît
	 * migrée alors que ses produits ne le sont qu'en partie.
	 */
	public const WOO_NOTICE = 'WooCommerce products are migrated only in part: variations, global attributes, gallery, linked products (upsells, cross-sells, grouped) and reviews do not carry over yet, and a direct migration also loses the product type (every product arrives as simple). Check the products on the target before relying on the shop.';

	private const EXCLUDED = array(
		// Verrous et attribution : pointent vers des ID utilisateur de la SOURCE.
		'_edit_lock',
		'_edit_last',
		// Fichier et miniatures : décrivent le média tel qu'il existe sur la
		// SOURCE. La cible ré-uploade et régénère les siennes ; écraser ces
		// clés casserait le média après l'avoir correctement transféré.
		'_wp_attached_file',
		'_wp_attachment_metadata',
		'_wp_attachment_backup_sizes',
		// Redirections d'anciens permaliens : sans objet sur la cible.
		'_wp_old_slug',
		// Provenance posée par WPMove sur un contenu migré (WPMVC_Receiver::ORIGIN_KEY) :
		// propre à CE site, jamais transportée vers un autre.
		'_wpmove_origin',
		'_wp_old_date',
		// État de corbeille.
		'_wp_trash_meta_status',
		'_wp_trash_meta_time',
		'_wp_desired_post_slug',
		// Références d'ID : traitées par le remapping (lot G), jamais copiées brutes.
		'_thumbnail_id',
		'_menu_item_object_id',
		'_menu_item_menu_item_parent',
		// WooCommerce : produits liés, enfants d'un produit groupé, galerie. Des ID
		// source qu'aucun chemin ne traduit encore : recopiés, ils désignaient sur
		// une cible peuplée D'AUTRES objets (mesuré). Absent plutôt que faux.
		'_upsell_ids',
		'_crosssell_ids',
		'_children',
		'_product_image_gallery',
		// File d'attente de pings, propre à la source.
		'_pingme',
		'_encloseme',
	);

	/**
	 * Une clé doit-elle être ignorée ?
	 *
	 * Le filtre permet d'ajuster sans attendre une release — même approche que
	 * `wxr_export_skip_postmeta` du cœur de WordPress, qui n'exclut nativement
	 * qu'`_edit_lock` et délègue le reste.
	 */
	public static function is_excluded( string $key, int $post_id = 0 ): bool {
		$skip = in_array( $key, self::EXCLUDED, true );
		if ( ! $skip && $post_id ) {
			$skip = self::is_acf_reference( $key, $post_id );
		}

		return (bool) apply_filters( 'wpmvc_skip_meta_key', $skip, $key, $post_id );
	}

	/**
	 * Toutes les meta d'un post, hors exclusions.
	 *
	 * Conserve la forme multi-valeurs de get_post_meta() : un tableau de valeurs
	 * par clé. Aplatir ici écraserait silencieusement les occurrences suivantes.
	 *
	 * @return array<string,array<int,mixed>>
	 */
	/**
	 * La clé est-elle un champ ACF porteur de référence — ou la clé compagne d'un
	 * tel champ ?
	 *
	 * ACF stocke la valeur sous `ma_cle` et, à côté, `_ma_cle` = clé du champ
	 * (`field_xxx`). C'est ce compagnon qui permet de retrouver la DÉFINITION, donc
	 * le type : impossible de le déduire du nom (`temoin_image` est arbitraire) ni
	 * de la valeur (`6` est indiscernable d'un prix).
	 *
	 * Détection fiable côté SOURCE, où ACF et le contenu coexistent ; côté
	 * récepteur elle est best-effort (la cible n'a pas encore les compagnons) —
	 * c'est de la défense en profondeur, pas la ligne principale.
	 */
	private static function is_acf_reference( string $key, int $post_id ): bool {
		if ( ! function_exists( 'acf_get_field' ) ) {
			return false;
		}
		// `_ma_cle` : on juge sur le champ qu'elle décrit, pour ne pas laisser un
		// compagnon orphelin désigner une valeur qu'on vient d'exclure.
		$value_key = '_' === substr( $key, 0, 1 ) ? substr( $key, 1 ) : $key;
		if ( '' === $value_key ) {
			return false;
		}

		$field_key = get_post_meta( $post_id, '_' . $value_key, true );
		if ( ! is_string( $field_key ) || 0 !== strpos( $field_key, 'field_' ) ) {
			return false;
		}

		$field = acf_get_field( $field_key );

		return is_array( $field )
			&& in_array( $field['type'] ?? '', self::ACF_REFERENCE_TYPES, true );
	}

	/**
	 * Champs ACF pointant vers un média, exprimés en URL plutôt qu'en ID.
	 *
	 * C'est le cœur du lot G1 : un ID ne survit pas au changement de base, une URL
	 * si. La conversion se fait ICI, côté source, où `wp_get_attachment_url()`
	 * répond — la cible n'a plus qu'à retrouver ou téléverser le fichier.
	 *
	 * @return array<string,array{urls:string[],multiple:bool,field_key:string}>
	 */
	public static function collect_references( int $post_id ): array {
		if ( ! function_exists( 'acf_get_field' ) ) {
			return array();
		}
		$refs = array();
		foreach ( get_post_meta( $post_id ) as $key => $values ) {
			$key = (string) $key;
			// On ne parcourt que les clés de valeur ; le compagnon `_ma_cle` est
			// réémis avec elles, jamais traité pour lui-même.
			if ( '_' === substr( $key, 0, 1 ) ) {
				continue;
			}
			$field_key = get_post_meta( $post_id, '_' . $key, true );
			if ( ! is_string( $field_key ) || 0 !== strpos( $field_key, 'field_' ) ) {
				continue;
			}
			$field = acf_get_field( $field_key );
			$type  = is_array( $field ) ? ( $field['type'] ?? '' ) : '';
			if ( ! in_array( $type, self::ACF_MEDIA_TYPES, true ) ) {
				continue;
			}

			$ids  = array_filter( array_map( 'absint', (array) maybe_unserialize( $values[0] ) ) );
			$urls = array();
			foreach ( $ids as $id ) {
				$url = wp_get_attachment_url( $id );
				if ( $url ) {
					$urls[] = $url;
				}
			}
			if ( $urls ) {
				$refs[ $key ] = array(
					// L'URL est la vérité pour une cible LOCALE (elle sideload).
					// L'ID source sert au SaaS, dont tout le pipeline média et la
					// table de correspondance sont indexés par ID : le lui faire
					// reconstruire depuis l'URL serait fragile et coûteux.
					'urls'      => $urls,
					'ids'       => array_values( $ids ),
					'multiple'  => 'gallery' === $type,
					'field_key' => $field_key,
				);
			}
		}
		return $refs;
	}

	public static function collect( int $post_id ): array {
		$out = array();
		foreach ( get_post_meta( $post_id ) as $key => $values ) {
			if ( self::is_excluded( (string) $key, $post_id ) ) {
				continue;
			}
			$out[ $key ] = array_map( 'maybe_unserialize', (array) $values );
		}
		return $out;
	}

	/**
	 * Applique des meta reçues sur un post local.
	 *
	 * ⚠️ La liste d'exclusion est REJOUÉE ici, et pas seulement à la collecte :
	 * côté cible, nous seuls savons quel fichier vient d'être uploadé et quelles
	 * miniatures ont été générées. Une règle de sécurité ne se délègue pas au
	 * correspondant — un pair plus ancien ou modifié pourrait envoyer n'importe quoi.
	 *
	 * @param array<string,mixed> $meta
	 */
	public static function apply( int $post_id, array $meta, bool $references_resolved = false ): int {
		$written = 0;
		foreach ( $meta as $key => $values ) {
			$key = (string) $key;
			// Une référence DÉJÀ résolue (lot G1) porte un ID valide sur CETTE base :
			// la rejeter comme « référence » la perdrait justement une fois traduite.
			// La liste EXCLUDED, elle, reste appliquée dans tous les cas.
			$excluded = $references_resolved
				? in_array( $key, self::EXCLUDED, true )
				: self::is_excluded( $key, $post_id );
			if ( '' === $key || $excluded ) {
				continue;
			}
			$values = array_values( (array) $values );
			// update_post_meta() remplace TOUTES les occurrences : pour une clé
			// multi-valeurs il faut purger puis ré-ajouter une à une.
			delete_post_meta( $post_id, $key );
			foreach ( $values as $value ) {
				// add_post_meta() applique wp_unslash() sur la valeur : sans wp_slash()
				// en amont, tout antislash est mangé au passage. Fatal pour du JSON
				// échappé — `_elementor_data` contient des `\uXXXX`, et « \u2014 »
				// arriverait en « u2014 », corrompant silencieusement la mise en page.
				add_post_meta( $post_id, $key, wp_slash( $value ) );
				++$written;
			}
		}
		return $written;
	}

	/**
	 * Met les meta en forme pour l'API REST d'un site distant.
	 *
	 * Le cœur n'accepte que les clés enregistrées `show_in_rest` et ignore
	 * silencieusement les autres (WP_REST_Meta_Fields::update_value() n'itère
	 * que sur les champs enregistrés) : on peut donc envoyer large sans erreur.
	 *
	 * Les champs `single => true` attendent une valeur scalaire, pas un tableau
	 * d'un élément — d'où l'aplatissement.
	 *
	 * @param array<string,mixed> $meta
	 * @return array<string,mixed>
	 */
	public static function for_rest( array $meta ): array {
		$out = array();
		foreach ( $meta as $key => $values ) {
			$values = array_values( (array) $values );
			if ( ! $values ) {
				continue;
			}
			$out[ $key ] = ( 1 === count( $values ) ) ? $values[0] : $values;
		}
		return $out;
	}
}
