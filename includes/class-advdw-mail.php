<?php
/**
 * Email delivery: which plugin handles wp_mail(), its configuration,
 * recent failures, and sending a diagnostic test email.
 *
 * @package AdvancedDashboardWidgets
 */

defined( 'ABSPATH' ) || exit;

class ADVDW_Mail {

	const FAILURES_OPTION = 'advdw_mail_failures';
	const SUCCESS_OPTION  = 'advdw_mail_last_success';

	/**
	 * Known email/SMTP plugins: basename => label.
	 *
	 * @var array
	 */
	private static $known = array(
		'wp-mail-smtp/wp_mail_smtp.php'                              => 'WP Mail SMTP',
		'wp-mail-smtp-pro/wp_mail_smtp.php'                          => 'WP Mail SMTP Pro',
		'fluent-smtp/fluent-smtp.php'                                => 'FluentSMTP',
		'post-smtp/postman-smtp.php'                                 => 'Post SMTP',
		'easy-wp-smtp/easy-wp-smtp.php'                              => 'Easy WP SMTP',
		'wp-smtp/wp-smtp.php'                                        => 'WP SMTP',
		'smtp-mailer/main.php'                                       => 'SMTP Mailer',
		'gmail-smtp/main.php'                                        => 'Gmail SMTP',
		'wp-ses/wp-ses.php'                                          => 'WP Offload SES Lite',
		'wp-offload-ses/wp-offload-ses.php'                          => 'WP Offload SES',
		'mailgun/mailgun.php'                                        => 'Mailgun',
		'postmark-approved-wordpress-plugin/postmark.php'            => 'Postmark',
		'sendgrid-email-delivery-simplified/wpsendgrid.php'          => 'SendGrid',
		'mailin/sendinblue.php'                                      => 'Brevo (Sendinblue)',
		'sparkpost/wordpress-sparkpost.php'                          => 'SparkPost',
		'smtp2go/smtp2go-wordpress-plugin.php'                       => 'SMTP2GO',
		'suremails/suremails.php'                                    => 'SureMail',
		'site-mailer/site-mailer.php'                                => 'Site Mailer',
		'mailersend-official-smtp-integration/mailersend.php'        => 'MailerSend',
		'wp-mail-bank/wp-mail-bank.php'                              => 'Mail Bank',
	);

	public static function init() {
		add_action( 'wp_mail_failed', array( __CLASS__, 'record_failure' ) );
		add_action( 'wp_mail_succeeded', array( __CLASS__, 'record_success' ) );
	}

	/* ------------------------------------------------------------------
	 * Logging
	 * ------------------------------------------------------------------ */

	/**
	 * @param WP_Error $error Error from wp_mail().
	 */
	public static function record_failure( $error ) {
		$data     = $error->get_error_data();
		$failures = (array) get_option( self::FAILURES_OPTION, array() );

		array_unshift(
			$failures,
			array(
				'time'    => time(),
				'message' => wp_strip_all_tags( $error->get_error_message() ),
				'to'      => isset( $data['to'] ) ? implode( ', ', (array) $data['to'] ) : '',
				'subject' => isset( $data['subject'] ) ? wp_strip_all_tags( $data['subject'] ) : '',
			)
		);

		update_option( self::FAILURES_OPTION, array_slice( $failures, 0, 10 ), false );
	}

	public static function record_success() {
		// Throttle DB writes on busy sites: only store once every 5 minutes.
		$last = (int) get_option( self::SUCCESS_OPTION, 0 );
		if ( time() - $last > 5 * MINUTE_IN_SECONDS ) {
			update_option( self::SUCCESS_OPTION, time(), false );
		}
	}

	public static function failures() {
		return (array) get_option( self::FAILURES_OPTION, array() );
	}

	/* ------------------------------------------------------------------
	 * Detection
	 * ------------------------------------------------------------------ */

	/**
	 * Works out who is really sending WordPress email.
	 *
	 * @return array
	 */
	public static function detect() {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$handlers = array();
		$notes    = array();

		// 1. A plugin replaced wp_mail() entirely (it's a pluggable function).
		$override = null;
		try {
			$ref  = new ReflectionFunction( 'wp_mail' );
			$file = wp_normalize_path( $ref->getFileName() );
			if ( false === strpos( $file, wp_normalize_path( ABSPATH . WPINC ) ) ) {
				$override = self::owner_from_file( $file );
			}
		} catch ( ReflectionException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
		}
		if ( $override ) {
			$handlers[ $override['name'] ] = array_merge( $override, array( 'how' => __( 'replaces wp_mail()', 'advanced-dashboard-widgets' ) ) );
		}

		// 2. Hooks that intercept (pre_wp_mail) or reconfigure (phpmailer_init) sending.
		foreach ( array(
			'pre_wp_mail'    => __( 'sends via its own API', 'advanced-dashboard-widgets' ),
			'phpmailer_init' => 'configures PHPMailer',
		) as $hook => $how ) {
			foreach ( self::hook_owners( $hook ) as $owner ) {
				if ( ! isset( $handlers[ $owner['name'] ] ) ) {
					$handlers[ $owner['name'] ] = array_merge( $owner, array( 'how' => $how ) );
				}
			}
		}

		// 3. Known plugins that are active (they may only hook in on send).
		foreach ( self::$known as $basename => $label ) {
			if ( is_plugin_active( $basename ) ) {
				$plugins = get_plugins();
				$name    = isset( $plugins[ $basename ] ) ? $plugins[ $basename ]['Name'] : $label;
				if ( ! isset( $handlers[ $name ] ) ) {
					$handlers[ $name ] = array(
						'name' => $name,
						'type' => 'plugin',
						'file' => $basename,
						'how'  => __( 'email plugin active', 'advanced-dashboard-widgets' ),
					);
				}
			}
		}

		/*
		 * The primary handler is a known email plugin, or failing that something that
		 * replaces wp_mail() / short-circuits it via pre_wp_mail. Plugins that merely
		 * tweak PHPMailer (e.g. Contact Form 7) don't count as the delivery method.
		 */
		$primary  = null;
		$delivers = array();
		foreach ( $handlers as $handler ) {
			$is_known = isset( $handler['file'] ) && isset( self::$known[ $handler['file'] ] );
			if ( $is_known && ! $primary ) {
				$primary = $handler;
			}
			if ( $is_known || 'configures PHPMailer' !== $handler['how'] || preg_match( '/smtp|mail/i', $handler['name'] ) ) {
				$delivers[] = $handler;
			}
		}
		if ( ! $primary && $delivers ) {
			$primary = $delivers[0];
		}

		$config = $primary && isset( $primary['file'] ) ? self::plugin_config( $primary['file'] ) : array();

		if ( ! $primary ) {
			$sendmail = ini_get( 'sendmail_path' );
			$config   = array(
				'mailer' => __( 'PHP mail()', 'advanced-dashboard-widgets' ),
				'host'   => $sendmail ? $sendmail : ini_get( 'SMTP' ) . ':' . ini_get( 'smtp_port' ),
			);
			$notes[]  = __( 'No SMTP or email-service plugin detected. WordPress is using PHP mail(), which is often rejected or sent to spam. An SMTP plugin with an authenticated mail service is strongly recommended.', 'advanced-dashboard-widgets' );
		}

		if ( count( $delivers ) > 1 ) {
			$notes[] = __( 'More than one plugin is modifying outgoing email. If you see problems, check they aren\'t conflicting.', 'advanced-dashboard-widgets' );
		}

		// From address after all filters have run.
		$site_host    = strtolower( (string) wp_parse_url( network_home_url(), PHP_URL_HOST ) );
		$default_from = 'wordpress@' . preg_replace( '/^www\./', '', $site_host );
		// Applying core's own filters to see the From address other plugins have set.
		$from      = apply_filters( 'wp_mail_from', $default_from ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$from_name = apply_filters( 'wp_mail_from_name', 'WordPress' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		if ( ! empty( $config['from'] ) ) {
			$from = $config['from'];
		}
		if ( ! empty( $config['from_name'] ) ) {
			$from_name = $config['from_name'];
		}
		$from_domain = strtolower( (string) substr( strrchr( $from, '@' ), 1 ) );

		if ( $from_domain && ! ADVDW_DNS::is_local( $site_host ) && ADVDW_DNS::registrable( $from_domain ) !== ADVDW_DNS::registrable( $site_host ) ) {
			$notes[] = sprintf(
				/* translators: 1: from domain, 2: site domain */
				__( 'The From address uses %1$s but the site is on %2$s. That\'s fine if %1$s is set up to authorise your mail service.', 'advanced-dashboard-widgets' ),
				$from_domain,
				$site_host
			);
		}

		return array(
			'primary'      => $primary,
			'handlers'     => array_values( $handlers ),
			'config'       => $config,
			'from'         => $from,
			'from_name'    => $from_name,
			'from_domain'  => $from_domain,
			'admin_email'  => get_option( 'admin_email' ),
			'notes'        => $notes,
			'last_success' => (int) get_option( self::SUCCESS_OPTION, 0 ),
		);
	}

	/**
	 * Plugins/themes that have attached callbacks to a hook.
	 *
	 * @param string $hook Hook name.
	 * @return array
	 */
	private static function hook_owners( $hook ) {
		global $wp_filter;

		$owners = array();
		if ( empty( $wp_filter[ $hook ] ) ) {
			return $owners;
		}

		foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$file  = self::callback_file( $callback['function'] );
				$owner = $file ? self::owner_from_file( $file ) : null;
				if ( $owner && ! ( isset( $owner['file'] ) && plugin_basename( ADVDW_FILE ) === $owner['file'] ) ) {
					$owners[ $owner['name'] ] = $owner;
				}
			}
		}

		return $owners;
	}

	private static function callback_file( $callback ) {
		try {
			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) ) {
				$ref = new ReflectionMethod( $callback[0], $callback[1] );
			} elseif ( is_string( $callback ) || $callback instanceof Closure ) {
				$ref = new ReflectionFunction( $callback );
			} elseif ( is_object( $callback ) ) {
				$ref = new ReflectionMethod( $callback, '__invoke' );
			} else {
				return '';
			}
			return (string) $ref->getFileName();
		} catch ( ReflectionException $e ) {
			return '';
		}
	}

	/**
	 * Maps a PHP file to the plugin, mu-plugin or theme it belongs to.
	 *
	 * @param string $file Absolute path.
	 * @return array|null
	 */
	private static function owner_from_file( $file ) {
		$file       = wp_normalize_path( $file );
		$plugin_dir = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );
		$mu_dir     = trailingslashit( wp_normalize_path( WPMU_PLUGIN_DIR ) );
		$theme_dir  = trailingslashit( wp_normalize_path( get_theme_root() ) );

		if ( 0 === strpos( $file, $plugin_dir ) ) {
			$relative = substr( $file, strlen( $plugin_dir ) );
			$folder   = strtok( $relative, '/' );
			foreach ( get_plugins() as $basename => $plugin ) {
				if ( $basename === $relative || 0 === strpos( $basename, $folder . '/' ) ) {
					return array(
						'name' => $plugin['Name'],
						'type' => 'plugin',
						'file' => $basename,
					);
				}
			}
			return array(
				'name' => $folder,
				'type' => 'plugin',
			);
		}

		if ( 0 === strpos( $file, $mu_dir ) ) {
			return array(
				'name' => basename( $file ) . ' (must-use)',
				'type' => 'mu-plugin',
			);
		}

		if ( 0 === strpos( $file, $theme_dir ) ) {
			$slug  = strtok( substr( $file, strlen( $theme_dir ) ), '/' );
			$theme = wp_get_theme( $slug );
			return array(
				'name' => ( $theme->exists() ? $theme->get( 'Name' ) : $slug ) . ' (theme)',
				'type' => 'theme',
			);
		}

		return null;
	}

	/**
	 * Reads non-secret settings from popular SMTP plugins.
	 *
	 * @param string $basename Plugin basename.
	 * @return array mailer, host, port, encryption, auth, from, from_name, errors[], settings_url
	 */
	private static function plugin_config( $basename ) {
		$config = array( 'errors' => array() );
		$dir    = dirname( $basename );

		if ( 0 === strpos( $dir, 'wp-mail-smtp' ) || 'easy-wp-smtp' === $dir ) {
			$option = 'easy-wp-smtp' === $dir ? get_option( 'easy_wp_smtp', array() ) : get_option( 'wp_mail_smtp', array() );
			$mail   = isset( $option['mail'] ) ? $option['mail'] : array();
			$mailer = isset( $mail['mailer'] ) ? $mail['mailer'] : '';
			$smtp   = isset( $option[ $mailer ] ) ? $option[ $mailer ] : ( isset( $option['smtp'] ) ? $option['smtp'] : array() );

			// Constants in wp-config.php override stored settings.
			if ( defined( 'WPMS_ON' ) && WPMS_ON ) {
				$mailer = defined( 'WPMS_MAILER' ) ? WPMS_MAILER : $mailer;
				if ( defined( 'WPMS_SMTP_HOST' ) ) {
					$smtp['host'] = WPMS_SMTP_HOST;
				}
				if ( defined( 'WPMS_SMTP_PORT' ) ) {
					$smtp['port'] = WPMS_SMTP_PORT;
				}
			}

			$config['mailer']     = $mailer ? ucwords( str_replace( array( '_', '-' ), ' ', $mailer ) ) : '';
			$config['host']       = isset( $smtp['host'] ) ? $smtp['host'] : '';
			$config['port']       = isset( $smtp['port'] ) ? $smtp['port'] : '';
			$config['encryption'] = isset( $smtp['encryption'] ) ? strtoupper( $smtp['encryption'] ) : '';
			$config['auth']       = ! empty( $smtp['auth'] );
			$config['from']       = ! empty( $mail['from_email_force'] ) && ! empty( $mail['from_email'] ) ? $mail['from_email'] : '';
			$config['from_name']  = ! empty( $mail['from_name_force'] ) && ! empty( $mail['from_name'] ) ? $mail['from_name'] : '';

			$debug = get_option( 'wp_mail_smtp_debug', array() );
			foreach ( array_slice( (array) $debug, -3 ) as $entry ) {
				$config['errors'][] = is_array( $entry ) ? wp_strip_all_tags( implode( ' ', array_map( 'strval', array_filter( $entry, 'is_scalar' ) ) ) ) : wp_strip_all_tags( (string) $entry );
			}
			$config['settings_url'] = admin_url( 'easy-wp-smtp' === $dir ? 'admin.php?page=easy-wp-smtp' : 'admin.php?page=wp-mail-smtp' );
		} elseif ( 'fluent-smtp' === $dir ) {
			$option      = get_option( 'fluentmail-settings', array() );
			$connections = isset( $option['connections'] ) ? (array) $option['connections'] : array();
			$default     = isset( $option['misc']['default_connection'] ) ? $option['misc']['default_connection'] : key( $connections );
			$conn        = isset( $connections[ $default ]['provider_settings'] ) ? $connections[ $default ]['provider_settings'] : array();

			$config['mailer']     = isset( $conn['provider'] ) ? ucwords( str_replace( '_', ' ', $conn['provider'] ) ) : '';
			$config['host']       = isset( $conn['host'] ) ? $conn['host'] : '';
			$config['port']       = isset( $conn['port'] ) ? $conn['port'] : '';
			$config['encryption'] = isset( $conn['encryption'] ) ? strtoupper( $conn['encryption'] ) : '';
			$config['auth']       = isset( $conn['auth'] ) && 'yes' === $conn['auth'];
			$config['from']       = isset( $conn['sender_email'] ) && ! empty( $conn['force_from_email'] ) && 'yes' === $conn['force_from_email'] ? $conn['sender_email'] : '';
			$config['from_name']  = isset( $conn['sender_name'] ) && ! empty( $conn['force_from_name'] ) && 'yes' === $conn['force_from_name'] ? $conn['sender_name'] : '';
			$config['settings_url'] = admin_url( 'options-general.php?page=fluent-mail#/connections' );
			if ( count( $connections ) > 1 ) {
				/* translators: %d: count */
				$config['extra'] = sprintf( __( '%d connections configured', 'advanced-dashboard-widgets' ), count( $connections ) );
			}

			global $wpdb;
			$table = $wpdb->prefix . 'fsmpt_email_logs';
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Reads FluentSMTP's own log table; the table name is the site prefix plus a fixed string.
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
				$failed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'failed' AND created_at > %s", gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS ) ) );
				if ( $failed ) {
					/* translators: %d: count */
					$config['errors'][] = sprintf( _n( 'FluentSMTP logged %d failed email in the last 7 days.', 'FluentSMTP logged %d failed emails in the last 7 days.', $failed, 'advanced-dashboard-widgets' ), $failed );
				}
			}
			// phpcs:enable
		} elseif ( 'post-smtp' === $dir ) {
			$option = get_option( 'postman_options', array() );

			$config['mailer']       = isset( $option['transport_type'] ) ? ucwords( str_replace( '_', ' ', $option['transport_type'] ) ) : '';
			$config['host']         = isset( $option['hostname'] ) ? $option['hostname'] : '';
			$config['port']         = isset( $option['port'] ) ? $option['port'] : '';
			$config['encryption']   = isset( $option['enc_type'] ) ? strtoupper( $option['enc_type'] ) : '';
			$config['auth']         = isset( $option['auth_type'] ) && 'none' !== $option['auth_type'];
			$config['from']         = isset( $option['sender_email'] ) ? $option['sender_email'] : '';
			$config['from_name']    = isset( $option['sender_name'] ) ? $option['sender_name'] : '';
			$config['settings_url'] = admin_url( 'admin.php?page=postman' );
		} else {
			$config['settings_url'] = '';
		}

		$config['errors'] = array_values( array_filter( $config['errors'] ) );
		return $config;
	}

	/* ------------------------------------------------------------------
	 * Test email
	 * ------------------------------------------------------------------ */

	/**
	 * Sends a test message and captures everything useful about the attempt.
	 *
	 * @param string $to Recipient.
	 * @return array
	 */
	public static function send_test( $to ) {
		global $phpmailer;

		$transcript = array();
		$errors     = array();
		$transport  = array();

		$capture = function ( $mailer ) use ( &$transcript, &$transport ) {
			$transport = array(
				'mailer' => $mailer->Mailer,
				'host'   => $mailer->Host,
				'port'   => $mailer->Port,
				'secure' => $mailer->SMTPSecure,
				'auth'   => $mailer->SMTPAuth,
			);
			if ( 'smtp' === $mailer->Mailer ) {
				$mailer->SMTPDebug   = 3; // Connection + client/server conversation.
				$mailer->Debugoutput = function ( $line ) use ( &$transcript ) {
					$transcript[] = rtrim( $line );
				};
			}
		};

		$fail = function ( $error ) use ( &$errors ) {
			$errors[] = $error->get_error_message();
		};

		add_action( 'phpmailer_init', $capture, PHP_INT_MAX );
		add_action( 'wp_mail_failed', $fail );

		$detect  = self::detect();
		$handler = $detect['primary'] ? $detect['primary']['name'] : __( 'WordPress default (PHP mail)', 'advanced-dashboard-widgets' );
		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$time    = wp_date( 'Y-m-d H:i:s T' );

		$body  = '<p>' . esc_html__( 'This is a test email from the Advanced Dashboard Widgets plugin. If you are reading this, email delivery is working.', 'advanced-dashboard-widgets' ) . '</p>';
		$body .= '<table cellpadding="4" style="border-collapse:collapse;font-family:sans-serif;font-size:13px">';
		foreach ( array(
			__( 'Site', 'advanced-dashboard-widgets' )       => home_url(),
			__( 'Sent', 'advanced-dashboard-widgets' )       => $time,
			__( 'Handled by', 'advanced-dashboard-widgets' ) => $handler,
			__( 'From', 'advanced-dashboard-widgets' )       => $detect['from'],
			__( 'Server', 'advanced-dashboard-widgets' )     => function_exists( 'gethostname' ) ? gethostname() : '',
		) as $label => $value ) {
			$body .= '<tr><th align="left">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		$body .= '</table>';

		$start = microtime( true );
		$sent  = wp_mail(
			$to,
			/* translators: 1: site name, 2: time */
			sprintf( __( '[%1$s] Test email — %2$s', 'advanced-dashboard-widgets' ), $site, $time ),
			$body,
			array( 'Content-Type: text/html; charset=UTF-8' )
		);
		$duration = microtime( true ) - $start;

		remove_action( 'phpmailer_init', $capture, PHP_INT_MAX );
		remove_action( 'wp_mail_failed', $fail );

		if ( ! $sent && ! $errors && $phpmailer && ! empty( $phpmailer->ErrorInfo ) ) {
			$errors[] = $phpmailer->ErrorInfo;
		}

		return array(
			'sent'       => (bool) $sent,
			'to'         => $to,
			'duration'   => $duration,
			'handler'    => $handler,
			'transport'  => $transport,
			'errors'     => array_values( array_unique( array_map( 'wp_strip_all_tags', $errors ) ) ),
			'transcript' => self::redact( $transcript ),
			'bypassed'   => ! $transport, // phpmailer_init never ran → plugin used its own API.
		);
	}

	/**
	 * Strips credentials out of an SMTP transcript.
	 *
	 * @param string[] $lines Transcript lines.
	 * @return string[]
	 */
	private static function redact( $lines ) {
		$out       = array();
		$redacting = false;

		foreach ( $lines as $line ) {
			if ( preg_match( '/CLIENT -> SERVER:\s*AUTH\s+(PLAIN|LOGIN|XOAUTH2|CRAM-MD5)(\s+\S+)?/i', $line, $m ) ) {
				$out[]     = preg_replace( '/(AUTH\s+\S+)\s+\S+/i', '$1 [redacted]', $line );
				$redacting = true;
				continue;
			}
			if ( $redacting && preg_match( '/CLIENT -> SERVER:\s*\S+\s*$/', $line ) && ! preg_match( '/CLIENT -> SERVER:\s*(MAIL|RCPT|DATA|QUIT|EHLO|HELO|RSET|NOOP)\b/i', $line ) ) {
				$out[] = preg_replace( '/(CLIENT -> SERVER:\s*).*/', '$1[redacted]', $line );
				continue;
			}
			if ( preg_match( '/SERVER -> CLIENT:\s*235\b/', $line ) || preg_match( '/SERVER -> CLIENT:\s*5\d\d\b/', $line ) ) {
				$redacting = false;
			}
			// Don't echo the message headers/body back — only SMTP commands.
			if ( preg_match( '/CLIENT -> SERVER:\s*(.*)$/', $line, $m ) && ! preg_match( '/^(MAIL|RCPT|DATA|QUIT|EHLO|HELO|RSET|NOOP|STARTTLS|AUTH)\b|^\.$/i', trim( $m[1] ) ) ) {
				continue;
			}
			$out[] = $line;
		}

		return array_slice( $out, 0, 200 );
	}
}
