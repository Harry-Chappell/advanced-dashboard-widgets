<?php
/**
 * AJAX endpoints.
 *
 * Updates, deletes and auto-update toggles use WordPress core's own AJAX
 * actions (update-plugin, delete-theme, toggle-auto-updates …); the handlers
 * here cover what core doesn't expose over AJAX.
 *
 * @package AdvancedDashboardWidgets
 */

defined( 'ABSPATH' ) || exit;

class ADVDW_Ajax {

	public static function init() {
		$actions = array( 'changelog', 'update_core', 'update_translations', 'toggle_plugin', 'activate_theme', 'force_check', 'geo', 'domain', 'media_size', 'email_auth', 'test_email', 'log_exposure', 'site_health_start', 'site_health_save', 'cleanup', 'notices' );
		foreach ( $actions as $action ) {
			add_action( 'wp_ajax_advdw_' . $action, array( __CLASS__, $action ) );
		}
	}

	/**
	 * Check the nonce and permissions, or end the request with a 403.
	 *
	 * @param string|null $capability Extra capability the action needs.
	 */
	private static function verify( $capability = null ) {
		check_ajax_referer( 'advdw_action' );
		if ( ! current_user_can( advdw_capability() ) || ( $capability && ! current_user_can( $capability ) ) ) {
			wp_send_json_error( array( 'errorMessage' => __( 'Sorry, you are not allowed to do that.', 'advanced-dashboard-widgets' ) ), 403 );
		}
	}

	private static function post( $key ) {
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in verify().
	}

	/* ------------------------------------------------------------------
	 * Changelog tooltip
	 * ------------------------------------------------------------------ */

	public static function changelog() {
		self::verify();

		$kind = sanitize_key( self::post( 'kind' ) );
		$slug = self::post( 'slug' );
		$name = self::post( 'name' );
		$from = self::post( 'from' );
		$to   = self::post( 'to' );

		$cache_key = 'advdw_cl_' . md5( $kind . '|' . $slug . '|' . $from . '|' . $to );
		$cached    = get_site_transient( $cache_key );
		if ( false !== $cached ) {
			wp_send_json_success( array( 'html' => $cached ) );
		}

		$meta      = array();
		$changelog = '';
		$links     = array();

		if ( 'plugin' === $kind ) {
			if ( ! function_exists( 'plugins_api' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
			}

			$api = plugins_api(
				'plugin_information',
				array(
					'slug'   => $slug,
					'fields' => array(
						'sections'          => true,
						'short_description' => false,
						'reviews'           => false,
						'banners'           => false,
						'icons'             => false,
						'active_installs'   => false,
						'contributors'      => false,
						'ratings'           => false,
					),
				)
			);

			if ( ! is_wp_error( $api ) && is_object( $api ) ) {
				$sections  = isset( $api->sections ) ? (array) $api->sections : array();
				$changelog = isset( $sections['changelog'] ) ? $sections['changelog'] : '';
				if ( ! empty( $api->last_updated ) ) {
					/* translators: %s: date */
					$meta[] = sprintf( __( 'Released %s', 'advanced-dashboard-widgets' ), wp_date( get_option( 'date_format' ), strtotime( $api->last_updated ) ) );
				}
				if ( ! empty( $api->tested ) ) {
					/* translators: %s: version */
					$meta[] = sprintf( __( 'Tested up to WP %s', 'advanced-dashboard-widgets' ), $api->tested );
				}
				if ( ! empty( $api->requires_php ) ) {
					/* translators: %s: version */
					$meta[] = sprintf( __( 'Requires PHP %s', 'advanced-dashboard-widgets' ), $api->requires_php );
				}
			}

			$updates = get_site_transient( 'update_plugins' );
			if ( isset( $updates->response ) ) {
				foreach ( (array) $updates->response as $response ) {
					if ( isset( $response->slug ) && $response->slug === $slug && ! empty( $response->upgrade_notice ) ) {
						array_unshift( $meta, '<strong>' . esc_html__( 'Upgrade notice:', 'advanced-dashboard-widgets' ) . '</strong> ' . wp_strip_all_tags( $response->upgrade_notice ) );
					}
				}
			}

			$links[] = array(
				'url'      => self_admin_url( 'plugin-install.php?tab=plugin-information&plugin=' . rawurlencode( $slug ) . '&section=changelog&TB_iframe=true&width=772&height=600' ),
				'label'    => __( 'View full details', 'advanced-dashboard-widgets' ),
				'thickbox' => true,
			);
		} elseif ( 'theme' === $kind ) {
			if ( ! function_exists( 'themes_api' ) ) {
				require_once ABSPATH . 'wp-admin/includes/theme.php';
			}

			$api = themes_api(
				'theme_information',
				array(
					'slug'   => $slug,
					'fields' => array( 'sections' => true ),
				)
			);

			if ( ! is_wp_error( $api ) && is_object( $api ) ) {
				$sections  = isset( $api->sections ) ? (array) $api->sections : array();
				$changelog = isset( $sections['changelog'] ) ? $sections['changelog'] : '';
				if ( ! empty( $api->last_updated ) ) {
					/* translators: %s: date */
					$meta[] = sprintf( __( 'Released %s', 'advanced-dashboard-widgets' ), wp_date( get_option( 'date_format' ), strtotime( $api->last_updated ) ) );
				}
				if ( ! empty( $api->requires_php ) ) {
					/* translators: %s: version */
					$meta[] = sprintf( __( 'Requires PHP %s', 'advanced-dashboard-widgets' ), $api->requires_php );
				}
			}

			$updates = get_site_transient( 'update_themes' );
			$url     = isset( $updates->response[ $slug ]['url'] ) ? $updates->response[ $slug ]['url'] : '';
			if ( $url ) {
				$links[] = array(
					'url'   => $url,
					'label' => __( 'View version details', 'advanced-dashboard-widgets' ),
				);
			}
		} elseif ( 'core' === $kind ) {
			$major  = implode( '.', array_slice( explode( '.', $to ), 0, 2 ) ) !== implode( '.', array_slice( explode( '.', $from ), 0, 2 ) );
			$meta[] = $major
				? __( 'This is a major release with new features. Test on a staging site first if you can.', 'advanced-dashboard-widgets' )
				: __( 'This is a maintenance/security release containing bug fixes. Updating promptly is recommended.', 'advanced-dashboard-widgets' );

			$links[] = array(
				'url'   => 'https://wordpress.org/documentation/wordpress-version/version-' . str_replace( '.', '-', $to ) . '/',
				'label' => __( 'Release notes', 'advanced-dashboard-widgets' ),
			);
			$links[] = array(
				'url'   => admin_url( 'update-core.php' ),
				'label' => __( 'WordPress Updates screen', 'advanced-dashboard-widgets' ),
			);
		} else {
			wp_send_json_error( array( 'errorMessage' => __( 'Unknown item.', 'advanced-dashboard-widgets' ) ) );
		}

		$excerpt = self::extract_changelog( $changelog, $from );

		ob_start();
		?>
		<div class="advdw-popover-head">
			<strong><?php echo esc_html( $name ); ?></strong>
			<span class="advdw-item-meta"><?php echo esc_html( $from ); ?> &rarr; <?php echo esc_html( $to ); ?></span>
		</div>
		<?php if ( $meta ) : ?>
			<ul class="advdw-popover-meta">
				<?php foreach ( $meta as $line ) : ?>
					<li><?php echo wp_kses( $line, array( 'strong' => array() ) ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php if ( $excerpt ) : ?>
			<div class="advdw-changelog"><?php echo wp_kses( $excerpt, self::changelog_tags() ); ?></div>
		<?php elseif ( 'core' !== $kind ) : ?>
			<p class="advdw-item-meta"><?php esc_html_e( 'No changelog is available for this update.', 'advanced-dashboard-widgets' ); ?></p>
		<?php endif; ?>
		<?php if ( $links ) : ?>
			<p class="advdw-popover-links">
				<?php foreach ( $links as $link ) : ?>
					<a href="<?php echo esc_url( $link['url'] ); ?>" <?php echo empty( $link['thickbox'] ) ? 'target="_blank" rel="noopener"' : 'class="thickbox open-plugin-details-modal"'; ?>><?php echo esc_html( $link['label'] ); ?></a>
				<?php endforeach; ?>
			</p>
		<?php endif; ?>
		<?php
		$html = ob_get_clean();

		set_site_transient( $cache_key, $html, 12 * HOUR_IN_SECONDS );
		wp_send_json_success( array( 'html' => $html ) );
	}

	/**
	 * Keeps only the changelog entries newer than the installed version.
	 *
	 * @param string $html Changelog HTML from the API.
	 * @param string $from Installed version.
	 * @return string Sanitized HTML.
	 */
	/**
	 * Tags a changelog excerpt may keep.
	 *
	 * @return array
	 */
	private static function changelog_tags() {
		$tags = array_fill_keys( array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'ul', 'ol', 'li', 'strong', 'em', 'b', 'i', 'code', 'br' ), array() );
		$tags['a'] = array( 'href' => true );
		return $tags;
	}

	public static function extract_changelog( $html, $from ) {
		if ( '' === trim( (string) $html ) ) {
			return '';
		}

		$parts   = preg_split( '/(?=<h[1-6][^>]*>)/i', $html, -1, PREG_SPLIT_NO_EMPTY );
		$out     = '';
		$entries = 0;

		foreach ( $parts as $part ) {
			if ( ! preg_match( '/^<h[1-6][^>]*>(.*?)<\/h[1-6]>/is', $part, $heading ) ) {
				continue; // Intro text before the first version heading.
			}
			if ( $from && preg_match( '/\d+(?:\.\d+)+/', wp_strip_all_tags( $heading[1] ), $version ) && version_compare( $version[0], $from, '<=' ) ) {
				break;
			}
			$out .= $part;
			if ( ++$entries >= 10 ) {
				break;
			}
		}

		// Unrecognised format — show the beginning of the changelog instead.
		if ( '' === $out ) {
			$out = $html;
		}

		if ( strlen( $out ) > 12000 ) {
			$out = force_balance_tags( substr( $out, 0, 12000 ) ) . '<p>…</p>';
		}

		return wp_kses( $out, self::changelog_tags() );
	}

	/* ------------------------------------------------------------------
	 * Core & translation updates (core only exposes these as full-page forms)
	 * ------------------------------------------------------------------ */

	private static function load_upgrader() {
		ADVDW_Data::load_admin_includes();
		if ( ! function_exists( 'request_filesystem_credentials' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		// The upgrader classes are never loaded in AJAX until something needs them.
		if ( ! class_exists( 'WP_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
	}

	/**
	 * Turns an upgrader result + skin into an error payload.
	 *
	 * @param mixed                 $result Upgrader return value.
	 * @param WP_Ajax_Upgrader_Skin $skin   Skin that collected feedback.
	 * @return array|null Null when there's no error.
	 */
	private static function upgrader_error( $result, $skin ) {
		if ( is_wp_error( $result ) ) {
			return array(
				'errorCode'    => $result->get_error_code(),
				'errorMessage' => wp_strip_all_tags( $result->get_error_message() ),
			);
		}
		if ( $skin->get_errors()->has_errors() ) {
			return array(
				'errorCode'    => $skin->get_errors()->get_error_code(),
				'errorMessage' => wp_strip_all_tags( $skin->get_error_messages() ),
			);
		}
		if ( ! $result ) {
			global $wp_filesystem;
			$fs_failed = ! $wp_filesystem || ( $wp_filesystem instanceof WP_Filesystem_Base && is_wp_error( $wp_filesystem->errors ) && $wp_filesystem->errors->has_errors() );
			return array(
				'errorCode'    => $fs_failed ? 'unable_to_connect_to_filesystem' : 'update_failed',
				'errorMessage' => __( 'The update could not be completed.', 'advanced-dashboard-widgets' ),
			);
		}
		return null;
	}

	public static function update_core() {
		self::verify( 'update_core' );
		self::load_upgrader();

		$version = self::post( 'version' );
		$locale  = self::post( 'locale' );
		$update  = find_core_update( $version, $locale ? $locale : 'en_US' );

		if ( ! $update ) {
			wp_send_json_error( array( 'errorMessage' => __( 'That WordPress update is no longer available. Check for updates and try again.', 'advanced-dashboard-widgets' ) ) );
		}

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Core_Upgrader( $skin );
		$result   = $upgrader->upgrade(
			$update,
			array( 'allow_relaxed_file_ownership' => isset( $update->new_files ) && ! $update->new_files )
		);

		$error = self::upgrader_error( $result, $skin );
		if ( $error ) {
			wp_send_json_error( $error );
		}

		wp_send_json_success( array( 'newVersion' => is_string( $result ) ? $result : $update->current ) );
	}

	public static function update_translations() {
		self::verify( 'update_languages' );
		self::load_upgrader();

		$updates = wp_get_translation_updates();
		if ( ! $updates ) {
			wp_send_json_success( array( 'updated' => 0 ) );
		}

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Language_Pack_Upgrader( $skin );
		$result   = $upgrader->bulk_upgrade( $updates, array( 'clear_update_cache' => true ) );

		$error = self::upgrader_error( $result, $skin );
		if ( $error ) {
			wp_send_json_error( $error );
		}

		$failed = is_array( $result ) ? count( array_filter( $result, 'is_wp_error' ) ) : 0;
		if ( $failed ) {
			wp_send_json_error(
				array(
					/* translators: %d: count */
					'errorMessage' => sprintf( _n( '%d translation could not be updated.', '%d translations could not be updated.', $failed, 'advanced-dashboard-widgets' ), $failed ),
				)
			);
		}

		wp_send_json_success( array( 'updated' => count( $updates ) ) );
	}

	/* ------------------------------------------------------------------
	 * Plugin activation / deactivation
	 * ------------------------------------------------------------------ */

	public static function toggle_plugin() {
		self::verify( 'activate_plugins' );
		ADVDW_Data::load_admin_includes();

		$file  = plugin_basename( self::post( 'plugin' ) );
		$state = self::post( 'state' );

		if ( ! array_key_exists( $file, get_plugins() ) ) {
			wp_send_json_error( array( 'errorMessage' => __( 'Plugin not found.', 'advanced-dashboard-widgets' ) ) );
		}

		// The same checks as the Plugins screen, for this one plugin: the per-plugin
		// capabilities, and network plugins left to the Network Admin on multisite.
		if ( 'deactivate' === $state ) {
			if ( ! current_user_can( 'deactivate_plugin', $file ) ) {
				wp_send_json_error( array( 'errorMessage' => __( 'Sorry, you are not allowed to deactivate this plugin.', 'advanced-dashboard-widgets' ) ), 403 );
			}
			if ( is_multisite() && is_plugin_active_for_network( $file ) ) {
				wp_send_json_error( array( 'errorMessage' => __( 'Network-activated plugins must be deactivated from the Network Admin.', 'advanced-dashboard-widgets' ) ) );
			}
			deactivate_plugins( $file );
			wp_send_json_success( array( 'active' => false ) );
		}

		if ( 'activate' === $state ) {
			if ( ! current_user_can( 'activate_plugin', $file ) ) {
				wp_send_json_error( array( 'errorMessage' => __( 'Sorry, you are not allowed to activate this plugin.', 'advanced-dashboard-widgets' ) ), 403 );
			}
			if ( is_multisite() && is_network_only_plugin( $file ) ) {
				wp_send_json_error( array( 'errorMessage' => __( 'This plugin can only be activated for the whole network, from the Network Admin.', 'advanced-dashboard-widgets' ) ) );
			}
			// Activate for this site only, never network-wide.
			$result = activate_plugin( $file, '', false );
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'errorMessage' => $result->get_error_message() ) );
			}
			wp_send_json_success( array( 'active' => is_plugin_active( $file ) ) );
		}

		wp_send_json_error( array( 'errorMessage' => __( 'Invalid request.', 'advanced-dashboard-widgets' ) ) );
	}

	/* ------------------------------------------------------------------
	 * Theme switching
	 * ------------------------------------------------------------------ */

	public static function activate_theme() {
		self::verify( 'switch_themes' );

		$stylesheet = self::post( 'stylesheet' );
		$theme      = wp_get_theme( $stylesheet );

		if ( ! $theme->exists() || ! $theme->is_allowed() ) {
			wp_send_json_error( array( 'errorMessage' => __( 'That theme cannot be activated.', 'advanced-dashboard-widgets' ) ) );
		}

		$requirements = function_exists( 'validate_theme_requirements' ) ? validate_theme_requirements( $stylesheet ) : true;
		if ( is_wp_error( $requirements ) ) {
			wp_send_json_error( array( 'errorMessage' => wp_strip_all_tags( $requirements->get_error_message() ) ) );
		}

		switch_theme( $theme->get_stylesheet() );
		wp_send_json_success();
	}

	/* ------------------------------------------------------------------
	 * Force an update check
	 * ------------------------------------------------------------------ */

	public static function force_check() {
		self::verify();

		if ( function_exists( 'wp_clean_update_cache' ) ) {
			wp_clean_update_cache();
		}
		wp_version_check( array(), true );
		wp_update_plugins();
		wp_update_themes();

		wp_send_json_success();
	}

	/* ------------------------------------------------------------------
	 * Lazy-loaded blocks
	 * ------------------------------------------------------------------ */

	public static function geo() {
		self::verify();
		$geo = ADVDW_Data::geo( (bool) self::post( 'refresh' ) );
		wp_send_json_success(
			array(
				'html'    => ADVDW_Dashboard::geo_html( $geo ),
				'summary' => ADVDW_Dashboard::geo_summary( $geo ),
			)
		);
	}

	public static function media_size() {
		self::verify( 'upload_files' );

		$size = ADVDW_Data::media_size( (bool) self::post( 'refresh' ) );
		if ( ! $size ) {
			wp_send_json_error( array( 'errorMessage' => __( 'Size unavailable', 'advanced-dashboard-widgets' ) ) );
		}

		$text = sprintf(
			/* translators: 1: size, 2: number of files */
			__( '%1$s on disk (%2$s files)', 'advanced-dashboard-widgets' ),
			size_format( $size['bytes'], 1 ),
			number_format_i18n( $size['files'] )
		);
		if ( $size['partial'] ) {
			$text = '> ' . $text;
		}

		wp_send_json_success(
			array(
				'size'  => ( $size['partial'] ? '> ' : '' ) . size_format( $size['bytes'], 1 ),
				/* translators: %s: number of files */
				'files' => sprintf( __( '%s files', 'advanced-dashboard-widgets' ), number_format_i18n( $size['files'] ) ),
				'text'  => $text,
				/* translators: %s: human time diff */
				'title' => sprintf( __( 'Uploads folder including resized copies. Calculated %s ago.', 'advanced-dashboard-widgets' ), human_time_diff( $size['time'] ) ),
			)
		);
	}

	public static function domain() {
		self::verify();
		wp_send_json_success( ADVDW_Dashboard::domain_html( ADVDW_DNS::domain_details( (bool) self::post( 'refresh' ) ) ) );
	}

	public static function email_auth() {
		self::verify();
		$mail = ADVDW_Mail::detect();
		wp_send_json_success( ADVDW_Dashboard::email_auth_html( ADVDW_DNS::email_auth( $mail['from_domain'], (bool) self::post( 'refresh' ) ) ) );
	}

	public static function test_email() {
		self::verify( 'manage_options' );

		$to = sanitize_email( self::post( 'to' ) );
		if ( ! is_email( $to ) ) {
			wp_send_json_error( array( 'errorMessage' => __( 'Please enter a valid email address.', 'advanced-dashboard-widgets' ) ) );
		}

		$result = ADVDW_Mail::send_test( $to );
		wp_send_json_success(
			array(
				'sent' => $result['sent'],
				'html' => ADVDW_Dashboard::test_result_html( $result ),
			)
		);
	}

	public static function log_exposure() {
		self::verify();

		$info = ADVDW_Error_Log::info();
		if ( ! $info || ! $info['url'] ) {
			wp_send_json_success( array( 'html' => '' ) );
		}

		$exposed = ADVDW_Error_Log::is_exposed( (bool) self::post( 'refresh' ) );
		$html    = '';

		if ( true === $exposed ) {
			$html = '<div class="notice notice-error inline"><p><strong>' . esc_html__( 'Your error log is publicly accessible!', 'advanced-dashboard-widgets' ) . '</strong> '
				. '<a href="' . esc_url( $info['url'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open direct link', 'advanced-dashboard-widgets' ) . '</a>. '
				. esc_html__( 'Anyone can read it. Set WP_DEBUG_LOG to a path outside the web root, or block access in your server config.', 'advanced-dashboard-widgets' ) . '</p></div>';
		} elseif ( false === $exposed ) {
			$html = '<p class="advdw-footnote"><span class="dashicons dashicons-lock advdw-status advdw-status-good" aria-hidden="true"></span>' . esc_html__( 'Log is not publicly accessible from the web.', 'advanced-dashboard-widgets' ) . '</p>';
		}

		wp_send_json_success( array( 'html' => $html ) );
	}

	/* ------------------------------------------------------------------
	 * Site Health tests (see ADVDW_Data::site_health_direct())
	 * ------------------------------------------------------------------ */

	public static function site_health_start() {
		self::verify( 'view_site_health_checks' );
		$run = ADVDW_Data::site_health_direct();
		wp_send_json_success(
			$run + array(
				'restNonce' => wp_create_nonce( 'wp_rest' ),
				'ajaxNonce' => wp_create_nonce( 'health-check-site-status' ),
			)
		);
	}

	public static function site_health_save() {
		self::verify( 'view_site_health_checks' );
		// The results are JSON whose descriptions contain Site Health's HTML, so they're
		// decoded and then sanitised field by field straight away: each becomes plain text.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in verify(); sanitised by clean_site_health_results() on this line.
		$results = isset( $_POST['results'] ) ? ADVDW_Data::clean_site_health_results( json_decode( wp_unslash( $_POST['results'] ), true ) ) : array();
		if ( ! $results ) {
			wp_send_json_error( array( 'errorMessage' => __( 'No test results were received.', 'advanced-dashboard-widgets' ) ), 400 );
		}
		$entry = ADVDW_Data::save_site_health( $results );
		ob_start();
		ADVDW_Dashboard::render_health_body( $entry );
		wp_send_json_success( array( 'html' => ob_get_clean() ) );
	}

	/* ------------------------------------------------------------------
	 * De-bloat widget
	 * ------------------------------------------------------------------ */

	public static function cleanup() {
		$op   = sanitize_key( self::post( 'op' ) );
		$caps = array(
			'deactivate'     => 'activate_plugins',
			'delete_plugins' => 'delete_plugins',
			'delete_themes'  => 'delete_themes',
			'delete_spam'    => 'moderate_comments',
			'delete_trash'   => 'moderate_comments',
			'delete_all'     => 'moderate_comments',
			'comments_off'   => 'manage_options',
			'comments_on'    => 'manage_options',
		);
		if ( ! isset( $caps[ $op ] ) ) {
			self::verify();
			wp_send_json_error( array( 'errorMessage' => __( 'Invalid request.', 'advanced-dashboard-widgets' ) ) );
		}
		self::verify( $caps[ $op ] );

		switch ( $op ) {
			case 'deactivate':
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in verify(); each file is checked against get_plugins().
				$files  = isset( $_POST['plugins'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['plugins'] ) ) : array();
				$result = ADVDW_Cleanup::deactivate( $files );
				break;
			case 'delete_plugins':
				$result = ADVDW_Cleanup::delete_inactive_plugins();
				break;
			case 'delete_themes':
				$result = ADVDW_Cleanup::delete_inactive_themes();
				break;
			case 'delete_spam':
			case 'delete_trash':
			case 'delete_all':
				$result = ADVDW_Cleanup::delete_comments( substr( $op, 7 ) );
				break;
			default:
				$result = ADVDW_Cleanup::set_comments_off( 'comments_off' === $op );
		}

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'errorMessage' => $result->get_error_message() ) );
		}

		ob_start();
		ADVDW_Dashboard::render_debloat_body();
		wp_send_json_success(
			array(
				'message' => $result,
				'html'    => ob_get_clean(),
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Notices widget: hide / restore
	 * ------------------------------------------------------------------ */

	public static function notices() {
		self::verify();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in verify(); values are validated in ADVDW_Notices::update().
		$add    = isset( $_POST['hide'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['hide'] ) ) : array();
		$remove = isset( $_POST['show'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['show'] ) ) : array();
		// phpcs:enable
		wp_send_json_success( array( 'hidden' => ADVDW_Notices::update( $add, $remove ) ) );
	}
}
