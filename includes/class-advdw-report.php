<?php
/**
 * The information a connected dashboard can request.
 *
 * summary() holds counts, versions, dates and statuses only (no email
 * addresses, usernames, log contents or credentials), so the dashboard can
 * keep it between requests. detail() is the full widget data, which the
 * dashboard shows and discards.
 *
 * @package AdvancedDashboardWidgets
 */

defined( 'ABSPATH' ) || exit;

class ADVDW_Report {

	const SCHEMA = 1;

	/** Runs a collector, returning null instead of failing the whole response. */
	private static function safely( $callback ) {
		try {
			return call_user_func( $callback );
		} catch ( Throwable $e ) {
			return null;
		}
	}

	/* ------------------------------------------------------------------
	 * Summary
	 * ------------------------------------------------------------------ */

	public static function summary() {
		ADVDW_Data::load_admin_includes();

		$core    = self::safely( array( 'ADVDW_Data', 'core' ) );
		$plugins = self::safely( array( 'ADVDW_Data', 'plugins' ) );
		$themes  = self::safely( array( 'ADVDW_Data', 'themes' ) );
		$server  = self::safely( array( 'ADVDW_Data', 'server' ) );
		$debug   = self::safely( array( 'ADVDW_Data', 'debug' ) );
		$domain  = self::safely( array( 'ADVDW_DNS', 'domain_details' ) );

		return array(
			'schema'    => self::SCHEMA,
			'generated' => time(),
			'site'      => array(
				'url'            => home_url( '/' ),
				'name'           => get_bloginfo( 'name' ),
				'adw_version'    => ADVDW_VERSION,
				'wp_version'     => $core ? $core['version'] : null,
				'php_version'    => PHP_VERSION,
				'environment'    => wp_get_environment_type(),
				'multisite'      => is_multisite(),
				'locale'         => get_locale(),
				'search_visible' => (bool) get_option( 'blog_public' ),
				'admin_email'    => (string) get_option( 'admin_email' ),
				'icon'           => (string) get_site_icon_url( 64 ),
			),
			'php'       => self::safely( array( __CLASS__, 'php_summary' ) ),
			'theme'     => $themes && ! empty( $themes['active'] ) ? array(
				'name'       => (string) $themes['active']['name'],
				'version'    => (string) $themes['active']['version'],
				'parent'     => (string) $themes['active']['parent'],
				'screenshot' => (string) $themes['active']['screenshot'],
			) : null,
			'updates'   => array(
				'core'         => $core && $core['update'] ? $core['update']['version'] : null,
				'core_major'   => $core && $core['update'] ? (bool) $core['update']['major'] : null,
				'plugins'      => $plugins ? (int) $plugins['updates'] : null,
				'themes'       => $themes ? (int) $themes['updates'] : null,
				'translations' => $core ? (int) $core['translations'] : null,
				'last_checked' => $core && $core['last_checked'] ? (int) $core['last_checked'] : null,
			),
			'plugins'   => $plugins ? array(
				'total'    => (int) $plugins['total'],
				'active'   => (int) $plugins['active'],
				'inactive' => (int) $plugins['inactive'],
				// Slugs and versions, so the dashboard can match known vulnerabilities
				// and compare plugins across sites.
				'list'     => self::software_list( $plugins['items'], 'slug' ),
			) : null,
			'themes'    => $themes ? array(
				'total' => (int) $themes['total'],
				'list'  => self::software_list( array_merge( $themes['active'] ? array( $themes['active'] ) : array(), $themes['others'] ), 'stylesheet' ),
			) : null,
			'backup'    => self::safely( array( 'ADVDW_Backup', 'summary' ) ),
			'errors'    => (array) self::safely( array( __CLASS__, 'errors_summary' ) ) + array(
				'display_errors' => $debug ? (bool) $debug['display_errors'] : null,
				'debug'          => $debug ? (bool) $debug['WP_DEBUG'] : null,
			),
			'health'    => self::safely( array( __CLASS__, 'health_summary' ) ),
			'ssl'       => is_array( $domain ) && ! empty( $domain['ssl']['to'] ) ? array(
				'valid_to' => (int) $domain['ssl']['to'],
				'trusted'  => ! empty( $domain['ssl']['trusted'] ),
			) : null,
			'domain'    => array(
				'expires' => is_array( $domain ) && ! empty( $domain['rdap']['expires'] ) ? (int) $domain['rdap']['expires'] : null,
			),
			'email'     => self::safely( array( __CLASS__, 'email_summary' ) ),
			'server'    => $server ? array(
				'php_secure'      => (bool) $server['php_secure'],
				'disk_free_ratio' => $server['disk_free'] && $server['disk_total'] ? round( $server['disk_free'] / $server['disk_total'], 3 ) : null,
			) : null,
		);
	}

	/**
	 * Name, slug and version of each plugin or theme, at most 200.
	 *
	 * @param array  $items    Plugins or themes as ADVDW_Data lists them.
	 * @param string $slug_key Key holding the slug.
	 * @return array[]
	 */
	public static function software_list( $items, $slug_key ) {
		$out = array();
		foreach ( array_slice( (array) $items, 0, 200 ) as $item ) {
			$out[] = array(
				'slug'    => (string) $item[ $slug_key ],
				'name'    => (string) $item['name'],
				'version' => (string) $item['version'],
				'active'  => ! empty( $item['active'] ),
				'update'  => ! empty( $item['update']['version'] ) ? (string) $item['update']['version'] : null,
			);
		}
		return $out;
	}

	/** PHP status as the System Overview shows it. */
	public static function php_summary() {
		$state = ADVDW_Dashboard::php_state();
		return array(
			'status'  => $state['status'],
			'summary' => $state['summary'],
		);
	}

	/** @return array */
	public static function errors_summary() {
		$log = ADVDW_Error_Log::summary( 0 );
		return array(
			'day'         => (int) $log['day'],
			'counts'      => array_map( 'intval', $log['counts'] ),
			// When the newest fatal error was logged, so the dashboard can tell
			// whether an update it just installed broke something.
			'last_fatal'  => (int) $log['last_fatal'],
			'log_exposed' => ADVDW_Error_Log::is_exposed(),
		);
	}

	/** Site Health results plus this plugin's own checks. */
	public static function health_summary() {
		$counts = array(
			'good'        => 0,
			'recommended' => 0,
			'critical'    => 0,
		);
		$health = ADVDW_Data::health();
		$site   = $health['site_health'];
		if ( is_array( $site ) && isset( $site['counts'] ) ) {
			foreach ( $counts as $status => $count ) {
				$counts[ $status ] += isset( $site['counts'][ $status ] ) ? (int) $site['counts'][ $status ] : 0;
			}
		}
		foreach ( $health['checks'] as $check ) {
			if ( isset( $counts[ $check['status'] ] ) ) {
				++$counts[ $check['status'] ];
			}
		}
		$counts['checked'] = is_array( $site ) && ! empty( $site['fetched'] ) ? (int) $site['fetched'] : null;
		return $counts;
	}

	/** @return array */
	public static function email_summary() {
		$cutoff   = time() - WEEK_IN_SECONDS;
		$failures = array_filter(
			ADVDW_Mail::failures(),
			function ( $failure ) use ( $cutoff ) {
				return isset( $failure['time'] ) && $failure['time'] >= $cutoff;
			}
		);
		$mail = ADVDW_Mail::detect();
		$auth = ! empty( $mail['from_domain'] ) ? ADVDW_DNS::email_auth( $mail['from_domain'] ) : null;
		$last = (int) get_option( ADVDW_Mail::SUCCESS_OPTION, 0 );

		return array(
			'provider'     => ! empty( $mail['primary']['name'] ) ? (string) $mail['primary']['name'] : null,
			'config_error' => ! empty( $mail['config']['errors'] ),
			'failures_7d'  => count( $failures ),
			'last_success' => $last ? $last : null,
			'spf'          => isset( $auth['spf']['status'] ) ? $auth['spf']['status'] : null,
			'dkim'         => isset( $auth['dkim']['status'] ) ? $auth['dkim']['status'] : null,
			'dmarc'        => isset( $auth['dmarc']['status'] ) ? $auth['dmarc']['status'] : null,
		);
	}

	/* ------------------------------------------------------------------
	 * Full detail
	 * ------------------------------------------------------------------ */

	/** @return string[] Section names. */
	public static function sections() {
		return array( 'core', 'plugins', 'themes', 'content', 'server', 'database', 'domain', 'email', 'errors', 'health', 'debug' );
	}

	/**
	 * @param string[] $sections   Sections wanted (all if empty).
	 * @param array    $connection The connection making the request.
	 * @return array
	 */
	public static function detail( $sections, $connection ) {
		ADVDW_Data::load_admin_includes();

		$sections = $sections ? array_values( array_intersect( self::sections(), $sections ) ) : self::sections();
		$out      = array(
			'schema'    => self::SCHEMA,
			'generated' => time(),
			'sections'  => array(),
		);

		foreach ( $sections as $section ) {
			$out['sections'][ $section ] = self::safely(
				function () use ( $section, $connection ) {
					return self::section( $section, $connection );
				}
			);
		}
		return $out;
	}

	private static function section( $section, $connection ) {
		switch ( $section ) {
			case 'core':
				return ADVDW_Data::core();
			case 'plugins':
				return ADVDW_Data::plugins();
			case 'themes':
				return ADVDW_Data::themes();
			case 'content':
				// Content counts depend on capabilities, so run as the administrator who approved the connection.
				return self::as_user( (int) $connection['created_by'], array( 'ADVDW_Data', 'content' ) );
			case 'server':
				$server = ADVDW_Data::server();
				$php    = ADVDW_Dashboard::php_state();
				$server['php_state'] = array(
					'status'  => $php['status'],
					'summary' => $php['summary'],
					'notes'   => $php['notes'],
				);
				return $server;
			case 'database':
				// Connection details aren't needed remotely.
				return array_diff_key( ADVDW_Data::database(), array_flip( array( 'name', 'host', 'user', 'prefix' ) ) );
			case 'domain':
				return ADVDW_DNS::domain_details();
			case 'email':
				$mail = ADVDW_Mail::detect();
				return array(
					'sender'       => $mail,
					'failures'     => ADVDW_Mail::failures(),
					'last_success' => (int) get_option( ADVDW_Mail::SUCCESS_OPTION, 0 ),
					'auth'         => ! empty( $mail['from_domain'] ) ? ADVDW_DNS::email_auth( $mail['from_domain'] ) : null,
				);
			case 'errors':
				$info = ADVDW_Error_Log::info();
				if ( $info ) {
					unset( $info['path'] );
				}
				return array(
					'summary' => ADVDW_Error_Log::summary( 20 ),
					'log'     => $info,
					'exposed' => ADVDW_Error_Log::is_exposed(),
				);
			case 'health':
				return ADVDW_Data::health();
			case 'debug':
				return ADVDW_Data::debug();
		}
		return null;
	}

	/**
	 * Runs a collector as a given user, then restores the anonymous request.
	 * Skipped if that user no longer exists or is no longer an administrator.
	 *
	 * @param int      $user_id  User ID.
	 * @param callable $callback Collector.
	 * @return mixed|null
	 */
	private static function as_user( $user_id, $callback ) {
		if ( ! $user_id || ! user_can( $user_id, 'manage_options' ) ) {
			return null;
		}
		$previous = get_current_user_id();
		wp_set_current_user( $user_id );
		try {
			return call_user_func( $callback );
		} finally {
			wp_set_current_user( $previous );
		}
	}
}
