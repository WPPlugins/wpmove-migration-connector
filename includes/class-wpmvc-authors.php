<?php
/**
 * Auteurs des contenus migrés (lot A1) : retrouve sur la cible le compte qui
 * correspond à l'auteur d'un contenu source, ou le crée.
 *
 * Indépendante du transport : elle reçoit une fonction qui appelle l'API REST de
 * la cible (`/wp/v2/users`). Même logique, copie conforme, côté SaaS
 * (`WPMove_Authors`) — corriger l'une, reporter dans l'autre.
 *
 * Règles (todo-features/feature-authors.md, mesurées sur le banc) :
 * - la clé est l'ADRESSE, jamais l'identifiant ni le slug (un « bob » de la
 *   cible peut être quelqu'un d'autre) ; un compte retrouvé est réutilisé tel quel ;
 * - les deux collisions répondent 500 : création en UNE tentative, recherche avant ;
 * - identifiant pris par une autre personne → identifiant dérivé (`bob-2`…) ;
 * - rôle de la source s'il existe sur la cible, sinon `author` ; jamais
 *   `administrator` sauf case explicite (l'API, elle, l'accepte) : un admin de la
 *   source est créé ÉDITEUR. Super-admin : le rôle tenu dans le sous-site, ou
 *   administrateur s'il n'en a pas (ses droits viennent du réseau) ;
 * - mot de passe aléatoire, jamais communiqué ; la création REST n'envoie aucun
 *   courriel (mesuré).
 */
class WPMVC_Authors {

	/** @var callable(string,string,array,bool):array{code:int,body:mixed} */
	private $rest;

	private bool $keep_admins;

	/** @var array<string,array> Adresse (minuscules) → résultat, pour le run. */
	private array $cache = array();

	/**
	 * @param callable $rest        fn( $method, $endpoint, $body, $single_attempt ) → {code, body}.
	 * @param bool     $keep_admins Case « Garder le rôle administrateur » (jamais enregistrée).
	 */
	public function __construct( callable $rest, bool $keep_admins = false ) {
		$this->rest        = $rest;
		$this->keep_admins = $keep_admins;
	}

	/**
	 * Transport vers les comptes de CE site (lot A2 : pull et import de fichier) :
	 * rest_do_request(), donc la même route, les mêmes contrôles de droits et le même
	 * silence (aucun courriel) qu'une cible distante. Le compte connecté doit pouvoir
	 * lister et créer des comptes — un administrateur.
	 */
	public static function local_rest(): callable {
		return static function ( string $method, string $endpoint, array $body = array(), bool $single = false ): array {
			unset( $single ); // Une requête locale ne se retente pas.
			$query = array();
			wp_parse_str( (string) wp_parse_url( $endpoint, PHP_URL_QUERY ), $query );
			$req = new WP_REST_Request( $method, '/wp/v2' . (string) wp_parse_url( $endpoint, PHP_URL_PATH ) );
			$req->set_query_params( $query );
			foreach ( $body as $key => $value ) {
				$req->set_param( $key, $value );
			}
			$resp = rest_do_request( $req );
			return array(
				'code' => (int) $resp->get_status(),
				'body' => rest_get_server()->response_to_data( $resp, false ),
			);
		};
	}

	/**
	 * Forme portable d'un compte de CE site (source locale d'un push, export de
	 * fichier). Rôles lus sur CE site : un super-admin peut n'en avoir aucun ici,
	 * `is_super` le dit.
	 */
	public static function local_ref( int $user_id ): array {
		$u = $user_id ? get_userdata( $user_id ) : false;
		if ( ! $u ) {
			return array();
		}
		return array(
			'id'          => (int) $u->ID,
			'email'       => (string) $u->user_email,
			'username'    => (string) $u->user_login,
			'name'        => (string) $u->display_name,
			'first_name'  => (string) $u->first_name,
			'last_name'   => (string) $u->last_name,
			'nickname'    => (string) $u->nickname,
			'slug'        => (string) $u->user_nicename,
			'description' => (string) $u->description,
			'url'         => (string) $u->user_url,
			'roles'       => array_values( (array) $u->roles ),
			'is_super'    => is_multisite() && is_super_admin( $u->ID ),
		);
	}

	/**
	 * Forme portable d'un compte lu par REST (`/wp/v2/users?context=edit`).
	 * `is_super_admin` n'est pas un champ du cœur : absent, le compte n'est pas
	 * traité en super-admin.
	 */
	public static function rest_ref( array $u ): array {
		return array(
			'id'          => (int) ( $u['id'] ?? 0 ),
			'email'       => (string) ( $u['email'] ?? '' ),
			'username'    => (string) ( $u['username'] ?? '' ),
			'name'        => (string) ( $u['name'] ?? '' ),
			'first_name'  => (string) ( $u['first_name'] ?? '' ),
			'last_name'   => (string) ( $u['last_name'] ?? '' ),
			'nickname'    => (string) ( $u['nickname'] ?? '' ),
			'slug'        => (string) ( $u['slug'] ?? '' ),
			'description' => (string) ( $u['description'] ?? '' ),
			'url'         => (string) ( $u['url'] ?? '' ),
			'roles'       => array_values( (array) ( $u['roles'] ?? array() ) ),
			'is_super'    => ! empty( $u['is_super_admin'] ),
		);
	}

	/**
	 * Compte de la cible pour un auteur de la source.
	 *
	 * @param array $ref Forme portable : email, username, name, first_name, last_name,
	 *                   nickname, slug, description, url, roles, is_super.
	 * @return array{id:int, status:string, role:string, login:string, note:string}
	 *   status : found | created | no_email | lookup_failed | create_failed.
	 */
	public function resolve( array $ref ): array {
		$email = strtolower( trim( (string) ( $ref['email'] ?? '' ) ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return $this->result( 0, 'no_email' );
		}
		if ( isset( $this->cache[ $email ] ) ) {
			return $this->cache[ $email ];
		}
		$found = $this->find( $email );
		if ( false === $found ) {
			// Recherche impossible (compte de la cible sans `list_users`) : sans elle on
			// ne sait pas si le compte existe — on ne crée rien, on ne devine rien.
			return $this->cache[ $email ] = $this->result( 0, 'lookup_failed' );
		}
		if ( $found ) {
			return $this->cache[ $email ] = $this->result( (int) $found['id'], 'found', (string) ( $found['roles'][0] ?? '' ), (string) ( $found['username'] ?? '' ) );
		}
		return $this->cache[ $email ] = $this->create( $email, $ref );
	}

	/**
	 * Ce que resolve() ferait, sans rien créer (rapport pré-migration).
	 *
	 * @return array{status:string, role:string, note:string}
	 *   status : found | create | no_email | lookup_failed.
	 */
	public function preview( array $ref ): array {
		$email = strtolower( trim( (string) ( $ref['email'] ?? '' ) ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return array(
				'status' => 'no_email',
				'role'   => '',
				'note'   => '',
			);
		}
		$found = $this->find( $email );
		if ( false === $found ) {
			return array(
				'status' => 'lookup_failed',
				'role'   => '',
				'note'   => '',
			);
		}
		if ( $found ) {
			return array(
				'status' => 'found',
				'role'   => (string) ( $found['roles'][0] ?? '' ),
				'note'   => '',
			);
		}
		list( $role, $note ) = $this->role_for( $ref );
		return array(
			'status' => 'create',
			'role'   => $role,
			'note'   => $note,
		);
	}

	/**
	 * Rôle à donner sur la cible, et pourquoi quand ce n'est pas celui de la source.
	 *
	 * @return array{0:string,1:string} rôle, note (`admin_as_editor`, `admin_kept`, '').
	 */
	public function role_for( array $ref ): array {
		$roles    = array_values( array_filter( (array) ( $ref['roles'] ?? array() ), 'is_string' ) );
		$is_admin = in_array( 'administrator', $roles, true ) || ( ! $roles && ! empty( $ref['is_super'] ) );
		if ( $is_admin ) {
			return $this->keep_admins ? array( 'administrator', 'admin_kept' ) : array( 'editor', 'admin_as_editor' );
		}
		return array( $roles[0] ?? 'author', '' );
	}

	/** @return array|null|false Compte trouvé, null = absent, false = recherche impossible. */
	private function find( string $email ) {
		$r = ( $this->rest )( 'GET', '/users?context=edit&per_page=100&search=' . rawurlencode( $email ), array(), false );
		if ( 200 !== $r['code'] || ! is_array( $r['body'] ) ) {
			return false;
		}
		// `search` est une recherche approchée (identifiant, nom, adresse…) : on ne garde
		// que l'adresse identique.
		foreach ( $r['body'] as $u ) {
			if ( is_array( $u ) && strtolower( (string) ( $u['email'] ?? '' ) ) === $email ) {
				return $u;
			}
		}
		return null;
	}

	private function create( string $email, array $ref ): array {
		list( $role, $note ) = $this->role_for( $ref );
		$base                = sanitize_user( (string) ( $ref['username'] ?? '' ), true );
		if ( '' === $base ) {
			$base = sanitize_user( strstr( $email, '@', true ), true );
		}
		$body  = array_filter(
			array(
				'email'       => $email,
				'password'    => wp_generate_password( 32, true, true ),
				'name'        => (string) ( $ref['name'] ?? '' ),
				'first_name'  => (string) ( $ref['first_name'] ?? '' ),
				'last_name'   => (string) ( $ref['last_name'] ?? '' ),
				'nickname'    => (string) ( $ref['nickname'] ?? '' ),
				'slug'        => (string) ( $ref['slug'] ?? '' ),
				'description' => (string) ( $ref['description'] ?? '' ),
				'url'         => (string) ( $ref['url'] ?? '' ),
			),
			'strlen'
		);
		$login = $base;
		for ( $i = 1; $i <= 5; $i++ ) {
			$body['username'] = $login;
			$body['roles']    = array( $role );
			$r                = ( $this->rest )( 'POST', '/users', $body, true );
			$code             = (string) ( $r['body']['code'] ?? '' );
			if ( 'rest_user_invalid_role' === $code && 'author' !== $role ) {
				// Rôle d'extension absent de la cible : auteur, et on le dit.
				$role = 'author';
				$note = $note ? $note : 'role_fallback';
				continue;
			}
			if ( 'existing_user_login' === $code ) {
				// Même identifiant, autre personne (l'adresse, elle, n'existe pas) : on dérive.
				$login = $base . '-' . ( $i + 1 );
				continue;
			}
			if ( 'existing_user_email' === $code ) {
				// Créé entre-temps (un autre lot du même run) : on le retrouve.
				$again = $this->find( $email );
				if ( $again ) {
					return $this->result( (int) $again['id'], 'found', (string) ( $again['roles'][0] ?? '' ), (string) ( $again['username'] ?? '' ) );
				}
			}
			if ( $r['code'] >= 200 && $r['code'] < 300 && ! empty( $r['body']['id'] ) ) {
				// Un slug déjà pris est renommé en silence (`frank-2`) : l'adresse de la
				// page auteur change, on le signale.
				$slug_changed = isset( $body['slug'] ) && (string) ( $r['body']['slug'] ?? '' ) !== $body['slug'];
				return $this->result( (int) $r['body']['id'], 'created', $role, $login, trim( $note . ( $slug_changed ? ' slug_changed:' . (string) $r['body']['slug'] : '' ) ) );
			}
			return $this->result( 0, 'create_failed', $role, $login, '' !== $code ? $code : 'HTTP ' . $r['code'] );
		}
		return $this->result( 0, 'create_failed', $role, $login, 'existing_user_login' );
	}

	private function result( int $id, string $status, string $role = '', string $login = '', string $note = '' ): array {
		return array(
			'id'     => $id,
			'status' => $status,
			'role'   => $role,
			'login'  => $login,
			'note'   => $note,
		);
	}

	/** Ligne de journal lisible pour un auteur résolu. */
	public static function describe( string $name, array $res ): string {
		$who = '' !== $name ? $name : __( '(no name)', 'wpmove-migration-connector' );
		switch ( $res['status'] ) {
			case 'found':
				/* translators: 1: author name, 2: target user ID. */
				return sprintf( __( 'Author %1$s: existing account #%2$d on the target, used as is.', 'wpmove-migration-connector' ), $who, $res['id'] );
			case 'created':
				$line = 0 === strpos( $res['note'], 'admin_as_editor' )
					/* translators: 1: author name, 2: target user ID. */
					? sprintf( __( 'Author %1$s: administrator on the source, created as editor (#%2$d) — promote by hand if needed.', 'wpmove-migration-connector' ), $who, $res['id'] )
					/* translators: 1: author name, 2: target user ID, 3: role. */
					: sprintf( __( 'Author %1$s: account created on the target (#%2$d, role %3$s), no email sent.', 'wpmove-migration-connector' ), $who, $res['id'], $res['role'] );
				if ( false !== strpos( $res['note'], 'role_fallback' ) ) {
					$line .= ' ' . __( 'The source role does not exist on the target: author instead.', 'wpmove-migration-connector' );
				}
				if ( preg_match( '/slug_changed:(\S+)/', $res['note'], $m ) ) {
					/* translators: %s: new author slug. */
					$line .= ' ' . sprintf( __( 'Author page address taken: now /author/%s/.', 'wpmove-migration-connector' ), $m[1] );
				}
				return $line;
			case 'no_email':
				/* translators: %s: author name. */
				return sprintf( __( 'Author %s: email not readable on the source (the source account needs the administrator role) — kept under the migrating account.', 'wpmove-migration-connector' ), $who );
			case 'lookup_failed':
				/* translators: %s: author name. */
				return sprintf( __( 'Author %s: accounts of the target could not be searched (the target account needs the administrator role) — kept under the migrating account.', 'wpmove-migration-connector' ), $who );
			default:
				/* translators: 1: author name, 2: technical reason. */
				return sprintf( __( 'Author %1$s: account could not be created (%2$s) — kept under the migrating account.', 'wpmove-migration-connector' ), $who, $res['note'] );
		}
	}
}
