<?php
/**
 * Which backup plugin a site uses, and when it last finished a backup,
 * for the plugins that record it somewhere we can read. Read-only.
 *
 * @package AdvancedDashboardWidgets
 */

defined( 'ABSPATH' ) || exit;

class ADVDW_Backup {

	/**
	 * Known backup plugins: main file => [ name, reader method or '' ].
	 * Plugins without a reader are reported as present, with no date.
	 */
	const PLUGINS = array(
		'updraftplus/updraftplus.php'                       => array( 'UpdraftPlus', 'updraftplus' ),
		'backwpup/backwpup.php'                             => array( 'BackWPup', 'backwpup' ),
		'wpvivid-backuprestore/wpvivid-backuprestore.php'   => array( 'WPvivid', 'wpvivid' ),
		'all-in-one-wp-migration/all-in-one-wp-migration.php' => array( 'All-in-One WP Migration', 'ai1wm' ),
		'duplicator/duplicator.php'                         => array( 'Duplicator', 'duplicator' ),
		'duplicator-pro/duplicator-pro.php'                 => array( 'Duplicator Pro', '' ),
		'backup-backup/backup-backup.php'                   => array( 'Backup Migration', '' ),
		'blogvault-real-time-backup/blogvault.php'          => array( 'BlogVault', '' ),
		'jetpack-backup/jetpack-backup.php'                 => array( 'Jetpack VaultPress Backup', '' ),
		'vaultpress/vaultpress.php'                         => array( 'VaultPress', '' ),
		'backupbuddy/backupbuddy.php'                       => array( 'Solid Backups', '' ),
		'wp-time-capsule/wp-time-capsule.php'               => array( 'WP Time Capsule', '' ),
		'worker/init.php'                                   => array( 'ManageWP Worker', '' ),
	);

	/**
	 * @return array { plugins: string[], last: int|null, success: bool|null, source: string }
	 */
	public static function summary() {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$found   = array();
		$last    = null;
		$success = null;
		$source  = '';
		foreach ( self::PLUGINS as $file => $plugin ) {
			if ( ! is_plugin_active( $file ) ) {
				continue;
			}
			$found[] = $plugin[0];
			if ( ! $plugin[1] ) {
				continue;
			}
			$read = call_user_func( array( __CLASS__, 'read_' . $plugin[1] ) );
			if ( $read && ( null === $last || $read['time'] > $last ) ) {
				$last    = (int) $read['time'];
				$success = isset( $read['success'] ) ? (bool) $read['success'] : null;
				$source  = $plugin[0];
			}
		}
		return array(
			'plugins' => $found,
			'last'    => $last,
			'success' => $success,
			'source'  => $source,
		);
	}

	private static function read_updraftplus() {
		$last = get_option( 'updraft_last_backup' );
		if ( ! is_array( $last ) || empty( $last['backup_time'] ) ) {
			return null;
		}
		return array(
			'time'    => (int) $last['backup_time'],
			'success' => ! empty( $last['success'] ),
		);
	}

	private static function read_backwpup() {
		$time = 0;
		foreach ( (array) get_option( 'backwpup_jobs', array() ) as $job ) {
			if ( is_array( $job ) && ! empty( $job['lastrun'] ) ) {
				$time = max( $time, (int) $job['lastrun'] );
			}
		}
		return $time ? array( 'time' => $time ) : null;
	}

	private static function read_wpvivid() {
		$time = 0;
		foreach ( (array) get_option( 'wpvivid_backup_list', array() ) as $backup ) {
			if ( is_array( $backup ) && ! empty( $backup['create_time'] ) ) {
				$time = max( $time, (int) $backup['create_time'] );
			}
		}
		return $time ? array( 'time' => $time ) : null;
	}

	private static function read_ai1wm() {
		$files = glob( WP_CONTENT_DIR . '/ai1wm-backups/*.wpress' );
		$time  = 0;
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			$time = max( $time, (int) filemtime( $file ) );
		}
		return $time ? array( 'time' => $time ) : null;
	}

	private static function read_duplicator() {
		global $wpdb;
		$table = $wpdb->prefix . 'duplicator_packages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix.
		$created = $wpdb->get_var( "SELECT MAX(created) FROM {$table} WHERE status >= 100" );
		$time    = $created ? strtotime( $created . ' UTC' ) : 0;
		return $time ? array( 'time' => $time ) : null;
	}
}
