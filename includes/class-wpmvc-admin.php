<?php
/**
 * Admin UI for the free connector: the WPMove Migration Connector page and its
 * two AJAX handlers (export, import).
 *
 * This free build does file export/import only. Direct site-to-site migration
 * (pull/push, media) lives in the separate premium add-on; here those modes are
 * shown locked and open an upsell popin pointing to wpmove.app.
 *
 * Both handlers require manage_options and a nonce.
 *
 * @package WPMoveConnector
 */

defined( 'ABSPATH' ) || exit;

class WPMVC_Admin {

	/**
	 * Admin menu icon: the WPMove mark (two opposite arrows) as a filled SVG,
	 * so WordPress can recolour it to match the admin colour scheme.
	 */
	const MENU_ICON = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyMCAyMCI+PHBhdGggZmlsbD0iYmxhY2siIGQ9Ik0zIDZoMTBWMy41TDE3LjUgNyAxMyAxMC41VjhIM3pNMTcgMTJIN1Y5LjVMMi41IDEzIDcgMTYuNVYxNGgxMHoiLz48L3N2Zz4=';

	private string $hook = '';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		add_action( 'wp_ajax_wpmvc_export', array( $this, 'ajax_export' ) );
		add_action( 'wp_ajax_wpmvc_import', array( $this, 'ajax_import' ) );
		add_action( 'wp_ajax_wpmvc_save_rest_exposure', array( $this, 'ajax_save_rest_exposure' ) );
		add_action( 'wp_ajax_wpmvc_import_preflight', array( $this, 'ajax_import_preflight' ) );
	}

	public function register_menu(): void {
		$this->hook = add_menu_page(
			__( 'WPMove Migration Connector', 'wpmove-migration-connector' ),
			__( 'WPMove Migration Connector', 'wpmove-migration-connector' ),
			'manage_options',
			'wpmove-migration-connector',
			array( $this, 'render_page' ),
			self::MENU_ICON,
			71
		);
	}

	public function enqueue_assets( string $hook ): void {
		if ( $hook !== $this->hook ) {
			return;
		}
		wp_enqueue_style( 'wpmvc-admin', WPMVC_URL . 'assets/css/wpmvc-admin.css', array(), WPMVC_VERSION );
		// États de chargement (cadres grisés, squelette du pré-import), même fichier que le
		// Premium : chargé AVANT wpmvc-admin.js, qui écoute les mêmes requêtes.
		wp_enqueue_script( 'wpmvc-motion', WPMVC_URL . 'assets/js/wpmvc-motion.js', array( 'jquery' ), WPMVC_VERSION, true );
		wp_enqueue_script( 'wpmvc-admin', WPMVC_URL . 'assets/js/wpmvc-admin.js', array( 'jquery', 'wpmvc-motion' ), WPMVC_VERSION, true );
		wp_localize_script(
			'wpmvc-admin',
			'WPMVCAdmin',
			array(
				'ajax_url' => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( 'wpmvc_nonce' ),
				'i18n'     => array(
					'exporting'              => __( 'Exporting…', 'wpmove-migration-connector' ),
					'export'                 => __( 'Export to file', 'wpmove-migration-connector' ),
					'importing'              => __( 'Importing…', 'wpmove-migration-connector' ),
					'import'                 => __( 'Import file', 'wpmove-migration-connector' ),
					'pick_file'              => __( 'Please choose an export file (.json) first.', 'wpmove-migration-connector' ),
					/* translators: %d: number of items written. */
					'export_done'            => __( 'Exported %d item(s) to a file.', 'wpmove-migration-connector' ),
					/* translators: 1: created count, 2: skipped count, 3: error count. */
					'import_done'            => __( 'Import complete — %1$d added, %2$d skipped, %3$d error(s).', 'wpmove-migration-connector' ),
					'import_preview_from'    => __( 'Exported from', 'wpmove-migration-connector' ),
					'import_preview_on'      => __( 'on', 'wpmove-migration-connector' ),
					'import_preview_items'   => __( 'item(s)', 'wpmove-migration-connector' ),
					'import_preview_invalid' => __( "This doesn't look like a WPMove Migration Connector export file.", 'wpmove-migration-connector' ),
				),
			)
		);
		$this->enqueue_shell();
	}

	/**
	 * App frame (assets/js/wpmvc-shell.js): step sidebar + summary rail, as on
	 * wpmove.app. Purely presentational — it reads the form and proxies clicks
	 * to the real buttons; the page keeps working without it. Same file as the
	 * Premium: one card at a time (`steps`), version box in the sidebar.
	 */
	private function enqueue_shell(): void {
		$fr   = 0 === strpos( get_user_locale(), 'fr' );
		$base = 'https://wpmove.app/' . ( $fr ? 'fr/' : '' );
		wp_enqueue_script( 'wpmvc-shell', WPMVC_URL . 'assets/js/wpmvc-shell.js', array( 'jquery', 'wpmvc-admin' ), WPMVC_VERSION, true );
		wp_localize_script(
			'wpmvc-shell',
			'WPMVCShell',
			array(
				'premium'     => false,
				'steps'       => true,
				// Version installée et mise à jour publiée sur wordpress.org, lue dans le
				// transient de WordPress : aucun appel ici.
				'version'     => WPMVC_VERSION,
				'update'      => $this->update_offer(),
				'home_url'    => home_url( '/' ),
				'account_url' => $base . ( $fr ? 'mon-compte/' : 'my-account/' ),
				'help_url'    => $base . ( $fr ? 'foire-aux-questions/' : 'faq/' ),
				'i18n'        => array(
					'product'       => __( 'Migration Connector', 'wpmove-migration-connector' ),
					'steps'         => __( 'Steps', 'wpmove-migration-connector' ),
					'summary'       => __( 'Summary', 'wpmove-migration-connector' ),
					'account'       => __( 'Your wpmove.app account', 'wpmove-migration-connector' ),
					'help'          => __( 'Help & FAQ', 'wpmove-migration-connector' ),
					'free'          => __( 'Free', 'wpmove-migration-connector' ),
					'premium'       => __( 'Premium', 'wpmove-migration-connector' ),
					'active'        => __( 'Active', 'wpmove-migration-connector' ),
					'file_only'     => __( 'File mode', 'wpmove-migration-connector' ),
					'direct_on'     => __( 'Direct migration unlocked.', 'wpmove-migration-connector' ),
					'need_key'      => __( 'Add your wpmove.app API key to unlock direct migration with media.', 'wpmove-migration-connector' ),
					'lite_text'     => __( 'Export and import content as a file.', 'wpmove-migration-connector' ),
					'upgrade'       => __( 'See what Premium adds →', 'wpmove-migration-connector' ),
					'mode'          => __( 'Mode', 'wpmove-migration-connector' ),
					'route'         => __( 'Route', 'wpmove-migration-connector' ),
					'file'          => __( 'File (.json)', 'wpmove-migration-connector' ),
					'content'       => __( 'Content', 'wpmove-migration-connector' ),
					'options'       => __( 'Options', 'wpmove-migration-connector' ),
					'not_set'       => __( 'Not set yet', 'wpmove-migration-connector' ),
					'status'        => __( 'Status', 'wpmove-migration-connector' ),
					'site'          => __( 'Site', 'wpmove-migration-connector' ),
					'site_identity' => __( 'Homepage and identity', 'wpmove-migration-connector' ),
					'site_general'  => __( 'General settings', 'wpmove-migration-connector' ),
					'site_menus'    => __( 'Menus', 'wpmove-migration-connector' ),
					'site_widgets'  => __( 'Widgets', 'wpmove-migration-connector' ),
					'authors'       => __( 'Authors', 'wpmove-migration-connector' ),
					'taxonomies'    => __( 'Taxonomies', 'wpmove-migration-connector' ),
					'skip_existing' => __( 'Skip existing', 'wpmove-migration-connector' ),
					'comments'      => __( 'Comments', 'wpmove-migration-connector' ),
					'sync'          => __( 'Sync mode', 'wpmove-migration-connector' ),
					'media_reuse'   => __( 'Media (reuse existing)', 'wpmove-migration-connector' ),
					'media_replace' => __( 'Media (replace existing)', 'wpmove-migration-connector' ),
					'running'       => __( 'A migration is running — follow it in the Progress card.', 'wpmove-migration-connector' ),
					'note_export'   => __( 'The file is downloaded to your computer — nothing is sent to wpmove.app.', 'wpmove-migration-connector' ),
					'note_import'   => __( 'Items are added, never overwritten.', 'wpmove-migration-connector' ),
					'note_direct'   => __( 'Analyze first to see what will be migrated, skipped or replaced.', 'wpmove-migration-connector' ),
					// Parcours par étapes (une carte à la fois), comme le Premium.
					'prev'          => __( 'Back', 'wpmove-migration-connector' ),
					/* translators: %s: title of the next step. */
					'next'          => __( 'Next: %s', 'wpmove-migration-connector' ),
					/* translators: %s: installed version number. */
					'version'       => __( 'Version %s', 'wpmove-migration-connector' ),
					/* translators: %s: version number of the available update. */
					'update_avail'  => __( 'Version %s is available', 'wpmove-migration-connector' ),
					'update_now'    => __( 'Update now', 'wpmove-migration-connector' ),
					'update_page'   => __( 'Open the Plugins page', 'wpmove-migration-connector' ),
					'up_to_date'    => __( 'Up to date', 'wpmove-migration-connector' ),
				),
			)
		);
	}

	/**
	 * A newer Lite published on wordpress.org, as WordPress left it in its update
	 * transient: its version and where to install it (WordPress's own updater when the
	 * user may update plugins, the Plugins page otherwise). Null when up to date.
	 * Same routine as the Premium, whose updates come from wpmove.app instead.
	 *
	 * @return array{version:string, url:string, direct:bool}|null
	 */
	private function update_offer(): ?array {
		$basename = plugin_basename( WPMVC_FILE );
		$updates  = get_site_transient( 'update_plugins' );
		$item     = is_object( $updates ) && isset( $updates->response[ $basename ] ) ? $updates->response[ $basename ] : null;
		$version  = is_object( $item ) && isset( $item->new_version ) ? (string) $item->new_version : '';
		if ( '' === $version || ! version_compare( $version, WPMVC_VERSION, '>' ) ) {
			return null;
		}
		$direct = current_user_can( 'update_plugins' ) && wp_is_file_mod_allowed( 'plugin_update' ) && ! empty( $item->package );
		return array(
			'version' => $version,
			'url'     => $direct
				? wp_nonce_url( self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $basename ) ), 'upgrade-plugin_' . $basename )
				: self_admin_url( 'plugins.php' ),
			'direct'  => $direct,
		);
	}

	public function render_page(): void {
		$upgrade_url = wpmvc_upgrade_url();
		?>
		<div class="wrap wpmvc-wrap">
			<div class="wpmvc-head">
				<span class="wpmvc-head__logo" aria-hidden="true">
					<svg viewBox="0 0 34 34" width="42" height="42" fill="none"><path d="M9 12h11l-3-3M25 22H14l3 3" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
				</span>
				<div class="wpmvc-head__text">
					<h1><?php esc_html_e( 'WPMove Migration Connector', 'wpmove-migration-connector' ); ?></h1>
					<p><?php esc_html_e( 'Export this site&#8217;s posts, pages and custom post types to a portable file, or import one exported elsewhere.', 'wpmove-migration-connector' ); ?></p>
				</div>
			</div>

			<?php
			/*
			 * 🔴 Sans ce marqueur, WordPress insère les notices d'administration
			 * juste après le PREMIER <h1> de `.wrap` (wp-admin/js/common.js :
			 * `$headerEnd = $( '.wrap h1, .wrap h2' ).first()`). Notre <h1> vivant
			 * DANS le bandeau, au-dessus de sa description, la moindre notice d'une
			 * autre extension venait le déchirer en deux. `.wp-header-end` dit à
			 * WordPress où poser les notices : sous l'en-tête complet.
			 */
			?>
			<hr class="wp-header-end">

			<div id="wpmvc-config">
				<div class="wpmvc-card">
					<h2><span class="wpmvc-step">1</span><?php esc_html_e( 'What do you want to do?', 'wpmove-migration-connector' ); ?></h2>

					<div class="wpmvc-modes-group">
						<span class="wpmvc-modes-group__label"><?php esc_html_e( 'Free — with a file, no account needed', 'wpmove-migration-connector' ); ?></span>
						<div class="wpmvc-modes">
							<label class="wpmvc-mode">
								<input type="radio" name="wpmvc_mode" value="import" checked>
								<span class="wpmvc-mode__body">
									<span class="wpmvc-mode__title"><?php esc_html_e( 'Import from a file', 'wpmove-migration-connector' ); ?></span>
									<span class="wpmvc-mode__desc"><?php esc_html_e( 'Add posts, pages and custom post types from a file exported by this plugin. Items are added, never overwritten.', 'wpmove-migration-connector' ); ?></span>
								</span>
							</label>
							<label class="wpmvc-mode">
								<input type="radio" name="wpmvc_mode" value="export">
								<span class="wpmvc-mode__body">
									<span class="wpmvc-mode__title"><?php esc_html_e( 'Export to a file', 'wpmove-migration-connector' ); ?></span>
									<span class="wpmvc-mode__desc"><?php esc_html_e( 'Save this site&#8217;s posts, pages and custom post types to a portable file you can import elsewhere.', 'wpmove-migration-connector' ); ?></span>
								</span>
							</label>
						</div>
					</div>

					<div class="wpmvc-modes-group wpmvc-modes-group--premium">
						<span class="wpmvc-modes-group__label"><?php esc_html_e( 'Premium — directly with another live site', 'wpmove-migration-connector' ); ?> <span class="wpmvc-lock" aria-hidden="true"></span></span>
						<div class="wpmvc-modes">
							<button type="button" class="wpmvc-mode wpmvc-mode--locked wpmvc-upsell-trigger">
								<span class="wpmvc-mode__body">
									<span class="wpmvc-mode__title"><?php esc_html_e( 'Import from another site', 'wpmove-migration-connector' ); ?> <span class="wpmvc-mode__tag">Pull</span> <span class="wpmvc-lock" aria-hidden="true"></span></span>
									<span class="wpmvc-mode__desc"><?php esc_html_e( 'This site receives content from a live site. Nothing changes on the other site.', 'wpmove-migration-connector' ); ?></span>
								</span>
							</button>
							<button type="button" class="wpmvc-mode wpmvc-mode--locked wpmvc-upsell-trigger">
								<span class="wpmvc-mode__body">
									<span class="wpmvc-mode__title"><?php esc_html_e( 'Export to another site', 'wpmove-migration-connector' ); ?> <span class="wpmvc-mode__tag">Push</span> <span class="wpmvc-lock" aria-hidden="true"></span></span>
									<span class="wpmvc-mode__desc"><?php esc_html_e( 'This site’s content is copied to a live site. This site is not changed.', 'wpmove-migration-connector' ); ?></span>
								</span>
							</button>
						</div>
						<p class="wpmvc-hint">
							<?php esc_html_e( 'Direct site-to-site migration with media is a premium feature.', 'wpmove-migration-connector' ); ?>
							<a href="#" class="wpmvc-upsell-trigger"><?php esc_html_e( 'See what Premium adds →', 'wpmove-migration-connector' ); ?></a>
						</p>
					</div>
				</div>

				<?php $this->render_rest_exposure_card(); ?>

				<div class="wpmvc-card wpmvc-hidden" data-modes="export" id="wpmvc-card-export">
					<h2><?php esc_html_e( 'Export options', 'wpmove-migration-connector' ); ?></h2>
					<div class="wpmvc-row">
						<div class="wpmvc-field">
							<span class="wpmvc-label"><?php esc_html_e( 'Post types', 'wpmove-migration-connector' ); ?></span>
							<?php foreach ( $this->file_mode_post_types() as $pt ) : ?>
							<label class="wpmvc-check"><input type="checkbox" class="wpmvc-exp-ptype" value="<?php echo esc_attr( $pt->name ); ?>"<?php checked( 'post', $pt->name ); ?>> <?php echo esc_html( $pt->label ); ?></label>
							<?php endforeach; ?>
						</div>
						<div class="wpmvc-field">
							<label class="wpmvc-label" for="wpmvc_exp_status"><?php esc_html_e( 'Status', 'wpmove-migration-connector' ); ?></label>
							<select id="wpmvc_exp_status" class="wpmvc-input">
								<option value="any"><?php esc_html_e( 'Any', 'wpmove-migration-connector' ); ?></option>
								<option value="publish" selected><?php esc_html_e( 'Published only', 'wpmove-migration-connector' ); ?></option>
								<option value="draft"><?php esc_html_e( 'Drafts only', 'wpmove-migration-connector' ); ?></option>
							</select>
						</div>
					</div>
					<div class="wpmvc-field">
						<span class="wpmvc-label"><?php esc_html_e( 'Options', 'wpmove-migration-connector' ); ?></span>
						<label class="wpmvc-check">
							<input type="checkbox" id="wpmvc_exp_taxonomies" checked>
							<?php esc_html_e( 'Include full taxonomy structure (all terms with hierarchy and descriptions)', 'wpmove-migration-connector' ); ?>
						</label>
						<label class="wpmvc-check">
							<input type="checkbox" id="wpmvc_exp_authors">
							<?php esc_html_e( 'Include the authors (name, email, role and bio of each item’s author: personal data)', 'wpmove-migration-connector' ); ?>
						</label>
					</div>
					<p class="wpmvc-hint"><?php esc_html_e( 'Media files are not included in the file export. Use a wpmove.app account to migrate media between live sites.', 'wpmove-migration-connector' ); ?></p>
					<button type="button" class="wpmvc-btn wpmvc-btn--primary wpmvc-btn--lg" id="wpmvc-export"><?php esc_html_e( 'Export to file', 'wpmove-migration-connector' ); ?></button>
				</div>

				<div class="wpmvc-card wpmvc-hidden" data-modes="import" id="wpmvc-card-import">
					<h2><?php esc_html_e( 'Import from file', 'wpmove-migration-connector' ); ?></h2>
					<div class="wpmvc-field">
						<label class="wpmvc-label" for="wpmvc_import_file"><?php esc_html_e( 'Export file (.json)', 'wpmove-migration-connector' ); ?></label>
						<input type="file" id="wpmvc_import_file" class="wpmvc-file" accept=".json,application/json">
						<p class="wpmvc-key-info wpmvc-hidden" id="wpmvc-import-preview"></p>
						<div class="wpmvc-preflight wpmvc-hidden" id="wpmvc-import-report" aria-live="polite"></div>
					</div>
					<div class="wpmvc-field">
						<span class="wpmvc-label"><?php esc_html_e( 'Import these types', 'wpmove-migration-connector' ); ?></span>
						<?php foreach ( $this->file_mode_post_types() as $pt ) : ?>
						<label class="wpmvc-check"><input type="checkbox" class="wpmvc-imp-ptype" value="<?php echo esc_attr( $pt->name ); ?>" checked> <?php echo esc_html( $pt->label ); ?></label>
						<?php endforeach; ?>
					</div>
					<div class="wpmvc-field">
						<span class="wpmvc-label"><?php esc_html_e( 'Authors', 'wpmove-migration-connector' ); ?></span>
						<label class="wpmvc-check"><input type="checkbox" id="wpmvc_imp_authors"> <?php esc_html_e( 'Keep the authors (found on this site by email, or created here without any email sent — the file must have been exported with its authors)', 'wpmove-migration-connector' ); ?></label>
						<?php /* Jamais cochée au chargement : affichée par le rapport pré-import quand il nomme des administrateurs à créer. */ ?>
						<label class="wpmvc-check wpmvc-hidden" id="wpmvc-imp-keep-admins-row"><input type="checkbox" id="wpmvc_imp_keep_admins"> <?php esc_html_e( 'Keep the administrator role', 'wpmove-migration-connector' ); ?></label>
					</div>
					<div class="wpmvc-field">
						<span class="wpmvc-label"><?php esc_html_e( 'Site settings', 'wpmove-migration-connector' ); ?></span>
						<label class="wpmvc-check"><input type="checkbox" id="wpmvc_imp_site_identity"> <?php esc_html_e( 'Homepage and identity (homepage, posts page, site icon and logo)', 'wpmove-migration-connector' ); ?></label>
						<label class="wpmvc-check"><input type="checkbox" id="wpmvc_imp_site_general"> <?php esc_html_e( 'General settings (title, tagline, language, timezone, date formats)', 'wpmove-migration-connector' ); ?></label>
						<label class="wpmvc-check"><input type="checkbox" id="wpmvc_imp_site_menus"> <?php esc_html_e( 'Menus (navigation and classic menus, links pointed at the imported content)', 'wpmove-migration-connector' ); ?></label>
						<label class="wpmvc-check"><input type="checkbox" id="wpmvc_imp_site_widgets"> <?php esc_html_e( 'Widgets (only into widget areas that exist and are empty on this site; menus and images linked to the imported ones)', 'wpmove-migration-connector' ); ?></label>
						<p class="wpmvc-hint"><?php esc_html_e( 'Off by default: they replace this site’s own settings. The file carries no media, so the site icon and logo are only applied if the same file is already in this site’s library.', 'wpmove-migration-connector' ); ?></p>
					</div>
					<p class="wpmvc-hint"><?php esc_html_e( 'Items are added as new posts — nothing on this site is overwritten or deleted. If the export included the taxonomy structure, all terms are recreated before posts are imported.', 'wpmove-migration-connector' ); ?></p>
					<button type="button" class="wpmvc-btn wpmvc-btn--primary wpmvc-btn--lg" id="wpmvc-import"><?php esc_html_e( 'Import file', 'wpmove-migration-connector' ); ?></button>
				</div>

				<div class="wpmvc-log-free wpmvc-hidden" id="wpmvc-free-log" aria-live="polite"></div>
			</div>

			<div id="wpmvc-msg" class="wpmvc-msg wpmvc-hidden"><p></p></div>

			<div id="wpmvc-upsell-modal" class="wpmvc-modal-overlay wpmvc-hidden" role="dialog" aria-modal="true" aria-labelledby="wpmvc-upsell-title">
				<div class="wpmvc-modal wpmvc-upsell">
					<button type="button" class="wpmvc-modal__close" id="wpmvc-upsell-close" aria-label="<?php esc_attr_e( 'Close', 'wpmove-migration-connector' ); ?>">
						<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12"/></svg>
					</button>
					<h3 id="wpmvc-upsell-title"><?php esc_html_e( 'Unlock direct site-to-site migration', 'wpmove-migration-connector' ); ?></h3>
					<p class="wpmvc-upsell__lead"><?php esc_html_e( 'WPMove Migration Connector Premium migrates content straight between two live WordPress sites — no file to move around, media included.', 'wpmove-migration-connector' ); ?></p>
					<ul class="wpmvc-upsell__list">
						<li><?php esc_html_e( 'Pull or push directly between two running sites over their REST APIs.', 'wpmove-migration-connector' ); ?></li>
						<li><?php esc_html_e( 'Migrate media too — featured images and inline files.', 'wpmove-migration-connector' ); ?></li>
						<li><?php esc_html_e( 'Works even when one site can&#8217;t be reached from the internet (localhost, firewall).', 'wpmove-migration-connector' ); ?></li>
						<li><?php esc_html_e( 'Pick specific posts to migrate — no duplicate posts, existing content is updated.', 'wpmove-migration-connector' ); ?></li>
					</ul>
					<div class="wpmvc-upsell__cta">
						<a href="<?php echo esc_url( $upgrade_url ); ?>" target="_blank" rel="noopener" class="wpmvc-btn wpmvc-btn--primary wpmvc-btn--lg"><?php esc_html_e( 'See Premium plans', 'wpmove-migration-connector' ); ?></a>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/* AJAX handlers */

	/**
	 * Free, offline export: serialise the selected post types to a JSON payload
	 * the browser turns into a downloadable file. No API key, no external call.
	 */
	public function ajax_export(): void {
		$this->guard();
		$types              = $this->post_types();
		$status             = sanitize_key( $this->post( 'post_status' ) ?: 'any' );
		$include_taxonomies = ! empty( $_POST['include_taxonomies'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		$include_authors    = ! empty( $_POST['include_authors'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		$payload            = WPMVC_Portable::export( $types, $status, $include_taxonomies, $include_authors );

		$host     = wp_parse_url( home_url(), PHP_URL_HOST ) ?: 'site';
		$filename = 'wpmove-export-' . sanitize_file_name( (string) $host ) . '-' . gmdate( 'Ymd-His' ) . '.json';

		wp_send_json_success(
			array(
				'filename' => $filename,
				'count'    => (int) $payload['count'],
				'payload'  => $payload,
			)
		);
	}

	/**
	 * Free, offline import: read an uploaded connector export file and append its
	 * items as new posts. No API key, no external call.
	 */
	public function ajax_import(): void {
		$this->guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		if ( empty( $_FILES['file']['tmp_name'] ) || ! is_uploaded_file( sanitize_text_field( wp_unslash( $_FILES['file']['tmp_name'] ) ) ) ) {
			wp_send_json_error( array( 'message' => __( 'No file was uploaded.', 'wpmove-migration-connector' ) ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		$tmp = sanitize_text_field( wp_unslash( $_FILES['file']['tmp_name'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		$size = isset( $_FILES['file']['size'] ) ? (int) $_FILES['file']['size'] : 0;
		if ( $size <= 0 || $size > 32 * MB_IN_BYTES ) {
			wp_send_json_error( array( 'message' => __( 'The file is empty or too large (32 MB max).', 'wpmove-migration-connector' ) ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a freshly uploaded temp file, not a remote/WP-managed path.
		$raw  = file_get_contents( $tmp );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) || ( $data['format'] ?? '' ) !== WPMVC_Portable::FORMAT ) {
			wp_send_json_error( array( 'message' => __( 'This is not a valid WPMove Migration Connector export file.', 'wpmove-migration-connector' ) ) );
		}

		$result = WPMVC_Portable::import(
			$data,
			$this->post_types(),
			array(
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
				'identity'    => ! empty( $_POST['site_identity'] ),
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
				'general'     => ! empty( $_POST['site_general'] ),
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
				'menus'       => ! empty( $_POST['site_menus'] ),
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
				'widgets'     => ! empty( $_POST['site_widgets'] ),
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
				'authors'     => ! empty( $_POST['import_authors'] ),
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
				'keep_admins' => ! empty( $_POST['import_authors'] ) && ! empty( $_POST['authors_keep_admins'] ),
			)
		);
		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( array( 'message' => $result['message'] ?? __( 'Import failed.', 'wpmove-migration-connector' ) ) );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Rapport pré-import d'un fichier : ce qu'il contient et ce que l'import ferait
	 * ICI (conflits d'adresse, types ou taxonomies absents, builders non actifs).
	 * Lecture seule — rien n'est créé, le fichier n'est pas conservé.
	 */
	public function ajax_import_preflight(): void {
		$this->guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		if ( empty( $_FILES['file']['tmp_name'] ) || ! is_uploaded_file( sanitize_text_field( wp_unslash( $_FILES['file']['tmp_name'] ) ) ) ) {
			wp_send_json_error( array( 'message' => __( 'No file was uploaded.', 'wpmove-migration-connector' ) ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		$tmp = sanitize_text_field( wp_unslash( $_FILES['file']['tmp_name'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		$size = isset( $_FILES['file']['size'] ) ? (int) $_FILES['file']['size'] : 0;
		if ( $size <= 0 || $size > 32 * MB_IN_BYTES ) {
			wp_send_json_error( array( 'message' => __( 'The file is empty or too large (32 MB max).', 'wpmove-migration-connector' ) ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a freshly uploaded temp file, not a remote/WP-managed path.
		$raw  = file_get_contents( $tmp );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) || ( $data['format'] ?? '' ) !== WPMVC_Portable::FORMAT ) {
			wp_send_json_error( array( 'message' => __( 'This is not a valid WPMove Migration Connector export file.', 'wpmove-migration-connector' ) ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		wp_send_json_success( array( 'findings' => WPMVC_Preflight::file_findings( $data, ! empty( $_POST['authors_keep_admins'] ) ) ) );
	}

	/**
	 * Persiste la liste des taxonomies que le site expose désormais via REST
	 * (opt-in explicite, cf. WPMVC_Rest_Exposure).
	 */
	public function ajax_save_rest_exposure(): void {
		$this->guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in guard(); values sanitized in WPMVC_Rest_Exposure::save_opted_in().
		$raw = isset( $_POST['taxonomies'] ) && is_array( $_POST['taxonomies'] ) ? wp_unslash( $_POST['taxonomies'] ) : array();
		WPMVC_Rest_Exposure::save_opted_in( $raw );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in guard(); values sanitized in WPMVC_Rest_Exposure::save_opted_in_types().
		$raw_types = isset( $_POST['post_types'] ) && is_array( $_POST['post_types'] ) ? wp_unslash( $_POST['post_types'] ) : array();
        WPMVC_Rest_Exposure::save_opted_in_types( $raw_types );
		wp_send_json_success( array( 'message' => __( 'Taxonomy visibility settings saved.', 'wpmove-migration-connector' ) ) );
	}

	/* Helpers */

	/**
	 * Public post types selectable in the file export/import UI. Excludes
	 * 'attachment' — this plugin only moves post content/meta/terms, never the
	 * underlying file, so offering "Media" here would let a user export/import
	 * media items with no file attached (see WPMVC_Portable::sanitize_types()).
	 *
	 * @return WP_Post_Type[]
	 */
	private function file_mode_post_types(): array {
		return array_filter(
			get_post_types( array( 'public' => true ), 'objects' ),
			static function ( $pt ) {
				return 'attachment' !== $pt->name;
			}
		);
	}

	/**
	 * Carte "Taxonomy REST visibility" — réglage permanent du site, pas une
	 * étape du run en cours : pas de badge wpmvc-step, pas de data-modes.
	 * Masquée entièrement si aucune taxonomie n'a besoin de ce correctif.
	 */
	private function render_rest_exposure_card(): void {
		$taxonomies = WPMVC_Rest_Exposure::discover();
		$types      = WPMVC_Rest_Exposure::discover_post_types();
		if ( empty( $taxonomies ) && empty( $types ) ) {
			return;
		}
		$opted_in       = WPMVC_Rest_Exposure::get_opted_in();
		$opted_in_types = WPMVC_Rest_Exposure::get_opted_in_types();
		?>
		<div class="wpmvc-card" id="wpmvc-card-rest-exposure">
			<h2><?php esc_html_e( 'REST API visibility', 'wpmove-migration-connector' ); ?></h2>
			<p class="wpmvc-hint"><?php esc_html_e( "Some content types or taxonomies on this site aren't visible to WPMove because they weren't registered with REST API support. This matters on the site WPMove reads through the REST API: the source for a direct or pull migration, the target for a push.", 'wpmove-migration-connector' ); ?></p>
			<p class="wpmvc-hint"><strong><?php esc_html_e( "Exposing an item here makes it publicly readable through this site's REST API — not just to WPMove. Only enable what you're comfortable exposing.", 'wpmove-migration-connector' ); ?></strong></p>
			<?php if ( $types ) : ?>
			<p class="wpmvc-label"><?php esc_html_e( 'Content types', 'wpmove-migration-connector' ); ?></p>
			<div class="wpmvc-field">
				<?php foreach ( $types as $type ) : ?>
				<label class="wpmvc-check">
					<input type="checkbox" class="wpmvc-rest-exposure-type" value="<?php echo esc_attr( $type['name'] ); ?>"<?php checked( in_array( $type['name'], $opted_in_types, true ) ); ?>>
					<?php echo esc_html( $type['label'] ); ?> <code><?php echo esc_html( $type['name'] ); ?></code>
				</label>
				<?php endforeach; ?>
			</div>
			<?php endif; ?>
			<?php if ( $taxonomies ) : ?>
			<p class="wpmvc-label"><?php esc_html_e( 'Taxonomies', 'wpmove-migration-connector' ); ?></p>
			<div class="wpmvc-field">
				<?php foreach ( $taxonomies as $tax ) : ?>
				<label class="wpmvc-check">
					<input type="checkbox" class="wpmvc-rest-exposure-tax" value="<?php echo esc_attr( $tax['name'] ); ?>"<?php checked( in_array( $tax['name'], $opted_in, true ) ); ?>>
					<?php
					printf(
						/* translators: 1: taxonomy label, 2: comma-separated list of post type names it's attached to. */
						esc_html__( '%1$s — attached to: %2$s', 'wpmove-migration-connector' ),
						esc_html( $tax['label'] ),
						esc_html( implode( ', ', $tax['object_type'] ) )
					);
					?>
				</label>
				<?php endforeach; ?>
			</div>
			<?php endif; ?>
			<button type="button" class="wpmvc-btn wpmvc-btn--primary" id="wpmvc-save-rest-exposure"><?php esc_html_e( 'Save', 'wpmove-migration-connector' ); ?></button>
		</div>
		<?php
	}

	private function guard(): void {
		check_ajax_referer( 'wpmvc_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden.', 'wpmove-migration-connector' ) ) );
		}
	}

	private function post( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	/**
	 * The JS already prevents unchecking every post type box, but a request
	 * that bypasses the UI (or a bug) could still submit an empty list — fail
	 * loudly here instead of silently defaulting to 'post', which used to hide
	 * the fact that nothing meaningful had actually been selected.
	 */
	private function post_types(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in guard(); values sanitized via sanitize_key below.
		$raw   = isset( $_POST['post_types'] ) && is_array( $_POST['post_types'] ) ? wp_unslash( $_POST['post_types'] ) : array();
		$types = array_filter( array_map( 'sanitize_key', $raw ) );
		if ( empty( $types ) ) {
			wp_send_json_error( array( 'message' => __( 'Select at least one post type.', 'wpmove-migration-connector' ) ) );
		}
		return $types;
	}
}
