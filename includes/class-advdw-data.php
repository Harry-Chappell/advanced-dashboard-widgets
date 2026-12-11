<?php
/**
 * Collects all the information displayed by the widgets.
 *
 * @package AdvancedDashboardWidgets
 */

defined( 'ABSPATH' ) || exit;

class ADVDW_Data {

	/**
	 * Per-request cache so each collector only runs once.
	 *
	 * @var array
	 */
	private static $cache = array();

	/**
	 * Core's admin helpers the collectors call. They're already loaded on admin
	 * screens and in AJAX; only load a file when its function isn't there yet
	 * (WP-Cron, front-end requests), and only the file that function lives in.
	 */
	public static function load_admin_includes() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! function_exists( 'get_theme_updates' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
		if ( ! function_exists( 'delete_theme' ) ) {
			require_once ABSPATH . 'wp-admin/includes/theme.php';
		}
		if ( ! function_exists( 'wp_check_php_version' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}
	}

	private static function remember( $key, $callback ) {
		if ( ! isset( self::$cache[ $key ] ) ) {
			self::$cache[ $key ] = call_user_func( $callback );
		}
		return self::$cache[ $key ];
	}

	/* ------------------------------------------------------------------
	 * WordPress core
	 * ------------------------------------------------------------------ */

	public static function core() {
		return self::remember(
			'core',
			function () {
				global $wp_version;
				self::load_admin_includes();

				$update       = null;
				$core_updates = get_core_updates();
				if ( is_array( $core_updates ) ) {
					foreach ( $core_updates as $candidate ) {
						if ( isset( $candidate->response ) && 'upgrade' === $candidate->response ) {
							$update = $candidate;
							break;
						}
					}
				}

				$transient = get_site_transient( 'update_core' );

				$data = array(
					'name'         => get_bloginfo( 'name' ),
					'url'          => home_url( '/' ),
					'admin_email'  => get_option( 'admin_email' ),
					'version'      => $wp_version,
					'locale'       => get_locale(),
					'multisite'    => is_multisite(),
					'environment'  => wp_get_environment_type(),
					'translations' => count( wp_get_translation_updates() ),
					'last_checked' => isset( $transient->last_checked ) ? (int) $transient->last_checked : 0,
					'update'       => null,
				);

				if ( $update ) {
					$php_ok   = empty( $update->php_version ) || version_compare( PHP_VERSION, $update->php_version, '>=' );
					$mysql_ok = true;
					if ( ! empty( $update->mysql_version ) ) {
						global $wpdb;
						$mysql_ok = version_compare( $wpdb->db_version(), $update->mysql_version, '>=' ) || file_exists( WP_CONTENT_DIR . '/db.php' );
					}

					$data['update'] = array(
						'version'      => $update->current,
						'locale'       => $update->locale,
						'requires_php' => isset( $update->php_version ) ? $update->php_version : '',
						'compatible'   => $php_ok && $mysql_ok,
						'major'        => self::is_major_update( $wp_version, $update->current ),
					);
				}

				return $data;
			}
		);
	}

	private static function is_major_update( $from, $to ) {
		$a = array_slice( explode( '.', $from ), 0, 2 );
		$b = array_slice( explode( '.', $to ), 0, 2 );
		return implode( '.', $a ) !== implode( '.', $b );
	}

	/* ------------------------------------------------------------------
	 * Plugins
	 * ------------------------------------------------------------------ */

	public static function plugins() {
		return self::remember(
			'plugins',
			function () {
				self::load_admin_includes();

				$updates   = get_site_transient( 'update_plugins' );
				$responses = isset( $updates->response ) ? (array) $updates->response : array();
				$no_update = isset( $updates->no_update ) ? (array) $updates->no_update : array();
				$auto      = (array) get_site_option( 'auto_update_plugins', array() );
				$items     = array();

				foreach ( get_plugins() as $file => $plugin ) {
					$response = isset( $responses[ $file ] ) ? $responses[ $file ] : null;
					$info     = $response ? $response : ( isset( $no_update[ $file ] ) ? $no_update[ $file ] : null );

					if ( $info && ! empty( $info->slug ) ) {
						$slug = $info->slug;
					} else {
						$slug = false !== strpos( $file, '/' ) ? dirname( $file ) : basename( $file, '.php' );
					}

					$network = is_multisite() && is_plugin_active_for_network( $file );

					$item = array(
						'file'        => $file,
						'slug'        => $slug,
						'name'        => wp_strip_all_tags( $plugin['Name'] ),
						'version'     => $plugin['Version'],
						'author'      => wp_strip_all_tags( $plugin['Author'] ),
						'description' => wp_strip_all_tags( $plugin['Description'] ),
						'active'      => is_plugin_active( $file ),
						'network'     => $network,
						'auto_update' => in_array( $file, $auto, true ),
						'wporg'       => $info && ! empty( $info->id ) && 0 === strpos( (string) $info->id, 'w.org/' ),
						'self'        => plugin_basename( ADVDW_FILE ) === $file,
						'update'      => null,
					);

					if ( $response && ! empty( $response->new_version ) ) {
						$requires_php = isset( $response->requires_php ) ? $response->requires_php : '';
						$requires_wp  = isset( $response->requires ) ? $response->requires : '';

						$item['update'] = array(
							'version'      => $response->new_version,
							'has_package'  => ! empty( $response->package ),
							'tested'       => isset( $response->tested ) ? $response->tested : '',
							'requires'     => $requires_wp,
							'requires_php' => $requires_php,
							'compatible'   => ( ! $requires_php || is_php_version_compatible( $requires_php ) ) && ( ! $requires_wp || is_wp_version_compatible( $requires_wp ) ),
							'notice'       => isset( $response->upgrade_notice ) ? wp_strip_all_tags( $response->upgrade_notice ) : '',
						);
					}

					$items[] = $item;
				}

				// Updates first, then active, then alphabetical.
				usort(
					$items,
					function ( $a, $b ) {
						$a_key = ( $a['update'] ? 0 : 1 ) . ( $a['active'] ? 0 : 1 ) . strtolower( $a['name'] );
						$b_key = ( $b['update'] ? 0 : 1 ) . ( $b['active'] ? 0 : 1 ) . strtolower( $b['name'] );
						return strcmp( $a_key, $b_key );
					}
				);

				$active  = count( wp_list_filter( $items, array( 'active' => true ) ) );
				$pending = count( array_filter( wp_list_pluck( $items, 'update' ) ) );

				return array(
					'items'    => $items,
					'total'    => count( $items ),
					'active'   => $active,
					'inactive' => count( $items ) - $active,
					'updates'  => $pending,
					'mu'       => get_mu_plugins(),
					'dropins'  => get_dropins(),
					'auto'     => wp_is_auto_update_enabled_for_type( 'plugin' ),
				);
			}
		);
	}

	/* ------------------------------------------------------------------
	 * Themes
	 * ------------------------------------------------------------------ */

	public static function themes() {
		return self::remember(
			'themes',
			function () {
				self::load_admin_includes();

				$current   = wp_get_theme();
				$updates   = get_site_transient( 'update_themes' );
				$responses = isset( $updates->response ) ? (array) $updates->response : array();
				$auto      = (array) get_site_option( 'auto_update_themes', array() );
				$active    = null;
				$others    = array();

				foreach ( wp_get_themes() as $stylesheet => $theme ) {
					$response  = isset( $responses[ $stylesheet ] ) ? (array) $responses[ $stylesheet ] : null;
					$is_active = $stylesheet === $current->get_stylesheet();

					$item = array(
						'stylesheet'  => $stylesheet,
						'name'        => wp_strip_all_tags( $theme->get( 'Name' ) ),
						'version'     => $theme->get( 'Version' ),
						'author'      => wp_strip_all_tags( $theme->get( 'Author' ) ),
						'screenshot'  => $theme->get_screenshot(),
						'active'      => $is_active,
						'is_parent'   => ! $is_active && $current->get_template() === $stylesheet && $current->get_stylesheet() !== $current->get_template(),
						'parent'      => $theme->parent() ? wp_strip_all_tags( $theme->parent()->get( 'Name' ) ) : '',
						'block'       => method_exists( $theme, 'is_block_theme' ) && $theme->is_block_theme(),
						'auto_update' => in_array( $stylesheet, $auto, true ),
						'update'      => null,
					);

					if ( $response && ! empty( $response['new_version'] ) ) {
						$requires_php = isset( $response['requires_php'] ) ? $response['requires_php'] : '';
						$requires_wp  = isset( $response['requires'] ) ? $response['requires'] : '';

						$item['update'] = array(
							'version'      => $response['new_version'],
							'has_package'  => ! empty( $response['package'] ),
							'requires'     => $requires_wp,
							'requires_php' => $requires_php,
							'url'          => isset( $response['url'] ) ? $response['url'] : '',
							'compatible'   => ( ! $requires_php || is_php_version_compatible( $requires_php ) ) && ( ! $requires_wp || is_wp_version_compatible( $requires_wp ) ),
						);
					}

					if ( $is_active ) {
						$active = $item;
					} else {
						$others[] = $item;
					}
				}

				usort(
					$others,
					function ( $a, $b ) {
						$a_key = ( $a['is_parent'] ? 0 : 1 ) . ( $a['update'] ? 0 : 1 ) . strtolower( $a['name'] );
						$b_key = ( $b['is_parent'] ? 0 : 1 ) . ( $b['update'] ? 0 : 1 ) . strtolower( $b['name'] );
						return strcmp( $a_key, $b_key );
					}
				);

				$all = $active ? array_merge( array( $active ), $others ) : $others;

				return array(
					'active'  => $active,
					'others'  => $others,
					'total'   => count( $all ),
					'updates' => count( array_filter( wp_list_pluck( $all, 'update' ) ) ),
					'auto'    => wp_is_auto_update_enabled_for_type( 'theme' ),
				);
			}
		);
	}

	/**
	 * Flat list of every pending update, used by the "Update all" dialog.
	 *
	 * @return array
	 */
	public static function pending_updates() {
		$list    = array();
		$plugins = self::plugins();
		$themes  = self::themes();

		foreach ( $plugins['items'] as $plugin ) {
			if ( ! $plugin['update'] ) {
				continue;
			}
			$list[] = array(
				'type'       => 'plugin',
				'id'         => $plugin['file'],
				'slug'       => $plugin['slug'],
				'name'       => $plugin['name'],
				'from'       => $plugin['version'],
				'to'         => $plugin['update']['version'],
				'compatible' => $plugin['update']['compatible'],
				'package'    => $plugin['update']['has_package'],
				'active'     => $plugin['active'],
			);
		}

		$theme_items = $themes['active'] ? array_merge( array( $themes['active'] ), $themes['others'] ) : $themes['others'];
		foreach ( $theme_items as $theme ) {
			if ( ! $theme['update'] ) {
				continue;
			}
			$list[] = array(
				'type'       => 'theme',
				'id'         => $theme['stylesheet'],
				'slug'       => $theme['stylesheet'],
				'name'       => $theme['name'],
				'from'       => $theme['version'],
				'to'         => $theme['update']['version'],
				'compatible' => $theme['update']['compatible'],
				'package'    => $theme['update']['has_package'],
				'active'     => $theme['active'],
			);
		}

		return $list;
	}

	/* ------------------------------------------------------------------
	 * Server, PHP & database
	 * ------------------------------------------------------------------ */

	public static function server() {
		return self::remember(
			'server',
			function () {
				self::load_admin_includes();

				$php_check = function_exists( 'wp_check_php_version' ) ? wp_check_php_version() : false;

				$extensions = array( 'curl', 'dom', 'exif', 'fileinfo', 'hash', 'imagick', 'intl', 'json', 'mbstring', 'mysqli', 'openssl', 'pcre', 'sodium', 'xml', 'zip' );
				$missing    = array();
				foreach ( $extensions as $ext ) {
					if ( ! extension_loaded( $ext ) ) {
						$missing[] = $ext;
					}
				}
				if ( ! extension_loaded( 'gd' ) && ! extension_loaded( 'imagick' ) ) {
					$missing[] = 'gd';
				}

				$opcache = false;
				if ( function_exists( 'opcache_get_status' ) ) {
					$status  = @opcache_get_status( false ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
					$opcache = is_array( $status ) && ! empty( $status['opcache_enabled'] );
				}

				$disk_free  = function_exists( 'disk_free_space' ) ? @disk_free_space( ABSPATH ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$disk_total = function_exists( 'disk_total_space' ) ? @disk_total_space( ABSPATH ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors

				$server_addr = isset( $_SERVER['SERVER_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) ) : '';
				if ( ! $server_addr && isset( $_SERVER['LOCAL_ADDR'] ) ) {
					$server_addr = sanitize_text_field( wp_unslash( $_SERVER['LOCAL_ADDR'] ) );
				}

				return array(
					'software'         => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
					'hostname'         => function_exists( 'gethostname' ) ? gethostname() : '',
					'ip'               => $server_addr,
					'os'               => function_exists( 'php_uname' ) ? php_uname( 's' ) . ' ' . php_uname( 'r' ) . ' (' . php_uname( 'm' ) . ')' : PHP_OS,
					'php'              => PHP_VERSION,
					'php_sapi'         => PHP_SAPI,
					'php_bits'         => PHP_INT_SIZE * 8,
					'php_recommended'  => $php_check && ! empty( $php_check['recommended_version'] ) ? $php_check['recommended_version'] : '',
					'php_secure'       => $php_check ? ! empty( $php_check['is_secure'] ) : true,
					'php_acceptable'   => $php_check ? ! empty( $php_check['is_acceptable'] ) : true,
					'php_update_url'   => function_exists( 'wp_get_update_php_url' ) ? wp_get_update_php_url() : 'https://wordpress.org/support/update-php/',
					'memory_limit'     => ini_get( 'memory_limit' ),
					'wp_memory_limit'  => defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : '',
					'wp_max_memory'    => defined( 'WP_MAX_MEMORY_LIMIT' ) ? WP_MAX_MEMORY_LIMIT : '',
					'max_execution'    => ini_get( 'max_execution_time' ),
					'max_input_vars'   => ini_get( 'max_input_vars' ),
					'upload_max'       => size_format( wp_max_upload_size() ),
					'post_max'         => ini_get( 'post_max_size' ),
					'missing_ext'      => $missing,
					'opcache'          => $opcache,
					'disk_free'        => false !== $disk_free ? (float) $disk_free : null,
					'disk_total'       => false !== $disk_total ? (float) $disk_total : null,
					'server_time'      => gmdate( 'Y-m-d H:i:s' ) . ' UTC',
					'timezone'         => wp_timezone_string(),
				);
			}
		);
	}

	public static function database() {
		return self::remember(
			'database',
			function () {
				global $wpdb;

				$server_info = method_exists( $wpdb, 'db_server_info' ) ? (string) $wpdb->db_server_info() : '';
				$version     = (string) $wpdb->get_var( 'SELECT VERSION()' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No WP API for the server version string; read-only.
				$is_maria    = false !== stripos( $server_info . $version, 'mariadb' );

				// MariaDB often reports "5.5.5-10.6.12-MariaDB"; strip the compatibility prefix.
				if ( $is_maria && preg_match( '/(\d+\.\d+\.\d+)-MariaDB/i', $version, $m ) ) {
					$version = $m[1];
				} elseif ( preg_match( '/^(\d+\.\d+\.\d+)/', $version, $m ) ) {
					$version = $m[1];
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Database size has no WP API; read-only, admin-only.
				$stats = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT SUM(data_length + index_length) AS size, COUNT(*) AS tables FROM information_schema.TABLES WHERE table_schema = %s',
						DB_NAME
					)
				);

				return array(
					'type'    => $is_maria ? 'MariaDB' : 'MySQL',
					'version' => $version,
					'name'    => DB_NAME,
					'host'    => DB_HOST,
					'user'    => DB_USER,
					'prefix'  => $wpdb->prefix,
					'charset' => $wpdb->charset,
					'collate' => $wpdb->collate,
					'size'    => $stats && null !== $stats->size ? (float) $stats->size : null,
					'tables'  => $stats ? (int) $stats->tables : 0,
				);
			}
		);
	}

	/* ------------------------------------------------------------------
	 * Health & housekeeping checks
	 * ------------------------------------------------------------------ */

	public static function health() {
		return self::remember(
			'health',
			function () {
				$checks = array();

				// Extra checks that Site Health doesn't cover. WordPress's own
				// Site Health tests are run separately (see site_health()).

				// File editing.
				$file_edit = ! ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) && ! ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS );
				$checks[]  = array(
					'label'  => __( 'Theme/plugin file editor', 'advanced-dashboard-widgets' ),
					'status' => $file_edit ? 'recommended' : 'good',
					'value'  => $file_edit ? __( 'Enabled (consider DISALLOW_FILE_EDIT)', 'advanced-dashboard-widgets' ) : __( 'Disabled', 'advanced-dashboard-widgets' ),
				);

				// Administrator accounts.
				$admins   = get_users(
					array(
						'role'   => 'administrator',
						'fields' => 'user_login',
					)
				);
				$has_user = in_array( 'admin', $admins, true );
				$checks[] = array(
					'label'  => __( 'Administrator accounts', 'advanced-dashboard-widgets' ),
					'status' => $has_user ? 'recommended' : 'good',
					'value'  => number_format_i18n( count( $admins ) ) . ( $has_user ? ' · ' . __( 'an account named "admin" exists', 'advanced-dashboard-widgets' ) : '' ),
					'link'   => admin_url( 'users.php?role=administrator' ),
				);

				// Inactive plugins/themes are an unnecessary attack surface.
				$plugins  = self::plugins();
				$themes   = self::themes();
				$inactive = $themes['total'] - 1 - ( wp_get_theme()->parent() ? 1 : 0 );
				$checks[] = array(
					'label'  => __( 'Unused code', 'advanced-dashboard-widgets' ),
					'status' => ( $plugins['inactive'] > 0 || $inactive > 1 ) ? 'recommended' : 'good',
					'value'  => sprintf(
						/* translators: 1: inactive plugins, 2: inactive themes */
						__( '%1$s inactive plugins, %2$s inactive themes', 'advanced-dashboard-widgets' ),
						number_format_i18n( $plugins['inactive'] ),
						number_format_i18n( max( 0, $inactive ) )
					),
				);

				// Disk space.
				$server = self::server();
				if ( $server['disk_free'] && $server['disk_total'] ) {
					$ratio    = $server['disk_free'] / $server['disk_total'];
					$checks[] = array(
						'label'  => __( 'Disk space', 'advanced-dashboard-widgets' ),
						'status' => $ratio < 0.05 ? 'critical' : ( $ratio < 0.15 ? 'recommended' : 'good' ),
						/* translators: 1: free space, 2: total space */
						'value'  => sprintf( __( '%1$s free of %2$s', 'advanced-dashboard-widgets' ), size_format( $server['disk_free'], 1 ), size_format( $server['disk_total'], 1 ) ),
					);
				}

				return array(
					'site_health' => self::site_health(),
					'checks'      => $checks,
				);
			}
		);
	}

	/* ------------------------------------------------------------------
	 * WordPress Site Health tests
	 *
	 * The Site Health screen runs its tests on every visit and only saves
	 * the totals. To list the same results here, the dashboard runs the same
	 * tests the same way: direct tests in PHP (site_health_direct()), and
	 * async tests from the browser, exactly as the Site Health screen does.
	 * The browser then sends the full set back to be cached (save_site_health()).
	 * ------------------------------------------------------------------ */

	const SITE_HEALTH_CACHE = 'advdw_site_health';

	/** Results older than this are re-run in the background on the next dashboard visit. */
	const SITE_HEALTH_STALE = 12 * HOUR_IN_SECONDS;

	/**
	 * Marks the cached results out of date whenever plugins, themes or
	 * WordPress itself change, so the next dashboard visit re-runs the tests.
	 * Hooked on every request, since changes can come from anywhere (WP-CLI,
	 * automatic updates, the Plugins screen).
	 */
	public static function init() {
		$hooks = array(
			'upgrader_process_complete',
			'activated_plugin',
			'deactivated_plugin',
			'deleted_plugin',
			'switch_theme',
			'deleted_theme',
			'_core_updated_successfully',
			'automatic_updates_complete',
		);
		foreach ( $hooks as $hook ) {
			add_action( $hook, array( __CLASS__, 'mark_site_health_stale' ) );
		}
	}

	public static function mark_site_health_stale() {
		$cached = get_transient( self::SITE_HEALTH_CACHE );
		if ( is_array( $cached ) && empty( $cached['stale'] ) ) {
			$cached['stale'] = true;
			set_transient( self::SITE_HEALTH_CACHE, $cached, WEEK_IN_SECONDS );
		}
	}

	/**
	 * Cached Site Health results.
	 *
	 * @return array|null [ fetched, results[], counts[] ] or null if never run.
	 */
	public static function site_health() {
		$cached = get_transient( self::SITE_HEALTH_CACHE );
		if ( ! is_array( $cached ) || ! isset( $cached['results'] ) ) {
			return null;
		}

		// Out of date if WordPress has checked for updates since the tests ran.
		if ( empty( $cached['stale'] ) && ! empty( $cached['fetched'] ) ) {
			foreach ( array( 'update_plugins', 'update_themes', 'update_core' ) as $transient ) {
				$updates = get_site_transient( $transient );
				if ( is_object( $updates ) && ! empty( $updates->last_checked ) && $updates->last_checked > $cached['fetched'] ) {
					$cached['stale'] = true;
					break;
				}
			}
		}

		return $cached;
	}

	private static function site_health_instance() {
		if ( ! class_exists( 'WP_Site_Health' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-site-health.php';
		}
		return WP_Site_Health::get_instance();
	}

	/**
	 * Runs the direct tests and lists the async ones, as the Site Health screen does.
	 *
	 * @return array [ direct[], async[] ]
	 */
	public static function site_health_direct() {
		self::load_admin_includes();
		$health = self::site_health_instance();
		$tests  = WP_Site_Health::get_tests();

		// Site Health skips the HTTPS test on development environments.
		if ( in_array( wp_get_environment_type(), array( 'development', 'local' ), true ) ) {
			unset( $tests['async']['https_status'] );
		}

		$direct = array();
		foreach ( $tests['direct'] as $test ) {
			$callback = null;
			if ( is_string( $test['test'] ) && method_exists( $health, 'get_test_' . $test['test'] ) ) {
				$callback = array( $health, 'get_test_' . $test['test'] );
			} elseif ( is_callable( $test['test'] ) ) {
				$callback = $test['test'];
			}
			if ( $callback ) {
				/** This filter is documented in wp-admin/includes/class-wp-site-health.php */
				$direct[] = apply_filters( 'site_status_test_result', call_user_func( $callback ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core Site Health filter, applied as core does.
			}
		}

		$async = array();
		foreach ( $tests['async'] as $test ) {
			if ( is_string( $test['test'] ) ) {
				$async[] = array(
					'test'     => $test['test'],
					'has_rest' => ! empty( $test['has_rest'] ),
					'headers'  => isset( $test['headers'] ) ? (array) $test['headers'] : array(),
				);
			}
		}

		return array(
			'direct' => array_map( array( __CLASS__, 'clean_site_health_result' ), $direct ),
			'async'  => $async,
		);
	}

	/**
	 * Keeps only what the widget shows, in a safe form. Returns null for
	 * results Site Health itself would ignore.
	 *
	 * @param mixed $result A Site Health test result.
	 * @return array|null
	 */
	public static function clean_site_health_result( $result ) {
		if ( ! is_array( $result ) || ! isset( $result['status'], $result['label'] ) || ! in_array( $result['status'], array( 'good', 'recommended', 'critical' ), true ) ) {
			return null;
		}
		// The explanation, as plain paragraphs (Site Health's own wording).
		$description = array();
		if ( 'good' !== $result['status'] && ! empty( $result['description'] ) ) {
			// Direct tests are cleaned once on the server and come back from the
			// browser already split into paragraphs; async tests arrive as HTML.
			$parts = array();
			if ( is_array( $result['description'] ) ) {
				$parts = array_filter( $result['description'], 'is_scalar' );
			} else {
				$html  = preg_replace( '#<(script|style)[^>]*>.*?</\1>#is', '', (string) $result['description'] );
				$parts = preg_split( '#</p>|<br\s*/?>|</li>#i', $html );
			}
			foreach ( $parts as $part ) {
				// Decode entities first and strip tags after, so encoded markup can't come back.
				$text = sanitize_text_field( html_entity_decode( wp_strip_all_tags( (string) $part ), ENT_QUOTES, 'UTF-8' ) );
				if ( '' !== $text ) {
					$description[] = $text;
				}
			}
			$description = array_slice( $description, 0, 4 );
		}
		return array(
			'test'        => isset( $result['test'] ) ? sanitize_text_field( (string) $result['test'] ) : '',
			'label'       => sanitize_text_field( html_entity_decode( wp_strip_all_tags( (string) $result['label'] ), ENT_QUOTES, 'UTF-8' ) ),
			'status'      => $result['status'],
			'badge'       => isset( $result['badge']['label'] ) ? sanitize_text_field( (string) $result['badge']['label'] ) : '',
			'description' => $description,
		);
	}

	/**
	 * Caches a full set of results, and updates the totals WordPress shows in
	 * its own Site Health widget and menu badge, as the Site Health screen does.
	 *
	 * @param array $results Raw results from the browser.
	 * @return array The cached entry.
	 */
	/**
	 * Sanitises a list of Site Health results from the browser: at most 200,
	 * each reduced to known fields of plain text (see clean_site_health_result()).
	 *
	 * @param mixed $results Decoded JSON.
	 * @return array[]
	 */
	public static function clean_site_health_results( $results ) {
		return is_array( $results ) ? array_values( array_filter( array_map( array( __CLASS__, 'clean_site_health_result' ), array_slice( $results, 0, 200 ) ) ) ) : array();
	}

	/**
	 * @param array[] $clean Results already passed through clean_site_health_results().
	 */
	public static function save_site_health( $clean ) {
		$clean  = self::clean_site_health_results( $clean );
		$counts = array(
			'good'        => 0,
			'recommended' => 0,
			'critical'    => 0,
		);
		foreach ( $clean as $result ) {
			++$counts[ $result['status'] ];
		}

		$entry = array(
			'fetched' => time(),
			'results' => $clean,
			'counts'  => $counts,
		);
		set_transient( self::SITE_HEALTH_CACHE, $entry, WEEK_IN_SECONDS );
		set_transient( 'health-check-site-status-result', wp_json_encode( $counts ) );

		return $entry;
	}

	/* ------------------------------------------------------------------
	 * Debug configuration
	 * ------------------------------------------------------------------ */

	public static function debug() {
		$flag = function ( $name ) {
			return defined( $name ) ? constant( $name ) : null;
		};

		$log_setting = $flag( 'WP_DEBUG_LOG' );

		return array(
			'WP_DEBUG'         => (bool) $flag( 'WP_DEBUG' ),
			'WP_DEBUG_LOG'     => is_string( $log_setting ) && ! in_array( strtolower( $log_setting ), array( 'true', 'false', '1', '0', '' ), true ) ? $log_setting : (bool) $log_setting,
			'WP_DEBUG_DISPLAY' => null === $flag( 'WP_DEBUG_DISPLAY' ) ? true : (bool) $flag( 'WP_DEBUG_DISPLAY' ),
			'SCRIPT_DEBUG'     => (bool) $flag( 'SCRIPT_DEBUG' ),
			'SAVEQUERIES'      => (bool) $flag( 'SAVEQUERIES' ),
			'display_errors'   => filter_var( ini_get( 'display_errors' ), FILTER_VALIDATE_BOOLEAN ) || 'stderr' === ini_get( 'display_errors' ),
			'fatal_handler'    => ! ( defined( 'WP_DISABLE_FATAL_ERROR_HANDLER' ) && WP_DISABLE_FATAL_ERROR_HANDLER ),
			'environment'      => wp_get_environment_type(),
		);
	}

	/* ------------------------------------------------------------------
	 * Hosting location (remote lookup, cached)
	 * ------------------------------------------------------------------ */

	/**
	 * Looks up the server's public (outbound) IP and its approximate location.
	 *
	 * Sends a single request to ipinfo.io, cached for 12 hours. Disable with:
	 * add_filter( 'advdw_enable_ip_lookup', '__return_false' );
	 *
	 * @param bool $force Bypass the cache.
	 * @return array|WP_Error
	 */
	public static function geo( $force = false ) {
		if ( ! ADVDW_Settings::enabled( 'ip_lookup' ) ) {
			return new WP_Error( 'disabled', __( 'Hosting location lookup is turned off.', 'advanced-dashboard-widgets' ) );
		}

		$cached = get_site_transient( 'advdw_geo' );
		if ( ! $force && is_array( $cached ) ) {
			return $cached;
		}

		$response = wp_remote_get(
			apply_filters( 'advdw_ip_lookup_url', 'https://ipinfo.io/json' ),
			array(
				'timeout' => 6,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== wp_remote_retrieve_response_code( $response ) || ! is_array( $body ) || empty( $body['ip'] ) ) {
			return new WP_Error( 'lookup_failed', __( 'The location service did not return a valid response.', 'advanced-dashboard-widgets' ) );
		}

		$host        = wp_parse_url( home_url(), PHP_URL_HOST );
		$resolved_ip = $host ? gethostbyname( $host ) : '';

		$geo = array(
			'ip'          => sanitize_text_field( $body['ip'] ),
			'hostname'    => isset( $body['hostname'] ) ? sanitize_text_field( $body['hostname'] ) : '',
			'city'        => isset( $body['city'] ) ? sanitize_text_field( $body['city'] ) : '',
			'region'      => isset( $body['region'] ) ? sanitize_text_field( $body['region'] ) : '',
			'country'     => isset( $body['country'] ) ? strtoupper( sanitize_text_field( $body['country'] ) ) : '',
			'org'         => isset( $body['org'] ) ? trim( preg_replace( '/^AS\d+\s*/', '', sanitize_text_field( $body['org'] ) ) ) : '',
			'asn'         => isset( $body['org'] ) && preg_match( '/^(AS\d+)/', $body['org'], $m ) ? $m[1] : '',
			'timezone'    => isset( $body['timezone'] ) ? sanitize_text_field( $body['timezone'] ) : '',
			'loc'         => isset( $body['loc'] ) ? sanitize_text_field( $body['loc'] ) : '',
			'domain'      => $host,
			'resolved_ip' => $resolved_ip !== $host ? $resolved_ip : '',
			'fetched'     => time(),
		);

		set_site_transient( 'advdw_geo', $geo, 12 * HOUR_IN_SECONDS );

		return $geo;
	}

	/**
	 * The latest release and support status of the running PHP branch, from
	 * php.net. Only runs when the "Latest PHP releases" setting is on.
	 *
	 * @return array|null [ branch, latest, state, security_end ] or null if unavailable.
	 */
	public static function php_release() {
		if ( ! ADVDW_Settings::enabled( 'php_releases' ) ) {
			return null;
		}

		$branches = get_site_transient( 'advdw_php_branches' );
		if ( ! is_array( $branches ) ) {
			$response = wp_remote_get(
				apply_filters( 'advdw_php_releases_url', 'https://www.php.net/releases/branches.php' ),
				array(
					'timeout' => 5,
					'headers' => array( 'Accept' => 'application/json' ),
				)
			);
			$body     = is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
			$branches = array();
			if ( is_array( $body ) ) {
				foreach ( $body as $row ) {
					if ( isset( $row['branch'], $row['latest'], $row['state'] ) ) {
						$branches[ sanitize_text_field( $row['branch'] ) ] = array(
							'latest'       => sanitize_text_field( $row['latest'] ),
							'state'        => sanitize_key( $row['state'] ),
							'security_end' => isset( $row['security_support_end'] ) ? (int) strtotime( $row['security_support_end'] ) : 0,
						);
					}
				}
			}
			// Cache failures for an hour so a slow php.net doesn't hold up every page load.
			set_site_transient( 'advdw_php_branches', $branches, $branches ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
		}

		$branch = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
		if ( empty( $branches[ $branch ] ) ) {
			return null;
		}

		return array( 'branch' => $branch ) + $branches[ $branch ];
	}

	/* ------------------------------------------------------------------
	 * Content: post types, media, users, comments
	 * ------------------------------------------------------------------ */

	public static function content() {
		return self::remember(
			'content',
			function () {
				global $wpdb;

				// Internal block-editor types that aren't really "content".
				$skip = array( 'attachment', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_font_family', 'wp_font_face', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request' );
				$skip = apply_filters( 'advdw_content_skip_post_types', $skip );

				$types = array();
				foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $type ) {
					if ( in_array( $type->name, $skip, true ) || ! current_user_can( $type->cap->edit_posts ) ) {
						continue;
					}

					$counts = (array) wp_count_posts( $type->name );
					$total  = 0;
					foreach ( $counts as $status => $count ) {
						if ( ! in_array( $status, array( 'trash', 'auto-draft', 'inherit' ), true ) ) {
							$total += (int) $count;
						}
					}

					$types[] = array(
						'name'      => $type->name,
						'label'     => $type->labels->name,
						'icon'      => self::post_type_icon( $type ),
						'builtin'   => $type->_builtin,
						'public'    => $type->public,
						'total'     => $total,
						'publish'   => isset( $counts['publish'] ) ? (int) $counts['publish'] : 0,
						'draft'     => isset( $counts['draft'] ) ? (int) $counts['draft'] : 0,
						'pending'   => isset( $counts['pending'] ) ? (int) $counts['pending'] : 0,
						'future'    => isset( $counts['future'] ) ? (int) $counts['future'] : 0,
						'private'   => isset( $counts['private'] ) ? (int) $counts['private'] : 0,
						'trash'     => isset( $counts['trash'] ) ? (int) $counts['trash'] : 0,
						'latest'    => $total ? self::latest_edit( $type->name ) : null,
						'list_url'  => admin_url( 'edit.php?post_type=' . $type->name ),
						'new_url'   => current_user_can( $type->cap->create_posts ) ? admin_url( 'post-new.php?post_type=' . $type->name ) : '',
					);
				}

				// Posts and pages first, then by size.
				usort(
					$types,
					function ( $a, $b ) {
						$order = array( 'post' => 0, 'page' => 1 );
						$ao    = isset( $order[ $a['name'] ] ) ? $order[ $a['name'] ] : 2;
						$bo    = isset( $order[ $b['name'] ] ) ? $order[ $b['name'] ] : 2;
						return $ao !== $bo ? $ao - $bo : $b['total'] - $a['total'];
					}
				);

				// Media.
				$media = null;
				if ( current_user_can( 'upload_files' ) ) {
					$attachments = (array) wp_count_attachments();
					$groups      = array(
						'image'       => 0,
						'video'       => 0,
						'audio'       => 0,
						'document'    => 0,
					);
					$total       = 0;
					foreach ( $attachments as $mime => $count ) {
						if ( 'trash' === $mime ) {
							continue;
						}
						$total += (int) $count;
						$group  = strtok( $mime, '/' );
						if ( isset( $groups[ $group ] ) ) {
							$groups[ $group ] += (int) $count;
						} else {
							$groups['document'] += (int) $count;
						}
					}
					$latest     = get_posts(
						array(
							'post_type'      => 'attachment',
							'post_status'    => 'inherit',
							'posts_per_page' => 1,
							'orderby'        => 'date',
							'order'          => 'DESC',
							'no_found_rows'  => true,
						)
					);
					$latest     = $latest ? $latest[0] : null;
					$unattached = ( new WP_Query(
						array(
							'post_type'      => 'attachment',
							'post_status'    => 'inherit',
							'post_parent'    => 0,
							'posts_per_page' => 1,
							'fields'         => 'ids',
						)
					) )->found_posts;

					$media = array(
						'total'      => $total,
						'groups'     => $groups,
						'unattached' => $unattached,
						'latest'     => $latest ? array(
							'title' => $latest->post_title ? $latest->post_title : __( '(no title)', 'advanced-dashboard-widgets' ),
							'time'  => strtotime( $latest->post_date_gmt . ' UTC' ),
							'url'   => get_edit_post_link( $latest->ID, 'raw' ),
						) : null,
					);
				}

				// Users.
				$users = null;
				if ( current_user_can( 'list_users' ) ) {
					$count  = count_users();
					$roles  = wp_roles()->get_names();
					$latest = get_users(
						array(
							'number'  => 1,
							'orderby' => 'registered',
							'order'   => 'DESC',
							'fields'  => array( 'ID', 'display_name', 'user_registered' ),
						)
					);
					$by_role = array();
					foreach ( $count['avail_roles'] as $role => $n ) {
						if ( $n && 'none' !== $role ) {
							$by_role[ $role ] = array(
								'name'  => isset( $roles[ $role ] ) ? translate_user_role( $roles[ $role ] ) : $role,
								'count' => (int) $n,
							);
						}
					}
					uasort(
						$by_role,
						function ( $a, $b ) {
							return $b['count'] - $a['count'];
						}
					);

					$users = array(
						'total'  => (int) $count['total_users'],
						'roles'  => $by_role,
						'latest' => $latest ? array(
							'title' => $latest[0]->display_name,
							'time'  => strtotime( $latest[0]->user_registered . ' UTC' ),
							'url'   => get_edit_user_link( $latest[0]->ID ),
						) : null,
					);
				}

				// Comments.
				$comments = null;
				if ( current_user_can( 'moderate_comments' ) ) {
					$c      = wp_count_comments();
					$latest = get_comments(
						array(
							'number'  => 1,
							'orderby' => 'comment_date_gmt',
							'order'   => 'DESC',
							'status'  => 'all',
						)
					);

					$comments = array(
						'total'    => (int) $c->total_comments,
						'approved' => (int) $c->approved,
						'pending'  => (int) $c->moderated,
						'spam'     => (int) $c->spam,
						'latest'   => $latest ? array(
							'title' => $latest[0]->comment_author,
							'time'  => strtotime( $latest[0]->comment_date_gmt . ' UTC' ),
							'url'   => admin_url( 'comment.php?action=editcomment&c=' . $latest[0]->comment_ID ),
						) : null,
					);
				}

				return array(
					'types'    => $types,
					'media'    => $media,
					'users'    => $users,
					'comments' => $comments,
				);
			}
		);
	}

	private static function post_type_icon( $type ) {
		if ( 'post' === $type->name ) {
			return 'dashicons-admin-post';
		}
		if ( 'page' === $type->name ) {
			return 'dashicons-admin-page';
		}
		if ( 'wp_block' === $type->name ) {
			return 'dashicons-block-default';
		}
		if ( is_string( $type->menu_icon ) && 0 === strpos( $type->menu_icon, 'dashicons-' ) ) {
			return $type->menu_icon;
		}
		return 'dashicons-admin-post';
	}

	/**
	 * Most recently modified item of a post type, and who modified it.
	 *
	 * @param string $post_type Post type.
	 * @return array|null
	 */
	private static function latest_edit( $post_type ) {
		$rows = get_posts(
			array(
				'post_type'      => $post_type,
				'post_status'    => array_diff( get_post_stati(), array( 'auto-draft', 'trash', 'inherit' ) ),
				'posts_per_page' => 1,
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		);
		if ( ! $rows ) {
			return null;
		}
		$row = $rows[0];

		$editor_id = (int) get_post_meta( $row->ID, '_edit_last', true );
		$editor    = get_userdata( $editor_id ? $editor_id : (int) $row->post_author );

		return array(
			'title'  => '' !== $row->post_title ? $row->post_title : __( '(no title)', 'advanced-dashboard-widgets' ),
			'time'   => strtotime( $row->post_modified_gmt . ' UTC' ),
			'url'    => get_edit_post_link( $row->ID, 'raw' ),
			'editor' => $editor ? $editor->display_name : '',
		);
	}

	/**
	 * Total size of the uploads folder (originals plus generated thumbnails).
	 *
	 * Walks the directory once and caches the result for 12 hours. Gives up after
	 * 10 seconds on very large libraries and reports a partial total.
	 *
	 * @param bool $force Bypass cache.
	 * @return array|null bytes, files, partial, time.
	 */
	public static function media_size( $force = false ) {
		$cached = get_transient( 'advdw_media_size' );
		if ( ! $force && is_array( $cached ) ) {
			return $cached;
		}

		$uploads = wp_upload_dir( null, false );
		if ( empty( $uploads['basedir'] ) || ! is_dir( $uploads['basedir'] ) ) {
			return null;
		}

		$bytes   = 0;
		$files   = 0;
		$partial = false;
		$start   = microtime( true );

		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $uploads['basedir'], FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::LEAVES_ONLY,
				RecursiveIteratorIterator::CATCH_GET_CHILD
			);
			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					$bytes += $file->getSize();
					++$files;
				}
				if ( 0 === $files % 500 && microtime( true ) - $start > 10 ) {
					$partial = true;
					break;
				}
			}
		} catch ( Exception $e ) {
			return null;
		}

		$result = array(
			'bytes'   => $bytes,
			'files'   => $files,
			'partial' => $partial,
			'time'    => time(),
		);
		set_transient( 'advdw_media_size', $result, 12 * HOUR_IN_SECONDS );

		return $result;
	}
}
