<?php
/**
 * Installs updates requested by a connected dashboard.
 *
 * Only for connections an administrator here has allowed to install
 * updates. Each request installs one item, and only an update WordPress.org
 * already offers this site (the update transients); nothing else can be
 * installed. Updates run as the administrator who allowed them, with the
 * usual capability checks.
 *
 * @package AdvancedDashboardWidgets
 */

defined( 'ABSPATH' ) || exit;

class ADVDW_Remote_Update {

	/** Item types and the capability each needs. */
	const TYPES = array(
		'plugin'       => 'update_plugins',
		'theme'        => 'update_themes',
		'core'         => 'update_core',
		'translations' => 'update_languages',
	);

	const LOCK = 'advdw_remote_update_lock';

	/**
	 * Runs one update.
	 *
	 * @param array  $connection The connection asking.
	 * @param string $type       plugin, theme, core or translations.
	 * @param string $item       Plugin file, theme stylesheet, core version, or empty.
	 * @return array|WP_Error Result for the dashboard.
	 */
	public static function run( $connection, $type, $item ) {
		$type = (string) $type;
		$item = (string) $item;

		if ( 'update' !== ADVDW_Connections::effective_access( $connection ) ) {
			self::refuse( $connection, $type, $item );
			return new WP_Error( 'advdw_no_update_access', 'This site hasn\'t allowed this dashboard to install updates.', array( 'status' => 403 ) );
		}
		if ( ! isset( self::TYPES[ $type ] ) ) {
			return new WP_Error( 'advdw_bad_update', 'Unknown update type.', array( 'status' => 400 ) );
		}
		if ( 'translations' !== $type && ( '' === $item || strlen( $item ) > 255 || preg_match( '/[^A-Za-z0-9._\-\/]/', $item ) || false !== strpos( $item, '..' ) ) ) {
			return new WP_Error( 'advdw_bad_update', 'Invalid item.', array( 'status' => 400 ) );
		}

		$user_id = (int) $connection['update_by'];
		if ( ! user_can( $user_id, self::TYPES[ $type ] ) ) {
			self::refuse( $connection, $type, $item );
			return new WP_Error( 'advdw_no_capability', 'The administrator who allowed updates can\'t install this kind of update.', array( 'status' => 403 ) );
		}

		// One update at a time, whichever dashboard or tab asks.
		if ( get_transient( self::LOCK ) ) {
			return new WP_Error( 'advdw_update_busy', 'Another update is running on this site. Try again in a moment.', array( 'status' => 409 ) );
		}
		set_transient( self::LOCK, 1, 10 * MINUTE_IN_SECONDS );

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not allowed on every host.
		}

		$previous = get_current_user_id();
		wp_set_current_user( $user_id );
		try {
			self::load();
			$result = call_user_func( array( __CLASS__, 'update_' . $type ), $item );
			if ( ! empty( $result['ok'] ) ) {
				self::recheck( $type );
			}
		} catch ( Throwable $e ) {
			$result = array( 'ok' => false, 'error' => __( 'The update stopped with an error.', 'advanced-dashboard-widgets' ) );
		} finally {
			wp_set_current_user( $previous );
			delete_transient( self::LOCK );
		}

		$result = array_merge(
			array(
				'type'        => $type,
				'item'        => $item,
				'name'        => '',
				'from'        => '',
				'to'          => '',
				'error'       => '',
				'error_code'  => '',
			),
			$result
		);

		$detail = trim( self::type_label( $type ) . ': ' . ( $result['name'] ? $result['name'] : $item ) . ( $result['to'] ? ' ' . $result['from'] . ' → ' . $result['to'] : '' ) );
		ADVDW_Connections::log( $result['ok'] ? 'update_done' : 'update_failed', $connection['id'], $connection['hub_url'], $result['ok'] ? $detail : $detail . ' (' . $result['error'] . ')' );

		return $result;
	}

	private static function refuse( $connection, $type, $item ) {
		ADVDW_Connections::log( 'update_refused', $connection['id'], $connection['hub_url'], self::type_label( $type ) . ( $item ? ': ' . $item : '' ) );
	}

	private static function type_label( $type ) {
		$labels = array(
			'plugin'       => __( 'Plugin', 'advanced-dashboard-widgets' ),
			'theme'        => __( 'Theme', 'advanced-dashboard-widgets' ),
			'core'         => __( 'WordPress', 'advanced-dashboard-widgets' ),
			'translations' => __( 'Translations', 'advanced-dashboard-widgets' ),
		);
		return isset( $labels[ $type ] ) ? $labels[ $type ] : $type;
	}

	/**
	 * Upgraders clear the update cache, which wp-admin rebuilds on its next
	 * page load. Remotely there is no next page load, so rebuild it now:
	 * otherwise the site would report other pending updates as none.
	 *
	 * @param string $type Item type just updated.
	 */
	private static function recheck( $type ) {
		try {
			if ( 'plugin' === $type ) {
				wp_update_plugins();
			} elseif ( 'theme' === $type ) {
				wp_update_themes();
			} elseif ( 'core' === $type ) {
				wp_version_check( array(), true );
				wp_update_plugins();
				wp_update_themes();
			}
		} catch ( Throwable $e ) {
			// Not fatal: wp-admin checks again on its own schedule.
		}
	}

	private static function load() {
		ADVDW_Data::load_admin_includes();
		if ( ! function_exists( 'request_filesystem_credentials' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! class_exists( 'WP_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
	}

	/**
	 * An error result from an upgrader, or null if it worked.
	 *
	 * @param mixed                 $result Upgrader result for the item.
	 * @param WP_Ajax_Upgrader_Skin $skin   Skin.
	 * @return array|null
	 */
	private static function failure( $result, $skin ) {
		if ( is_wp_error( $result ) ) {
			return array( 'ok' => false, 'error_code' => $result->get_error_code(), 'error' => wp_strip_all_tags( $result->get_error_message() ) );
		}
		if ( $skin->get_errors()->has_errors() ) {
			return array( 'ok' => false, 'error_code' => (string) $skin->get_errors()->get_error_code(), 'error' => wp_strip_all_tags( $skin->get_error_messages() ) );
		}
		if ( ! $result ) {
			global $wp_filesystem;
			$fs_failed = ! $wp_filesystem || ( $wp_filesystem instanceof WP_Filesystem_Base && is_wp_error( $wp_filesystem->errors ) && $wp_filesystem->errors->has_errors() );
			return array(
				'ok'         => false,
				'error_code' => $fs_failed ? 'unable_to_connect_to_filesystem' : 'update_failed',
				'error'      => $fs_failed
					? __( 'WordPress couldn\'t write to its files on this site. Updates need direct file access (no FTP details).', 'advanced-dashboard-widgets' )
					: __( 'The update could not be completed.', 'advanced-dashboard-widgets' ),
			);
		}
		return null;
	}

	private static function update_plugin( $file ) {
		$plugins = get_plugins();
		if ( ! isset( $plugins[ $file ] ) ) {
			return array( 'ok' => false, 'error' => __( 'That plugin isn\'t installed.', 'advanced-dashboard-widgets' ) );
		}
		$name    = wp_strip_all_tags( $plugins[ $file ]['Name'] );
		$from    = $plugins[ $file ]['Version'];
		$updates = get_site_transient( 'update_plugins' );
		$offer   = isset( $updates->response[ $file ] ) ? $updates->response[ $file ] : null;
		if ( ! $offer || empty( $offer->package ) ) {
			return array( 'ok' => false, 'name' => $name, 'from' => $from, 'error' => __( 'No update is available for this plugin any more. Refresh the site to see its current state.', 'advanced-dashboard-widgets' ) );
		}

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->bulk_upgrade( array( $file ) );
		$fail     = self::failure( is_array( $result ) ? ( isset( $result[ $file ] ) ? $result[ $file ] : false ) : $result, $skin );
		if ( $fail ) {
			return array_merge( array( 'name' => $name, 'from' => $from ), $fail );
		}

		$data = get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false, false );
		return array( 'ok' => true, 'name' => $name, 'from' => $from, 'to' => $data['Version'] ? $data['Version'] : $offer->new_version );
	}

	private static function update_theme( $stylesheet ) {
		$theme = wp_get_theme( $stylesheet );
		if ( ! $theme->exists() ) {
			return array( 'ok' => false, 'error' => __( 'That theme isn\'t installed.', 'advanced-dashboard-widgets' ) );
		}
		$name    = wp_strip_all_tags( $theme->get( 'Name' ) );
		$from    = $theme->get( 'Version' );
		$updates = get_site_transient( 'update_themes' );
		$offer   = isset( $updates->response[ $stylesheet ] ) ? (array) $updates->response[ $stylesheet ] : null;
		if ( ! $offer || empty( $offer['package'] ) ) {
			return array( 'ok' => false, 'name' => $name, 'from' => $from, 'error' => __( 'No update is available for this theme any more. Refresh the site to see its current state.', 'advanced-dashboard-widgets' ) );
		}

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Theme_Upgrader( $skin );
		$result   = $upgrader->bulk_upgrade( array( $stylesheet ) );
		$fail     = self::failure( is_array( $result ) ? ( isset( $result[ $stylesheet ] ) ? $result[ $stylesheet ] : false ) : $result, $skin );
		if ( $fail ) {
			return array_merge( array( 'name' => $name, 'from' => $from ), $fail );
		}

		wp_clean_themes_cache();
		$after = wp_get_theme( $stylesheet );
		return array( 'ok' => true, 'name' => $name, 'from' => $from, 'to' => $after->get( 'Version' ) ? $after->get( 'Version' ) : $offer['new_version'] );
	}

	private static function update_core( $version ) {
		global $wp_version;
		$from   = $wp_version;
		$update = null;
		foreach ( (array) get_core_updates() as $candidate ) {
			if ( isset( $candidate->response, $candidate->current ) && 'upgrade' === $candidate->response && $candidate->current === $version ) {
				$update = $candidate;
				break;
			}
		}
		if ( ! $update ) {
			return array( 'ok' => false, 'name' => 'WordPress', 'from' => $from, 'error' => __( 'That WordPress update is no longer offered. Refresh the site to see its current state.', 'advanced-dashboard-widgets' ) );
		}

		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Core_Upgrader( $skin );
		$result   = $upgrader->upgrade( $update, array( 'allow_relaxed_file_ownership' => isset( $update->new_files ) && ! $update->new_files ) );
		$fail     = self::failure( $result, $skin );
		if ( $fail ) {
			return array_merge( array( 'name' => 'WordPress', 'from' => $from ), $fail );
		}
		return array( 'ok' => true, 'name' => 'WordPress', 'from' => $from, 'to' => is_string( $result ) ? $result : $update->current );
	}

	private static function update_translations() {
		$updates = wp_get_translation_updates();
		if ( ! $updates ) {
			return array( 'ok' => true, 'name' => __( 'Translations', 'advanced-dashboard-widgets' ) );
		}
		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Language_Pack_Upgrader( $skin );
		$result   = $upgrader->bulk_upgrade( $updates, array( 'clear_update_cache' => true ) );
		$fail     = self::failure( $result, $skin );
		if ( $fail ) {
			return array_merge( array( 'name' => __( 'Translations', 'advanced-dashboard-widgets' ) ), $fail );
		}
		$failed = is_array( $result ) ? count( array_filter( $result, 'is_wp_error' ) ) : 0;
		if ( $failed ) {
			return array(
				'ok'    => false,
				'name'  => __( 'Translations', 'advanced-dashboard-widgets' ),
				/* translators: %d: count */
				'error' => sprintf( _n( '%d translation could not be updated.', '%d translations could not be updated.', $failed, 'advanced-dashboard-widgets' ), $failed ),
			);
		}
		return array( 'ok' => true, 'name' => __( 'Translations', 'advanced-dashboard-widgets' ), 'to' => '' );
	}
}
