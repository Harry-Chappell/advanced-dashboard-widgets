<?php
/**
 * De-bloat: finds unused plugins, themes and comments, removes them in bulk,
 * and can switch comments off site-wide.
 *
 * @package AdvancedDashboardWidgets
 */

defined( 'ABSPATH' ) || exit;

class ADVDW_Cleanup {

	/** Comments are deleted in batches of this size. */
	const BATCH = 200;

	/**
	 * Runs on every request (front end too), since disabling comments has to
	 * affect the site, the REST API and the toolbar as well as the admin.
	 */
	public static function init() {
		if ( ADVDW_Settings::enabled( 'disable_comments' ) ) {
			self::disable_comments();
		}
	}

	/* ------------------------------------------------------------------
	 * Disable comments site-wide
	 * ------------------------------------------------------------------ */

	private static function disable_comments() {
		// Remove comment and trackback support from every post type.
		add_action(
			'init',
			function () {
				foreach ( get_post_types() as $type ) {
					if ( post_type_supports( $type, 'comments' ) ) {
						remove_post_type_support( $type, 'comments' );
						remove_post_type_support( $type, 'trackbacks' );
					}
				}
			},
			100
		);

		// Close comments and hide existing ones on the front end.
		add_filter( 'comments_open', '__return_false', 20 );
		add_filter( 'pings_open', '__return_false', 20 );
		add_filter( 'comments_array', '__return_empty_array', 20 );
		add_filter( 'get_comments_number', '__return_zero', 20 );
		add_filter( 'feed_links_show_comments_feed', '__return_false' );

		// REST API and XML-RPC.
		add_filter(
			'rest_endpoints',
			function ( $endpoints ) {
				foreach ( array_keys( $endpoints ) as $route ) {
					if ( 0 === strpos( $route, '/wp/v2/comments' ) ) {
						unset( $endpoints[ $route ] );
					}
				}
				return $endpoints;
			}
		);
		add_filter(
			'xmlrpc_methods',
			function ( $methods ) {
				foreach ( array( 'wp.newComment', 'wp.getComment', 'wp.getComments', 'wp.editComment', 'wp.deleteComment', 'wp.getCommentCount', 'wp.getCommentStatusList', 'pingback.ping' ) as $method ) {
					unset( $methods[ $method ] );
				}
				return $methods;
			}
		);

		// Hide comments from the admin.
		add_action(
			'admin_menu',
			function () {
				remove_menu_page( 'edit-comments.php' );
				remove_submenu_page( 'options-general.php', 'options-discussion.php' );
			},
			999
		);
		add_action(
			'admin_init',
			function () {
				global $pagenow;
				if ( in_array( $pagenow, array( 'edit-comments.php', 'comment.php', 'options-discussion.php' ), true ) ) {
					wp_safe_redirect( admin_url() );
					exit;
				}
			}
		);
		add_action(
			'admin_bar_menu',
			function ( $bar ) {
				$bar->remove_node( 'comments' );
			},
			999
		);
		add_action(
			'wp_dashboard_setup',
			function () {
				remove_meta_box( 'dashboard_recent_comments', 'dashboard', 'normal' );
			},
			999
		);
	}

	/* ------------------------------------------------------------------
	 * What can be cleaned up
	 * ------------------------------------------------------------------ */

	/**
	 * True when there's nothing to clean up: no unused or inactive plugins
	 * and themes, and no spam or trashed comments.
	 *
	 * @param array|null $d Result of data(), if already fetched.
	 * @return bool
	 */
	public static function is_clear( $d = null ) {
		$d = $d ? $d : self::data();
		return ! $d['inactive_plugins'] && ! $d['inactive_themes'] && ! $d['likely_unused'] && ! $d['comments']['spam'] && ! $d['comments']['trash'];
	}

	/**
	 * @return array [ inactive_plugins, likely_unused, inactive_themes, kept_themes, comments, comments_off, multisite ]
	 */
	public static function data() {
		ADVDW_Data::load_admin_includes();

		$self             = plugin_basename( ADVDW_FILE );
		$inactive_plugins = array();
		$likely_unused    = array();
		foreach ( get_plugins() as $file => $plugin ) {
			if ( $file === $self ) {
				continue;
			}
			$name = wp_strip_all_tags( $plugin['Name'] );
			if ( ! is_plugin_active( $file ) ) {
				$inactive_plugins[ $file ] = $name;
			} elseif ( ! ( is_multisite() && is_plugin_active_for_network( $file ) ) ) {
				$reason = self::unused_reason( $file );
				if ( $reason ) {
					$likely_unused[ $file ] = array(
						'name'   => $name,
						'reason' => $reason,
					);
				}
			}
		}

		// Keep the active theme, its parent, and WordPress's newest default theme as a fallback.
		$keep    = array( get_stylesheet(), get_template() );
		$default = method_exists( 'WP_Theme', 'get_core_default_theme' ) ? WP_Theme::get_core_default_theme() : false;
		if ( $default ) {
			$keep[] = $default->get_stylesheet();
		}
		$inactive_themes = array();
		$kept_themes     = array();
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$name = wp_strip_all_tags( $theme->get( 'Name' ) );
			if ( in_array( $stylesheet, $keep, true ) ) {
				$kept_themes[ $stylesheet ] = $name;
			} else {
				$inactive_themes[ $stylesheet ] = $name;
			}
		}

		$counts = wp_count_comments();

		return array(
			'inactive_plugins' => $inactive_plugins,
			'likely_unused'    => $likely_unused,
			'inactive_themes'  => $inactive_themes,
			'kept_themes'      => $kept_themes,
			'comments'         => array(
				'approved' => (int) $counts->approved,
				'pending'  => (int) $counts->moderated,
				'spam'     => (int) $counts->spam,
				'trash'    => (int) $counts->trash,
			),
			'comments_off'     => ADVDW_Settings::enabled( 'disable_comments' ),
			'multisite'        => is_multisite(),
		);
	}

	/**
	 * Why an active plugin is probably not needed, or '' if it probably is.
	 * Deliberately conservative: one-off tools, toys and unconfigured plugins.
	 *
	 * @param string $file Plugin file.
	 * @return string
	 */
	public static function unused_reason( $file ) {
		$slug = false === strpos( $file, '/' ) ? basename( $file, '.php' ) : dirname( $file );

		$one_off = __( 'A one-off tool. It only needs to be active while you\'re using it.', 'advanced-dashboard-widgets' );
		$dev     = __( 'A developer tool. It adds overhead and isn\'t needed on a live site.', 'advanced-dashboard-widgets' );

		$known = array(
			'hello'                       => __( 'Shows song lyrics in the admin. It doesn\'t do anything else.', 'advanced-dashboard-widgets' ),
			'hello-dolly'                 => __( 'Shows song lyrics in the admin. It doesn\'t do anything else.', 'advanced-dashboard-widgets' ),
			'wordpress-importer'          => $one_off,
			'blogger-importer'            => $one_off,
			'tumblr-importer'             => $one_off,
			'rss-importer'                => $one_off,
			'movabletype-importer'        => $one_off,
			'livejournal-importer'        => $one_off,
			'wpcat2tag-importer'          => $one_off,
			'duplicator'                  => $one_off,
			'all-in-one-wp-migration'     => $one_off,
			'wp-migrate-db'               => $one_off,
			'better-search-replace'       => $one_off,
			'search-and-replace'          => $one_off,
			'wp-reset'                    => $one_off,
			'regenerate-thumbnails'       => $one_off,
			'force-regenerate-thumbnails' => $one_off,
		);
		if ( 'production' === wp_get_environment_type() ) {
			$known += array(
				'query-monitor' => $dev,
				'debug-bar'     => $dev,
				'health-check'  => $dev,
			);
		}

		$reason = $known[ $slug ] ?? '';

		if ( in_array( $slug, array( 'akismet', 'antispam-bee' ), true ) ) {
			if ( ADVDW_Settings::enabled( 'disable_comments' ) ) {
				$reason = __( 'Filters comment spam, but comments are turned off.', 'advanced-dashboard-widgets' );
			} elseif ( 'akismet' === $slug && ! get_option( 'wordpress_api_key' ) && ! defined( 'WPCOM_API_KEY' ) ) {
				$reason = __( 'Not connected to an Akismet account, so it isn\'t filtering spam.', 'advanced-dashboard-widgets' );
			}
		}

		return (string) apply_filters( 'advdw_unused_plugin_reason', $reason, $file, $slug );
	}

	/* ------------------------------------------------------------------
	 * Actions. Each returns a message, or a WP_Error.
	 * ------------------------------------------------------------------ */

	/**
	 * @param string[] $files Plugin files to deactivate.
	 * @return string|WP_Error
	 */
	public static function deactivate( $files ) {
		ADVDW_Data::load_admin_includes();
		$files = array_values(
			array_filter(
				array_map( 'plugin_basename', (array) $files ),
				function ( $file ) {
					return array_key_exists( $file, get_plugins() ) && is_plugin_active( $file ) && plugin_basename( ADVDW_FILE ) !== $file
						&& current_user_can( 'deactivate_plugin', $file )
						&& ! ( is_multisite() && is_plugin_active_for_network( $file ) );
				}
			)
		);
		if ( ! $files ) {
			return new WP_Error( 'none', __( 'Nothing selected.', 'advanced-dashboard-widgets' ) );
		}
		deactivate_plugins( $files );
		/* translators: %s: count */
		return sprintf( _n( 'Deactivated %s plugin.', 'Deactivated %s plugins.', count( $files ), 'advanced-dashboard-widgets' ), number_format_i18n( count( $files ) ) );
	}

	/** @return string|WP_Error */
	public static function delete_inactive_plugins() {
		$data  = self::data();
		$files = array_keys( $data['inactive_plugins'] );
		if ( $data['multisite'] ) {
			return new WP_Error( 'multisite', __( 'On a multisite network, delete plugins from the Network Admin.', 'advanced-dashboard-widgets' ) );
		}
		if ( ! $files ) {
			return new WP_Error( 'none', __( 'There are no inactive plugins.', 'advanced-dashboard-widgets' ) );
		}
		$fs = self::filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		$result = delete_plugins( $files );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! $result ) {
			return new WP_Error( 'failed', __( 'The plugins could not be deleted.', 'advanced-dashboard-widgets' ) );
		}
		/* translators: %s: count */
		return sprintf( _n( 'Deleted %s plugin.', 'Deleted %s plugins.', count( $files ), 'advanced-dashboard-widgets' ), number_format_i18n( count( $files ) ) );
	}

	/** @return string|WP_Error */
	public static function delete_inactive_themes() {
		$data = self::data();
		if ( $data['multisite'] ) {
			return new WP_Error( 'multisite', __( 'On a multisite network, delete themes from the Network Admin.', 'advanced-dashboard-widgets' ) );
		}
		if ( ! $data['inactive_themes'] ) {
			return new WP_Error( 'none', __( 'There are no inactive themes.', 'advanced-dashboard-widgets' ) );
		}
		$fs = self::filesystem();
		if ( is_wp_error( $fs ) ) {
			return $fs;
		}
		$deleted = 0;
		$errors  = array();
		foreach ( array_keys( $data['inactive_themes'] ) as $stylesheet ) {
			$result = delete_theme( $stylesheet );
			if ( is_wp_error( $result ) || ! $result ) {
				$errors[] = $data['inactive_themes'][ $stylesheet ];
			} else {
				++$deleted;
			}
		}
		if ( $errors ) {
			/* translators: %s: theme names */
			return new WP_Error( 'failed', sprintf( __( 'Couldn\'t delete: %s.', 'advanced-dashboard-widgets' ), implode( ', ', $errors ) ) );
		}
		/* translators: %s: count */
		return sprintf( _n( 'Deleted %s theme.', 'Deleted %s themes.', $deleted, 'advanced-dashboard-widgets' ), number_format_i18n( $deleted ) );
	}

	/**
	 * Permanently deletes comments, in batches, for up to ~20 seconds.
	 *
	 * @param string $scope 'spam', 'trash' or 'all'.
	 * @return string|WP_Error
	 */
	public static function delete_comments( $scope ) {
		$statuses = array(
			'spam'  => 'spam',
			'trash' => 'trash',
			'all'   => 'any',
		);
		if ( ! isset( $statuses[ $scope ] ) ) {
			return new WP_Error( 'invalid', __( 'Invalid request.', 'advanced-dashboard-widgets' ) );
		}

		$deleted = 0;
		$start   = microtime( true );
		do {
			$ids = get_comments(
				array(
					'status'                    => $statuses[ $scope ],
					'fields'                    => 'ids',
					'number'                    => self::BATCH,
					'no_found_rows'             => true,
					'update_comment_meta_cache' => false,
				)
			);
			foreach ( $ids as $id ) {
				if ( wp_delete_comment( $id, true ) ) {
					++$deleted;
				}
			}
		} while ( count( $ids ) === self::BATCH && microtime( true ) - $start < 20 );

		/* translators: %s: count */
		$message = sprintf( _n( 'Deleted %s comment.', 'Deleted %s comments.', $deleted, 'advanced-dashboard-widgets' ), number_format_i18n( $deleted ) );
		if ( count( $ids ) === self::BATCH ) {
			$message .= ' ' . __( 'Some are left. Click the button again to carry on.', 'advanced-dashboard-widgets' );
		}
		return $message;
	}

	/**
	 * @param bool $off True to disable comments site-wide.
	 * @return string
	 */
	public static function set_comments_off( $off ) {
		$settings                     = wp_parse_args( (array) get_option( ADVDW_Settings::OPTION, array() ), ADVDW_Settings::defaults() );
		$settings['disable_comments'] = (bool) $off;
		update_option( ADVDW_Settings::OPTION, $settings );
		return $off
			? __( 'Comments are now turned off across the site.', 'advanced-dashboard-widgets' )
			: __( 'Comments are turned back on.', 'advanced-dashboard-widgets' );
	}

	/**
	 * Makes sure WordPress can write to the filesystem without asking for
	 * FTP details (which can't be entered here).
	 *
	 * @return true|WP_Error
	 */
	private static function filesystem() {
		if ( ! function_exists( 'request_filesystem_credentials' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		ob_start();
		$credentials = request_filesystem_credentials( '', '', false, false, null );
		ob_end_clean();
		if ( false === $credentials || ! WP_Filesystem( $credentials ) ) {
			return new WP_Error( 'fs', __( 'WordPress needs FTP/SSH credentials to delete files on this server. Use the Plugins or Themes screen instead.', 'advanced-dashboard-widgets' ) );
		}
		return true;
	}
}
