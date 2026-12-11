<?php
/**
 * Dashboard widget registration and rendering.
 *
 * @package AdvancedDashboardWidgets
 */

defined( 'ABSPATH' ) || exit;

class ADVDW_Dashboard {

	public static function init() {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		// 'admin_footer' runs before footer scripts are printed; 'admin_footer-index.php' runs after,
		// which left the dialog and popover missing when admin.js initialised.
		add_action( 'admin_footer', array( __CLASS__, 'maybe_render_dialog' ) );
		add_action( 'admin_notices', array( __CLASS__, 'maybe_render_welcome' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
	}

	/**
	 * The System Overview is always a full-width panel above the columns.
	 * This class lets CSS keep it out of sight until admin.js has moved it.
	 *
	 * @param string $classes Space-separated body classes.
	 * @return string
	 */
	public static function body_class( $classes ) {
		$screen = get_current_screen();
		if ( $screen && 'dashboard' === $screen->id && current_user_can( advdw_capability() ) ) {
			$classes .= ' advdw-overview-is-wide';
		}
		return $classes;
	}

	/**
	 * Full-width welcome banner with the plugin's settings, shown until an
	 * admin clicks "Save and close" (which sets hide_settings_widget).
	 * 'admin_notices' prints above the page heading, so a small script moves
	 * it to just above the widgets. It stays hidden until it has moved.
	 */
	public static function maybe_render_welcome() {
		$screen = get_current_screen();
		if ( ! $screen || 'dashboard' !== $screen->id || ! current_user_can( 'manage_options' ) || ! current_user_can( advdw_capability() ) || ADVDW_Settings::enabled( 'hide_settings_widget' ) ) {
			return;
		}
		$features = array(
			'heart'     => __( 'Site health', 'advanced-dashboard-widgets' ),
			'update'    => __( 'One-click updates', 'advanced-dashboard-widgets' ),
			'database'  => __( 'Server & database', 'advanced-dashboard-widgets' ),
			'email-alt' => __( 'Email delivery', 'advanced-dashboard-widgets' ),
			'warning'   => __( 'Error log', 'advanced-dashboard-widgets' ),
		);
		?>
		<div id="advdw-welcome" class="advdw-welcome-banner" hidden>
			<div class="advdw-welcome-inner">
				<div class="advdw-welcome-intro">
					<span class="advdw-welcome-badge dashicons dashicons-dashboard" aria-hidden="true"></span>
					<div class="advdw-welcome-copy">
						<p class="advdw-welcome-eyebrow"><?php esc_html_e( 'Advanced Dashboard Widgets', 'advanced-dashboard-widgets' ); ?></p>
						<h2 class="advdw-welcome-heading"><?php esc_html_e( 'Welcome! Your whole site, at a glance.', 'advanced-dashboard-widgets' ); ?></h2>
						<p class="advdw-welcome-lead"><?php esc_html_e( 'Everything you need to keep this site healthy, up to date and running smoothly, right here on your dashboard. We\'ve improved on the WordPress defaults and cleared out the bloat, replacing the stock widgets with tools that tell you what\'s actually going on.', 'advanced-dashboard-widgets' ); ?></p>
						<ul class="advdw-welcome-features">
							<?php foreach ( $features as $icon => $label ) : ?>
								<li><span class="dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span><?php echo esc_html( $label ); ?></li>
							<?php endforeach; ?>
						</ul>
					</div>
				</div>
				<div class="advdw-welcome-panel">
					<?php ADVDW_Settings::render_welcome_form(); ?>
				</div>
			</div>
		</div>
		<script>
		document.addEventListener( 'DOMContentLoaded', function () {
			var banner = document.getElementById( 'advdw-welcome' );
			var target = document.getElementById( 'welcome-panel' ) || document.getElementById( 'dashboard-widgets-wrap' );
			if ( banner && target ) {
				target.parentNode.insertBefore( banner, target );
				banner.hidden = false;
			}
		} );
		</script>
		<?php
	}

	public static function register() {
		if ( ! current_user_can( advdw_capability() ) ) {
			return;
		}

		// Default layout across the four dashboard columns (normal, side,
		// column3, column4), in order. The System Overview is always moved
		// above the columns (see admin.js). Users who have dragged widgets
		// around keep their own layout.
		$widgets = array(
			'advdw_overview' => array( __( 'System Overview', 'advanced-dashboard-widgets' ), 'render_overview', 'normal', 'high' ),
			'advdw_debloat'  => array( __( 'De-bloat', 'advanced-dashboard-widgets' ), 'render_debloat', 'normal', 'high' ),
			'advdw_health'   => array( __( 'Health Checks', 'advanced-dashboard-widgets' ), 'render_health', 'normal', 'high' ),
			'advdw_notices'  => array( __( 'Notices', 'advanced-dashboard-widgets' ), 'render_notices', 'side', 'high' ),
			'advdw_email'    => array( __( 'Email Delivery', 'advanced-dashboard-widgets' ), 'render_email', 'side', 'high' ),
			'advdw_server'   => array( __( 'Server, PHP & Database', 'advanced-dashboard-widgets' ), 'render_server', 'column3', 'high' ),
			'advdw_plugins'  => array( __( 'Plugins', 'advanced-dashboard-widgets' ), 'render_plugins', 'column3', 'high' ),
			'advdw_debug'    => array( __( 'Debugging & Error Log', 'advanced-dashboard-widgets' ), 'render_debug', 'column4', 'high' ),
			'advdw_content'  => array( __( 'Content', 'advanced-dashboard-widgets' ), 'render_content', 'column4', 'high' ),
			'advdw_themes'   => array( __( 'Themes', 'advanced-dashboard-widgets' ), 'render_themes', 'column4', 'high' ),
		);

		// De-bloat only shows when there's something to clean up.
		if ( ADVDW_Cleanup::is_clear() ) {
			unset( $widgets['advdw_debloat'] );
		}

		foreach ( apply_filters( 'advdw_widgets', $widgets ) as $id => $widget ) {
			wp_add_dashboard_widget( $id, $widget[0], array( __CLASS__, $widget[1] ), null, null, $widget[2], $widget[3] );
		}

		self::prefix_screen_options_labels( $widgets );

		// Optionally hide WordPress's own dashboard widgets (the Welcome panel isn't a widget, so it stays).
		if ( ADVDW_Settings::enabled( 'hide_core_widgets' ) ) {
			$core_widgets = array(
				'dashboard_site_health',
				'dashboard_right_now',
				'dashboard_activity',
				'dashboard_quick_press',
				'dashboard_primary',
				'dashboard_php_nag',
				'dashboard_browser_nag',
			);
			foreach ( $core_widgets as $core_widget ) {
				foreach ( array( 'normal', 'side', 'column3', 'column4' ) as $context ) {
					remove_meta_box( $core_widget, 'dashboard', $context );
				}
			}
		}
	}

	/**
	 * Prefix this plugin's widgets with "ADW" in Screen Options only. Core uses
	 * the '__widget_basename' arg for that list, and the title for the heading.
	 *
	 * @param array $widgets Widget definitions keyed by ID.
	 */
	private static function prefix_screen_options_labels( $widgets ) {
		global $wp_meta_boxes;

		if ( empty( $wp_meta_boxes['dashboard'] ) ) {
			return;
		}

		foreach ( $wp_meta_boxes['dashboard'] as $context => $priorities ) {
			foreach ( $priorities as $priority => $boxes ) {
				foreach ( $boxes as $id => $box ) {
					if ( ! $box || ! isset( $widgets[ $id ] ) || ! is_array( $box['args'] ) ) {
						continue;
					}
					/* translators: %s: widget title */
					$wp_meta_boxes['dashboard'][ $context ][ $priority ][ $id ]['args']['__widget_basename'] = sprintf( __( 'ADW %s', 'advanced-dashboard-widgets' ), $widgets[ $id ][0] );
				}
			}
		}
	}

	/**
	 * Sort the Screen Options checkboxes alphabetically. Core lists them by
	 * column and priority, and has no filter for the order, so this runs in JS.
	 */
	private static function sort_screen_options_script() {
		return "document.querySelectorAll( '#screen-options-wrap .metabox-prefs-container' ).forEach( function ( list ) {
	Array.prototype.slice.call( list.querySelectorAll( ':scope > label' ) )
		.sort( function ( a, b ) {
			return a.textContent.trim().localeCompare( b.textContent.trim(), undefined, { sensitivity: 'base', numeric: true } );
		} )
		.forEach( function ( label ) {
			list.appendChild( label );
		} );
} );";
	}

	/**
	 * Plugin version plus the file's modification time, so browsers never
	 * keep a stale copy after the file changes.
	 *
	 * @param string $file Path relative to the plugin folder.
	 * @return string
	 */
	private static function asset_version( $file ) {
		$mtime = @filemtime( ADVDW_DIR . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return ADVDW_VERSION . ( $mtime ? '.' . $mtime : '' );
	}

	/**
	 * Asset URL with the version in its own query arg. Security and
	 * optimisation plugins often strip "?ver=" from static resources, which
	 * leaves browsers holding a stale copy for as long as the server's
	 * cache headers allow. Pass null as the enqueue version alongside this.
	 *
	 * @param string $file Path relative to the plugin folder.
	 * @return string
	 */
	private static function asset_url( $file ) {
		return add_query_arg( 'advdw', self::asset_version( $file ), ADVDW_URL . $file );
	}

	public static function enqueue( $hook ) {
		if ( 'tools_page_' . ADVDW_Error_Log::PAGE === $hook ) {
			wp_enqueue_style( 'advdw-admin', self::asset_url( 'assets/css/admin.css' ), array(), ADVDW_VERSION );
			return;
		}

		if ( 'index.php' !== $hook ) {
			return;
		}

		// For every user, since it orders all widgets, not just this plugin's.
		wp_add_inline_script( 'common', self::sort_screen_options_script() );

		if ( ! current_user_can( advdw_capability() ) ) {
			return;
		}

		add_thickbox();
		wp_enqueue_style( 'advdw-admin', self::asset_url( 'assets/css/admin.css' ), array( 'dashicons' ), ADVDW_VERSION );
		wp_enqueue_script( 'advdw-admin', self::asset_url( 'assets/js/admin.js' ), array( 'jquery', 'wp-a11y' ), ADVDW_VERSION, true );

		$core = ADVDW_Data::core();

		wp_localize_script(
			'advdw-admin',
			'advdwData',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'advdw_action' ),
				'updatesNonce' => wp_create_nonce( 'updates' ),
				'updates'      => ADVDW_Data::pending_updates(),
				'core'         => $core['update'] && current_user_can( 'update_core' ) ? array(
					'from'       => $core['version'],
					'to'         => $core['update']['version'],
					'locale'     => $core['update']['locale'],
					'compatible' => $core['update']['compatible'],
				) : null,
				'translations' => current_user_can( 'update_languages' ) ? $core['translations'] : 0,
				'hiddenNotices' => ADVDW_Notices::hidden(),
				'can'          => array(
					'updatePlugins' => current_user_can( 'update_plugins' ),
					'updateThemes'  => current_user_can( 'update_themes' ),
				),
				'i18n'         => array(
					'updating'         => __( 'Updating…', 'advanced-dashboard-widgets' ),
					'updated'          => __( 'Updated!', 'advanced-dashboard-widgets' ),
					'updateFailed'     => __( 'Update failed', 'advanced-dashboard-widgets' ),
					'retry'            => __( 'Retry', 'advanced-dashboard-widgets' ),
					'deactivating'     => __( 'Deactivating…', 'advanced-dashboard-widgets' ),
					'activating'       => __( 'Activating…', 'advanced-dashboard-widgets' ),
					'deleting'         => __( 'Deleting…', 'advanced-dashboard-widgets' ),
					'activate'         => __( 'Activate', 'advanced-dashboard-widgets' ),
					'deactivate'       => __( 'Deactivate', 'advanced-dashboard-widgets' ),
					'active'           => __( 'Active', 'advanced-dashboard-widgets' ),
					'inactive'         => __( 'Inactive', 'advanced-dashboard-widgets' ),
					'enableAuto'       => __( 'Enable auto-updates', 'advanced-dashboard-widgets' ),
					'disableAuto'      => __( 'Disable auto-updates', 'advanced-dashboard-widgets' ),
					'autoOn'           => __( 'Auto-updates on', 'advanced-dashboard-widgets' ),
					/* translators: %s: plugin name */
					'confirmDeactivate' => __( 'Deactivate "%s"?', 'advanced-dashboard-widgets' ),
					/* translators: %s: plugin name */
					'confirmDeactivateSelf' => __( 'Deactivate "%s"? These dashboard widgets will disappear.', 'advanced-dashboard-widgets' ),
					/* translators: %s: plugin name */
					'confirmActivate'  => __( 'Activate "%s"?', 'advanced-dashboard-widgets' ),
					/* translators: %s: plugin name */
					'confirmDelete'    => __( "Permanently delete \"%s\" and all of its files?\n\nThis cannot be undone.", 'advanced-dashboard-widgets' ),
					/* translators: %s: plugin name */
					'confirmDeleteActive' => __( "\"%s\" is active. It will be deactivated and then permanently deleted along with all of its files.\n\nThis cannot be undone. Continue?", 'advanced-dashboard-widgets' ),
					/* translators: %s: theme name */
					'confirmActivateTheme' => __( 'Switch the site\'s theme to "%s"? Visitors will see the change immediately.', 'advanced-dashboard-widgets' ),
					'confirmClearLog'  => __( 'Permanently clear the error log? This cannot be undone.', 'advanced-dashboard-widgets' ),
					'genericError'     => __( 'Something went wrong. Please try again.', 'advanced-dashboard-widgets' ),
					'errHandlerMissing' => __( 'The server didn\'t recognise this request. This usually means Advanced Dashboard Widgets has been deactivated (for example by a database migration) or this page is out of date. Reload the dashboard and try again.', 'advanced-dashboard-widgets' ),
					'errSession'       => __( 'Your login session or security token has expired. Reload the dashboard and try again.', 'advanced-dashboard-widgets' ),
					'errTimeout'       => __( 'The server took too long to respond. The update may still finish in the background — reload the dashboard to check.', 'advanced-dashboard-widgets' ),
					'errNetwork'       => __( 'Couldn\'t reach the server. Check your connection and try again.', 'advanced-dashboard-widgets' ),
					/* translators: %s: HTTP status code */
					'errServer'        => __( 'The server returned an error (HTTP %s). Check the error log for details.', 'advanced-dashboard-widgets' ),
					/* translators: %s: HTTP status code */
					'errUnexpected'    => __( 'Unexpected response from the server (HTTP %s).', 'advanced-dashboard-widgets' ),
					'fsError'          => __( 'WordPress needs FTP/SSH credentials to modify files on this server. Please use the Plugins or Themes screen instead.', 'advanced-dashboard-widgets' ),
					'activationFailed' => __( 'Activation failed. The plugin may have triggered a fatal error — check the error log.', 'advanced-dashboard-widgets' ),
					'loading'          => __( 'Loading…', 'advanced-dashboard-widgets' ),
					'copied'           => __( 'Copied!', 'advanced-dashboard-widgets' ),
					'checking'         => __( 'Checking…', 'advanced-dashboard-widgets' ),
					'noticeHide'       => __( 'Hide', 'advanced-dashboard-widgets' ),
					'noticeRestore'    => __( 'Show again', 'advanced-dashboard-widgets' ),
					'noticesDismissed' => __( 'All notices dismissed.', 'advanced-dashboard-widgets' ),
					'confirmDeletePlugins' => __( "Permanently delete every inactive plugin and its files?\n\nThis cannot be undone.", 'advanced-dashboard-widgets' ),
					'confirmDeleteThemes'  => __( "Permanently delete every inactive theme listed?\n\nThis cannot be undone.", 'advanced-dashboard-widgets' ),
					'confirmDeleteSpam'    => __( 'Permanently delete all spam comments?', 'advanced-dashboard-widgets' ),
					'confirmDeleteTrash'   => __( 'Permanently delete all comments in the trash?', 'advanced-dashboard-widgets' ),
					'confirmDeleteAll'     => __( "Permanently delete EVERY comment on the site, including approved ones?\n\nThis cannot be undone.", 'advanced-dashboard-widgets' ),
					'confirmCommentsOff'   => __( 'Turn comments off across the whole site? Comment forms close, existing comments are hidden, and Comments disappears from the admin. Nothing is deleted, and you can turn them back on here.', 'advanced-dashboard-widgets' ),
					'confirmDeactivateSelected' => __( 'Deactivate the selected plugins?', 'advanced-dashboard-widgets' ),
					'healthRunning'    => __( 'Running the WordPress Site Health tests…', 'advanced-dashboard-widgets' ),
					'testUnavailable'  => __( 'A test is unavailable', 'advanced-dashboard-widgets' ),
					'unavailable'      => __( 'Unavailable', 'advanced-dashboard-widgets' ),
					'sending'          => __( 'Sending…', 'advanced-dashboard-widgets' ),
					'testSent'         => __( 'Test email sent.', 'advanced-dashboard-widgets' ),
					'testFailed'       => __( 'Test email failed.', 'advanced-dashboard-widgets' ),
					'nothingSelected'  => __( 'Nothing selected.', 'advanced-dashboard-widgets' ),
					/* translators: %d: number of updates */
					'updateSelected'   => __( 'Update selected (%d)', 'advanced-dashboard-widgets' ),
					'reload'           => __( 'Reload dashboard', 'advanced-dashboard-widgets' ),
					'done'             => __( 'Done', 'advanced-dashboard-widgets' ),
					'coreReloadNote'   => __( 'WordPress was updated — reload the dashboard to load the new admin files.', 'advanced-dashboard-widgets' ),
					'close'            => __( 'Close', 'advanced-dashboard-widgets' ),
					'plugin'           => __( 'Plugin', 'advanced-dashboard-widgets' ),
					'theme'            => __( 'Theme', 'advanced-dashboard-widgets' ),
					'core'             => __( 'WordPress', 'advanced-dashboard-widgets' ),
					'translationsLabel' => __( 'Translations', 'advanced-dashboard-widgets' ),
					'incompatible'     => __( 'Not compatible with your PHP or WordPress version', 'advanced-dashboard-widgets' ),
					'noPackage'        => __( 'Update package unavailable (licence may be required)', 'advanced-dashboard-widgets' ),
					'coreNote'         => __( 'Runs last. The site briefly enters maintenance mode while files are replaced.', 'advanced-dashboard-widgets' ),
					'translationsNote' => '',
					/* translators: %s: version */
					'confirmCore'      => __( "Update WordPress to %s now?\n\nThe site will be in maintenance mode for a few moments. Make sure you have a recent backup.", 'advanced-dashboard-widgets' ),
					'coreFallback'     => __( 'Try the WordPress Updates screen', 'advanced-dashboard-widgets' ),
					'coreFallbackUrl'  => admin_url( 'update-core.php' ),
					/* translators: 1: number succeeded, 2: number failed */
					'doneSummary'      => __( 'Finished: %1$d updated, %2$d failed.', 'advanced-dashboard-widgets' ),
					'allUpToDate'      => __( 'Everything is up to date.', 'advanced-dashboard-widgets' ),
					'upToDate'         => __( 'Up to date', 'advanced-dashboard-widgets' ),
					'everythingUpToDate' => __( 'Everything is up to date', 'advanced-dashboard-widgets' ),
					/* translators: %s: count */
					'nUpdateShort'     => __( '%s update', 'advanced-dashboard-widgets' ),
					/* translators: %s: count */
					'nUpdatesShort'    => __( '%s updates', 'advanced-dashboard-widgets' ),
					/* translators: %s: count */
					'nUpdate'          => __( '%s update available', 'advanced-dashboard-widgets' ),
					/* translators: %s: count */
					'nUpdates'         => __( '%s updates available', 'advanced-dashboard-widgets' ),
					'active_theme'     => __( 'active', 'advanced-dashboard-widgets' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Small render helpers
	 * ------------------------------------------------------------------ */

	private static function badge( $text, $class = '' ) {
		return '<span class="advdw-badge ' . esc_attr( $class ) . '">' . esc_html( $text ) . '</span>';
	}

	/**
	 * Red "N updates" pill, or a green "Up to date" tick when there's nothing to do.
	 * The JS swaps between the two as updates complete (keyed by data-pill).
	 *
	 * @param int    $count Pending updates.
	 * @param string $key   Stat key the JS recounts.
	 * @return string
	 */
	private static function update_pill( $count, $key ) {
		if ( ! $count ) {
			return self::up_to_date_pill();
		}
		return '<span class="advdw-pill advdw-pill-update" data-pill="' . esc_attr( $key ) . '">' . esc_html(
			/* translators: %s: number of updates */
			sprintf( _n( '%s update', '%s updates', $count, 'advanced-dashboard-widgets' ), number_format_i18n( $count ) )
		) . '</span>';
	}

	private static function up_to_date_pill() {
		return '<span class="advdw-pill advdw-pill-good"><span class="dashicons dashicons-yes" aria-hidden="true"></span>' . esc_html__( 'Up to date', 'advanced-dashboard-widgets' ) . '</span>';
	}

	private static function status_icon( $status ) {
		$map = array(
			'good'        => 'dashicons-yes-alt',
			'recommended' => 'dashicons-warning',
			'critical'    => 'dashicons-dismiss',
			'info'        => 'dashicons-info-outline',
			'update'      => 'dashicons-update',
		);
		$icon = isset( $map[ $status ] ) ? $map[ $status ] : 'dashicons-marker';
		return '<span class="dashicons ' . esc_attr( $icon ) . ' advdw-status advdw-status-' . esc_attr( $status ) . '" aria-hidden="true"></span>';
	}

	/**
	 * Info icon that reveals a changelog tooltip.
	 */
	private static function info_button( $kind, $slug, $name, $from, $to ) {
		return sprintf(
			'<button type="button" class="advdw-info" data-kind="%1$s" data-slug="%2$s" data-name="%3$s" data-from="%4$s" data-to="%5$s" aria-label="%6$s" aria-expanded="false"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span></button>',
			esc_attr( $kind ),
			esc_attr( $slug ),
			esc_attr( $name ),
			esc_attr( $from ),
			esc_attr( $to ),
			/* translators: 1: name, 2: version */
			esc_attr( sprintf( __( 'What\'s new in %1$s %2$s', 'advanced-dashboard-widgets' ), $name, $to ) )
		);
	}

	private static function stat( $label, $value, $sub = '', $status = '', $stat_key = '', $url = '', $icon = '', $class = '' ) {
		$tag = $url ? 'a' : 'div';
		?>
		<<?php echo $tag; // phpcs:ignore WordPress.Security.EscapeOutput ?> class="advdw-stat <?php echo $status ? 'advdw-stat-' . esc_attr( $status ) : ''; ?> <?php echo esc_attr( $class ); ?>" <?php echo $url ? 'href="' . esc_url( $url ) . '"' : ''; ?>>
			<span class="advdw-stat-label">
				<?php if ( $icon ) : ?>
					<span class="dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
				<?php endif; ?>
				<?php echo esc_html( $label ); ?>
			</span>
			<span class="advdw-stat-value" <?php echo $stat_key ? 'data-stat="' . esc_attr( $stat_key ) . '"' : ''; ?>><?php echo esc_html( $value ); ?></span>
			<?php if ( $sub ) : ?>
				<span class="advdw-stat-sub"><?php echo wp_kses_post( $sub ); ?></span>
			<?php endif; ?>
		</<?php echo $tag; // phpcs:ignore WordPress.Security.EscapeOutput ?>>
		<?php
	}

	private static function row( $label, $value, $allow_html = false ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . ( $allow_html ? wp_kses_post( $value ) : esc_html( $value ) ) . '</td></tr>';
	}

	/* ------------------------------------------------------------------
	 * Widget: System Overview
	 * ------------------------------------------------------------------ */

	public static function render_overview() {
		$core     = ADVDW_Data::core();
		$plugins  = ADVDW_Data::plugins();
		$themes   = ADVDW_Data::themes();
		$pending  = ADVDW_Data::pending_updates();
		$total    = count( $pending ) + ( $core['update'] ? 1 : 0 ) + ( $core['translations'] ? 1 : 0 );
		$p_update = wp_list_filter( $pending, array( 'type' => 'plugin' ) );
		$t_update = wp_list_filter( $pending, array( 'type' => 'theme' ) );
		$active   = $themes['active'];
		$public   = (bool) get_option( 'blog_public' );
		$new_mail = get_option( 'new_admin_email' );

		$n_updates = function ( $n ) {
			/* translators: %s: number of updates */
			return sprintf( _n( '%s update available', '%s updates available', $n, 'advanced-dashboard-widgets' ), number_format_i18n( $n ) );
		};
		$ok        = self::status_icon( 'good' ) . esc_html__( 'Up to date', 'advanced-dashboard-widgets' );
		?>
		<div class="advdw-widget advdw-overview">
			<div class="advdw-cards">
				<?php
				// PHP.
				$php       = self::php_state();
				$php_class = array(
					'good'        => '',
					'recommended' => 'is-warning',
					'critical'    => 'is-critical',
				);
				?>
				<div class="advdw-card <?php echo esc_attr( $php_class[ $php['status'] ] ); ?>">
					<div class="advdw-card-head">
						<span class="advdw-card-icon" aria-hidden="true"><span class="dashicons dashicons-editor-code"></span></span>
						<div>
							<span class="advdw-card-label">PHP</span>
							<span class="advdw-card-value"><?php echo esc_html( PHP_VERSION ); ?></span>
						</div>
					</div>
					<div class="advdw-card-status">
						<span class="advdw-item-meta"><?php echo self::status_icon( $php['status'] ) . esc_html( $php['summary'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
					</div>
					<div class="advdw-item-actions">
						<a class="button button-small advdw-jump" href="<?php echo esc_url( admin_url( 'site-health.php?tab=debug' ) ); ?>" data-widget="advdw_server"><?php esc_html_e( 'View details', 'advanced-dashboard-widgets' ); ?></a>
					</div>
				</div>

				<?php // WordPress. ?>
				<div class="advdw-card <?php echo $core['update'] ? 'has-update' : ''; ?>" data-update-row="core">
					<div class="advdw-card-head">
						<span class="advdw-card-icon" aria-hidden="true"><span class="dashicons dashicons-wordpress"></span></span>
						<div>
							<span class="advdw-card-label">WordPress</span>
							<span class="advdw-card-value" data-stat="core-version"><?php echo esc_html( $core['version'] ); ?></span>
						</div>
					</div>
					<div class="advdw-card-status">
						<?php if ( $core['update'] ) : ?>
							<span class="advdw-item-update advdw-row-status">
								<?php
								printf(
									/* translators: 1: version, 2: minor or major */
									esc_html__( '%1$s available (%2$s)', 'advanced-dashboard-widgets' ),
									esc_html( $core['update']['version'] ),
									$core['update']['major'] ? esc_html__( 'major release', 'advanced-dashboard-widgets' ) : esc_html__( 'maintenance release', 'advanced-dashboard-widgets' )
								);
								echo self::info_button( 'core', 'wordpress', 'WordPress', $core['version'], $core['update']['version'] ); // phpcs:ignore WordPress.Security.EscapeOutput
								?>
							</span>
						<?php else : ?>
							<span class="advdw-item-meta advdw-row-status"><?php echo $ok; // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
						<?php endif; ?>
						<span class="advdw-item-error" role="alert" hidden></span>
					</div>
					<?php if ( $core['update'] && current_user_can( 'update_core' ) ) : ?>
						<div class="advdw-item-actions">
							<?php if ( $core['update']['compatible'] ) : ?>
								<button type="button" class="button button-small advdw-core-update"><?php esc_html_e( 'Update WordPress', 'advanced-dashboard-widgets' ); ?></button>
							<?php else : ?>
								<span class="advdw-text-error">
									<?php
									/* translators: %s: PHP version */
									printf( esc_html__( 'Requires PHP %s', 'advanced-dashboard-widgets' ), esc_html( $core['update']['requires_php'] ) );
									?>
								</span>
							<?php endif; ?>
						</div>
					<?php endif; ?>
				</div>

				<?php // Theme. ?>
				<div class="advdw-card <?php echo $t_update ? 'has-update' : ''; ?>" data-update-row="theme">
					<div class="advdw-card-head">
						<?php if ( $active && $active['screenshot'] ) : ?>
							<img class="advdw-card-shot" src="<?php echo esc_url( $active['screenshot'] ); ?>" alt="" loading="lazy">
						<?php else : ?>
							<span class="advdw-card-icon" aria-hidden="true"><span class="dashicons dashicons-admin-appearance"></span></span>
						<?php endif; ?>
						<div>
							<span class="advdw-card-label"><?php esc_html_e( 'Theme', 'advanced-dashboard-widgets' ); ?></span>
							<span class="advdw-card-value advdw-card-value-text"><?php echo esc_html( $active ? $active['name'] : '—' ); ?></span>
							<?php if ( $active ) : ?>
								<span class="advdw-item-meta"><?php echo esc_html( $active['version'] . ( $active['parent'] ? ' · ' . sprintf( /* translators: %s: parent theme */ __( 'child of %s', 'advanced-dashboard-widgets' ), $active['parent'] ) : '' ) ); ?></span>
							<?php endif; ?>
						</div>
					</div>
					<div class="advdw-card-status">
						<?php if ( $t_update ) : ?>
							<span class="advdw-item-update advdw-row-status"><?php echo esc_html( $n_updates( count( $t_update ) ) ); ?></span>
						<?php else : ?>
							<span class="advdw-item-meta advdw-row-status"><?php echo $ok; // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
						<?php endif; ?>
					</div>
					<?php if ( $t_update && current_user_can( 'update_themes' ) ) : ?>
						<div class="advdw-item-actions">
							<button type="button" class="button button-small advdw-update-all" data-scope="theme"><?php echo esc_html( _n( 'Update theme', 'Update themes', count( $t_update ), 'advanced-dashboard-widgets' ) ); ?></button>
						</div>
					<?php endif; ?>
				</div>

				<?php // Plugins. ?>
				<div class="advdw-card <?php echo $p_update ? 'has-update' : ''; ?>" data-update-row="plugin">
					<div class="advdw-card-head">
						<span class="advdw-card-icon" aria-hidden="true"><span class="dashicons dashicons-admin-plugins"></span></span>
						<div>
							<span class="advdw-card-label"><?php esc_html_e( 'Plugins', 'advanced-dashboard-widgets' ); ?></span>
							<span class="advdw-card-value" data-stat="plugins-total"><?php echo esc_html( number_format_i18n( $plugins['total'] ) ); ?></span>
							<span class="advdw-item-meta">
								<?php
								/* translators: %s: count */
								printf( esc_html__( '%s active', 'advanced-dashboard-widgets' ), '<span data-stat="plugins-active">' . esc_html( number_format_i18n( $plugins['active'] ) ) . '</span>' );
								?>
							</span>
						</div>
					</div>
					<div class="advdw-card-status">
						<?php if ( $p_update ) : ?>
							<span class="advdw-item-update advdw-row-status"><?php echo esc_html( $n_updates( count( $p_update ) ) ); ?></span>
						<?php else : ?>
							<span class="advdw-item-meta advdw-row-status"><?php echo $ok; // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
						<?php endif; ?>
					</div>
					<?php if ( $p_update && current_user_can( 'update_plugins' ) ) : ?>
						<div class="advdw-item-actions">
							<button type="button" class="button button-small advdw-update-all" data-scope="plugin"><?php echo esc_html( _n( 'Update plugin', 'Update plugins', count( $p_update ), 'advanced-dashboard-widgets' ) ); ?></button>
						</div>
					<?php endif; ?>
				</div>

				<?php // Translations. ?>
				<div class="advdw-card <?php echo $core['translations'] ? 'has-update' : ''; ?>" data-update-row="translations">
					<div class="advdw-card-head">
						<span class="advdw-card-icon" aria-hidden="true"><span class="dashicons dashicons-translation"></span></span>
						<div>
							<span class="advdw-card-label"><?php esc_html_e( 'Translations', 'advanced-dashboard-widgets' ); ?></span>
							<span class="advdw-card-value advdw-card-value-text"><?php echo esc_html( $core['locale'] ); ?></span>
						</div>
					</div>
					<div class="advdw-card-status">
						<?php if ( $core['translations'] ) : ?>
							<span class="advdw-item-update advdw-row-status"><?php echo esc_html( $n_updates( $core['translations'] ) ); ?></span>
						<?php else : ?>
							<span class="advdw-item-meta advdw-row-status"><?php echo $ok; // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
						<?php endif; ?>
						<span class="advdw-item-error" role="alert" hidden></span>
					</div>
					<?php if ( $core['translations'] && current_user_can( 'update_languages' ) ) : ?>
						<div class="advdw-item-actions">
							<button type="button" class="button button-small advdw-translations-update"><?php esc_html_e( 'Update translations', 'advanced-dashboard-widgets' ); ?></button>
						</div>
					<?php endif; ?>
				</div>

				<?php self::render_status_cards(); ?>
			</div>

			<?php // Updates, plus site settings worth keeping an eye on: one row when there's room. ?>
			<div class="advdw-facts">
				<?php // Overall update status. ?>
				<div class="advdw-banner <?php echo $total ? 'is-update' : 'is-good'; ?>" data-banner>
					<span class="advdw-banner-icon" aria-hidden="true"><span class="dashicons <?php echo $total ? 'dashicons-update' : 'dashicons-yes'; ?>"></span></span>
					<div class="advdw-banner-text">
						<strong data-banner-title><?php echo esc_html( $total ? $n_updates( $total ) : __( 'Everything is up to date', 'advanced-dashboard-widgets' ) ); ?></strong>
						<span class="advdw-footnote">
							<?php
							if ( $core['last_checked'] ) {
								/* translators: %s: human time diff */
								printf( esc_html__( 'Last checked %s ago', 'advanced-dashboard-widgets' ), esc_html( human_time_diff( $core['last_checked'] ) ) );
							} else {
								esc_html_e( 'Not checked for updates yet', 'advanced-dashboard-widgets' );
							}
							?>
							<?php // A reload arrow, not the update icon: this only checks, it never installs anything. ?>
							<button type="button" class="advdw-icon-button advdw-icon-button-text advdw-check-updates" title="<?php esc_attr_e( 'Check for updates now (nothing is installed)', 'advanced-dashboard-widgets' ); ?>">
								<span class="dashicons dashicons-image-rotate" aria-hidden="true"></span>
								<span><?php esc_html_e( 'Check now', 'advanced-dashboard-widgets' ); ?></span>
							</button>
						</span>
					</div>
					<?php if ( $total ) : ?>
						<button type="button" class="button button-primary advdw-update-all" data-scope="all">
							<span class="dashicons dashicons-update" aria-hidden="true"></span>
							<span>
								<?php
								/* translators: %s: count */
								printf( esc_html__( 'Update all (%s)', 'advanced-dashboard-widgets' ), '<span data-stat="updates-total">' . esc_html( number_format_i18n( $total ) ) . '</span>' );
								?>
							</span>
						</button>
					<?php endif; ?>
				</div>

				<div class="advdw-fact <?php echo $public ? '' : ( 'production' === $core['environment'] ? 'is-critical' : 'is-warning' ); ?>">
					<span class="dashicons <?php echo $public ? 'dashicons-visibility' : 'dashicons-hidden'; ?>" aria-hidden="true"></span>
					<div>
						<span class="advdw-card-label"><?php esc_html_e( 'Search engines', 'advanced-dashboard-widgets' ); ?></span>
						<?php if ( $public ) : ?>
							<span><?php echo self::status_icon( 'good' ); // phpcs:ignore WordPress.Security.EscapeOutput ?><?php esc_html_e( 'Visible', 'advanced-dashboard-widgets' ); ?></span>
						<?php else : ?>
							<span><?php echo self::status_icon( 'production' === $core['environment'] ? 'critical' : 'recommended' ); // phpcs:ignore WordPress.Security.EscapeOutput ?><?php esc_html_e( 'Hidden from search engines', 'advanced-dashboard-widgets' ); ?></span>
						<?php endif; ?>
					</div>
					<?php if ( current_user_can( 'manage_options' ) ) : ?>
						<a class="advdw-fact-link" href="<?php echo esc_url( admin_url( 'options-reading.php' ) ); ?>"><?php esc_html_e( 'Change', 'advanced-dashboard-widgets' ); ?></a>
					<?php endif; ?>
				</div>
				<div class="advdw-fact">
					<span class="dashicons dashicons-email-alt" aria-hidden="true"></span>
					<div>
						<span class="advdw-card-label"><?php esc_html_e( 'Admin email', 'advanced-dashboard-widgets' ); ?></span>
						<a href="mailto:<?php echo esc_attr( $core['admin_email'] ); ?>"><?php echo esc_html( $core['admin_email'] ); ?></a>
						<?php if ( $new_mail && $new_mail !== $core['admin_email'] ) : ?>
							<span class="advdw-item-meta">
								<?php
								/* translators: %s: email */
								printf( esc_html__( 'Change to %s awaiting confirmation', 'advanced-dashboard-widgets' ), esc_html( $new_mail ) );
								?>
							</span>
						<?php endif; ?>
					</div>
					<?php if ( current_user_can( 'manage_options' ) ) : ?>
						<a class="advdw-fact-link" href="<?php echo esc_url( admin_url( 'options-general.php#new_admin_email' ) ); ?>"><?php esc_html_e( 'Change', 'advanced-dashboard-widgets' ); ?></a>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Overview cards summarising the Email, Health and Debugging widgets.
	 * Each links to its full widget (or the matching admin screen if hidden).
	 */
	private static function render_status_cards() {
		$cards = array();

		// Email delivery.
		$mail     = ADVDW_Mail::detect();
		$failures = array_filter(
			ADVDW_Mail::failures(),
			function ( $failure ) {
				return $failure['time'] > time() - WEEK_IN_SECONDS;
			}
		);
		$errors   = ! empty( $mail['config']['errors'] );
		if ( $failures || $errors ) {
			$status = 'critical';
			$text   = $failures
				/* translators: %s: count */
				? sprintf( _n( '%s failed email in the last 7 days', '%s failed emails in the last 7 days', count( $failures ), 'advanced-dashboard-widgets' ), number_format_i18n( count( $failures ) ) )
				/* translators: %s: plugin name */
				: sprintf( __( '%s is reporting errors', 'advanced-dashboard-widgets' ), $mail['primary']['name'] );
		} elseif ( ! $mail['primary'] ) {
			$status = 'recommended';
			$text   = __( 'No SMTP plugin — using PHP mail()', 'advanced-dashboard-widgets' );
		} else {
			$status = 'good';
			$text   = __( 'No failed emails in the last 7 days', 'advanced-dashboard-widgets' );
		}
		$cards[] = array(
			'widget' => 'advdw_email',
			'url'    => $mail['config']['settings_url'] ?? '',
			'icon'   => 'dashicons-email-alt',
			'label'  => __( 'Email delivery', 'advanced-dashboard-widgets' ),
			'value'  => $mail['primary'] ? $mail['primary']['name'] : __( 'PHP mail()', 'advanced-dashboard-widgets' ),
			'text'   => $text,
			'status' => $status,
		);

		// Health checks: the same WordPress Site Health results as the Health widget.
		$health   = ADVDW_Data::health();
		$sh       = $health['site_health'];
		$critical = $sh ? $sh['counts']['critical'] : 0;
		$review   = $sh ? $sh['counts']['recommended'] : 0;
		$passed   = $sh ? $sh['counts']['good'] : 0;
		if ( ! $sh ) {
			$value  = __( 'Not checked yet', 'advanced-dashboard-widgets' );
			$status = 'info';
		} elseif ( $critical ) {
			/* translators: %s: count */
			$value  = sprintf( _n( '%s critical issue', '%s critical issues', $critical, 'advanced-dashboard-widgets' ), number_format_i18n( $critical ) );
			$status = 'critical';
		} elseif ( $review ) {
			/* translators: %s: count */
			$value  = sprintf( _n( '%s to review', '%s to review', $review, 'advanced-dashboard-widgets' ), number_format_i18n( $review ) );
			$status = 'recommended';
		} else {
			$value  = __( 'All good', 'advanced-dashboard-widgets' );
			$status = 'good';
		}
		$cards[] = array(
			'widget' => 'advdw_health',
			'url'    => admin_url( 'site-health.php' ),
			'icon'   => 'dashicons-heart',
			'label'  => __( 'Health checks', 'advanced-dashboard-widgets' ),
			'value'  => $value,
			'text'   => $sh
				? sprintf(
					/* translators: 1: passed count, 2: recommended count */
					__( '%1$s passed · %2$s recommended', 'advanced-dashboard-widgets' ),
					number_format_i18n( $passed ),
					number_format_i18n( $review )
				)
				: __( 'Site Health tests run in the Health widget', 'advanced-dashboard-widgets' ),
			'status' => $status,
		);

		// Debugging & error log.
		$debug   = ADVDW_Data::debug();
		$summary = ADVDW_Error_Log::info() ? ADVDW_Error_Log::summary() : null;
		$mode    = $debug['WP_DEBUG']
			/* translators: %s: environment type */
			? sprintf( __( 'Debug mode on (%s)', 'advanced-dashboard-widgets' ), $debug['environment'] )
			: __( 'Debug mode off', 'advanced-dashboard-widgets' );
		if ( ! $summary ) {
			$value  = __( 'No error log', 'advanced-dashboard-widgets' );
			$status = $debug['WP_DEBUG'] && 'production' === $debug['environment'] ? 'recommended' : 'good';
		} else {
			/* translators: %s: count */
			$value  = sprintf( _n( '%s error in 24h', '%s errors in 24h', $summary['day'], 'advanced-dashboard-widgets' ), number_format_i18n( $summary['day'] ) );
			$status = $summary['counts']['fatal'] ? 'critical' : ( $summary['day'] ? 'recommended' : 'good' );
			if ( $summary['counts']['fatal'] ) {
				/* translators: %s: count */
				$mode = sprintf( _n( '%s fatal error in recent log', '%s fatal errors in recent log', $summary['counts']['fatal'], 'advanced-dashboard-widgets' ), number_format_i18n( $summary['counts']['fatal'] ) ) . ' · ' . $mode;
			}
		}
		if ( $debug['WP_DEBUG'] && $debug['WP_DEBUG_DISPLAY'] && 'production' === $debug['environment'] ) {
			$status = 'critical';
		}
		$cards[] = array(
			'widget' => 'advdw_debug',
			'url'    => ADVDW_Error_Log::page_url(),
			'icon'   => 'dashicons-code-standards',
			'label'  => __( 'Debugging & error log', 'advanced-dashboard-widgets' ),
			'value'  => $value,
			'text'   => $mode,
			'status' => $status,
		);

		$classes = array(
			'good'        => '',
			'info'        => 'is-info',
			'recommended' => 'is-warning',
			'critical'    => 'is-critical',
		);

		foreach ( $cards as $card ) :
			?>
			<div class="advdw-card <?php echo esc_attr( $classes[ $card['status'] ] ); ?>">
				<div class="advdw-card-head">
					<span class="advdw-card-icon" aria-hidden="true"><span class="dashicons <?php echo esc_attr( $card['icon'] ); ?>"></span></span>
					<div>
						<span class="advdw-card-label"><?php echo esc_html( $card['label'] ); ?></span>
						<span class="advdw-card-value advdw-card-value-text"><?php echo esc_html( $card['value'] ); ?></span>
					</div>
				</div>
				<div class="advdw-card-status">
					<span class="advdw-item-meta"><?php echo self::status_icon( $card['status'] ) . esc_html( $card['text'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
				</div>
				<div class="advdw-item-actions">
					<a class="button button-small advdw-jump" href="<?php echo esc_url( $card['url'] ? $card['url'] : admin_url() ); ?>" data-widget="<?php echo esc_attr( $card['widget'] ); ?>"><?php esc_html_e( 'View details', 'advanced-dashboard-widgets' ); ?></a>
				</div>
			</div>
			<?php
		endforeach;
	}

	/* ------------------------------------------------------------------
	 * Widget: Plugins
	 * ------------------------------------------------------------------ */

	public static function render_plugins() {
		$data = ADVDW_Data::plugins();
		?>
		<div class="advdw-widget advdw-plugins" data-list="plugin">
			<div class="advdw-stats advdw-stats-compact">
				<?php
				self::stat( __( 'Installed', 'advanced-dashboard-widgets' ), $data['total'], '', '', 'plugins-total' );
				self::stat( __( 'Active', 'advanced-dashboard-widgets' ), $data['active'], '', 'good', 'plugins-active' );
				self::stat( __( 'Inactive', 'advanced-dashboard-widgets' ), $data['inactive'], '', $data['inactive'] ? 'recommended' : '', 'plugins-inactive' );
				self::stat( __( 'Updates', 'advanced-dashboard-widgets' ), $data['updates'], '', $data['updates'] ? 'update' : 'good', 'plugins-updates' );
				?>
			</div>

			<?php if ( $data['updates'] && current_user_can( 'update_plugins' ) ) : ?>
				<p class="advdw-toolbar">
					<button type="button" class="button button-primary advdw-update-all" data-scope="plugin">
						<span class="dashicons dashicons-update" aria-hidden="true"></span>
						<?php
						/* translators: %s: count */
						printf( esc_html( _n( 'Update %s plugin', 'Update %s plugins', $data['updates'], 'advanced-dashboard-widgets' ) ), '<span data-stat="plugins-updates">' . esc_html( number_format_i18n( $data['updates'] ) ) . '</span>' );
						?>
					</button>
				</p>
			<?php endif; ?>

			<details class="advdw-accordion" data-advdw-key="plugins">
				<summary>
					<span class="advdw-accordion-title"><?php esc_html_e( 'Installed plugins', 'advanced-dashboard-widgets' ); ?></span>
					<span class="advdw-count" data-stat="plugins-total"><?php echo esc_html( number_format_i18n( $data['total'] ) ); ?></span>
					<?php echo self::update_pill( $data['updates'], 'plugins-updates' ); // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped in update_pill(). ?>
				</summary>
				<div class="advdw-accordion-body">
					<?php if ( $data['total'] > 6 ) : ?>
						<p class="advdw-filter-wrap">
							<label class="screen-reader-text" for="advdw-filter-plugins"><?php esc_html_e( 'Filter plugins', 'advanced-dashboard-widgets' ); ?></label>
							<input type="search" id="advdw-filter-plugins" class="advdw-filter" placeholder="<?php esc_attr_e( 'Filter plugins…', 'advanced-dashboard-widgets' ); ?>">
						</p>
					<?php endif; ?>
					<ul class="advdw-items">
						<?php
						foreach ( $data['items'] as $plugin ) {
							self::render_plugin_item( $plugin, $data['auto'] );
						}
						?>
					</ul>
				</div>
			</details>

			<?php if ( $data['mu'] || $data['dropins'] ) : ?>
				<details class="advdw-accordion" data-advdw-key="mu-plugins">
					<summary>
						<span class="advdw-accordion-title"><?php esc_html_e( 'Must-use plugins & drop-ins', 'advanced-dashboard-widgets' ); ?></span>
						<span class="advdw-count"><?php echo esc_html( number_format_i18n( count( $data['mu'] ) + count( $data['dropins'] ) ) ); ?></span>
					</summary>
					<div class="advdw-accordion-body">
						<ul class="advdw-items">
							<?php foreach ( $data['mu'] as $file => $mu ) : ?>
								<li class="advdw-item">
									<div class="advdw-item-main">
										<span class="advdw-item-name"><?php echo esc_html( $mu['Name'] ? $mu['Name'] : $file ); ?></span>
										<?php if ( $mu['Version'] ) : ?>
											<span class="advdw-item-version"><?php echo esc_html( $mu['Version'] ); ?></span>
										<?php endif; ?>
										<?php echo self::badge( __( 'Must-use', 'advanced-dashboard-widgets' ), 'advdw-badge-info' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
									</div>
								</li>
							<?php endforeach; ?>
							<?php foreach ( $data['dropins'] as $file => $dropin ) : ?>
								<li class="advdw-item">
									<div class="advdw-item-main">
										<span class="advdw-item-name"><code><?php echo esc_html( $file ); ?></code></span>
										<?php if ( $dropin['Name'] ) : ?>
											<span class="advdw-item-meta"><?php echo esc_html( $dropin['Name'] ); ?></span>
										<?php endif; ?>
										<?php echo self::badge( __( 'Drop-in', 'advanced-dashboard-widgets' ), 'advdw-badge-info' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
									</div>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				</details>
			<?php endif; ?>

			<p class="advdw-footer-links">
				<a href="<?php echo esc_url( self_admin_url( 'plugins.php' ) ); ?>"><?php esc_html_e( 'Manage plugins', 'advanced-dashboard-widgets' ); ?></a>
				<?php if ( current_user_can( 'install_plugins' ) ) : ?>
					| <a href="<?php echo esc_url( self_admin_url( 'plugin-install.php' ) ); ?>"><?php esc_html_e( 'Add new', 'advanced-dashboard-widgets' ); ?></a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	private static function render_plugin_item( $plugin, $auto_enabled ) {
		$update  = $plugin['update'];
		$classes = array( 'advdw-item', $plugin['active'] ? 'is-active' : 'is-inactive' );
		if ( $update ) {
			$classes[] = 'has-update';
		}
		?>
		<li class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>"
			data-type="plugin"
			data-id="<?php echo esc_attr( $plugin['file'] ); ?>"
			data-slug="<?php echo esc_attr( $plugin['slug'] ); ?>"
			data-name="<?php echo esc_attr( $plugin['name'] ); ?>"
			data-self="<?php echo $plugin['self'] ? '1' : '0'; ?>"
			data-search="<?php echo esc_attr( strtolower( $plugin['name'] . ' ' . $plugin['author'] . ' ' . $plugin['slug'] ) ); ?>">
			<div class="advdw-item-main">
				<span class="advdw-item-name" title="<?php echo esc_attr( $plugin['description'] ); ?>"><?php echo esc_html( $plugin['name'] ); ?></span>
				<span class="advdw-item-version"><?php echo esc_html( $plugin['version'] ); ?></span>
				<span class="advdw-badge advdw-state-badge <?php echo $plugin['active'] ? 'advdw-badge-good' : ''; ?>">
					<?php $plugin['active'] ? esc_html_e( 'Active', 'advanced-dashboard-widgets' ) : esc_html_e( 'Inactive', 'advanced-dashboard-widgets' ); ?>
				</span>
				<?php
				if ( $plugin['network'] ) {
					echo self::badge( __( 'Network active', 'advanced-dashboard-widgets' ), 'advdw-badge-info' ); // phpcs:ignore WordPress.Security.EscapeOutput
				}
				?>
				<span class="advdw-badge advdw-badge-info advdw-auto-badge" <?php echo $plugin['auto_update'] ? '' : 'hidden'; ?>><?php esc_html_e( 'Auto-updates on', 'advanced-dashboard-widgets' ); ?></span>
				<?php if ( $plugin['author'] ) : ?>
					<span class="advdw-item-meta">
						<?php
						/* translators: %s: author */
						printf( esc_html__( 'by %s', 'advanced-dashboard-widgets' ), esc_html( $plugin['author'] ) );
						?>
					</span>
				<?php endif; ?>
				<?php if ( $update ) : ?>
					<span class="advdw-item-update">
						<?php echo self::status_icon( 'update' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
						<?php
						/* translators: %s: version */
						printf( esc_html__( 'Version %s available', 'advanced-dashboard-widgets' ), esc_html( $update['version'] ) );
						echo self::info_button( 'plugin', $plugin['slug'], $plugin['name'], $plugin['version'], $update['version'] ); // phpcs:ignore WordPress.Security.EscapeOutput
						if ( ! $update['compatible'] ) {
							echo ' <span class="advdw-text-error">' . esc_html__( 'Not compatible with your PHP/WordPress version', 'advanced-dashboard-widgets' ) . '</span>';
						} elseif ( $update['tested'] && ! is_wp_version_compatible( $update['tested'] ) ) {
							// Tested-up-to is lower than the installed WP version.
							echo ' <span class="advdw-item-meta">' . esc_html(
								/* translators: %s: WP version */
								sprintf( __( 'Tested up to WP %s', 'advanced-dashboard-widgets' ), $update['tested'] )
							) . '</span>';
						}
						?>
					</span>
					<?php if ( $update['notice'] ) : ?>
						<span class="advdw-upgrade-notice"><?php echo esc_html( $update['notice'] ); ?></span>
					<?php endif; ?>
				<?php endif; ?>
				<span class="advdw-item-error" role="alert" hidden></span>
			</div>
			<div class="advdw-item-actions">
				<?php if ( $update && current_user_can( 'update_plugins' ) ) : ?>
					<?php if ( ! $update['has_package'] ) : ?>
						<span class="advdw-item-meta" title="<?php esc_attr_e( 'The update package is unavailable — a licence may be required.', 'advanced-dashboard-widgets' ); ?>"><?php esc_html_e( 'Update unavailable', 'advanced-dashboard-widgets' ); ?></span>
					<?php else : ?>
						<button type="button" class="button button-primary button-small advdw-do-update" data-to="<?php echo esc_attr( $update['version'] ); ?>" <?php disabled( ! $update['compatible'] ); ?>>
							<?php
							/* translators: %s: version */
							printf( esc_html__( 'Update to %s', 'advanced-dashboard-widgets' ), esc_html( $update['version'] ) );
							?>
						</button>
					<?php endif; ?>
				<?php endif; ?>
				<span class="visible row-actions">
					<?php if ( current_user_can( 'activate_plugins' ) && ! $plugin['network'] ) : ?>
						<button type="button" class="button-link advdw-do-toggle" data-state="<?php echo $plugin['active'] ? 'deactivate' : 'activate'; ?>">
							<?php $plugin['active'] ? esc_html_e( 'Deactivate', 'advanced-dashboard-widgets' ) : esc_html_e( 'Activate', 'advanced-dashboard-widgets' ); ?>
						</button>
					<?php endif; ?>
					<?php if ( $auto_enabled && current_user_can( 'update_plugins' ) ) : ?>
						<span class="advdw-sep">|</span>
						<button type="button" class="button-link advdw-do-auto" data-state="<?php echo $plugin['auto_update'] ? 'disable' : 'enable'; ?>">
							<?php $plugin['auto_update'] ? esc_html_e( 'Disable auto-updates', 'advanced-dashboard-widgets' ) : esc_html_e( 'Enable auto-updates', 'advanced-dashboard-widgets' ); ?>
						</button>
					<?php endif; ?>
					<?php if ( current_user_can( 'delete_plugins' ) && ! $plugin['network'] ) : ?>
						<span class="advdw-sep">|</span>
						<button type="button" class="button-link button-link-delete advdw-do-delete"><?php esc_html_e( 'Delete', 'advanced-dashboard-widgets' ); ?></button>
					<?php endif; ?>
				</span>
			</div>
		</li>
		<?php
	}

	/* ------------------------------------------------------------------
	 * Widget: Themes
	 * ------------------------------------------------------------------ */

	public static function render_themes() {
		$data   = ADVDW_Data::themes();
		$active = $data['active'];
		?>
		<div class="advdw-widget advdw-themes" data-list="theme">
			<?php if ( $data['updates'] && current_user_can( 'update_themes' ) ) : ?>
				<p class="advdw-toolbar">
					<button type="button" class="button button-primary advdw-update-all" data-scope="theme">
						<span class="dashicons dashicons-update" aria-hidden="true"></span>
						<?php
						/* translators: %s: count */
						printf( esc_html( _n( 'Update %s theme', 'Update %s themes', $data['updates'], 'advanced-dashboard-widgets' ) ), '<span data-stat="themes-updates">' . esc_html( number_format_i18n( $data['updates'] ) ) . '</span>' );
						?>
					</button>
				</p>
			<?php endif; ?>

			<?php if ( $active ) : ?>
				<ul class="advdw-items advdw-active-theme">
					<?php self::render_theme_item( $active ); ?>
				</ul>
			<?php endif; ?>

			<?php if ( $data['others'] ) : ?>
				<details class="advdw-accordion" data-advdw-key="themes">
					<summary>
						<span class="advdw-accordion-title"><?php esc_html_e( 'Other installed themes', 'advanced-dashboard-widgets' ); ?></span>
						<span class="advdw-count" data-stat="themes-others"><?php echo esc_html( number_format_i18n( count( $data['others'] ) ) ); ?></span>
						<?php echo self::update_pill( count( array_filter( wp_list_pluck( $data['others'], 'update' ) ) ), 'themes-others-updates' ); // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped in update_pill(). ?>
					</summary>
					<div class="advdw-accordion-body">
						<ul class="advdw-items">
							<?php
							foreach ( $data['others'] as $theme ) {
								self::render_theme_item( $theme );
							}
							?>
						</ul>
					</div>
				</details>
			<?php endif; ?>

			<p class="advdw-footer-links">
				<a href="<?php echo esc_url( admin_url( 'themes.php' ) ); ?>"><?php esc_html_e( 'Manage themes', 'advanced-dashboard-widgets' ); ?></a>
				<?php if ( $active && current_user_can( 'edit_theme_options' ) ) : ?>
					| <a href="<?php echo esc_url( $active['block'] ? admin_url( 'site-editor.php' ) : admin_url( 'customize.php' ) ); ?>">
						<?php $active['block'] ? esc_html_e( 'Open Site Editor', 'advanced-dashboard-widgets' ) : esc_html_e( 'Customize', 'advanced-dashboard-widgets' ); ?>
					</a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}

	private static function render_theme_item( $theme ) {
		$update  = $theme['update'];
		$classes = array( 'advdw-item', 'advdw-theme-item', $theme['active'] ? 'is-active' : 'is-inactive' );
		if ( $update ) {
			$classes[] = 'has-update';
		}
		?>
		<li class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>"
			data-type="theme"
			data-id="<?php echo esc_attr( $theme['stylesheet'] ); ?>"
			data-slug="<?php echo esc_attr( $theme['stylesheet'] ); ?>"
			data-name="<?php echo esc_attr( $theme['name'] ); ?>"
			data-search="<?php echo esc_attr( strtolower( $theme['name'] . ' ' . $theme['author'] ) ); ?>">
			<?php if ( $theme['screenshot'] ) : ?>
				<img class="advdw-theme-shot" src="<?php echo esc_url( $theme['screenshot'] ); ?>" alt="" loading="lazy" width="<?php echo $theme['active'] ? 96 : 64; ?>">
			<?php else : ?>
				<span class="advdw-theme-shot advdw-theme-shot-empty dashicons dashicons-admin-appearance" aria-hidden="true"></span>
			<?php endif; ?>
			<div class="advdw-item-main">
				<span class="advdw-item-name"><?php echo esc_html( $theme['name'] ); ?></span>
				<span class="advdw-item-version"><?php echo esc_html( $theme['version'] ); ?></span>
				<?php
				if ( $theme['active'] ) {
					echo self::badge( __( 'Active theme', 'advanced-dashboard-widgets' ), 'advdw-badge-good' ); // phpcs:ignore WordPress.Security.EscapeOutput
				}
				if ( $theme['is_parent'] ) {
					echo self::badge( __( 'Parent of active theme', 'advanced-dashboard-widgets' ), 'advdw-badge-info' ); // phpcs:ignore WordPress.Security.EscapeOutput
				}
				echo self::badge( $theme['block'] ? __( 'Block theme', 'advanced-dashboard-widgets' ) : __( 'Classic theme', 'advanced-dashboard-widgets' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
				?>
				<span class="advdw-badge advdw-badge-info advdw-auto-badge" <?php echo $theme['auto_update'] ? '' : 'hidden'; ?>><?php esc_html_e( 'Auto-updates on', 'advanced-dashboard-widgets' ); ?></span>
				<span class="advdw-item-meta">
					<?php
					if ( $theme['author'] ) {
						/* translators: %s: author */
						printf( esc_html__( 'by %s', 'advanced-dashboard-widgets' ), esc_html( $theme['author'] ) );
					}
					if ( $theme['parent'] ) {
						echo ' · ';
						/* translators: %s: parent theme */
						printf( esc_html__( 'child of %s', 'advanced-dashboard-widgets' ), esc_html( $theme['parent'] ) );
					}
					?>
				</span>
				<?php if ( $update ) : ?>
					<span class="advdw-item-update">
						<?php echo self::status_icon( 'update' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
						<?php
						/* translators: %s: version */
						printf( esc_html__( 'Version %s available', 'advanced-dashboard-widgets' ), esc_html( $update['version'] ) );
						echo self::info_button( 'theme', $theme['stylesheet'], $theme['name'], $theme['version'], $update['version'] ); // phpcs:ignore WordPress.Security.EscapeOutput
						if ( ! $update['compatible'] ) {
							echo ' <span class="advdw-text-error">' . esc_html__( 'Not compatible with your PHP/WordPress version', 'advanced-dashboard-widgets' ) . '</span>';
						}
						?>
					</span>
				<?php endif; ?>
				<span class="advdw-item-error" role="alert" hidden></span>
			</div>
			<div class="advdw-item-actions">
				<?php if ( $update && current_user_can( 'update_themes' ) ) : ?>
					<?php if ( ! $update['has_package'] ) : ?>
						<span class="advdw-item-meta"><?php esc_html_e( 'Update unavailable', 'advanced-dashboard-widgets' ); ?></span>
					<?php else : ?>
						<button type="button" class="button button-primary button-small advdw-do-update" data-to="<?php echo esc_attr( $update['version'] ); ?>" <?php disabled( ! $update['compatible'] ); ?>>
							<?php
							/* translators: %s: version */
							printf( esc_html__( 'Update to %s', 'advanced-dashboard-widgets' ), esc_html( $update['version'] ) );
							?>
						</button>
					<?php endif; ?>
				<?php endif; ?>
				<span class="visible row-actions">
					<?php
					$links = array();
					if ( ! $theme['active'] && current_user_can( 'switch_themes' ) ) {
						$links[] = '<button type="button" class="button-link advdw-do-activate-theme">' . esc_html__( 'Activate', 'advanced-dashboard-widgets' ) . '</button>';
					}
					if ( ! $theme['active'] && ! $theme['is_parent'] && current_user_can( 'delete_themes' ) ) {
						$links[] = '<button type="button" class="button-link button-link-delete advdw-do-delete">' . esc_html__( 'Delete', 'advanced-dashboard-widgets' ) . '</button>';
					}
					echo implode( ' <span class="advdw-sep">|</span> ', $links ); // phpcs:ignore WordPress.Security.EscapeOutput
					?>
				</span>
			</div>
		</li>
		<?php
	}

	/* ------------------------------------------------------------------
	 * Widget: Server, PHP & Database
	 * ------------------------------------------------------------------ */

	/**
	 * PHP version status, shared by the Overview card and the Server widget.
	 * Combines WordPress's own check with the latest release for this branch
	 * from php.net (when that lookup is turned on).
	 *
	 * @return array [ status, notes[], release|null, summary ]
	 */
	public static function php_state() {
		$server     = ADVDW_Data::server();
		$php_status = $server['php_secure'] ? ( $server['php_recommended'] && version_compare( $server['php'], $server['php_recommended'], '<' ) ? 'recommended' : 'good' ) : 'critical';
		$summary    = 'good' === $php_status ? '' : __( 'Update recommended', 'advanced-dashboard-widgets' );
		$php_notes  = array();

		// Patch releases and end-of-life dates for this branch, from php.net (opt-in).
		$php_rel = ADVDW_Data::php_release();
		if ( $php_rel ) {
			if ( 'eol' === $php_rel['state'] ) {
				$php_status  = 'critical';
				/* translators: %s: PHP branch, e.g. 8.1 */
				$php_notes[] = sprintf( __( 'PHP %s no longer receives security fixes.', 'advanced-dashboard-widgets' ), $php_rel['branch'] );
				$summary     = __( 'No longer supported', 'advanced-dashboard-widgets' );
			} elseif ( version_compare( $server['php'], $php_rel['latest'], '<' ) ) {
				$php_status  = 'critical' === $php_status ? 'critical' : 'recommended';
				/* translators: %s: version */
				$php_notes[] = sprintf( __( '%s is available for this branch.', 'advanced-dashboard-widgets' ), $php_rel['latest'] );
				/* translators: %s: version */
				$summary = sprintf( __( '%s available', 'advanced-dashboard-widgets' ), $php_rel['latest'] );
			}
			if ( 'security' === $php_rel['state'] && $php_rel['security_end'] ) {
				/* translators: %s: date */
				$php_notes[] = sprintf( __( 'Security fixes only, until %s.', 'advanced-dashboard-widgets' ), date_i18n( get_option( 'date_format' ), $php_rel['security_end'] ) );
			}
		}

		if ( ! $summary ) {
			$summary = $php_rel ? __( 'Latest release', 'advanced-dashboard-widgets' ) : __( 'Supported version', 'advanced-dashboard-widgets' );
		}

		return array(
			'status'  => $php_status,
			'notes'   => $php_notes,
			'release' => $php_rel,
			'summary' => $summary,
		);
	}

	public static function render_server() {
		$server = ADVDW_Data::server();
		$db     = ADVDW_Data::database();
		$host   = ADVDW_DNS::site_host();

		$php        = self::php_state();
		$php_status = $php['status'];
		$php_rel    = $php['release'];
		$php_notes  = $php['notes'];

		$php_value = self::status_icon( $php_status ) . esc_html( $server['php'] ) . ' <span class="advdw-item-meta">(' . esc_html( $server['php_sapi'] . ', ' . $server['php_bits'] . '-bit' ) . ')</span>';
		foreach ( $php_notes as $note ) {
			$php_value .= '<br><span class="advdw-item-meta">' . esc_html( $note ) . '</span>';
		}
		if ( ! $php_rel && ! ADVDW_Settings::enabled( 'php_releases' ) && current_user_can( 'manage_options' ) ) {
			$php_value .= '<br><span class="advdw-item-meta">' . sprintf(
				/* translators: %s: settings link */
				esc_html__( 'Patch releases not checked. Turn on %s to compare with the latest version.', 'advanced-dashboard-widgets' ),
				'<a href="' . esc_url( ADVDW_Settings::url() ) . '">' . esc_html__( 'Latest PHP releases', 'advanced-dashboard-widgets' ) . '</a>'
			) . '</span>';
		}
		if ( 'good' !== $php_status ) {
			$php_value .= '<br><a href="' . esc_url( $server['php_update_url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Learn about updating PHP', 'advanced-dashboard-widgets' ) . '</a>';
			if ( $server['php_recommended'] ) {
				/* translators: %s: version */
				$php_value .= ' <span class="advdw-item-meta">' . esc_html( sprintf( __( '(%s+ recommended)', 'advanced-dashboard-widgets' ), $server['php_recommended'] ) ) . '</span>';
			}
		}

		$software   = $server['software'] ? strtok( $server['software'], ' ' ) : __( 'Unknown server', 'advanced-dashboard-widgets' );
		$os_short   = function_exists( 'php_uname' ) ? php_uname( 's' ) : PHP_OS;
		$disk_used  = null !== $server['disk_free'] && $server['disk_total'] ? 1 - $server['disk_free'] / $server['disk_total'] : null;
		$server_sum = $software . ' · ' . $os_short . ( null !== $disk_used ? ' · ' . sprintf( /* translators: %s: percent */ __( 'disk %s%% used', 'advanced-dashboard-widgets' ), round( $disk_used * 100 ) ) : '' );
		$php_sum    = $server['php'] . ' · ' . $server['memory_limit'] . ( $server['missing_ext'] ? ' · ' . sprintf( /* translators: %d: count */ _n( '%d missing extension', '%d missing extensions', count( $server['missing_ext'] ), 'advanced-dashboard-widgets' ), count( $server['missing_ext'] ) ) : '' );
		$db_sum     = $db['type'] . ' ' . $db['version'] . ( null !== $db['size'] ? ' · ' . size_format( $db['size'], 1 ) : '' ) . ' · ' . sprintf( /* translators: %s: count */ _n( '%s table', '%s tables', $db['tables'], 'advanced-dashboard-widgets' ), number_format_i18n( $db['tables'] ) );
		?>
		<div class="advdw-widget advdw-server">
			<details class="advdw-accordion" data-advdw-key="srv-hosting">
				<summary>
					<span class="dashicons dashicons-location" aria-hidden="true"></span>
					<span class="advdw-accordion-title"><?php esc_html_e( 'Hosting', 'advanced-dashboard-widgets' ); ?></span>
					<span class="advdw-accordion-meta" id="advdw-geo-summary"><?php esc_html_e( 'Looking up…', 'advanced-dashboard-widgets' ); ?></span>
				</summary>
				<div class="advdw-accordion-body">
					<div id="advdw-geo" class="advdw-geo" aria-live="polite">
						<p class="advdw-pad"><span class="spinner is-active"></span> <?php esc_html_e( 'Looking up hosting location…', 'advanced-dashboard-widgets' ); ?></p>
					</div>
				</div>
			</details>

			<details class="advdw-accordion" data-advdw-key="srv-domain">
				<summary>
					<span class="dashicons dashicons-admin-site-alt3" aria-hidden="true"></span>
					<span class="advdw-accordion-title"><?php echo esc_html( $host ); ?></span>
					<span class="advdw-accordion-meta" id="advdw-domain-summary"><?php esc_html_e( 'Looking up…', 'advanced-dashboard-widgets' ); ?></span>
				</summary>
				<div class="advdw-accordion-body">
					<div id="advdw-domain" aria-live="polite">
						<p class="advdw-pad"><span class="spinner is-active"></span> <?php esc_html_e( 'Looking up DNS, registration and SSL details…', 'advanced-dashboard-widgets' ); ?></p>
					</div>
				</div>
			</details>

			<details class="advdw-accordion" data-advdw-key="srv-server">
				<summary>
					<span class="dashicons dashicons-admin-generic" aria-hidden="true"></span>
					<span class="advdw-accordion-title"><?php esc_html_e( 'Server', 'advanced-dashboard-widgets' ); ?></span>
					<span class="advdw-accordion-meta"><?php echo esc_html( $server_sum ); ?></span>
				</summary>
				<div class="advdw-accordion-body">
					<table class="widefat striped advdw-table">
						<tbody>
							<?php
							self::row( __( 'Web server', 'advanced-dashboard-widgets' ), $server['software'] ? $server['software'] : '—' );
							self::row( __( 'Operating system', 'advanced-dashboard-widgets' ), $server['os'] );
							self::row( __( 'Hostname', 'advanced-dashboard-widgets' ), $server['hostname'] ? $server['hostname'] : '—' );
							self::row( __( 'Server IP (local)', 'advanced-dashboard-widgets' ), $server['ip'] ? $server['ip'] : '—' );
							if ( null !== $disk_used ) {
								self::row(
									__( 'Disk', 'advanced-dashboard-widgets' ),
									sprintf(
										/* translators: 1: free, 2: total */
										esc_html__( '%1$s free of %2$s', 'advanced-dashboard-widgets' ),
										size_format( $server['disk_free'], 1 ),
										size_format( $server['disk_total'], 1 )
									) . '<span class="advdw-meter' . ( $disk_used > 0.85 ? ' is-warning' : '' ) . '"><span style="width:' . esc_attr( round( $disk_used * 100 ) ) . '%"></span></span>',
									true
								);
							}
							self::row( __( 'Timezone', 'advanced-dashboard-widgets' ), $server['timezone'] );
							?>
						</tbody>
					</table>
				</div>
			</details>

			<details class="advdw-accordion" data-advdw-key="srv-php">
				<summary>
					<?php echo self::status_icon( $php_status ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<span class="advdw-accordion-title">PHP</span>
					<span class="advdw-accordion-meta"><?php echo esc_html( $php_sum ); ?></span>
				</summary>
				<div class="advdw-accordion-body">
					<table class="widefat striped advdw-table">
						<tbody>
							<?php
							self::row( __( 'Version', 'advanced-dashboard-widgets' ), $php_value, true );
							self::row( __( 'Memory limit', 'advanced-dashboard-widgets' ), $server['memory_limit'] . ( $server['wp_memory_limit'] ? ' · WP ' . $server['wp_memory_limit'] : '' ) . ( $server['wp_max_memory'] ? ' / admin ' . $server['wp_max_memory'] : '' ) );
							self::row( __( 'Max execution time', 'advanced-dashboard-widgets' ), $server['max_execution'] ? $server['max_execution'] . 's' : __( 'Unlimited', 'advanced-dashboard-widgets' ) );
							self::row( __( 'Max upload size', 'advanced-dashboard-widgets' ), $server['upload_max'] . ' · post ' . $server['post_max'] );
							self::row( __( 'Max input vars', 'advanced-dashboard-widgets' ), $server['max_input_vars'] );
							self::row( 'OPcache', self::status_icon( $server['opcache'] ? 'good' : 'recommended' ) . ( $server['opcache'] ? esc_html__( 'Enabled', 'advanced-dashboard-widgets' ) : esc_html__( 'Disabled', 'advanced-dashboard-widgets' ) ), true );
							self::row(
								__( 'Extensions', 'advanced-dashboard-widgets' ),
								$server['missing_ext']
									? self::status_icon( 'recommended' ) . esc_html__( 'Missing:', 'advanced-dashboard-widgets' ) . ' <code>' . implode( '</code> <code>', array_map( 'esc_html', $server['missing_ext'] ) ) . '</code>'
									: self::status_icon( 'good' ) . esc_html__( 'All recommended extensions loaded', 'advanced-dashboard-widgets' ),
								true
							);
							?>
						</tbody>
					</table>
				</div>
			</details>

			<details class="advdw-accordion" data-advdw-key="srv-db">
				<summary>
					<span class="dashicons dashicons-database" aria-hidden="true"></span>
					<span class="advdw-accordion-title"><?php esc_html_e( 'Database', 'advanced-dashboard-widgets' ); ?></span>
					<span class="advdw-accordion-meta"><?php echo esc_html( $db_sum ); ?></span>
				</summary>
				<div class="advdw-accordion-body">
					<table class="widefat striped advdw-table">
						<tbody>
							<?php
							self::row( __( 'Server', 'advanced-dashboard-widgets' ), $db['type'] . ' ' . $db['version'] );
							self::row( __( 'Name', 'advanced-dashboard-widgets' ), '<code>' . esc_html( $db['name'] ) . '</code>', true );
							self::row( __( 'Host', 'advanced-dashboard-widgets' ), '<code>' . esc_html( $db['host'] ) . '</code>', true );
							self::row( __( 'User', 'advanced-dashboard-widgets' ), '<code>' . esc_html( $db['user'] ) . '</code>', true );
							self::row( __( 'Table prefix', 'advanced-dashboard-widgets' ), '<code>' . esc_html( $db['prefix'] ) . '</code>', true );
							self::row(
								__( 'Size', 'advanced-dashboard-widgets' ),
								( null !== $db['size'] ? size_format( $db['size'], 1 ) : '—' ) . ' · ' . sprintf(
									/* translators: %s: count */
									_n( '%s table', '%s tables', $db['tables'], 'advanced-dashboard-widgets' ),
									number_format_i18n( $db['tables'] )
								)
							);
							self::row( __( 'Charset / collation', 'advanced-dashboard-widgets' ), $db['charset'] . ' / ' . ( $db['collate'] ? $db['collate'] : '—' ) );
							?>
						</tbody>
					</table>
				</div>
			</details>

			<p class="advdw-footer-links">
				<a href="<?php echo esc_url( admin_url( 'site-health.php?tab=debug' ) ); ?>"><?php esc_html_e( 'Full Site Health info', 'advanced-dashboard-widgets' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * One-line hosting summary for the accordion title.
	 *
	 * @param array|WP_Error $geo Lookup result.
	 * @return string
	 */
	public static function geo_summary( $geo ) {
		if ( is_wp_error( $geo ) ) {
			return 'disabled' === $geo->get_error_code() ? __( 'Location lookup off', 'advanced-dashboard-widgets' ) : __( 'Location unavailable', 'advanced-dashboard-widgets' );
		}
		return implode( ' · ', array_filter( array( trim( self::flag( $geo['country'] ) . ' ' . implode( ', ', array_filter( array( $geo['city'], $geo['country'] ) ) ) ), $geo['org'], $geo['ip'] ) ) );
	}

	private static function flag( $country ) {
		if ( function_exists( 'mb_chr' ) && 2 === strlen( $country ) && ctype_alpha( $country ) ) {
			// Regional indicator symbols → flag emoji.
			$country = strtoupper( $country );
			return mb_chr( 0x1F1E6 + ord( $country[0] ) - 65, 'UTF-8' ) . mb_chr( 0x1F1E6 + ord( $country[1] ) - 65, 'UTF-8' );
		}
		return '';
	}

	/**
	 * HTML for the hosting location block (returned via AJAX).
	 *
	 * @param array|WP_Error $geo Lookup result.
	 * @return string
	 */
	public static function geo_html( $geo ) {
		ob_start();
		if ( is_wp_error( $geo ) ) {
			?>
			<p class="advdw-item-meta advdw-pad">
				<?php echo self::status_icon( 'info' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<?php echo esc_html( $geo->get_error_message() ); ?>
				<?php if ( 'disabled' === $geo->get_error_code() ) : ?>
					<?php if ( current_user_can( 'manage_options' ) ) : ?>
						<a href="<?php echo esc_url( ADVDW_Settings::url() ); ?>"><?php esc_html_e( 'Enable in settings', 'advanced-dashboard-widgets' ); ?></a>
					<?php endif; ?>
				<?php else : ?>
					<button type="button" class="button-link advdw-geo-refresh"><?php esc_html_e( 'Try again', 'advanced-dashboard-widgets' ); ?></button>
				<?php endif; ?>
			</p>
			<?php
			return ob_get_clean();
		}

		$flag  = self::flag( $geo['country'] );
		$place = implode( ', ', array_filter( array( $geo['city'], $geo['region'], $geo['country'] ) ) );
		$local = $geo['resolved_ip'] && preg_match( '/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|::1)/', $geo['resolved_ip'] );
		?>
		<table class="widefat striped advdw-table">
			<tbody>
				<tr>
					<th scope="row"><?php esc_html_e( 'Location', 'advanced-dashboard-widgets' ); ?></th>
					<td>
						<?php if ( $flag ) : ?>
							<span class="advdw-flag" aria-hidden="true"><?php echo esc_html( $flag ); ?></span>
						<?php endif; ?>
						<?php echo esc_html( $place ? $place : '—' ); ?>
						<?php if ( $geo['loc'] ) : ?>
							<a href="<?php echo esc_url( 'https://www.openstreetmap.org/?mlat=' . rawurlencode( strtok( $geo['loc'], ',' ) ) . '&mlon=' . rawurlencode( (string) strtok( ',' ) ) . '#map=10/' . str_replace( ',', '/', $geo['loc'] ) ); ?>" target="_blank" rel="noopener" class="advdw-item-meta"><?php esc_html_e( 'map', 'advanced-dashboard-widgets' ); ?></a>
						<?php endif; ?>
					</td>
				</tr>
				<?php if ( $geo['org'] ) : ?>
					<tr><th scope="row"><?php esc_html_e( 'Network / host', 'advanced-dashboard-widgets' ); ?></th><td><?php echo esc_html( $geo['org'] ); ?> <?php echo $geo['asn'] ? '<span class="advdw-item-meta">' . esc_html( $geo['asn'] ) . '</span>' : ''; ?></td></tr>
				<?php endif; ?>
				<tr><th scope="row"><?php esc_html_e( 'Public IP (outbound)', 'advanced-dashboard-widgets' ); ?></th><td><code><?php echo esc_html( $geo['ip'] ); ?></code></td></tr>
				<?php if ( $geo['resolved_ip'] ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Domain resolves to', 'advanced-dashboard-widgets' ); ?></th>
						<td>
							<code><?php echo esc_html( $geo['resolved_ip'] ); ?></code>
							<?php if ( $local ) : ?>
								<span class="advdw-item-meta"><?php esc_html_e( '(local / private network)', 'advanced-dashboard-widgets' ); ?></span>
							<?php elseif ( $geo['resolved_ip'] !== $geo['ip'] ) : ?>
								<span class="advdw-item-meta"><?php esc_html_e( '(differs — likely a CDN or proxy)', 'advanced-dashboard-widgets' ); ?></span>
							<?php endif; ?>
						</td>
					</tr>
				<?php endif; ?>
				<?php if ( $geo['hostname'] ) : ?>
					<tr><th scope="row"><?php esc_html_e( 'Reverse DNS', 'advanced-dashboard-widgets' ); ?></th><td><?php echo esc_html( $geo['hostname'] ); ?></td></tr>
				<?php endif; ?>
			</tbody>
		</table>
		<p class="advdw-footnote">
			<?php
			/* translators: %s: human time diff */
			printf( esc_html__( 'Via ipinfo.io, checked %s ago.', 'advanced-dashboard-widgets' ), esc_html( human_time_diff( $geo['fetched'] ) ) );
			?>
			<button type="button" class="button-link advdw-geo-refresh"><?php esc_html_e( 'Refresh', 'advanced-dashboard-widgets' ); ?></button>
		</p>
		<?php
		return ob_get_clean();
	}

	/* ------------------------------------------------------------------
	 * Widget: Debugging & Error Log
	 * ------------------------------------------------------------------ */

	public static function render_debug() {
		$debug  = ADVDW_Data::debug();
		$info   = ADVDW_Error_Log::info();
		$levels = ADVDW_Error_Log::levels();
		$is_prod = 'production' === $debug['environment'];

		$flags = array(
			'WP_DEBUG'         => array( $debug['WP_DEBUG'], $is_prod ? 'recommended' : 'info' ),
			'WP_DEBUG_LOG'     => array( $debug['WP_DEBUG_LOG'], 'info' ),
			'WP_DEBUG_DISPLAY' => array( $debug['WP_DEBUG'] && $debug['WP_DEBUG_DISPLAY'], $is_prod ? 'critical' : 'info' ),
			'SCRIPT_DEBUG'     => array( $debug['SCRIPT_DEBUG'], $is_prod ? 'recommended' : 'info' ),
			'SAVEQUERIES'      => array( $debug['SAVEQUERIES'], $is_prod ? 'recommended' : 'info' ),
			'display_errors'   => array( $debug['display_errors'], $is_prod ? 'critical' : 'info' ),
		);
		$summary = $info ? ADVDW_Error_Log::summary() : null;
		?>
		<div class="advdw-widget advdw-debug">
			<?php if ( $summary ) : ?>
				<div class="advdw-stats advdw-stats-compact">
					<?php
					self::stat( __( 'Last 24h', 'advanced-dashboard-widgets' ), number_format_i18n( $summary['day'] ), '', $summary['day'] ? 'recommended' : 'good', '', ADVDW_Error_Log::page_url() );
					$shown = array( 'fatal', 'warning', 'notice', 'deprecated' );
					foreach ( $summary['counts'] as $level => $count ) {
						if ( ! in_array( $level, $shown, true ) && ! $count ) {
							continue;
						}
						$status = $count ? ( 'fatal' === $level || 'database' === $level ? 'critical' : ( 'warning' === $level ? 'recommended' : '' ) ) : 'good';
						self::stat( $levels[ $level ], number_format_i18n( $count ), '', $status, '', ADVDW_Error_Log::page_url( array( 'level' => $level ) ) );
					}
					?>
				</div>
			<?php endif; ?>

			<details class="advdw-accordion" data-advdw-key="log-entries" <?php echo $summary && $summary['counts']['fatal'] ? 'open' : ''; ?>>
				<summary>
					<span class="dashicons dashicons-media-text" aria-hidden="true"></span>
					<span class="advdw-accordion-title"><?php esc_html_e( 'Error log', 'advanced-dashboard-widgets' ); ?></span>
					<?php if ( $summary && $summary['recent'] ) : ?>
						<span class="advdw-pill advdw-pill-alert"><?php echo esc_html( number_format_i18n( count( $summary['recent'] ) ) ); ?></span>
					<?php endif; ?>
					<span class="advdw-accordion-meta">
						<?php
						if ( ! $info ) {
							esc_html_e( 'No log file found', 'advanced-dashboard-widgets' );
						} else {
							echo esc_html( size_format( $info['size'], 1 ) ) . ' · ';
							/* translators: %s: human time diff */
							printf( esc_html__( 'updated %s ago', 'advanced-dashboard-widgets' ), esc_html( human_time_diff( $info['modified'] ) ) );
						}
						?>
					</span>
				</summary>
				<div class="advdw-accordion-body">
					<?php if ( ! $info ) : ?>
						<p class="advdw-pad advdw-item-meta">
							<?php esc_html_e( 'No error log found.', 'advanced-dashboard-widgets' ); ?>
							<?php if ( ! $debug['WP_DEBUG_LOG'] ) : ?>
								<?php esc_html_e( 'To enable one, set WP_DEBUG and WP_DEBUG_LOG to true in wp-config.php.', 'advanced-dashboard-widgets' ); ?>
							<?php endif; ?>
						</p>
					<?php else : ?>
						<div class="advdw-pad advdw-log-head">
							<p class="advdw-log-file">
								<code title="<?php echo esc_attr( $info['path'] ); ?>"><?php echo esc_html( self::short_path( $info['path'] ) ); ?></code>
								<span class="advdw-item-meta">
									<?php echo esc_html( size_format( $info['size'], 1 ) ); ?> ·
									<?php
									/* translators: %s: human time diff */
									printf( esc_html__( 'updated %s ago', 'advanced-dashboard-widgets' ), esc_html( human_time_diff( $info['modified'] ) ) );
									?>
								</span>
							</p>
							<?php if ( $info['url'] ) : ?>
								<div id="advdw-log-exposure" aria-live="polite"></div>
							<?php endif; ?>
							<p class="advdw-toolbar">
								<a class="button button-small" href="<?php echo esc_url( ADVDW_Error_Log::page_url() ); ?>"><?php esc_html_e( 'View full log', 'advanced-dashboard-widgets' ); ?></a>
								<a class="button button-small" href="<?php echo esc_url( ADVDW_Error_Log::download_url() ); ?>"><?php esc_html_e( 'Download', 'advanced-dashboard-widgets' ); ?></a>
								<?php if ( $info['writable'] && $info['size'] ) : ?>
									<button type="button" class="button button-small advdw-clear-log"><?php esc_html_e( 'Clear log', 'advanced-dashboard-widgets' ); ?></button>
								<?php endif; ?>
							</p>
						</div>

						<?php if ( $summary['recent'] ) : ?>
							<h4 class="advdw-subhead">
								<?php
								/* translators: %s: count */
								printf( esc_html( _n( 'Recent errors (from %s log entry)', 'Recent errors (from %s log entries)', $summary['total'], 'advanced-dashboard-widgets' ) ), esc_html( number_format_i18n( $summary['total'] ) ) );
								?>
							</h4>
							<ul class="advdw-log-entries">
								<?php foreach ( $summary['recent'] as $entry ) : ?>
									<li class="advdw-log-entry advdw-log-<?php echo esc_attr( $entry['level'] ); ?>">
										<details>
											<summary>
												<span class="advdw-level advdw-level-<?php echo esc_attr( $entry['level'] ); ?>"><?php echo esc_html( $levels[ $entry['level'] ] ); ?></span>
												<?php if ( $entry['count'] > 1 ) : ?>
													<span class="advdw-badge" title="<?php esc_attr_e( 'Occurrences in the recent log', 'advanced-dashboard-widgets' ); ?>">×<?php echo esc_html( number_format_i18n( $entry['count'] ) ); ?></span>
												<?php endif; ?>
												<?php if ( $entry['time'] ) : ?>
													<span class="advdw-item-meta" title="<?php echo esc_attr( $entry['raw'] ); ?>">
														<?php
														/* translators: %s: human time diff */
														printf( esc_html__( '%s ago', 'advanced-dashboard-widgets' ), esc_html( human_time_diff( $entry['time'] ) ) );
														?>
													</span>
												<?php endif; ?>
												<span class="advdw-log-message"><?php echo esc_html( self::shorten_message( $entry['message'] ) ); ?></span>
											</summary>
											<pre><?php echo esc_html( $entry['message'] . ( $entry['detail'] ? "\n" . $entry['detail'] : '' ) ); ?></pre>
										</details>
									</li>
								<?php endforeach; ?>
							</ul>
						<?php else : ?>
							<p class="advdw-pad advdw-item-meta"><?php echo self::status_icon( 'good' ); // phpcs:ignore WordPress.Security.EscapeOutput ?><?php esc_html_e( 'The log is empty.', 'advanced-dashboard-widgets' ); ?></p>
						<?php endif; ?>
					<?php endif; ?>
				</div>
			</details>

			<?php
			$on_flags = array_keys( array_filter( wp_list_pluck( $flags, 0 ) ) );
			$worst    = 'good';
			foreach ( $flags as $flag ) {
				if ( $flag[0] && 'critical' === $flag[1] ) {
					$worst = 'critical';
				} elseif ( $flag[0] && 'recommended' === $flag[1] && 'critical' !== $worst ) {
					$worst = 'recommended';
				}
			}
			?>
			<details class="advdw-accordion" data-advdw-key="debug-flags">
				<summary>
					<?php echo self::status_icon( $debug['WP_DEBUG'] ? ( 'good' === $worst ? 'info' : $worst ) : 'good' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<span class="advdw-accordion-title"><?php esc_html_e( 'Debug settings', 'advanced-dashboard-widgets' ); ?></span>
					<span class="advdw-accordion-meta">
						<?php
						echo $debug['WP_DEBUG']
							/* translators: %s: environment */
							? esc_html( sprintf( __( 'Debug mode ON · %s', 'advanced-dashboard-widgets' ), $debug['environment'] ) )
							: esc_html__( 'Debug mode off', 'advanced-dashboard-widgets' );
						if ( $on_flags ) {
							/* translators: %d: count */
							echo ' · ' . esc_html( sprintf( _n( '%d setting on', '%d settings on', count( $on_flags ), 'advanced-dashboard-widgets' ), count( $on_flags ) ) );
						}
						?>
					</span>
				</summary>
				<div class="advdw-accordion-body advdw-pad">
					<?php if ( $debug['WP_DEBUG'] && $is_prod ) : ?>
						<div class="inline notice notice-warning">
							<p><?php esc_html_e( 'This site is marked as production — consider turning debugging off in wp-config.php.', 'advanced-dashboard-widgets' ); ?></p>
						</div>
					<?php endif; ?>
					<ul class="advdw-flags">
						<?php foreach ( $flags as $name => $flag ) : ?>
							<?php
							list( $value, $warn ) = $flag;
							$on = (bool) $value;
							?>
							<li class="<?php echo $on ? 'is-on advdw-flag-' . esc_attr( $warn ) : 'is-off'; ?>">
								<code><?php echo esc_html( $name ); ?></code>
								<span class="advdw-badge <?php echo $on ? ( 'info' === $warn ? 'advdw-badge-info' : ( 'critical' === $warn ? 'advdw-badge-critical' : 'advdw-badge-warning' ) ) : ''; ?>">
									<?php echo $on ? esc_html__( 'On', 'advanced-dashboard-widgets' ) : esc_html__( 'Off', 'advanced-dashboard-widgets' ); ?>
								</span>
							</li>
						<?php endforeach; ?>
					</ul>
					<?php if ( is_string( $debug['WP_DEBUG_LOG'] ) ) : ?>
						<p class="advdw-footnote"><?php esc_html_e( 'WP_DEBUG_LOG path:', 'advanced-dashboard-widgets' ); ?> <code><?php echo esc_html( $debug['WP_DEBUG_LOG'] ); ?></code></p>
					<?php endif; ?>
				</div>
			</details>

		</div>
		<?php
	}

	private static function short_path( $path ) {
		$path = wp_normalize_path( $path );
		$root = wp_normalize_path( untrailingslashit( ABSPATH ) );
		return 0 === strpos( $path, $root ) ? '…' . substr( $path, strlen( $root ) ) : $path;
	}

	private static function shorten_message( $message ) {
		$message = preg_replace( '/^PHP (Fatal error|Parse error|Warning|Notice|Deprecated|Recoverable fatal error|User \w+):\s*/i', '', $message );
		$message = str_replace( wp_normalize_path( ABSPATH ), '', wp_normalize_path( $message ) );
		return mb_strlen( $message ) > 180 ? mb_substr( $message, 0, 180 ) . '…' : $message;
	}

	/* ------------------------------------------------------------------
	 * Widget: Health checks
	 * ------------------------------------------------------------------ */

	/**
	 * One row in the Health Checks list.
	 *
	 * @param array $check label, status, value, optional link, test and description.
	 */
	private static function render_check( $check ) {
		if ( ! empty( $check['description'] ) ) {
			self::render_check_detail( $check );
			return;
		}
		?>
		<li>
			<?php echo self::status_icon( $check['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<span class="advdw-check-label">
				<?php if ( ! empty( $check['link'] ) ) : ?>
					<a href="<?php echo esc_url( $check['link'] ); ?>"><?php echo esc_html( $check['label'] ); ?></a>
				<?php else : ?>
					<?php echo esc_html( $check['label'] ); ?>
				<?php endif; ?>
			</span>
			<span class="advdw-check-value"><?php echo esc_html( $check['value'] ); ?></span>
		</li>
		<?php
	}

	/**
	 * An issue that expands to show Site Health's explanation.
	 *
	 * @param array $check See render_check().
	 */
	private static function render_check_detail( $check ) {
		?>
		<li class="advdw-check-has-detail">
			<details class="advdw-check-detail">
				<summary>
					<?php echo self::status_icon( $check['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<span class="advdw-check-label"><?php echo esc_html( $check['label'] ); ?></span>
					<span class="advdw-check-value"><?php echo esc_html( $check['value'] ); ?></span>
				</summary>
				<div class="advdw-check-body">
					<?php foreach ( $check['description'] as $paragraph ) : ?>
						<p><?php echo esc_html( $paragraph ); ?></p>
					<?php endforeach; ?>
					<?php if ( 'theme_version' === $check['test'] && 'good' !== $check['status'] ) : ?>
						<p><?php esc_html_e( 'The De-bloat widget\'s "Delete all inactive themes" keeps your default theme for you.', 'advanced-dashboard-widgets' ); ?></p>
					<?php endif; ?>
					<p><a href="<?php echo esc_url( $check['link'] ); ?>"><?php esc_html_e( 'Open in Site Health', 'advanced-dashboard-widgets' ); ?> &rarr;</a></p>
				</div>
			</details>
		</li>
		<?php
	}

	public static function render_health() {
		$health = ADVDW_Data::health();
		$sh     = $health['site_health'];
		$stale  = ! $sh || ! empty( $sh['stale'] ) || $sh['fetched'] < time() - ADVDW_Data::SITE_HEALTH_STALE;
		$can    = current_user_can( 'view_site_health_checks' );
		?>
		<div class="advdw-widget advdw-health">
			<div id="advdw-health-body" data-run="<?php echo $stale && $can ? '1' : '0'; ?>" aria-live="polite">
				<?php self::render_health_body( $sh ); ?>
			</div>
			<?php self::render_extra_checks( $health['checks'] ); ?>
		</div>
		<?php
	}

	/**
	 * WordPress Site Health results: the same tests, counts and statuses as
	 * Tools → Site Health. Also returned over AJAX after a re-run.
	 *
	 * @param array|null $sh Cached results from ADVDW_Data::site_health().
	 */
	public static function render_health_body( $sh ) {
		$site_health_url = admin_url( 'site-health.php' );

		if ( ! $sh ) {
			?>
			<p class="advdw-footnote advdw-health-status">
				<?php if ( current_user_can( 'view_site_health_checks' ) ) : ?>
					<span class="spinner is-active"></span>
					<?php esc_html_e( 'Running the WordPress Site Health tests…', 'advanced-dashboard-widgets' ); ?>
				<?php else : ?>
					<a href="<?php echo esc_url( $site_health_url ); ?>"><?php esc_html_e( 'Open Site Health', 'advanced-dashboard-widgets' ); ?></a>
				<?php endif; ?>
			</p>
			<?php
			return;
		}

		$checks = array();
		foreach ( $sh['results'] as $result ) {
			$checks[] = array(
				'label'       => $result['label'],
				'status'      => $result['status'],
				'value'       => $result['badge'],
				'link'        => $site_health_url,
				'test'        => $result['test'],
				'description' => isset( $result['description'] ) ? (array) $result['description'] : array(),
			);
		}
		$issues = array_merge( wp_list_filter( $checks, array( 'status' => 'critical' ) ), wp_list_filter( $checks, array( 'status' => 'recommended' ) ) );
		$passed = wp_list_filter( $checks, array( 'status' => 'good' ) );
		$counts = $sh['counts'];
		?>
		<div class="advdw-stats advdw-stats-compact">
			<?php
			self::stat( __( 'Critical', 'advanced-dashboard-widgets' ), $counts['critical'], '', $counts['critical'] ? 'critical' : 'good' );
			self::stat( __( 'Recommended', 'advanced-dashboard-widgets' ), $counts['recommended'], '', $counts['recommended'] ? 'recommended' : 'good' );
			self::stat( __( 'Passed', 'advanced-dashboard-widgets' ), $counts['good'], '', 'good' );
			?>
		</div>
		<p class="advdw-footnote advdw-health-status">
			<?php
			printf(
				/* translators: 1: link to Site Health, 2: human time diff */
				esc_html__( 'The same tests as %1$s, run %2$s ago.', 'advanced-dashboard-widgets' ),
				'<a href="' . esc_url( $site_health_url ) . '">' . esc_html__( 'Site Health', 'advanced-dashboard-widgets' ) . '</a>',
				esc_html( human_time_diff( $sh['fetched'] ) )
			);
			?>
			<?php if ( current_user_can( 'view_site_health_checks' ) ) : ?>
				<button type="button" class="button-link advdw-health-refresh"><?php esc_html_e( 'Re-check', 'advanced-dashboard-widgets' ); ?></button>
			<?php endif; ?>
		</p>

		<?php if ( $issues ) : ?>
			<ul class="advdw-checks">
				<?php array_map( array( __CLASS__, 'render_check' ), $issues ); ?>
			</ul>
		<?php else : ?>
			<p class="advdw-item-meta"><?php echo self::status_icon( 'good' ); // phpcs:ignore WordPress.Security.EscapeOutput ?><?php esc_html_e( 'No issues found.', 'advanced-dashboard-widgets' ); ?></p>
		<?php endif; ?>

		<?php if ( $passed ) : ?>
			<details class="advdw-accordion advdw-checks-passed" data-advdw-key="health-passed">
				<summary>
					<?php echo self::status_icon( 'good' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<span class="advdw-accordion-title"><?php esc_html_e( 'Passed tests', 'advanced-dashboard-widgets' ); ?></span>
					<span class="advdw-count"><?php echo esc_html( number_format_i18n( count( $passed ) ) ); ?></span>
				</summary>
				<div class="advdw-accordion-body">
					<ul class="advdw-checks">
						<?php array_map( array( __CLASS__, 'render_check' ), $passed ); ?>
					</ul>
				</div>
			</details>
		<?php endif; ?>
		<?php
	}

	/**
	 * This plugin's own checks, for things Site Health doesn't test. Kept
	 * apart (and out of the counts) so the counts match Site Health.
	 *
	 * @param array $checks Checks from ADVDW_Data::health().
	 */
	private static function render_extra_checks( $checks ) {
		if ( ! $checks ) {
			return;
		}
		$rank = array(
			'critical'    => 0,
			'recommended' => 1,
			'info'        => 2,
			'good'        => 3,
		);
		usort(
			$checks,
			function ( $a, $b ) use ( $rank ) {
				return $rank[ $a['status'] ] - $rank[ $b['status'] ];
			}
		);
		$worst  = $checks[0]['status'];
		$issues = count(
			array_filter(
				$checks,
				function ( $check ) {
					return in_array( $check['status'], array( 'critical', 'recommended' ), true );
				}
			)
		);
		?>
		<details class="advdw-accordion advdw-checks-extra" data-advdw-key="health-extra">
			<summary>
				<?php echo self::status_icon( 'info' === $worst ? 'good' : $worst ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<span class="advdw-accordion-title"><?php esc_html_e( 'More checks', 'advanced-dashboard-widgets' ); ?></span>
				<span class="advdw-accordion-meta">
					<?php
					echo esc_html(
						$issues
							/* translators: %s: count */
							? sprintf( _n( '%s to review', '%s to review', $issues, 'advanced-dashboard-widgets' ), number_format_i18n( $issues ) )
							: __( 'All good', 'advanced-dashboard-widgets' )
					);
					?>
				</span>
			</summary>
			<div class="advdw-accordion-body">
				<ul class="advdw-checks">
					<?php array_map( array( __CLASS__, 'render_check' ), $checks ); ?>
				</ul>
				<p class="advdw-footnote advdw-pad"><?php esc_html_e( 'Extra checks from this plugin. They aren\'t part of Site Health, so they aren\'t included in the counts above.', 'advanced-dashboard-widgets' ); ?></p>
			</div>
		</details>
		<?php
	}

	/* ------------------------------------------------------------------
	 * Widget: Notices
	 *
	 * Admin notices and banners are moved in here by admin.js, after
	 * WordPress and other plugins have added them to the page.
	 * ------------------------------------------------------------------ */

	public static function render_notices() {
		?>
		<div class="advdw-widget advdw-notices" id="advdw-notices">
			<div class="advdw-allclear" data-notices-empty>
				<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
				<div>
					<strong><?php esc_html_e( 'All clear', 'advanced-dashboard-widgets' ); ?></strong>
					<span><?php esc_html_e( 'No notices from WordPress or your plugins.', 'advanced-dashboard-widgets' ); ?></span>
				</div>
			</div>
			<p class="advdw-toolbar" data-notices-toolbar hidden>
				<button type="button" class="button advdw-notices-dismiss-all"><?php esc_html_e( 'Dismiss all', 'advanced-dashboard-widgets' ); ?></button>
			</p>
			<ul class="advdw-notices-list" data-notices-list></ul>
			<details class="advdw-accordion" data-advdw-key="notices-hidden" data-notices-hidden hidden>
				<summary>
					<span class="dashicons dashicons-hidden" aria-hidden="true"></span>
					<span class="advdw-accordion-title"><?php esc_html_e( 'Hidden notices', 'advanced-dashboard-widgets' ); ?></span>
					<span class="advdw-count" data-notices-hidden-count>0</span>
				</summary>
				<div class="advdw-accordion-body">
					<ul class="advdw-notices-list" data-notices-hidden-list></ul>
					<p class="advdw-footnote advdw-pad">
						<?php esc_html_e( 'Hidden notices stay hidden on every admin screen until their wording changes.', 'advanced-dashboard-widgets' ); ?>
						<button type="button" class="button-link advdw-notices-restore-all"><?php esc_html_e( 'Show all again', 'advanced-dashboard-widgets' ); ?></button>
					</p>
				</div>
			</details>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------
	 * Widget: De-bloat
	 * ------------------------------------------------------------------ */

	public static function render_debloat() {
		?>
		<div class="advdw-widget advdw-debloat">
			<div class="advdw-debloat-message" role="status" aria-live="polite"></div>
			<div id="advdw-debloat-body">
				<?php self::render_debloat_body(); ?>
			</div>
		</div>
		<?php
	}

	/** Also returned over AJAX after each clean-up action. */
	public static function render_debloat_body() {
		$d        = ADVDW_Cleanup::data();
		$c        = $d['comments'];
		$clear    = ADVDW_Cleanup::is_clear( $d );
		$can_plug = current_user_can( 'delete_plugins' ) && ! $d['multisite'];
		$can_them = current_user_can( 'delete_themes' ) && ! $d['multisite'];
		$can_mod  = current_user_can( 'moderate_comments' );
		?>
		<?php if ( $clear ) : ?>
			<div class="advdw-allclear">
				<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
				<div>
					<strong><?php esc_html_e( 'All clear', 'advanced-dashboard-widgets' ); ?></strong>
					<span><?php esc_html_e( 'No unused plugins or themes, and no spam or trashed comments.', 'advanced-dashboard-widgets' ); ?></span>
				</div>
			</div>
		<?php endif; ?>

		<?php if ( $d['likely_unused'] ) : ?>
			<h3 class="advdw-section-title"><span class="dashicons dashicons-admin-plugins" aria-hidden="true"></span><?php esc_html_e( 'Probably not needed', 'advanced-dashboard-widgets' ); ?></h3>
			<ul class="advdw-items advdw-boxed">
				<?php foreach ( $d['likely_unused'] as $file => $plugin ) : ?>
					<li class="advdw-item">
						<label class="advdw-debloat-pick">
							<input type="checkbox" value="<?php echo esc_attr( $file ); ?>" data-unused-plugin>
							<span>
								<strong><?php echo esc_html( $plugin['name'] ); ?></strong>
								<span class="advdw-item-meta"><?php echo esc_html( $plugin['reason'] ); ?></span>
							</span>
						</label>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php if ( current_user_can( 'activate_plugins' ) ) : ?>
				<p class="advdw-toolbar"><button type="button" class="button advdw-cleanup" data-op="deactivate" data-confirm="confirmDeactivateSelected"><?php esc_html_e( 'Deactivate selected', 'advanced-dashboard-widgets' ); ?></button></p>
			<?php endif; ?>
		<?php endif; ?>

		<?php if ( $d['inactive_plugins'] ) : ?>
			<?php self::render_debloat_group( 'debloat-plugins', 'dashicons-admin-plugins', __( 'Inactive plugins', 'advanced-dashboard-widgets' ), $d['inactive_plugins'] ); ?>
			<?php if ( $can_plug ) : ?>
				<p class="advdw-toolbar"><button type="button" class="button advdw-cleanup advdw-button-danger" data-op="delete_plugins" data-confirm="confirmDeletePlugins"><?php esc_html_e( 'Delete all inactive plugins', 'advanced-dashboard-widgets' ); ?></button></p>
			<?php endif; ?>
		<?php endif; ?>

		<?php if ( $d['inactive_themes'] ) : ?>
			<?php self::render_debloat_group( 'debloat-themes', 'dashicons-admin-appearance', __( 'Inactive themes', 'advanced-dashboard-widgets' ), $d['inactive_themes'] ); ?>
			<p class="advdw-footnote">
				<?php
				/* translators: %s: theme names */
				printf( esc_html__( 'Keeps %s: your active theme, its parent, and a default WordPress theme as a fallback.', 'advanced-dashboard-widgets' ), esc_html( implode( ', ', $d['kept_themes'] ) ) );
				?>
			</p>
			<?php if ( $can_them ) : ?>
				<p class="advdw-toolbar"><button type="button" class="button advdw-cleanup advdw-button-danger" data-op="delete_themes" data-confirm="confirmDeleteThemes"><?php esc_html_e( 'Delete all inactive themes', 'advanced-dashboard-widgets' ); ?></button></p>
			<?php endif; ?>
		<?php endif; ?>

		<?php if ( $d['multisite'] && ( $d['inactive_plugins'] || $d['inactive_themes'] ) ) : ?>
			<p class="advdw-footnote"><?php esc_html_e( 'On a multisite network, plugins and themes may be in use on other sites, so delete them from the Network Admin.', 'advanced-dashboard-widgets' ); ?></p>
		<?php endif; ?>

		<h3 class="advdw-section-title"><span class="dashicons dashicons-admin-comments" aria-hidden="true"></span><?php esc_html_e( 'Comments', 'advanced-dashboard-widgets' ); ?></h3>
		<div class="advdw-stats advdw-stats-compact">
			<?php
			self::stat( __( 'Approved', 'advanced-dashboard-widgets' ), number_format_i18n( $c['approved'] ) );
			self::stat( __( 'Pending', 'advanced-dashboard-widgets' ), number_format_i18n( $c['pending'] ), '', $c['pending'] ? 'recommended' : '' );
			self::stat( __( 'Spam', 'advanced-dashboard-widgets' ), number_format_i18n( $c['spam'] ), '', $c['spam'] ? 'critical' : 'good' );
			self::stat( __( 'Trash', 'advanced-dashboard-widgets' ), number_format_i18n( $c['trash'] ), '', $c['trash'] ? 'recommended' : 'good' );
			?>
		</div>
		<?php if ( $can_mod ) : ?>
			<p class="advdw-toolbar advdw-debloat-actions">
				<?php if ( $c['spam'] ) : ?>
					<button type="button" class="button advdw-cleanup" data-op="delete_spam" data-confirm="confirmDeleteSpam"><?php esc_html_e( 'Delete spam', 'advanced-dashboard-widgets' ); ?></button>
				<?php endif; ?>
				<?php if ( $c['trash'] ) : ?>
					<button type="button" class="button advdw-cleanup" data-op="delete_trash" data-confirm="confirmDeleteTrash"><?php esc_html_e( 'Empty trash', 'advanced-dashboard-widgets' ); ?></button>
				<?php endif; ?>
				<?php if ( $c['approved'] + $c['pending'] + $c['spam'] + $c['trash'] ) : ?>
					<button type="button" class="button advdw-cleanup advdw-button-danger" data-op="delete_all" data-confirm="confirmDeleteAll"><?php esc_html_e( 'Delete all comments', 'advanced-dashboard-widgets' ); ?></button>
				<?php endif; ?>
			</p>
		<?php endif; ?>
		<?php if ( current_user_can( 'manage_options' ) ) : ?>
			<div class="advdw-fact <?php echo $d['comments_off'] ? '' : 'advdw-comments-switch'; ?>">
				<span class="dashicons <?php echo $d['comments_off'] ? 'dashicons-lock' : 'dashicons-admin-comments'; ?>" aria-hidden="true"></span>
				<div>
					<strong><?php echo $d['comments_off'] ? esc_html__( 'Comments are off site-wide', 'advanced-dashboard-widgets' ) : esc_html__( 'Not using comments?', 'advanced-dashboard-widgets' ); ?></strong>
					<span class="advdw-item-meta">
						<?php
						echo $d['comments_off']
							? esc_html__( 'Comment forms are closed and Comments is hidden from the admin. Existing comments are kept.', 'advanced-dashboard-widgets' )
							: esc_html__( 'Close comments everywhere and hide them from the admin. Nothing is deleted.', 'advanced-dashboard-widgets' );
						?>
					</span>
				</div>
				<?php if ( $d['comments_off'] ) : ?>
					<button type="button" class="button advdw-cleanup" data-op="comments_on"><?php esc_html_e( 'Turn back on', 'advanced-dashboard-widgets' ); ?></button>
				<?php else : ?>
					<button type="button" class="button button-primary advdw-cleanup" data-op="comments_off" data-confirm="confirmCommentsOff"><?php esc_html_e( 'Disable comments', 'advanced-dashboard-widgets' ); ?></button>
				<?php endif; ?>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * A collapsed list of names with a count, for the De-bloat widget.
	 *
	 * @param string   $key   Accordion key (remembers open/closed).
	 * @param string   $icon  Dashicon class.
	 * @param string   $title Title.
	 * @param string[] $names Names to list.
	 */
	private static function render_debloat_group( $key, $icon, $title, $names ) {
		?>
		<details class="advdw-accordion" data-advdw-key="<?php echo esc_attr( $key ); ?>">
			<summary>
				<span class="dashicons <?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
				<span class="advdw-accordion-title"><?php echo esc_html( $title ); ?></span>
				<span class="advdw-count"><?php echo esc_html( number_format_i18n( count( $names ) ) ); ?></span>
			</summary>
			<div class="advdw-accordion-body">
				<ul class="advdw-items">
					<?php foreach ( $names as $name ) : ?>
						<li class="advdw-item"><span class="advdw-item-name"><?php echo esc_html( $name ); ?></span></li>
					<?php endforeach; ?>
				</ul>
			</div>
		</details>
		<?php
	}

	/* ------------------------------------------------------------------
	 * Widget: Content
	 * ------------------------------------------------------------------ */

	public static function render_content() {
		$data   = ADVDW_Data::content();
		$filled = array_filter(
			$data['types'],
			function ( $t ) {
				return $t['total'] > 0;
			}
		);
		$empty  = array_diff_key( $data['types'], $filled );

		// Every content type with something in it goes in the Posts tab: built-in
		// types (Posts, Pages, Patterns…) first, then custom post types.
		$post_types = wp_list_filter( $filled, array( 'builtin' => true ) ) + wp_list_filter( $filled, array( 'builtin' => false ) );
		$comments   = $data['comments'] && ( $data['comments']['total'] || $data['comments']['spam'] ) && ! ADVDW_Settings::enabled( 'disable_comments' ) ? $data['comments'] : null;

		$tabs = array(
			'pages' => array(
				'label' => __( 'Posts', 'advanced-dashboard-widgets' ),
				'icon'  => 'dashicons-admin-page',
				'count' => array_sum( wp_list_pluck( $post_types, 'total' ) ),
				'title' => __( 'Posts, pages and custom post types', 'advanced-dashboard-widgets' ),
			),
		);
		if ( $data['media'] ) {
			$tabs['media'] = array(
				'label' => __( 'Media', 'advanced-dashboard-widgets' ),
				'icon'  => 'dashicons-admin-media',
				'count' => $data['media']['total'],
			);
		}
		if ( $data['users'] ) {
			$tabs['users'] = array(
				'label' => __( 'Users', 'advanced-dashboard-widgets' ),
				'icon'  => 'dashicons-admin-users',
				'count' => $data['users']['total'],
			);
		}
		if ( $empty ) {
			$tabs['empty'] = array(
				'label' => __( 'Empty', 'advanced-dashboard-widgets' ),
				'icon'  => 'dashicons-portfolio',
				'count' => count( $empty ),
				'title' => __( 'Content types with nothing in them yet', 'advanced-dashboard-widgets' ),
			);
		}
		$first = key( $tabs );
		?>
		<div class="advdw-widget advdw-content">
			<div class="advdw-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Content', 'advanced-dashboard-widgets' ); ?>">
				<?php foreach ( $tabs as $key => $tab ) : ?>
					<button type="button" role="tab" class="advdw-tab" id="advdw-tab-<?php echo esc_attr( $key ); ?>" data-tab="<?php echo esc_attr( $key ); ?>" aria-controls="advdw-panel-<?php echo esc_attr( $key ); ?>" aria-selected="<?php echo $key === $first ? 'true' : 'false'; ?>" tabindex="<?php echo $key === $first ? '0' : '-1'; ?>" <?php echo isset( $tab['title'] ) ? 'title="' . esc_attr( $tab['title'] ) . '"' : ''; ?>>
						<span class="dashicons <?php echo esc_attr( $tab['icon'] ); ?>" aria-hidden="true"></span>
						<span class="advdw-tab-label"><?php echo esc_html( $tab['label'] ); ?></span>
						<span class="advdw-tab-count"><?php echo esc_html( number_format_i18n( $tab['count'] ) ); ?></span>
					</button>
				<?php endforeach; ?>
			</div>

			<?php // Posts, pages and custom post types. ?>
			<div class="advdw-tab-panel" role="tabpanel" id="advdw-panel-pages" aria-labelledby="advdw-tab-pages" <?php echo 'pages' === $first ? '' : 'hidden'; ?>>
				<?php if ( $post_types || $comments ) : ?>
					<ul class="advdw-items">
						<?php
						foreach ( $post_types as $t ) {
							self::render_content_row( $t );
						}
						?>
						<?php if ( $comments ) : ?>
							<li class="advdw-item <?php echo $comments['pending'] ? 'has-warning' : ''; ?>">
								<span class="dashicons dashicons-admin-comments advdw-row-icon" aria-hidden="true"></span>
								<div class="advdw-item-main">
									<a class="advdw-item-name" href="<?php echo esc_url( admin_url( 'edit-comments.php' ) ); ?>"><?php esc_html_e( 'Comments', 'advanced-dashboard-widgets' ); ?></a>
									<span class="advdw-content-total"><?php echo esc_html( number_format_i18n( $comments['approved'] ) ); ?></span>
									<?php if ( $comments['pending'] ) : ?>
										<a class="advdw-badge advdw-badge-warning" href="<?php echo esc_url( admin_url( 'edit-comments.php?comment_status=moderated' ) ); ?>"><?php echo esc_html( number_format_i18n( $comments['pending'] ) . ' ' . __( 'awaiting moderation', 'advanced-dashboard-widgets' ) ); ?></a>
									<?php endif; ?>
									<?php if ( $comments['spam'] ) : ?>
										<a class="advdw-badge" href="<?php echo esc_url( admin_url( 'edit-comments.php?comment_status=spam' ) ); ?>"><?php echo esc_html( number_format_i18n( $comments['spam'] ) . ' ' . __( 'spam', 'advanced-dashboard-widgets' ) ); ?></a>
									<?php endif; ?>
									<?php if ( $comments['latest'] ) : ?>
										<span class="advdw-content-latest advdw-item-meta">
											<span class="dashicons dashicons-format-chat" aria-hidden="true"></span>
											<?php
											/* translators: %s: human-readable time difference, e.g. "3 days" */
											echo esc_html( self::ago( $comments['latest']['time'], __( 'Latest comment %s ago', 'advanced-dashboard-widgets' ) ) );
											?>:
											<a href="<?php echo esc_url( $comments['latest']['url'] ); ?>"><?php echo esc_html( $comments['latest']['title'] ); ?></a>
										</span>
									<?php endif; ?>
								</div>
							</li>
						<?php endif; ?>
					</ul>
				<?php else : ?>
					<p class="advdw-pad advdw-item-meta"><?php esc_html_e( 'No posts yet.', 'advanced-dashboard-widgets' ); ?></p>
				<?php endif; ?>
			</div>

			<?php if ( $data['media'] ) : ?>
				<?php $m = $data['media']; ?>
				<div class="advdw-tab-panel" role="tabpanel" id="advdw-panel-media" aria-labelledby="advdw-tab-media" hidden>
					<div class="advdw-stats advdw-stats-compact">
						<?php
						$groups = array(
							'image'    => array( __( 'Images', 'advanced-dashboard-widgets' ), 'dashicons-format-image', 'image' ),
							'document' => array( __( 'Documents', 'advanced-dashboard-widgets' ), 'dashicons-media-document', 'application' ),
							'video'    => array( __( 'Video', 'advanced-dashboard-widgets' ), 'dashicons-format-video', 'video' ),
							'audio'    => array( __( 'Audio', 'advanced-dashboard-widgets' ), 'dashicons-format-audio', 'audio' ),
						);
						foreach ( $groups as $key => $group ) {
							if ( $m['groups'][ $key ] || 'image' === $key ) {
								self::stat( $group[0], number_format_i18n( $m['groups'][ $key ] ), '', '', '', admin_url( 'upload.php?mode=list&attachment-filter=post_mime_type:' . $group[2] ), $group[1] );
							}
						}
						self::stat( __( 'Unattached', 'advanced-dashboard-widgets' ), number_format_i18n( $m['unattached'] ), '', '', '', admin_url( 'upload.php?mode=list&attachment-filter=detached' ), 'dashicons-editor-unlink' );
						?>
						<div class="advdw-stat advdw-stat-text" id="advdw-media-size-tile">
							<span class="advdw-stat-label"><span class="dashicons dashicons-database" aria-hidden="true"></span> <?php esc_html_e( 'Size on disk', 'advanced-dashboard-widgets' ); ?></span>
							<span class="advdw-stat-value" id="advdw-media-size"><span class="spinner is-active"></span></span>
							<span class="advdw-stat-sub" id="advdw-media-files"></span>
						</div>
					</div>
					<div class="advdw-tab-footer">
						<?php if ( $m['latest'] ) : ?>
							<span class="advdw-content-latest advdw-item-meta">
								<span class="dashicons dashicons-upload" aria-hidden="true"></span>
								<?php
								/* translators: %s: human-readable time difference, e.g. "3 days" */
								echo esc_html( self::ago( $m['latest']['time'], __( 'Last upload %s ago', 'advanced-dashboard-widgets' ) ) );
								?>:
								<a href="<?php echo esc_url( $m['latest']['url'] ); ?>"><?php echo esc_html( wp_html_excerpt( $m['latest']['title'], 50, '…' ) ); ?></a>
							</span>
						<?php endif; ?>
						<span>
							<a class="button button-small" href="<?php echo esc_url( admin_url( 'upload.php' ) ); ?>"><?php esc_html_e( 'Media library', 'advanced-dashboard-widgets' ); ?></a>
							<a class="button button-small" href="<?php echo esc_url( admin_url( 'media-new.php' ) ); ?>"><?php esc_html_e( 'Upload', 'advanced-dashboard-widgets' ); ?></a>
						</span>
					</div>
				</div>
			<?php endif; ?>

			<?php if ( $data['users'] ) : ?>
				<?php $u = $data['users']; ?>
				<div class="advdw-tab-panel" role="tabpanel" id="advdw-panel-users" aria-labelledby="advdw-tab-users" hidden>
					<div class="advdw-stats advdw-stats-compact">
						<?php
						foreach ( $u['roles'] as $slug => $role ) {
							self::stat( $role['name'], number_format_i18n( $role['count'] ), '', '', '', admin_url( 'users.php?role=' . rawurlencode( $slug ) ), 'dashicons-admin-users' );
						}
						?>
					</div>
					<div class="advdw-tab-footer">
						<?php if ( $u['latest'] ) : ?>
							<span class="advdw-content-latest advdw-item-meta">
								<span class="dashicons dashicons-id" aria-hidden="true"></span>
								<?php
								/* translators: %s: human-readable time difference, e.g. "3 days" */
								echo esc_html( self::ago( $u['latest']['time'], __( 'Newest user registered %s ago', 'advanced-dashboard-widgets' ) ) );
								?>:
								<a href="<?php echo esc_url( $u['latest']['url'] ); ?>"><?php echo esc_html( $u['latest']['title'] ); ?></a>
							</span>
						<?php endif; ?>
						<span>
							<a class="button button-small" href="<?php echo esc_url( admin_url( 'users.php' ) ); ?>"><?php esc_html_e( 'All users', 'advanced-dashboard-widgets' ); ?></a>
							<?php if ( current_user_can( 'create_users' ) ) : ?>
								<a class="button button-small" href="<?php echo esc_url( admin_url( 'user-new.php' ) ); ?>"><?php esc_html_e( 'Add new', 'advanced-dashboard-widgets' ); ?></a>
							<?php endif; ?>
						</span>
					</div>
				</div>
			<?php endif; ?>

			<?php if ( $empty ) : ?>
				<div class="advdw-tab-panel" role="tabpanel" id="advdw-panel-empty" aria-labelledby="advdw-tab-empty" hidden>
					<ul class="advdw-items">
						<?php foreach ( $empty as $t ) : ?>
							<li class="advdw-item">
								<span class="dashicons <?php echo esc_attr( $t['icon'] ); ?> advdw-row-icon" aria-hidden="true"></span>
								<div class="advdw-item-main">
									<a class="advdw-item-name" href="<?php echo esc_url( $t['list_url'] ); ?>"><?php echo esc_html( $t['label'] ); ?></a>
									<code class="advdw-item-meta"><?php echo esc_html( $t['name'] ); ?></code>
								</div>
								<?php if ( $t['new_url'] ) : ?>
									<div class="advdw-item-actions">
										<a class="button button-small" href="<?php echo esc_url( $t['new_url'] ); ?>"><?php esc_html_e( 'Add new', 'advanced-dashboard-widgets' ); ?></a>
									</div>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * One post type row in the Content widget.
	 *
	 * @param array $t Post type summary from ADVDW_Data::content().
	 */
	private static function render_content_row( $t ) {
		?>
		<li class="advdw-item">
			<span class="dashicons <?php echo esc_attr( $t['icon'] ); ?> advdw-row-icon" aria-hidden="true"></span>
			<div class="advdw-item-main">
				<a class="advdw-item-name" href="<?php echo esc_url( $t['list_url'] ); ?>"><?php echo esc_html( $t['label'] ); ?></a>
				<span class="advdw-content-total"><?php echo esc_html( number_format_i18n( $t['total'] ) ); ?></span>
				<?php
				$statuses = array(
					'publish' => array( __( 'published', 'advanced-dashboard-widgets' ), 'advdw-badge-good', 'publish' ),
					'draft'   => array( __( 'drafts', 'advanced-dashboard-widgets' ), '', 'draft' ),
					'pending' => array( __( 'pending', 'advanced-dashboard-widgets' ), 'advdw-badge-warning', 'pending' ),
					'future'  => array( __( 'scheduled', 'advanced-dashboard-widgets' ), 'advdw-badge-info', 'future' ),
					'private' => array( __( 'private', 'advanced-dashboard-widgets' ), '', 'private' ),
					'trash'   => array( __( 'in trash', 'advanced-dashboard-widgets' ), '', 'trash' ),
				);
				foreach ( $statuses as $key => $status ) {
					if ( $t[ $key ] && ( 'publish' !== $key || $t['publish'] !== $t['total'] ) ) {
						printf(
							'<a class="advdw-badge %1$s" href="%2$s">%3$s %4$s</a>',
							esc_attr( $status[1] ),
							esc_url( add_query_arg( 'post_status', $status[2], $t['list_url'] ) ),
							esc_html( number_format_i18n( $t[ $key ] ) ),
							esc_html( $status[0] )
						);
					}
				}
				?>
				<?php if ( $t['latest'] ) : ?>
					<span class="advdw-content-latest advdw-item-meta">
						<span class="dashicons dashicons-edit" aria-hidden="true"></span>
						<span title="<?php echo esc_attr( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $t['latest']['time'] ) ); ?>">
							<?php
							/* translators: %s: human-readable time difference, e.g. \"3 days\" */
							echo esc_html( self::ago( $t['latest']['time'], __( 'Last edited %s ago', 'advanced-dashboard-widgets' ) ) );
							?>:
						</span>
						<?php if ( $t['latest']['url'] ) : ?>
							<a href="<?php echo esc_url( $t['latest']['url'] ); ?>"><?php echo esc_html( wp_html_excerpt( $t['latest']['title'], 50, '…' ) ); ?></a>
						<?php else : ?>
							<?php echo esc_html( wp_html_excerpt( $t['latest']['title'], 50, '…' ) ); ?>
						<?php endif; ?>
						<?php
						if ( $t['latest']['editor'] ) {
							/* translators: %s: user name */
							echo esc_html( sprintf( __( 'by %s', 'advanced-dashboard-widgets' ), $t['latest']['editor'] ) );
						}
						?>
					</span>
				<?php endif; ?>
			</div>
			<?php if ( $t['new_url'] ) : ?>
				<div class="advdw-item-actions">
					<a class="button button-small" href="<?php echo esc_url( $t['new_url'] ); ?>"><?php esc_html_e( 'Add new', 'advanced-dashboard-widgets' ); ?></a>
				</div>
			<?php endif; ?>
		</li>
		<?php
	}

	/**
	 * "edited 3 days ago" style text.
	 *
	 * @param int    $time   Timestamp.
	 * @param string $format Format with one %s placeholder.
	 * @return string
	 */
	private static function ago( $time, $format ) {
		return sprintf( $format, human_time_diff( $time ) );
	}

	/* ------------------------------------------------------------------
	 * Widget: Email Delivery
	 * ------------------------------------------------------------------ */

	public static function render_email() {
		$mail     = ADVDW_Mail::detect();
		$failures = ADVDW_Mail::failures();
		$primary  = $mail['primary'];
		$config   = $mail['config'];
		$user     = wp_get_current_user();

		$transport = array_filter(
			array(
				! empty( $config['mailer'] ) ? $config['mailer'] : '',
				! empty( $config['host'] ) ? $config['host'] . ( ! empty( $config['port'] ) ? ':' . $config['port'] : '' ) : '',
				! empty( $config['encryption'] ) && 'NONE' !== $config['encryption'] ? $config['encryption'] : '',
			)
		);
		$recent_fail = $failures && $failures[0]['time'] > time() - WEEK_IN_SECONDS;
		$status      = ! $primary ? 'recommended' : ( $recent_fail || ! empty( $config['errors'] ) ? 'critical' : 'good' );
		?>
		<div class="advdw-widget advdw-email">
			<div class="advdw-mail-handler advdw-stat-<?php echo esc_attr( $status ); ?>">
				<?php echo self::status_icon( $status ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<div>
					<span class="advdw-stat-label"><?php esc_html_e( 'Email handled by', 'advanced-dashboard-widgets' ); ?></span>
					<strong class="advdw-mail-handler-name">
						<?php echo esc_html( $primary ? $primary['name'] : __( 'WordPress default (PHP mail)', 'advanced-dashboard-widgets' ) ); ?>
					</strong>
					<?php if ( $transport ) : ?>
						<span class="advdw-item-meta"><?php echo esc_html( implode( ' · ', $transport ) ); ?></span>
					<?php endif; ?>
					<?php if ( ! empty( $config['settings_url'] ) ) : ?>
						<a class="advdw-item-meta" href="<?php echo esc_url( $config['settings_url'] ); ?>"><?php esc_html_e( 'Settings', 'advanced-dashboard-widgets' ); ?></a>
					<?php endif; ?>
				</div>
			</div>

			<?php if ( ! empty( $config['errors'] ) ) : ?>
				<div class="inline notice notice-error">
					<p>
						<strong>
							<?php
							/* translators: %s: plugin name */
							printf( esc_html__( 'Errors reported by %s:', 'advanced-dashboard-widgets' ), esc_html( $primary['name'] ) );
							?>
						</strong>
					</p>
					<ul class="advdw-bullets">
						<?php foreach ( $config['errors'] as $error ) : ?>
							<li><?php echo esc_html( $error ); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>

			<?php foreach ( $mail['notes'] as $note ) : ?>
				<div class="inline notice notice-warning"><p><?php echo esc_html( $note ); ?></p></div>
			<?php endforeach; ?>

			<details class="advdw-accordion" data-advdw-key="mail-details">
				<summary>
					<span class="dashicons dashicons-email-alt" aria-hidden="true"></span>
					<span class="advdw-accordion-title"><?php esc_html_e( 'Sending details', 'advanced-dashboard-widgets' ); ?></span>
					<span class="advdw-accordion-meta"><?php echo esc_html( $mail['from'] ); ?></span>
				</summary>
				<div class="advdw-accordion-body">
					<table class="widefat striped advdw-table">
						<tbody>
							<?php
							if ( $mail['handlers'] ) {
								$lines = array();
								foreach ( $mail['handlers'] as $handler ) {
									$how     = 'configures PHPMailer' === $handler['how'] ? __( 'modifies outgoing emails', 'advanced-dashboard-widgets' ) : $handler['how'];
									$lines[] = '<strong>' . esc_html( $handler['name'] ) . '</strong> <span class="advdw-item-meta">— ' . esc_html( $how ) . '</span>';
								}
								self::row( __( 'Plugins involved', 'advanced-dashboard-widgets' ), implode( '<br>', $lines ), true );
							}
							if ( ! empty( $config['mailer'] ) ) {
								self::row( __( 'Mailer', 'advanced-dashboard-widgets' ), $config['mailer'] . ( ! empty( $config['extra'] ) ? ' (' . $config['extra'] . ')' : '' ) );
							}
							if ( ! empty( $config['host'] ) ) {
								self::row( __( 'Host', 'advanced-dashboard-widgets' ), '<code>' . esc_html( $config['host'] . ( ! empty( $config['port'] ) ? ':' . $config['port'] : '' ) ) . '</code>', true );
							}
							if ( ! empty( $config['encryption'] ) ) {
								self::row( __( 'Encryption', 'advanced-dashboard-widgets' ), $config['encryption'] );
							}
							if ( isset( $config['auth'] ) ) {
								self::row( __( 'SMTP authentication', 'advanced-dashboard-widgets' ), $config['auth'] ? __( 'Yes', 'advanced-dashboard-widgets' ) : __( 'No', 'advanced-dashboard-widgets' ) );
							}
							self::row( __( 'From', 'advanced-dashboard-widgets' ), $mail['from_name'] . ' <' . $mail['from'] . '>' );
							self::row( __( 'Admin email', 'advanced-dashboard-widgets' ), $mail['admin_email'] );
							self::row(
								__( 'Last successful send', 'advanced-dashboard-widgets' ),
								/* translators: %s: human time diff */
								$mail['last_success'] ? sprintf( __( '%s ago', 'advanced-dashboard-widgets' ), human_time_diff( $mail['last_success'] ) ) : __( 'Not recorded yet', 'advanced-dashboard-widgets' )
							);
							?>
						</tbody>
					</table>
				</div>
			</details>

			<details class="advdw-accordion" data-advdw-key="mail-auth">
				<summary>
					<span class="dashicons dashicons-shield" aria-hidden="true"></span>
					<span class="advdw-accordion-title"><?php esc_html_e( 'Domain auth', 'advanced-dashboard-widgets' ); ?></span>
					<span class="advdw-accordion-meta" id="advdw-mailauth-summary"><?php esc_html_e( 'Checking…', 'advanced-dashboard-widgets' ); ?></span>
				</summary>
				<div class="advdw-accordion-body">
					<div id="advdw-mailauth" data-domain="<?php echo esc_attr( $mail['from_domain'] ); ?>" aria-live="polite">
						<p class="advdw-pad"><span class="spinner is-active"></span> <?php esc_html_e( 'Checking SPF, DKIM and DMARC…', 'advanced-dashboard-widgets' ); ?></p>
					</div>
				</div>
			</details>

			<?php if ( $failures ) : ?>
				<details class="advdw-accordion" data-advdw-key="mail-failures" <?php echo $recent_fail ? 'open' : ''; ?>>
					<summary>
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<span class="advdw-accordion-title"><?php esc_html_e( 'Failed emails', 'advanced-dashboard-widgets' ); ?></span>
						<span class="advdw-count"><?php echo esc_html( number_format_i18n( count( $failures ) ) ); ?></span>
						<span class="advdw-accordion-meta">
							<?php
							/* translators: %s: human time diff */
							printf( esc_html__( 'last %s ago', 'advanced-dashboard-widgets' ), esc_html( human_time_diff( $failures[0]['time'] ) ) );
							?>
						</span>
					</summary>
					<div class="advdw-accordion-body">
						<ul class="advdw-log-entries advdw-mail-failures">
							<?php foreach ( $failures as $failure ) : ?>
								<li class="advdw-log-entry advdw-log-fatal">
									<div class="advdw-pad">
										<span class="advdw-item-meta">
											<?php
											/* translators: %s: human time diff */
											printf( esc_html__( '%s ago', 'advanced-dashboard-widgets' ), esc_html( human_time_diff( $failure['time'] ) ) );
											if ( $failure['to'] ) {
												echo ' · ' . esc_html( $failure['to'] );
											}
											?>
										</span>
										<?php if ( $failure['subject'] ) : ?>
											<br><strong><?php echo esc_html( $failure['subject'] ); ?></strong>
										<?php endif; ?>
										<span class="advdw-log-message advdw-text-error"><?php echo esc_html( $failure['message'] ); ?></span>
									</div>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				</details>
			<?php endif; ?>

			<?php if ( current_user_can( 'manage_options' ) ) : ?>
				<form class="advdw-mail-test">
					<label for="advdw-test-to" class="advdw-stat-label"><?php esc_html_e( 'Send a test email', 'advanced-dashboard-widgets' ); ?></label>
					<div class="advdw-mail-test-row">
						<input type="email" id="advdw-test-to" class="regular-text" required value="<?php echo esc_attr( $user->user_email ); ?>">
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Send test', 'advanced-dashboard-widgets' ); ?></button>
					</div>
					<div class="advdw-mail-result" aria-live="polite"></div>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Result of a test send (returned via AJAX).
	 *
	 * @param array $r Result from ADVDW_Mail::send_test().
	 * @return string
	 */
	public static function test_result_html( $r ) {
		$t = $r['transport'];
		ob_start();
		?>
		<div class="notice <?php echo $r['sent'] ? 'notice-success' : 'notice-error'; ?> inline">
			<p>
				<strong>
					<?php
					echo $r['sent']
						/* translators: %s: email address */
						? esc_html( sprintf( __( 'Test email accepted for delivery to %s.', 'advanced-dashboard-widgets' ), $r['to'] ) )
						: esc_html__( 'The test email could not be sent.', 'advanced-dashboard-widgets' );
					?>
				</strong>
				<span class="advdw-item-meta">
					<?php
					/* translators: %s: seconds */
					printf( esc_html__( '(%ss)', 'advanced-dashboard-widgets' ), esc_html( number_format_i18n( $r['duration'], 2 ) ) );
					?>
				</span>
			</p>
			<?php if ( $r['sent'] ) : ?>
				<p class="advdw-item-meta"><?php esc_html_e( 'Check the inbox (and spam folder). "Accepted" means the mail server took it — not that it reached the inbox.', 'advanced-dashboard-widgets' ); ?></p>
			<?php endif; ?>
			<?php foreach ( $r['errors'] as $error ) : ?>
				<p class="advdw-text-error"><code><?php echo esc_html( $error ); ?></code></p>
			<?php endforeach; ?>
		</div>
		<table class="widefat striped advdw-table">
			<tbody>
				<?php
				self::row( __( 'Handled by', 'advanced-dashboard-widgets' ), $r['handler'] );
				if ( $r['bypassed'] ) {
					self::row( __( 'Transport', 'advanced-dashboard-widgets' ), __( 'Sent through the plugin\'s own API (PHPMailer was bypassed)', 'advanced-dashboard-widgets' ) );
				} else {
					self::row( __( 'Transport', 'advanced-dashboard-widgets' ), 'smtp' === $t['mailer'] ? 'SMTP' : ( 'mail' === $t['mailer'] ? 'PHP mail()' : $t['mailer'] ) );
					if ( 'smtp' === $t['mailer'] ) {
						self::row( __( 'Server', 'advanced-dashboard-widgets' ), $t['host'] . ':' . $t['port'] . ( $t['secure'] ? ' (' . strtoupper( $t['secure'] ) . ')' : '' ) . ( $t['auth'] ? ' · ' . __( 'authenticated', 'advanced-dashboard-widgets' ) : '' ) );
					}
				}
				?>
			</tbody>
		</table>
		<?php if ( $r['transcript'] ) : ?>
			<details class="advdw-transcript" <?php echo $r['sent'] ? '' : 'open'; ?>>
				<summary><?php esc_html_e( 'SMTP conversation (credentials removed)', 'advanced-dashboard-widgets' ); ?></summary>
				<pre><?php echo esc_html( implode( "\n", $r['transcript'] ) ); ?></pre>
			</details>
		<?php endif; ?>
		<?php
		return ob_get_clean();
	}

	/**
	 * SPF / DKIM / DMARC results (returned via AJAX).
	 *
	 * @param array $a Result from ADVDW_DNS::email_auth().
	 * @return array html + summary.
	 */
	public static function email_auth_html( $a ) {
		if ( ! $a['domain'] || $a['local'] ) {
			return array(
				'summary' => __( 'Local domain — not checked', 'advanced-dashboard-widgets' ),
				'html'    => '<p class="advdw-pad advdw-item-meta">' . esc_html(
					/* translators: %s: domain */
					sprintf( __( 'Emails are sent from "%s", which is a local/development domain with no public DNS. SPF, DKIM and DMARC are checked once the site uses a real domain.', 'advanced-dashboard-widgets' ), $a['domain'] )
				) . '</p>',
			);
		}

		$labels = array(
			'good'        => __( 'Pass', 'advanced-dashboard-widgets' ),
			'recommended' => __( 'Weak', 'advanced-dashboard-widgets' ),
			'critical'    => __( 'Missing', 'advanced-dashboard-widgets' ),
		);

		$summary = '';
		foreach ( array(
			'SPF'   => $a['spf']['status'],
			'DKIM'  => $a['dkim']['status'],
			'DMARC' => $a['dmarc']['status'],
		) as $name => $status ) {
			$summary .= '<span class="advdw-auth-pill">' . self::status_icon( $status ) . esc_html( $name ) . '</span>';
		}

		ob_start();
		?>
		<table class="widefat striped advdw-table advdw-auth-table">
			<tbody>
				<tr>
					<th scope="row"><?php echo self::status_icon( $a['spf']['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?>SPF</th>
					<td>
						<?php if ( $a['spf']['records'] ) : ?>
							<?php foreach ( $a['spf']['records'] as $record ) : ?>
								<code><?php echo esc_html( $record ); ?></code><br>
							<?php endforeach; ?>
						<?php else : ?>
							<?php esc_html_e( 'No SPF record found. Receiving servers can\'t tell which servers may send for this domain.', 'advanced-dashboard-widgets' ); ?>
						<?php endif; ?>
						<?php if ( ! empty( $a['spf']['note'] ) ) : ?>
							<span class="advdw-text-error"><?php echo esc_html( $a['spf']['note'] ); ?></span>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo self::status_icon( $a['dkim']['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?>DKIM</th>
					<td>
						<?php if ( $a['dkim']['found'] ) : ?>
							<?php esc_html_e( 'Signing key found for selector(s):', 'advanced-dashboard-widgets' ); ?>
							<code><?php echo implode( '</code> <code>', array_map( 'esc_html', $a['dkim']['found'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?></code>
						<?php else : ?>
							<?php esc_html_e( 'No key found under common selectors. It may use a custom selector — check your mail provider\'s DNS instructions.', 'advanced-dashboard-widgets' ); ?>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php echo self::status_icon( $a['dmarc']['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput ?>DMARC</th>
					<td>
						<?php if ( $a['dmarc']['record'] ) : ?>
							<?php
							/* translators: %s: policy */
							printf( esc_html__( 'Policy: %s', 'advanced-dashboard-widgets' ), '<strong>' . esc_html( $a['dmarc']['policy'] ? $a['dmarc']['policy'] : '?' ) . '</strong>' );
							?>
							<?php if ( 'none' === $a['dmarc']['policy'] ) : ?>
								<span class="advdw-item-meta"><?php esc_html_e( '(monitoring only)', 'advanced-dashboard-widgets' ); ?></span>
							<?php endif; ?>
							<br><code><?php echo esc_html( $a['dmarc']['record'] ); ?></code>
						<?php else : ?>
							<?php esc_html_e( 'No DMARC record. Gmail and Yahoo require one for bulk senders.', 'advanced-dashboard-widgets' ); ?>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row">MX</th>
					<td><?php echo $a['mx'] ? '<code>' . implode( '</code><br><code>', array_map( 'esc_html', $a['mx'] ) ) . '</code>' : esc_html__( 'None — this domain can\'t receive replies.', 'advanced-dashboard-widgets' ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
				</tr>
			</tbody>
		</table>
		<p class="advdw-footnote advdw-pad">
			<?php
			/* translators: 1: domain, 2: human time diff */
			printf( esc_html__( 'For %1$s, checked %2$s ago.', 'advanced-dashboard-widgets' ), '<code>' . esc_html( $a['domain'] ) . '</code>', esc_html( human_time_diff( $a['fetched'] ) ) );
			?>
			<button type="button" class="button-link advdw-mailauth-refresh"><?php esc_html_e( 'Re-check', 'advanced-dashboard-widgets' ); ?></button>
		</p>
		<?php
		return array(
			'summary' => $summary,
			'html'    => ob_get_clean(),
		);
	}

	/**
	 * Domain details (returned via AJAX).
	 *
	 * @param array $d Result from ADVDW_DNS::domain_details().
	 * @return array html + summary.
	 */
	public static function domain_html( $d ) {
		$summary = array();
		$date    = get_option( 'date_format' );
		$rdap    = is_array( $d['rdap'] ) && empty( $d['rdap']['error'] ) ? $d['rdap'] : null;
		$ssl     = is_array( $d['ssl'] ) && empty( $d['ssl']['error'] ) ? $d['ssl'] : null;

		$days = function ( $timestamp ) {
			return (int) floor( ( $timestamp - time() ) / DAY_IN_SECONDS );
		};

		if ( $d['local'] ) {
			$summary[] = __( 'Local domain', 'advanced-dashboard-widgets' );
		}
		if ( $rdap && $rdap['expires'] ) {
			/* translators: %s: days */
			$summary[] = sprintf( __( 'renews in %s days', 'advanced-dashboard-widgets' ), number_format_i18n( $days( $rdap['expires'] ) ) );
		} elseif ( $rdap && $rdap['registrar'] ) {
			$summary[] = $rdap['registrar'];
		}
		if ( $ssl ) {
			/* translators: %s: days */
			$summary[] = $ssl['trusted'] ? sprintf( __( 'SSL %s days', 'advanced-dashboard-widgets' ), number_format_i18n( $days( $ssl['to'] ) ) ) : __( 'SSL not trusted', 'advanced-dashboard-widgets' );
		}
		if ( $d['resolved'] ) {
			$summary[] = $d['resolved'];
		}

		ob_start();
		if ( $d['local'] ) :
			?>
			<p class="advdw-pad advdw-item-meta"><?php esc_html_e( 'This is a local/development domain, so it has no public DNS records or registration details. They\'ll appear here once the site runs on a real domain.', 'advanced-dashboard-widgets' ); ?></p>
			<?php
		endif;
		?>
		<h4 class="advdw-subhead"><?php esc_html_e( 'Overview', 'advanced-dashboard-widgets' ); ?></h4>
		<table class="widefat striped advdw-table">
			<tbody>
				<?php
				self::row( __( 'Site host', 'advanced-dashboard-widgets' ), '<code>' . esc_html( $d['host'] ) . '</code>', true );
				if ( $d['domain'] !== $d['host'] ) {
					self::row( __( 'Registered domain', 'advanced-dashboard-widgets' ), '<code>' . esc_html( $d['domain'] ) . '</code>', true );
				}
				self::row( __( 'Resolves to', 'advanced-dashboard-widgets' ), $d['resolved'] ? '<code>' . esc_html( $d['resolved'] ) . '</code>' : '—', true );
				?>
			</tbody>
		</table>

		<?php if ( $rdap || ( is_array( $d['rdap'] ) && ! empty( $d['rdap']['error'] ) ) ) : ?>
			<h4 class="advdw-subhead"><?php esc_html_e( 'Registration', 'advanced-dashboard-widgets' ); ?></h4>
			<table class="widefat striped advdw-table">
				<tbody>
					<?php
					if ( ! $rdap ) {
						$message = esc_html( $d['rdap']['error'] );
						if ( ! empty( $d['rdap']['disabled'] ) && current_user_can( 'manage_options' ) ) {
							$message .= ' <a href="' . esc_url( ADVDW_Settings::url() ) . '">' . esc_html__( 'Enable in settings', 'advanced-dashboard-widgets' ) . '</a>';
						}
						self::row( __( 'Status', 'advanced-dashboard-widgets' ), $message, true );
					} else {
						if ( $rdap['registrar'] ) {
							self::row( __( 'Registrar', 'advanced-dashboard-widgets' ), $rdap['registrar'] );
						}
						if ( $rdap['registered'] ) {
							self::row( __( 'Registered', 'advanced-dashboard-widgets' ), wp_date( $date, $rdap['registered'] ) );
						}
						if ( $rdap['expires'] ) {
							$left = $days( $rdap['expires'] );
							self::row(
								__( 'Expires', 'advanced-dashboard-widgets' ),
								self::status_icon( $left < 14 ? 'critical' : ( $left < 45 ? 'recommended' : 'good' ) ) . esc_html( wp_date( $date, $rdap['expires'] ) )
								/* translators: %s: days */
								. ' <span class="advdw-item-meta">' . esc_html( sprintf( __( '(%s days)', 'advanced-dashboard-widgets' ), number_format_i18n( $left ) ) ) . '</span>',
								true
							);
						}
						if ( $rdap['updated'] ) {
							self::row( __( 'Last changed', 'advanced-dashboard-widgets' ), wp_date( $date, $rdap['updated'] ) );
						}
						if ( $rdap['nameservers'] ) {
							self::row( __( 'Nameservers', 'advanced-dashboard-widgets' ), '<code>' . implode( '</code><br><code>', array_map( 'esc_html', $rdap['nameservers'] ) ) . '</code>', true );
						}
						if ( $rdap['status'] ) {
							self::row( __( 'Status', 'advanced-dashboard-widgets' ), implode( ', ', $rdap['status'] ) );
						}
						self::row( 'DNSSEC', $rdap['dnssec'] ? __( 'Signed', 'advanced-dashboard-widgets' ) : __( 'Not signed', 'advanced-dashboard-widgets' ) );
					}
					?>
				</tbody>
			</table>
		<?php endif; ?>

		<?php if ( $d['ssl'] ) : ?>
			<h4 class="advdw-subhead"><?php esc_html_e( 'SSL certificate', 'advanced-dashboard-widgets' ); ?></h4>
			<table class="widefat striped advdw-table">
				<tbody>
					<?php
					if ( ! $ssl ) {
						self::row( __( 'Status', 'advanced-dashboard-widgets' ), $d['ssl']['error'] );
					} else {
						$left = $days( $ssl['to'] );
						self::row( __( 'Trusted', 'advanced-dashboard-widgets' ), self::status_icon( $ssl['trusted'] ? 'good' : 'critical' ) . ( $ssl['trusted'] ? esc_html__( 'Yes — valid for this host', 'advanced-dashboard-widgets' ) : esc_html__( 'No — browsers will show a warning', 'advanced-dashboard-widgets' ) ), true );
						self::row( __( 'Issuer', 'advanced-dashboard-widgets' ), $ssl['issuer'] );
						self::row(
							__( 'Valid until', 'advanced-dashboard-widgets' ),
							self::status_icon( $left < 7 ? 'critical' : ( $left < 21 ? 'recommended' : 'good' ) ) . esc_html( wp_date( $date, $ssl['to'] ) )
							/* translators: %s: days */
							. ' <span class="advdw-item-meta">' . esc_html( sprintf( __( '(%s days)', 'advanced-dashboard-widgets' ), number_format_i18n( $left ) ) ) . '</span>',
							true
						);
						if ( $ssl['sans'] ) {
							self::row( __( 'Covers', 'advanced-dashboard-widgets' ), implode( ', ', array_slice( $ssl['sans'], 0, 12 ) ) . ( count( $ssl['sans'] ) > 12 ? ' …' : '' ) );
						}
					}
					?>
				</tbody>
			</table>
		<?php endif; ?>

		<?php if ( $d['dns'] ) : ?>
			<h4 class="advdw-subhead"><?php esc_html_e( 'DNS records', 'advanced-dashboard-widgets' ); ?></h4>
			<table class="widefat striped advdw-table advdw-dns-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Type', 'advanced-dashboard-widgets' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Name', 'advanced-dashboard-widgets' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Value', 'advanced-dashboard-widgets' ); ?></th>
						<th scope="col"><?php esc_html_e( 'TTL', 'advanced-dashboard-widgets' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $d['dns'] as $record ) : ?>
						<tr>
							<td><span class="advdw-badge advdw-badge-info"><?php echo esc_html( $record['type'] ); ?></span></td>
							<td><?php echo esc_html( $record['name'] === $d['domain'] ? '@' : preg_replace( '/\.' . preg_quote( $d['domain'], '/' ) . '$/', '', $record['name'] ) ); ?></td>
							<td><code><?php echo esc_html( $record['value'] ); ?></code></td>
							<td class="advdw-item-meta"><?php echo esc_html( $record['ttl'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php elseif ( ! $d['local'] ) : ?>
			<p class="advdw-pad advdw-item-meta"><?php esc_html_e( 'No DNS records could be retrieved.', 'advanced-dashboard-widgets' ); ?></p>
		<?php endif; ?>

		<p class="advdw-footnote advdw-pad">
			<?php
			/* translators: %s: human time diff */
			printf( esc_html__( 'Checked %s ago.', 'advanced-dashboard-widgets' ), esc_html( human_time_diff( $d['fetched'] ) ) );
			?>
			<button type="button" class="button-link advdw-domain-refresh"><?php esc_html_e( 'Refresh', 'advanced-dashboard-widgets' ); ?></button>
		</p>
		<?php
		return array(
			'summary' => implode( ' · ', $summary ),
			'html'    => ob_get_clean(),
		);
	}

	/* ------------------------------------------------------------------
	 * "Update all" dialog (populated by JS)
	 * ------------------------------------------------------------------ */

	public static function maybe_render_dialog() {
		$screen = get_current_screen();
		if ( $screen && 'dashboard' === $screen->id ) {
			self::render_dialog();
		}
	}

	public static function render_dialog() {
		if ( ! current_user_can( advdw_capability() ) ) {
			return;
		}
		?>
		<dialog id="advdw-update-dialog" class="advdw-dialog" aria-labelledby="advdw-dialog-title">
			<div class="advdw-dialog-header">
				<h2 id="advdw-dialog-title"><?php esc_html_e( 'Review updates', 'advanced-dashboard-widgets' ); ?></h2>
				<button type="button" class="advdw-dialog-close" data-close>
					<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
					<span class="screen-reader-text"><?php esc_html_e( 'Close', 'advanced-dashboard-widgets' ); ?></span>
				</button>
			</div>
			<div class="advdw-dialog-body">
				<div class="inline notice notice-warning">
					<p><?php esc_html_e( 'Back up your site before updating. Updates run one at a time — keep this window open until they finish.', 'advanced-dashboard-widgets' ); ?></p>
				</div>
				<table class="widefat striped advdw-dialog-table">
					<thead>
						<tr>
							<td class="check-column"><input type="checkbox" class="advdw-check-all" checked aria-label="<?php esc_attr_e( 'Select all', 'advanced-dashboard-widgets' ); ?>"></td>
							<th scope="col"><?php esc_html_e( 'Item', 'advanced-dashboard-widgets' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Type', 'advanced-dashboard-widgets' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Version', 'advanced-dashboard-widgets' ); ?></th>
							<th scope="col" class="advdw-col-status"><span class="screen-reader-text"><?php esc_html_e( 'Status', 'advanced-dashboard-widgets' ); ?></span></th>
						</tr>
					</thead>
					<tbody></tbody>
				</table>
				<p class="advdw-dialog-summary" aria-live="polite"></p>
			</div>
			<div class="advdw-dialog-footer">
				<button type="button" class="button" data-close><?php esc_html_e( 'Cancel', 'advanced-dashboard-widgets' ); ?></button>
				<button type="button" class="button button-primary advdw-dialog-run"></button>
			</div>
		</dialog>
		<div id="advdw-popover" class="advdw-popover" role="tooltip" hidden></div>
		<?php
	}
}
