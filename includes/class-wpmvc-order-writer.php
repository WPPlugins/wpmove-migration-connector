<?php
/**
 * Commandes WooCommerce (lot C2) : écriture d'une commande migrée sur CE site.
 *
 * Mesuré sur le banc (todo-features/feature-woo-orders.md § 2) : par `/wc/v3`, une
 * commande créée garde ses totaux mais perd ses dates (datée du jour), décompte le
 * stock une seconde fois, incrémente les codes promo, et envoie de vrais courriels
 * aux clients à chaque étape. Rien de tout ça ne se corrige après coup. D'où cette
 * écriture en PHP, servie par le récepteur (`POST /wpmvc/v1/orders`, SaaS et push) et
 * appelée directement en pull :
 *
 * - le statut est posé SANS transition (`set_object_read( false )` le temps de
 *   l'affecter) : aucune action `woocommerce_order_status_*`, donc ni courriel, ni
 *   stock réduit, ni compteur de code promo, ni ventes recomptées, ni note système
 *   « statut changé » ; les drapeaux correspondants sont posés à vrai pour qu'un
 *   changement de statut ultérieur ne recompte rien non plus ;
 * - courriels de WooCommerce coupés le temps de l'écriture, par précaution ;
 * - dates de création, de paiement et de fin posées telles qu'à la source ;
 * - totaux recopiés, jamais recalculés (taux et règles de la cible pourraient différer) ;
 * - produits retrouvés par UGS, puis par provenance, puis par slug ; variation par son
 *   UGS ou par ses attributs ; une ligne sans produit retrouvé garde nom et montants ;
 * - client lié par son adresse s'il a un compte ici ; un invité reste invité ;
 * - codes promo absents créés avec leurs compteurs de la source ; présents, laissés tels
 *   quels ;
 * - remboursements créés à leur date, SANS passerelle (aucun argent ne bouge) ;
 * - notes réécrites à leur date et avec leur visibilité, directement en commentaires
 *   (`add_order_note()` déclencherait le courriel « note ajoutée ») ;
 * - provenance `_wpmove_origin` : une relance retrouve la commande au lieu de la doubler ;
 *   ancien numéro gardé en méta `_wpmove_source_order_number`.
 *
 * Même fichier dans la Lite et le Premium.
 *
 * @package WPMoveConnector
 */

defined( 'ABSPATH' ) || exit;

class WPMVC_Order_Writer {

	/** Méta de l'ancien numéro de commande (factures, service client). */
	const NUMBER_KEY = '_wpmove_source_order_number';

	/**
	 * Dernière écriture de WPMove sur la commande (horodatage). Posée APRÈS l'enregistrement :
	 * `save_meta_data()` change lui-même la date de modification (mesuré, HPOS). Une date de
	 * modification au-delà de cette marque (+ SYNC_MARGIN) = commande modifiée sur ce site.
	 */
	const SYNCED_KEY = '_wpmove_synced_at';

	/** Marge de la garde « modifiée ici » : notre propre marque peut décaler la date d'une seconde. */
	const SYNC_MARGIN = 5;

	/** Champs d'adresse recopiés. */
	const ADDRESS_FIELDS = array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone' );

	/**
	 * Écrit une commande au format portable (voir WPMVC_Orders::build()).
	 *
	 * @return array{status:string,id:int,customer:string,unresolved:string[],coupons:string[],message:string}
	 *         status : created | found | error ; customer : linked | guest | missing.
	 */
	public static function write( array $o ): array {
		$out = array(
			'status'     => 'error',
			'id'         => 0,
			'customer'   => 'guest',
			'unresolved' => array(),
			'coupons'    => array(),
			'message'    => '',
		);
		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_orders' ) ) {
			$out['message'] = 'woocommerce_inactive';
			return $out;
		}
		$origin = WPMVC_Receiver::sanitize_origin( (string) ( $o['origin'] ?? '' ) );
		if ( '' === $origin ) {
			$out['message'] = 'missing_origin';
			return $out;
		}

		$existing = self::find_by_origin( $origin );
		if ( $existing ) {
			$out['id'] = $existing;
			// Mise à jour (option « mettre à jour ce qui est déjà migré », capacité
			// `orders.update`) : la commande est rendue identique à la source tant que ce
			// site n'y a pas touché. Sans l'option : laissée telle quelle.
			if ( empty( $o['update'] ) ) {
				$out['status'] = 'found';
				return $out;
			}
			return self::update( $existing, $o, $origin, $out );
		}
		// Quota de créations épuisé côté WPMove, mise à jour demandée : les commandes déjà
		// migrées passent encore, une nouvelle n'est PAS créée (et rien n'est écrit).
		if ( ! empty( $o['no_create'] ) ) {
			$out['status'] = 'not_created';
			return $out;
		}

		$mute = self::mute_emails();
		try {
			$order           = new WC_Order();
			$out['customer'] = self::set_customer( $order, $o );
			self::set_header( $order, $o );
			$out['unresolved'] = self::add_lines( $order, $o );
			// Codes promo APRÈS la préparation de la commande : une ligne qui échoue ne laisse
			// plus de code créé, avec ses compteurs, pour une commande qui n'existe pas.
			$out['coupons'] = self::ensure_coupons( (array) ( $o['coupons'] ?? array() ) );

			// Statut posé sans transition : aucun crochet de changement de statut.
			$status = self::status( (string) ( $o['status'] ?? 'pending' ) );
			$order->set_object_read( false );
			$order->set_status( $status );
			$order->set_object_read( true );
			foreach ( array( 'set_order_stock_reduced', 'set_recorded_sales', 'set_recorded_coupon_usage_counts' ) as $flag ) {
				if ( method_exists( $order, $flag ) ) {
					$order->$flag( true );
				}
			}
			$order->update_meta_data( WPMVC_Receiver::ORIGIN_KEY, $origin );
			if ( '' !== (string) ( $o['number'] ?? '' ) ) {
				$order->update_meta_data( self::NUMBER_KEY, sanitize_text_field( (string) $o['number'] ) );
			}
			$id = (int) $order->save();
			if ( ! $id ) {
				$out['message'] = 'save_failed';
				return $out;
			}

			self::add_refunds( $order, (array) ( $o['refunds'] ?? array() ), $origin );
			self::add_notes( $id, (array) ( $o['notes'] ?? array() ), $origin );
			// Droits de téléchargement : ouverts d'habitude au passage en « en cours » ou
			// « terminée », transition volontairement évitée ici.
			if ( in_array( $status, array( 'processing', 'completed' ), true ) && function_exists( 'wc_downloadable_product_permissions' ) ) {
				wc_downloadable_product_permissions( $id, true );
			}
			if ( function_exists( 'wc_delete_shop_order_transients' ) ) {
				wc_delete_shop_order_transients( $id );
			}
			self::mark_synced( $id );
			$out['status'] = 'created';
			$out['id']     = $id;
		} catch ( Throwable $e ) {
			// Throwable, pas Exception : une erreur de type (donnée inattendue de la source)
			// rendait un 500 sans message au lieu d'un échec propre (revue du 30/10).
			$out['message'] = $e->getMessage();
		} finally {
			$mute();
		}
		return $out;
	}

	/**
	 * Rend une commande déjà migrée identique à la source — sauf si ce site l'a modifiée depuis
	 * la dernière écriture de WPMove (status `kept`, rien n'est écrit). Mêmes garanties que la
	 * création : totaux recopiés, jamais recalculés ; statut posé SANS transition (ni courriel,
	 * ni stock, ni note système — mesuré, feature-woo-update.md § 1 ter) ; remboursements et
	 * notes ajoutés seulement s'ils manquent ; lignes réécrites seulement si elles diffèrent.
	 *
	 * @param array $out Réponse en cours (voir write()).
	 * @return array $out avec status : updated | found (rien à changer) | kept | error, et
	 *               `changes` : ce qui a été changé (header, customer, lines, status, refunds:N, notes:N).
	 */
	private static function update( int $id, array $o, string $origin, array $out ): array {
		$order = wc_get_order( $id );
		if ( ! $order ) {
			$out['message'] = 'order_not_loadable';
			return $out;
		}
		// Garde : modifiée sur CE site depuis notre dernière écriture → laissée telle quelle.
		// Une commande migrée avant cette marque n'en a pas : traitée comme non modifiée
		// (décision du 31/10 — la fonction commandes n'avait qu'un jour).
		$mark     = (int) $order->get_meta( self::SYNCED_KEY );
		$modified = $order->get_date_modified() ? $order->get_date_modified()->getTimestamp() : 0;
		if ( $mark && $modified > $mark + self::SYNC_MARGIN ) {
			$out['status'] = 'kept';
			return $out;
		}

		$changes = array();
		$mute    = self::mute_emails();
		try {
			if ( ! $order->get_customer_id() && 'linked' === self::set_customer( $order, $o ) ) {
				$changes[] = 'customer';
			}
			// Relevé avant / après, pas get_changes() : WooCommerce compare les dates en
			// objets, une date reposée à l'identique compterait comme un changement.
			$before = self::header_snapshot( $order );
			self::set_header( $order, $o );
			if ( self::header_snapshot( $order ) !== $before ) {
				$changes[] = 'header';
			}
			if ( self::lines_signature_of_order( $order ) !== self::lines_signature( $o ) ) {
				foreach ( array( 'line_item', 'shipping', 'fee', 'coupon', 'tax' ) as $type ) {
					foreach ( array_keys( $order->get_items( $type ) ) as $item_id ) {
						$order->remove_item( $item_id );
					}
				}
				$out['unresolved'] = self::add_lines( $order, $o );
				$out['coupons']    = self::ensure_coupons( (array) ( $o['coupons'] ?? array() ) );
				$changes[]         = 'lines';
			}
			$status = self::status( (string) ( $o['status'] ?? 'pending' ) );
			if ( $order->get_status() !== $status ) {
				// set_status() normal (enregistré), puis la transition en attente effacée :
				// save() n'appelle alors aucun crochet de changement de statut. L'astuce de la
				// création (set_object_read) ne vaut PAS ici : le statut ne serait pas enregistré.
				$order->set_status( $status );
				self::drop_status_transition( $order );
				// set_status() pose lui-même « payée le » / « terminée le » à MAINTENANT au
				// passage en payé / terminé (mesuré) : les dates de la source sont reposées après.
				$order->set_date_paid( self::ts( $o['date_paid_gmt'] ?? '' ) );
				$order->set_date_completed( self::ts( $o['date_completed_gmt'] ?? '' ) );
				$changes[] = 'status';
			}
			if ( $changes ) {
				$order->save();
			}
			$refunds = self::add_refunds( $order, (array) ( $o['refunds'] ?? array() ), $origin, true );
			if ( $refunds ) {
				$changes[] = 'refunds:' . $refunds;
			}
			$notes = self::add_notes( $id, (array) ( $o['notes'] ?? array() ), $origin, true );
			if ( $notes ) {
				$changes[] = 'notes:' . $notes;
			}
			if ( in_array( 'status', $changes, true ) && in_array( $status, array( 'processing', 'completed' ), true ) && function_exists( 'wc_downloadable_product_permissions' ) ) {
				wc_downloadable_product_permissions( $id, true );
			}
			if ( $changes && function_exists( 'wc_delete_shop_order_transients' ) ) {
				wc_delete_shop_order_transients( $id );
			}
			// Marque posée à chaque passage (même sans changement) : une commande migrée avant
			// la marque en reçoit une, et une modification ultérieure de ce site se verra.
			self::mark_synced( $id );
			$out['status']  = $changes ? 'updated' : 'found';
			$out['changes'] = $changes;
		} catch ( Throwable $e ) {
			$out['status']  = 'error';
			$out['message'] = $e->getMessage();
		} finally {
			$mute();
		}
		return $out;
	}

	/** Valeurs d'en-tête comparables (scalaires), pour savoir si set_header() a changé quelque chose. */
	private static function header_snapshot( WC_Order $order ): string {
		$ts   = static fn( $d ) => $d ? (int) $d->getTimestamp() : 0;
		$snap = array(
			$order->get_address( 'billing' ),
			$order->get_address( 'shipping' ),
			$order->get_currency(),
			$order->get_prices_include_tax(),
			$order->get_payment_method(),
			$order->get_payment_method_title(),
			$order->get_transaction_id(),
			$order->get_customer_note(),
			$ts( $order->get_date_created() ),
			$ts( $order->get_date_paid() ),
			$ts( $order->get_date_completed() ),
		);
		foreach ( array( 'discount_total', 'discount_tax', 'shipping_total', 'shipping_tax', 'cart_tax', 'total' ) as $k ) {
			$snap[] = self::num( $order->{'get_' . $k}() );
		}
		return (string) wp_json_encode( $snap );
	}

	/** Efface la transition de statut en attente (propriété protégée de WC_Order). */
	private static function drop_status_transition( WC_Order $order ): void {
		$prop = new ReflectionProperty( WC_Order::class, 'status_transition' );
		$prop->setAccessible( true );
		$prop->setValue( $order, false );
	}

	/** Pose la marque de dernière écriture APRÈS l'enregistrement (voir SYNCED_KEY). */
	private static function mark_synced( int $id ): void {
		$order = wc_get_order( $id );
		if ( $order ) {
			$order->update_meta_data( self::SYNCED_KEY, (string) time() );
			$order->save_meta_data();
		}
	}

	/** Empreinte des lignes de la source (forme portable), pour savoir s'il faut les réécrire. */
	private static function lines_signature( array $o ): string {
		$rows = array();
		foreach ( (array) ( $o['line_items'] ?? array() ) as $l ) {
			$rows[] = array( 'p', sanitize_text_field( (string) ( $l['name'] ?? '' ) ), self::num( $l['quantity'] ?? 1 ), self::num( $l['subtotal'] ?? 0 ), self::num( $l['total'] ?? 0 ), self::num( $l['total_tax'] ?? 0 ) );
		}
		foreach ( (array) ( $o['shipping_lines'] ?? array() ) as $l ) {
			$rows[] = array( 's', sanitize_text_field( (string) ( $l['method_title'] ?? '' ) ), self::num( $l['total'] ?? 0 ) );
		}
		foreach ( (array) ( $o['fee_lines'] ?? array() ) as $l ) {
			$rows[] = array( 'f', sanitize_text_field( (string) ( $l['name'] ?? '' ) ), self::num( $l['total'] ?? 0 ) );
		}
		foreach ( (array) ( $o['coupon_lines'] ?? array() ) as $l ) {
			$rows[] = array( 'c', wc_format_coupon_code( (string) ( $l['code'] ?? '' ) ), self::num( $l['discount'] ?? 0 ) );
		}
		return self::signature( $rows );
	}

	/** Même empreinte, lue sur la commande de CE site. */
	private static function lines_signature_of_order( WC_Order $order ): string {
		$rows = array();
		foreach ( $order->get_items( 'line_item' ) as $i ) {
			$rows[] = array( 'p', $i->get_name(), self::num( $i->get_quantity() ), self::num( $i->get_subtotal() ), self::num( $i->get_total() ), self::num( $i->get_total_tax() ) );
		}
		foreach ( $order->get_items( 'shipping' ) as $i ) {
			$rows[] = array( 's', $i->get_method_title(), self::num( $i->get_total() ) );
		}
		foreach ( $order->get_items( 'fee' ) as $i ) {
			$rows[] = array( 'f', $i->get_name(), self::num( $i->get_total() ) );
		}
		foreach ( $order->get_items( 'coupon' ) as $i ) {
			$rows[] = array( 'c', $i->get_code(), self::num( $i->get_discount() ) );
		}
		return self::signature( $rows );
	}

	private static function num( $v ): string {
		return number_format( (float) $v, 4, '.', '' );
	}

	private static function signature( array $rows ): string {
		$rows = array_map( 'wp_json_encode', $rows );
		sort( $rows );
		return md5( implode( "\n", $rows ) );
	}

	/** Commande de CE site portant cette provenance, 0 sinon (corbeille exclue). */
	public static function find_by_origin( string $origin ): int {
		$ids = wc_get_orders(
			array(
				'limit'      => 1,
				'return'     => 'ids',
				'type'       => 'shop_order',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- une provenance, une commande.
					array(
						'key'   => WPMVC_Receiver::ORIGIN_KEY,
						'value' => $origin,
					),
				),
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Coupe tous les courriels de WooCommerce jusqu'à l'appel de la fonction rendue.
	 *
	 * @return callable(): void Rétablit les courriels.
	 */
	private static function mute_emails(): callable {
		$ids = array();
		if ( function_exists( 'WC' ) && WC()->mailer() ) {
			foreach ( (array) WC()->mailer()->get_emails() as $email ) {
				if ( is_object( $email ) && ! empty( $email->id ) ) {
					$ids[] = (string) $email->id;
					add_filter( 'woocommerce_email_enabled_' . $email->id, '__return_false', PHP_INT_MAX );
				}
			}
		}
		return static function () use ( $ids ): void {
			foreach ( $ids as $id ) {
				remove_filter( 'woocommerce_email_enabled_' . $id, '__return_false', PHP_INT_MAX );
			}
		};
	}

	/** `completed`, `wc-completed` → `completed` ; inconnu ici → `on-hold`. */
	private static function status( string $status ): string {
		$status = sanitize_key( preg_replace( '/^wc-/', '', $status ) );
		return array_key_exists( 'wc-' . $status, wc_get_order_statuses() ) ? $status : 'on-hold';
	}

	private static function ts( $gmt ): ?int {
		$gmt = trim( (string) $gmt );
		if ( '' === $gmt ) {
			return null;
		}
		$t = strtotime( str_replace( 'T', ' ', $gmt ) . ' UTC' );
		return false === $t ? null : $t;
	}

	/** Client : compte de CE site retrouvé par son adresse, sinon invité. */
	private static function set_customer( WC_Order $order, array $o ): string {
		$email = sanitize_email( (string) ( $o['customer_email'] ?? '' ) );
		if ( '' === $email ) {
			return 'guest';
		}
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return 'missing';
		}
		$order->set_customer_id( (int) $user->ID );
		return 'linked';
	}

	private static function set_header( WC_Order $order, array $o ): void {
		foreach ( array( 'billing', 'shipping' ) as $kind ) {
			$address = array_intersect_key( (array) ( $o[ $kind ] ?? array() ), array_flip( self::ADDRESS_FIELDS ) );
			$address = array_map( 'sanitize_text_field', array_map( 'strval', $address ) );
			if ( isset( $address['email'] ) ) {
				$address['email'] = sanitize_email( $address['email'] );
			}
			$order->set_address( $address, $kind );
		}
		$order->set_currency( sanitize_text_field( (string) ( $o['currency'] ?? get_woocommerce_currency() ) ) );
		$order->set_prices_include_tax( ! empty( $o['prices_include_tax'] ) );
		$order->set_payment_method( sanitize_text_field( (string) ( $o['payment_method'] ?? '' ) ) );
		$order->set_payment_method_title( sanitize_text_field( (string) ( $o['payment_method_title'] ?? '' ) ) );
		$order->set_transaction_id( sanitize_text_field( (string) ( $o['transaction_id'] ?? '' ) ) );
		$order->set_customer_note( sanitize_textarea_field( (string) ( $o['customer_note'] ?? '' ) ) );
		$order->set_created_via( 'wpmove' );
		$order->set_date_created( self::ts( $o['date_created_gmt'] ?? '' ) ?? time() );
		$order->set_date_paid( self::ts( $o['date_paid_gmt'] ?? '' ) );
		$order->set_date_completed( self::ts( $o['date_completed_gmt'] ?? '' ) );
		// Totaux de la source, jamais recalculés.
		$order->set_discount_total( (string) ( $o['discount_total'] ?? 0 ) );
		$order->set_discount_tax( (string) ( $o['discount_tax'] ?? 0 ) );
		$order->set_shipping_total( (string) ( $o['shipping_total'] ?? 0 ) );
		$order->set_shipping_tax( (string) ( $o['shipping_tax'] ?? 0 ) );
		$order->set_cart_tax( (string) ( $o['cart_tax'] ?? 0 ) );
		$order->set_total( (string) ( $o['total'] ?? 0 ) );
	}

	/**
	 * Lignes de la commande. Rend le nom des lignes dont le produit est introuvable ici
	 * (gardées avec leurs montants, sans lien vers un produit).
	 *
	 * @return string[]
	 */
	private static function add_lines( WC_Order $order, array $o ): array {
		$unresolved = array();
		foreach ( (array) ( $o['line_items'] ?? array() ) as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			$item = new WC_Order_Item_Product();
			$item->set_name( sanitize_text_field( (string) ( $line['name'] ?? '' ) ) );
			$item->set_quantity( (float) ( $line['quantity'] ?? 1 ) );
			$item->set_subtotal( (string) ( $line['subtotal'] ?? 0 ) );
			$item->set_subtotal_tax( (string) ( $line['subtotal_tax'] ?? 0 ) );
			$item->set_total( (string) ( $line['total'] ?? 0 ) );
			$item->set_total_tax( (string) ( $line['total_tax'] ?? 0 ) );
			list( $product_id, $variation_id ) = self::resolve_product( $line );
			if ( $product_id ) {
				$item->set_product_id( $product_id );
				$item->set_variation_id( $variation_id );
			} else {
				$unresolved[] = (string) ( $line['name'] ?? '' );
			}
			foreach ( (array) ( $line['attributes'] ?? array() ) as $key => $value ) {
				$key = sanitize_title( (string) $key );
				if ( '' !== $key && '_' !== $key[0] ) {
					$item->add_meta_data( $key, sanitize_text_field( (string) $value ), true );
				}
			}
			$order->add_item( $item );
		}
		foreach ( (array) ( $o['shipping_lines'] ?? array() ) as $line ) {
			$item = new WC_Order_Item_Shipping();
			$item->set_method_title( sanitize_text_field( (string) ( $line['method_title'] ?? '' ) ) );
			$item->set_method_id( sanitize_key( (string) ( $line['method_id'] ?? '' ) ) );
			$item->set_total( (string) ( $line['total'] ?? 0 ) );
			// Taxes de la ligne : sans les identifiants de taux de la source (qui ne désignent rien ici).
			if ( (float) ( $line['total_tax'] ?? 0 ) ) {
				$item->set_props( array( 'total_tax' => (string) $line['total_tax'] ) );
			}
			$order->add_item( $item );
		}
		foreach ( (array) ( $o['fee_lines'] ?? array() ) as $line ) {
			$item = new WC_Order_Item_Fee();
			$item->set_name( sanitize_text_field( (string) ( $line['name'] ?? '' ) ) );
			$item->set_total( (string) ( $line['total'] ?? 0 ) );
			$item->set_total_tax( (string) ( $line['total_tax'] ?? 0 ) );
			$item->set_tax_status( 'none' );
			$order->add_item( $item );
		}
		foreach ( (array) ( $o['coupon_lines'] ?? array() ) as $line ) {
			$item = new WC_Order_Item_Coupon();
			$item->set_code( wc_format_coupon_code( (string) ( $line['code'] ?? '' ) ) );
			$item->set_discount( (string) ( $line['discount'] ?? 0 ) );
			$item->set_discount_tax( (string) ( $line['discount_tax'] ?? 0 ) );
			$order->add_item( $item );
		}
		foreach ( (array) ( $o['tax_lines'] ?? array() ) as $line ) {
			$item = new WC_Order_Item_Tax();
			$item->set_rate_code( sanitize_text_field( (string) ( $line['rate_code'] ?? '' ) ) );
			$item->set_label( sanitize_text_field( (string) ( $line['label'] ?? '' ) ) );
			$item->set_compound( ! empty( $line['compound'] ) );
			$item->set_tax_total( (string) ( $line['tax_total'] ?? 0 ) );
			$item->set_shipping_tax_total( (string) ( $line['shipping_tax_total'] ?? 0 ) );
			$order->add_item( $item );
		}
		return $unresolved;
	}

	/**
	 * Produit et variation de CE site pour une ligne : UGS, puis provenance, puis slug ;
	 * la variation par son UGS, sinon par ses attributs sous le produit retrouvé.
	 *
	 * @return array{0:int,1:int}
	 */
	private static function resolve_product( array $line ): array {
		$sku = (string) ( $line['sku'] ?? '' );
		if ( '' !== $sku ) {
			$id = (int) wc_get_product_id_by_sku( $sku );
			if ( $id ) {
				$product = wc_get_product( $id );
				if ( $product && $product->is_type( 'variation' ) ) {
					return array( (int) $product->get_parent_id(), $id );
				}
				if ( $product && empty( $line['variation'] ) ) {
					return array( $id, 0 );
				}
			}
		}

		$parent = 0;
		if ( '' !== (string) ( $line['product_sku'] ?? '' ) ) {
			$parent = (int) wc_get_product_id_by_sku( (string) $line['product_sku'] );
		}
		if ( ! $parent && '' !== (string) ( $line['product_origin'] ?? '' ) ) {
			$found  = WPMVC_Receiver::find_by_origins( array( (string) $line['product_origin'] ) );
			$parent = (int) ( $found[ (string) $line['product_origin'] ] ?? 0 );
		}
		if ( ! $parent && '' !== (string) ( $line['product_slug'] ?? '' ) ) {
			$post   = get_page_by_path( sanitize_title( (string) $line['product_slug'] ), OBJECT, 'product' );
			$parent = $post ? (int) $post->ID : 0;
		}
		if ( ! $parent ) {
			return array( 0, 0 );
		}
		if ( empty( $line['variation'] ) ) {
			return array( $parent, 0 );
		}
		$attributes = array();
		foreach ( (array) ( $line['attributes'] ?? array() ) as $key => $value ) {
			$attributes[ 'attribute_' . sanitize_title( (string) $key ) ] = (string) $value;
		}
		$product   = wc_get_product( $parent );
		$variation = ( $product && $attributes && class_exists( 'WC_Product_Data_Store_CPT' ) )
			? (int) ( new WC_Product_Data_Store_CPT() )->find_matching_product_variation( $product, $attributes )
			: 0;
		return array( $parent, $variation );
	}

	/**
	 * Codes promo cités par la commande : créés s'ils manquent, avec les compteurs de la
	 * source (utilisations, « utilisé par ») ; présents, laissés tels quels.
	 *
	 * @return string[] Codes créés.
	 */
	private static function ensure_coupons( array $coupons ): array {
		$created = array();
		foreach ( $coupons as $c ) {
			$code = wc_format_coupon_code( (string) ( $c['code'] ?? '' ) );
			if ( '' === $code || wc_get_coupon_id_by_code( $code ) ) {
				continue;
			}
			$coupon = new WC_Coupon();
			$coupon->set_props(
				array(
					'code'                   => $code,
					'amount'                 => (string) ( $c['amount'] ?? 0 ),
					'discount_type'          => sanitize_key( (string) ( $c['discount_type'] ?? 'fixed_cart' ) ),
					'description'            => sanitize_textarea_field( (string) ( $c['description'] ?? '' ) ),
					'date_expires'           => self::ts( $c['date_expires_gmt'] ?? '' ),
					'individual_use'         => ! empty( $c['individual_use'] ),
					'usage_limit'            => (int) ( $c['usage_limit'] ?? 0 ),
					'usage_limit_per_user'   => (int) ( $c['usage_limit_per_user'] ?? 0 ),
					'limit_usage_to_x_items' => (int) ( $c['limit_usage_to_x_items'] ?? 0 ),
					'free_shipping'          => ! empty( $c['free_shipping'] ),
					'exclude_sale_items'     => ! empty( $c['exclude_sale_items'] ),
					'minimum_amount'         => (string) ( $c['minimum_amount'] ?? '' ),
					'maximum_amount'         => (string) ( $c['maximum_amount'] ?? '' ),
					'email_restrictions'     => array_values( array_filter( array_map( 'sanitize_email', (array) ( $c['email_restrictions'] ?? array() ) ) ) ),
					'usage_count'            => (int) ( $c['usage_count'] ?? 0 ),
				)
			);
			$when = self::ts( $c['date_created_gmt'] ?? '' );
			if ( $when ) {
				$coupon->set_date_created( $when );
			}
			$id = (int) $coupon->save();
			if ( $id ) {
				// « Utilisé par » n'est JAMAIS écrit par l'enregistrement du code (mesuré) :
				// WooCommerce ajoute une ligne `_used_by` par utilisation, à la commande.
				foreach ( self::used_by( (array) ( $c['used_by'] ?? array() ) ) as $who ) {
					add_post_meta( $id, '_used_by', $who );
				}
				$created[] = $code;
			}
		}
		return $created;
	}

	/**
	 * « Utilisé par » arrive en adresses (WPMVC_Orders) : un compte de CE site → son ID,
	 * comme WooCommerce l'écrit pour un client connecté ; sinon l'adresse (invité).
	 *
	 * @return string[]
	 */
	private static function used_by( array $who ): array {
		$out = array();
		foreach ( $who as $w ) {
			$email = sanitize_email( (string) $w );
			if ( '' === $email ) {
				continue;
			}
			$user  = get_user_by( 'email', $email );
			$out[] = $user ? (string) $user->ID : $email;
		}
		return $out;
	}

	/**
	 * Remboursements à leur date, montant seul, sans passerelle ni remise en stock. Chacun
	 * porte sa provenance (`<commande>/r<id source>`) ; en mise à jour ($only_missing), un
	 * remboursement déjà là — même provenance, ou à défaut même montant à la même seconde
	 * (écrits avant la provenance) — n'est pas recréé.
	 *
	 * @return int Remboursements créés.
	 */
	private static function add_refunds( WC_Order $order, array $refunds, string $origin, bool $only_missing = false ): int {
		$have = array();
		if ( $only_missing ) {
			foreach ( $order->get_refunds() as $existing ) {
				$have[] = (string) $existing->get_meta( WPMVC_Receiver::ORIGIN_KEY );
				$have[] = self::num( $existing->get_amount() ) . '@' . ( $existing->get_date_created() ? $existing->get_date_created()->getTimestamp() : 0 );
			}
		}
		$created = 0;
		foreach ( $refunds as $r ) {
			$amount = abs( (float) ( $r['amount'] ?? 0 ) );
			if ( $amount <= 0 ) {
				continue;
			}
			$key  = ! empty( $r['id'] ) ? $origin . '/r' . (int) $r['id'] : '';
			$when = self::ts( $r['date_gmt'] ?? '' ) ?? time();
			if ( $only_missing && ( ( '' !== $key && in_array( $key, $have, true ) ) || in_array( self::num( $amount ) . '@' . $when, $have, true ) ) ) {
				continue;
			}
			$refund = new WC_Order_Refund();
			$refund->set_parent_id( $order->get_id() );
			$refund->set_currency( $order->get_currency() );
			$refund->set_amount( (string) $amount );
			$refund->set_total( (string) ( -1 * $amount ) );
			$refund->set_reason( sanitize_text_field( (string) ( $r['reason'] ?? '' ) ) );
			$refund->set_refunded_by( 0 );
			$refund->set_refunded_payment( false );
			$refund->set_date_created( $when );
			if ( '' !== $key ) {
				$refund->update_meta_data( WPMVC_Receiver::ORIGIN_KEY, $key );
			}
			$refund->save();
			++$created;
		}
		return $created;
	}

	/**
	 * Notes réelles (jamais les notes système de la source), à leur date. Provenance
	 * `<commande>/n<id source>` en méta de commentaire ; en mise à jour ($only_missing), une
	 * note déjà là — même provenance, ou à défaut même texte à la même seconde — est sautée.
	 *
	 * @return int Notes ajoutées.
	 */
	private static function add_notes( int $order_id, array $notes, string $origin, bool $only_missing = false ): int {
		$have = array();
		if ( $only_missing ) {
			// wc_get_order_notes(), pas get_comments() : WooCommerce retire ses notes des
			// requêtes de commentaires ordinaires.
			foreach ( wc_get_order_notes( array( 'order_id' => $order_id ) ) as $c ) {
				$have[] = (string) get_comment_meta( (int) $c->id, WPMVC_Receiver::ORIGIN_KEY, true );
				$have[] = md5( trim( wp_strip_all_tags( (string) $c->content ) ) ) . '@' . ( $c->date_created ? gmdate( 'Y-m-d H:i:s', $c->date_created->getTimestamp() ) : '' );
			}
		}
		$added = 0;
		foreach ( $notes as $n ) {
			$text = trim( (string) ( $n['note'] ?? '' ) );
			if ( '' === $text ) {
				continue;
			}
			$gmt = gmdate( 'Y-m-d H:i:s', self::ts( $n['date_gmt'] ?? '' ) ?? time() );
			$key = ! empty( $n['id'] ) ? $origin . '/n' . (int) $n['id'] : '';
			if ( $only_missing && ( ( '' !== $key && in_array( $key, $have, true ) ) || in_array( md5( trim( wp_strip_all_tags( wp_kses_post( $text ) ) ) ) . '@' . $gmt, $have, true ) ) ) {
				continue;
			}
			$by  = sanitize_text_field( (string) ( $n['author'] ?? '' ) );
			$cid = wp_insert_comment(
				array(
					'comment_post_ID'      => $order_id,
					'comment_author'       => '' !== $by ? wp_slash( $by ) : 'WooCommerce',
					'comment_author_email' => '',
					'comment_author_url'   => '',
					'comment_content'      => wp_slash( wp_kses_post( $text ) ),
					'comment_agent'        => 'WooCommerce',
					'comment_type'         => 'order_note',
					'comment_parent'       => 0,
					'comment_approved'     => 1,
					'comment_date_gmt'     => $gmt,
					'comment_date'         => get_date_from_gmt( $gmt ),
				)
			);
			if ( $cid && ! empty( $n['customer_note'] ) ) {
				add_comment_meta( (int) $cid, 'is_customer_note', 1 );
			}
			if ( $cid && '' !== $key ) {
				add_comment_meta( (int) $cid, WPMVC_Receiver::ORIGIN_KEY, $key );
			}
			if ( $cid ) {
				++$added;
			}
		}
		return $added;
	}
}
