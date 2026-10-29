<?php
/**
 * `wp wpmove` — export et import fichier en ligne de commande (Lite et Premium).
 *
 * Même format, mêmes règles que l'écran : la commande appelle WPMVC_Portable, rien
 * d'autre. Le Premium ajoute ses commandes de migration directe dans une classe
 * fille (WPMVC_CLI_Premium) : la Lite n'en contient aucune trace — pas de commande
 * verrouillée renvoyant vers l'offre payante, ce que wordpress.org refuse.
 *
 * @package WPMoveConnector
 */

defined( 'ABSPATH' ) || exit;

/**
 * Export and import WordPress content as a file — no account, no external service.
 */
class WPMVC_CLI {

	/**
	 * Exports content from this site to a JSON file (same format as the Export screen).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : File to write.
	 *
	 * [--types=<types>]
	 * : Content types, comma-separated.
	 * ---
	 * default: post,page
	 * ---
	 *
	 * [--status=<status>]
	 * : Content status (`any`, `publish`, `draft`…).
	 * ---
	 * default: any
	 * ---
	 *
	 * [--taxonomies]
	 * : Include the full taxonomy structure (hierarchy, descriptions).
	 *
	 * [--authors]
	 * : Include the authors' accounts (name, email, role, bio — personal data).
	 *
	 * [--force]
	 * : Overwrite the file if it exists.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpmove export export.json --types=post,page --taxonomies
	 *
	 * @param array<int,string>    $args  Arguments positionnels.
	 * @param array<string,string> $assoc Options.
	 */
	public function export( $args, $assoc ): void {
		$this->require_admin();
		$file = (string) $args[0];
		if ( file_exists( $file ) && ! \WP_CLI\Utils\get_flag_value( $assoc, 'force', false ) ) {
			WP_CLI::error( sprintf( '%s already exists. Use --force to overwrite it.', $file ) );
		}
		$payload = WPMVC_Portable::export(
			$this->list_option( $assoc, 'types', 'post,page' ),
			sanitize_key( (string) ( $assoc['status'] ?? 'any' ) ) ?: 'any',
			(bool) \WP_CLI\Utils\get_flag_value( $assoc, 'taxonomies', false ),
			(bool) \WP_CLI\Utils\get_flag_value( $assoc, 'authors', false )
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI writes the file the user named.
		if ( false === file_put_contents( $file, (string) wp_json_encode( $payload ) ) ) {
			WP_CLI::error( sprintf( 'Could not write %s.', $file ) );
		}
		WP_CLI::success( sprintf( '%d item(s) exported to %s.', (int) $payload['count'], $file ) );
	}

	/**
	 * Imports an export file. Items are ADDED, never merged — as from the Import screen.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : File produced by an export (screen or command).
	 *
	 * [--types=<types>]
	 * : Content types to import, comma-separated. Default: every type in the file.
	 *
	 * [--menus]
	 * : Also import the menus carried by the file.
	 *
	 * [--widgets]
	 * : Also import the widgets carried by the file (only into empty widget areas).
	 *
	 * [--identity]
	 * : Apply the file's homepage, posts page, site icon and logo.
	 *
	 * [--general]
	 * : Apply the file's title, tagline, language, timezone and date formats.
	 *
	 * [--authors]
	 * : Give each item its author (file exported with --authors): matched here by email, or created without any email sent.
	 *
	 * [--authors-keep-admins]
	 * : With --authors, create the source's administrators as administrators (editors otherwise).
	 *
	 * [--dry-run]
	 * : Show the pre-import report, write nothing.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpmove import export.json --dry-run
	 *     wp wpmove import export.json --menus --widgets --yes
	 *
	 * @param array<int,string>    $args  Arguments positionnels.
	 * @param array<string,string> $assoc Options.
	 */
	public function import( $args, $assoc ): void {
		$this->require_admin();
		$file = (string) $args[0];
		if ( ! is_readable( $file ) ) {
			WP_CLI::error( sprintf( 'Cannot read %s.', $file ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file named by the user.
		$data = json_decode( (string) file_get_contents( $file ), true );
		if ( ! is_array( $data ) || ( $data['format'] ?? '' ) !== WPMVC_Portable::FORMAT ) {
			WP_CLI::error( 'This is not a valid WPMove Migration Connector export file.' );
		}

		$authors     = (bool) \WP_CLI\Utils\get_flag_value( $assoc, 'authors', false );
		$keep_admins = $authors && (bool) \WP_CLI\Utils\get_flag_value( $assoc, 'authors-keep-admins', false );
		if ( \WP_CLI\Utils\get_flag_value( $assoc, 'dry-run', false ) ) {
			$this->print_findings( WPMVC_Preflight::file_findings( $data, $keep_admins ) );
			return;
		}

		$types = isset( $assoc['types'] )
			? $this->list_option( $assoc, 'types', '' )
			: array_values( array_unique( array_map( static fn( $i ) => sanitize_key( (string) ( $i['type'] ?? 'post' ) ), (array) ( $data['items'] ?? array() ) ) ) );
		if ( ! $types ) {
			WP_CLI::error( 'Nothing to import: the file holds no content of the requested types.' );
		}
		WP_CLI::confirm( sprintf( 'Import %d item(s) from %s into %s? They are added, never merged.', count( (array) ( $data['items'] ?? array() ) ), (string) ( $data['source_url'] ?? '?' ), home_url() ), $assoc );

		$result = WPMVC_Portable::import(
			$data,
			$types,
			array(
				'identity'    => (bool) \WP_CLI\Utils\get_flag_value( $assoc, 'identity', false ),
				'general'     => (bool) \WP_CLI\Utils\get_flag_value( $assoc, 'general', false ),
				'menus'       => (bool) \WP_CLI\Utils\get_flag_value( $assoc, 'menus', false ),
				'widgets'     => (bool) \WP_CLI\Utils\get_flag_value( $assoc, 'widgets', false ),
				'authors'     => $authors,
				'keep_admins' => $keep_admins,
			)
		);
		if ( empty( $result['ok'] ) ) {
			WP_CLI::error( (string) ( $result['message'] ?? 'Import failed.' ) );
		}
		foreach ( (array) ( $result['log'] ?? array() ) as $entry ) {
			$line = sprintf( '[%s] %s', strtoupper( (string) ( $entry['status'] ?? '' ) ), (string) ( $entry['title'] ?? '' ) );
			if ( ! empty( $entry['message'] ) ) {
				$line .= ' — ' . $entry['message'];
			}
			WP_CLI::log( $line );
		}
		$summary = sprintf( '%d created, %d skipped, %d error(s).', (int) $result['created'], (int) $result['skipped'], (int) $result['errors'] );
		if ( (int) $result['errors'] > 0 ) {
			WP_CLI::warning( $summary );
			WP_CLI::halt( 2 );
		}
		WP_CLI::success( $summary );
	}

	/**
	 * 🔴 Un compte administrateur est obligatoire. Sans utilisateur courant, WP-CLI
	 * écrit sans `unfiltered_html` (iframes et scripts retirés des contenus) et les
	 * écritures par les routes REST du cœur (menus, réglages) sont refusées.
	 */
	protected function require_admin(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			WP_CLI::error( 'Run this command as an administrator: add --user=<admin login or ID>. Without it, WordPress would strip iframes and scripts from the content and refuse to write menus and settings.' );
		}
	}

	/**
	 * @param array<string,string> $assoc
	 * @return string[]
	 */
	protected function list_option( array $assoc, string $key, string $default ): array {
		$raw = isset( $assoc[ $key ] ) ? (string) $assoc[ $key ] : $default;
		return array_values( array_filter( array_map( 'sanitize_key', array_map( 'trim', explode( ',', $raw ) ) ) ) );
	}

	/**
	 * @param array<int,array{level:string,text:string}> $findings
	 */
	protected function print_findings( array $findings ): void {
		foreach ( $findings as $f ) {
			$text = wp_strip_all_tags( html_entity_decode( (string) $f['text'], ENT_QUOTES ) );
			if ( 'error' === $f['level'] ) {
				WP_CLI::log( '✗ ' . $text );
			} elseif ( 'warn' === $f['level'] ) {
				WP_CLI::log( '! ' . $text );
			} else {
				WP_CLI::log( '· ' . $text );
			}
		}
	}
}
