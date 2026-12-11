<?php
/**
 * Connections to Advanced Dashboard Dashboard (ADD), a self-hosted hub that
 * shows many sites running this plugin in one place.
 *
 * Nothing is sent anywhere until an administrator approves a connection.
 * The protocol is described in docs/connection-protocol.md.
 *
 * @package AdvancedDashboardWidgets
 */

defined( 'ABSPATH' ) || exit;

class ADVDW_Connections {

	const OPTION     = 'advdw_connections';
	const LOG_OPTION = 'advdw_connection_log';
	const LOG_SIZE   = 100;

	/** Hub-started pairing: approved code, waiting for the hub to exchange it. */
	const CODE_TTL = 5 * MINUTE_IN_SECONDS;

	/** Site-started pairing: waiting for the user to approve on the hub. */
	const START_TTL = 15 * MINUTE_IN_SECONDS;

	public static function init() {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_post_advdw_connect_approve', array( __CLASS__, 'handle_approve' ) );
		add_action( 'admin_post_advdw_connect_start', array( __CLASS__, 'handle_start' ) );
		add_action( 'admin_post_advdw_connect_return', array( __CLASS__, 'handle_return' ) );
		add_action( 'admin_post_advdw_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'admin_post_advdw_connection_access', array( __CLASS__, 'handle_access' ) );
	}

	/**
	 * Whether connections can be used on this site. Turn them off entirely
	 * with define( 'ADVDW_DISABLE_CONNECTIONS', true ) or the
	 * 'advdw_connections_enabled' filter.
	 *
	 * @return bool
	 */
	public static function enabled() {
		if ( defined( 'ADVDW_DISABLE_CONNECTIONS' ) && ADVDW_DISABLE_CONNECTIONS ) {
			return false;
		}
		return ADVDW_Crypto::available() && (bool) apply_filters( 'advdw_connections_enabled', true );
	}

	/**
	 * Plain HTTP is only allowed for local development.
	 *
	 * @return bool
	 */
	public static function allow_insecure() {
		$allow = ( defined( 'ADVDW_ALLOW_INSECURE_CONNECTIONS' ) && ADVDW_ALLOW_INSECURE_CONNECTIONS )
			|| in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
		return (bool) apply_filters( 'advdw_allow_insecure_connections', $allow );
	}

	/**
	 * Access levels the site can grant. New connections are read only;
	 * an administrator here can also let a dashboard install updates.
	 */
	public static function access_levels() {
		return array(
			'read'   => __( 'Read only', 'advanced-dashboard-widgets' ),
			'update' => __( 'Read and install updates', 'advanced-dashboard-widgets' ),
		);
	}

	/**
	 * Whether a user may let a dashboard install updates. Updates then run
	 * as that user, so they need the update capabilities themselves.
	 *
	 * @param int|null $user_id User (current user if null).
	 * @return bool
	 */
	public static function can_grant_updates( $user_id = null ) {
		$user_id = null === $user_id ? get_current_user_id() : (int) $user_id;
		if ( ! $user_id || ! user_can( $user_id, 'manage_options' ) ) {
			return false;
		}
		foreach ( array( 'update_plugins', 'update_themes', 'update_core', 'update_languages' ) as $cap ) {
			if ( user_can( $user_id, $cap ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Remote updates can be turned off for every connection with
	 * define( 'ADVDW_DISABLE_REMOTE_UPDATES', true ) or the
	 * 'advdw_remote_updates_enabled' filter.
	 *
	 * @return bool
	 */
	public static function updates_allowed() {
		if ( defined( 'ADVDW_DISABLE_REMOTE_UPDATES' ) && ADVDW_DISABLE_REMOTE_UPDATES ) {
			return false;
		}
		if ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) {
			return false;
		}
		return (bool) apply_filters( 'advdw_remote_updates_enabled', true );
	}

	/** The admin's choice of whether dashboards connected from now on may install updates. */
	const UPDATES_DEFAULT_OPTION = 'advdw_connect_allow_updates';

	/**
	 * Whether "allow updates" starts ticked when connecting a dashboard.
	 * It is only a default: each connection is still approved on its own.
	 *
	 * @return bool
	 */
	public static function default_allows_updates() {
		return (bool) get_option( self::UPDATES_DEFAULT_OPTION, false ) && self::updates_allowed() && self::can_grant_updates();
	}

	/**
	 * Whether every connected dashboard may install updates now (false if
	 * there are none).
	 *
	 * @return bool
	 */
	public static function all_allow_updates() {
		$all = self::all();
		if ( ! $all ) {
			return false;
		}
		foreach ( $all as $connection ) {
			if ( 'update' !== self::effective_access( $connection ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Applies the welcome banner's "allow updates" choice: to every
	 * connected dashboard, and as the default for ones connected later.
	 * Granting needs a user who can install updates; they then run as them.
	 *
	 * @param bool $allow Allow or stop updates.
	 * @return int Connections changed.
	 */
	public static function apply_update_choice( $allow ) {
		if ( $allow && ( ! self::updates_allowed() || ! self::can_grant_updates() ) ) {
			return 0;
		}
		update_option( self::UPDATES_DEFAULT_OPTION, (bool) $allow, false );
		$changed = 0;
		foreach ( self::all() as $connection ) {
			$is_update = 'update' === self::effective_access( $connection );
			if ( $allow === $is_update ) {
				continue;
			}
			$connection['access']    = $allow ? 'update' : 'read';
			$connection['update_by'] = $allow ? get_current_user_id() : 0;
			self::save( $connection );
			self::log( $allow ? 'access_update' : 'access_read', $connection['id'], $connection['hub_url'] );
			++$changed;
		}
		return $changed;
	}

	/**
	 * The access a connection actually has right now: 'update' only while
	 * remote updates are allowed and the user who granted it still can.
	 *
	 * @param array $connection Connection.
	 * @return string
	 */
	public static function effective_access( $connection ) {
		if ( isset( $connection['access'] ) && 'update' === $connection['access'] && self::updates_allowed()
			&& ! empty( $connection['update_by'] ) && self::can_grant_updates( (int) $connection['update_by'] ) ) {
			return 'update';
		}
		return 'read';
	}

	/* ------------------------------------------------------------------
	 * Storage
	 * ------------------------------------------------------------------ */

	/** @return array id => connection */
	public static function all() {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	/** @return array|null */
	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ $id ] ) && is_array( $all[ $id ] ) ? $all[ $id ] : null;
	}

	public static function save( $connection ) {
		$all                      = self::all();
		$all[ $connection['id'] ] = $connection;
		update_option( self::OPTION, $all, false );
	}

	public static function delete( $id ) {
		$all = self::all();
		unset( $all[ $id ] );
		update_option( self::OPTION, $all, false );
	}

	/** Records when the hub last made a request (at most once a minute). */
	public static function touch( $connection ) {
		if ( time() - (int) $connection['last_seen'] > MINUTE_IN_SECONDS ) {
			$connection['last_seen'] = time();
			self::save( $connection );
		}
	}

	/**
	 * A new connection with a fresh key pair. The secret key is stored
	 * encrypted (see ADVDW_Crypto::seal()).
	 *
	 * @param array  $hub    Hub details from fetch_hub().
	 * @param string $access Access level.
	 * @param int    $user   Approving user.
	 * @param string $id     Connection ID (generated if empty).
	 * @return array
	 */
	private static function create( $hub, $access, $user, $id = '' ) {
		$keys = ADVDW_Crypto::keypair();
		return array(
			'id'          => $id ? $id : wp_generate_uuid4(),
			'hub_url'     => $hub['url'],
			'hub_name'    => $hub['name'],
			'hub_key'     => $hub['public_key'],
			'site_public' => $keys['public'],
			'site_secret' => ADVDW_Crypto::seal( $keys['secret'] ),
			'access'      => $access,
			'update_by'   => 'update' === $access ? (int) $user : 0,
			'created'     => time(),
			'created_by'  => (int) $user,
			'last_seen'   => 0,
		);
	}

	/* ------------------------------------------------------------------
	 * Activity log
	 * ------------------------------------------------------------------ */

	public static function log( $event, $connection_id = '', $hub = '', $detail = '' ) {
		$log = get_option( self::LOG_OPTION, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift(
			$log,
			array(
				'time'  => time(),
				'event' => sanitize_key( $event ),
				'id'    => (string) $connection_id,
				'hub'   => (string) $hub,
				'user'   => get_current_user_id(),
				'detail' => mb_substr( sanitize_text_field( (string) $detail ), 0, 200 ),
			)
		);
		update_option( self::LOG_OPTION, array_slice( $log, 0, self::LOG_SIZE ), false );
	}

	private static function event_label( $event ) {
		$labels = array(
			'paired'           => __( 'Connected', 'advanced-dashboard-widgets' ),
			'pair_failed'      => __( 'Connection attempt failed', 'advanced-dashboard-widgets' ),
			'summary'          => __( 'Summary requested', 'advanced-dashboard-widgets' ),
			'detail'           => __( 'Full details requested', 'advanced-dashboard-widgets' ),
			'disconnected'     => __( 'Disconnected from this site', 'advanced-dashboard-widgets' ),
			'disconnected_hub' => __( 'Disconnected by the dashboard', 'advanced-dashboard-widgets' ),
			'rejected'         => __( 'Request rejected (invalid signature)', 'advanced-dashboard-widgets' ),
			'access_update'    => __( 'Allowed to install updates', 'advanced-dashboard-widgets' ),
			'access_read'      => __( 'Changed to read only', 'advanced-dashboard-widgets' ),
			'update_done'      => __( 'Update installed', 'advanced-dashboard-widgets' ),
			'update_failed'    => __( 'Update failed', 'advanced-dashboard-widgets' ),
			'update_refused'   => __( 'Update refused', 'advanced-dashboard-widgets' ),
			'login'            => __( 'Logged in from the dashboard', 'advanced-dashboard-widgets' ),
			'login_rejected'   => __( 'Login link rejected', 'advanced-dashboard-widgets' ),
			'login_on'         => __( 'One-click login turned on', 'advanced-dashboard-widgets' ),
			'login_off'        => __( 'One-click login turned off', 'advanced-dashboard-widgets' ),
		);
		return isset( $labels[ $event ] ) ? $labels[ $event ] : $event;
	}

	/* ------------------------------------------------------------------
	 * URLs and HTTP
	 * ------------------------------------------------------------------ */

	/**
	 * Normalise a hub or site address to scheme://host[:port][/path], or
	 * false if it isn't acceptable. A missing scheme means https.
	 *
	 * @param string $url Address.
	 * @return string|false
	 */
	public static function normalize_url( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return false;
		}
		if ( ! preg_match( '#^[a-z][a-z0-9+.-]*://#i', $url ) ) {
			$url = 'https://' . $url;
		}
		$parts = wp_parse_url( $url );
		if ( ! $parts || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$scheme = strtolower( $parts['scheme'] );
		if ( 'https' !== $scheme && ! ( 'http' === $scheme && self::allow_insecure() ) ) {
			return false;
		}
		$host = strtolower( $parts['host'] );
		if ( ! preg_match( '/^[a-z0-9.\-]+$|^\[[0-9a-f:.]+\]$/', $host ) ) {
			return false;
		}
		$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		$path = isset( $parts['path'] ) ? untrailingslashit( $parts['path'] ) : '';
		return $scheme . '://' . $host . $port . $path;
	}

	/**
	 * Normalizes an address a person typed or pasted into a site's root URL.
	 * Anything from a WordPress path onwards is dropped, so
	 * "example.com/wp-admin/plugins.php" becomes "https://example.com" and a
	 * site in a subfolder ("example.com/blog/wp-login.php") keeps its folder.
	 *
	 * @param string $input Typed address.
	 * @return string|false
	 */
	public static function site_root( $input ) {
		$url = self::normalize_url( $input );
		if ( ! $url ) {
			return false;
		}
		return (string) preg_replace( '#/(?:wp-admin|wp-login\.php|wp-json|wp-content|wp-includes|wp-signup\.php|wp-cron\.php|xmlrpc\.php|index\.php)(?:/.*)?$#i', '', $url );
	}

	/** @return string scheme://host[:port] of a URL, lower case. */
	public static function origin( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! $parts || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		return strtolower( $parts['scheme'] . '://' . $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
	}

	/** @return bool Whether $url is on the same origin as $base and allowed. */
	private static function same_origin( $url, $base ) {
		return '' !== self::origin( $base ) && self::origin( $url ) === self::origin( $base ) && false !== self::normalize_url( $url );
	}

	/** @return string REST URL that works whatever the permalink setting. */
	public static function rest_endpoint( $base, $route ) {
		return trailingslashit( $base ) . '?rest_route=' . $route;
	}

	/** @return string This site's host, used as the signature audience. */
	public static function audience() {
		return strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * HTTP request to a hub. Redirects are not followed, so a request can't
	 * be bounced to another server.
	 *
	 * @param string $method GET or POST.
	 * @param string $url    URL.
	 * @param array  $args   Extra wp_remote_request() arguments.
	 * @return array|WP_Error [ 'code' => int, 'body' => array|null ]
	 */
	public static function remote( $method, $url, $args = array() ) {
		$args = array_merge(
			array(
				'method'      => $method,
				'timeout'     => 15,
				'redirection' => 0,
				'headers'     => array(),
			),
			$args
		);
		$args['headers'] = array_merge( array( 'Accept' => 'application/json' ), $args['headers'] );

		if ( self::allow_insecure() ) {
			// Local development: local hostnames and self-signed certificates.
			$args['sslverify'] = false;
			$response          = wp_remote_request( $url, $args );
		} else {
			$response = wp_safe_remote_request( $url, $args );
		}
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'body' => is_array( $body ) ? $body : null,
		);
	}

	/**
	 * Fetches and checks a hub's public details.
	 *
	 * @param string $base Hub address (normalised).
	 * @return array|WP_Error { name, url, public_key, authorize_url, exchange_url }
	 */
	public static function fetch_hub( $base ) {
		$response = self::remote( 'GET', self::rest_endpoint( $base, '/add/v1/hub' ) );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'hub_unreachable' );
		}
		$hub = $response['body'];
		if ( 200 !== $response['code'] || ! is_array( $hub ) ) {
			return new WP_Error( 'not_a_hub' );
		}
		if ( ! isset( $hub['protocol'] ) || ADVDW_Crypto::PROTOCOL !== (int) $hub['protocol'] ) {
			return new WP_Error( 'protocol' );
		}
		$url = isset( $hub['url'] ) ? self::normalize_url( $hub['url'] ) : false;
		if ( $url !== $base
			|| empty( $hub['public_key'] ) || ! ADVDW_Crypto::is_public_key( $hub['public_key'] )
			|| empty( $hub['authorize_url'] ) || ! self::same_origin( $hub['authorize_url'], $base )
			|| empty( $hub['exchange_url'] ) || ! self::same_origin( $hub['exchange_url'], $base ) ) {
			return new WP_Error( 'not_a_hub' );
		}
		$name = isset( $hub['name'] ) ? sanitize_text_field( (string) $hub['name'] ) : '';
		return array(
			'name'          => '' !== $name ? mb_substr( $name, 0, 100 ) : wp_parse_url( $base, PHP_URL_HOST ),
			'url'           => $base,
			'public_key'    => $hub['public_key'],
			'authorize_url' => esc_url_raw( $hub['authorize_url'] ),
			'exchange_url'  => esc_url_raw( $hub['exchange_url'] ),
		);
	}

	/**
	 * Redirect to a hub page. The host is added to the allowed redirect
	 * hosts for this one redirect.
	 *
	 * @param string $url URL on the hub.
	 */
	private static function redirect_to_hub( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		add_filter(
			'allowed_redirect_hosts',
			function ( $hosts ) use ( $host ) {
				$hosts[] = $host;
				return $hosts;
			}
		);
		wp_safe_redirect( $url );
		exit;
	}

	/** Back to the settings page with a message code. */
	private static function redirect_to_settings( $message, $error = '' ) {
		$args = array( 'advdw_msg' => $message );
		if ( $error ) {
			$args['advdw_err'] = $error;
		}
		wp_safe_redirect( add_query_arg( $args, ADVDW_Settings::url() ) . '#advdw-connections' );
		exit;
	}

	private static function is_token( $value, $min = 16, $max = 128 ) {
		return is_string( $value ) && strlen( $value ) >= $min && strlen( $value ) <= $max && ! preg_match( '/[^A-Za-z0-9\-_]/', $value );
	}

	/* ------------------------------------------------------------------
	 * Pairing started from the dashboard (ADD)
	 * ------------------------------------------------------------------ */

	public static function is_connect_screen() {
		return isset( $_GET['advdw-connect'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only decides which screen to show.
	}

	/**
	 * Reads and checks the pairing request parameters.
	 *
	 * @param array $source $_GET or $_POST.
	 * @return array|WP_Error
	 */
	private static function connect_params( $source ) {
		$get = function ( $key ) use ( $source ) {
			return isset( $source[ $key ] ) && is_string( $source[ $key ] ) ? sanitize_text_field( wp_unslash( $source[ $key ] ) ) : '';
		};
		$hub       = self::normalize_url( $get( 'hub' ) );
		$state     = $get( 'state' );
		$challenge = $get( 'challenge' );
		$return    = isset( $source['return'] ) && is_string( $source['return'] ) ? esc_url_raw( wp_unslash( $source['return'] ) ) : '';

		if ( ! $hub ) {
			return new WP_Error( $get( 'hub' ) && 0 === stripos( $get( 'hub' ), 'http://' ) ? 'insecure' : 'invalid' );
		}
		if ( ! self::is_token( $state ) || ! self::is_token( $challenge, 43, 43 ) || ! $return || ! self::same_origin( $return, $hub ) ) {
			return new WP_Error( 'invalid' );
		}
		return compact( 'hub', 'state', 'challenge', 'return' );
	}

	/** The approval screen, shown instead of the settings page. */
	public static function render_connect_screen() {
		$params = self::enabled() ? self::connect_params( $_GET ) : new WP_Error( 'disabled' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen; approval is a separate nonce-checked POST.
		$hub    = is_wp_error( $params ) ? $params : self::fetch_hub( $params['hub'] );
		?>
		<div class="wrap advdw-connect">
			<h1><?php esc_html_e( 'Connect to Advanced Dashboard Dashboard', 'advanced-dashboard-widgets' ); ?></h1>
			<?php if ( is_wp_error( $hub ) ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( self::error_message( $hub->get_error_code() ) ); ?></p></div>
				<p><a href="<?php echo esc_url( ADVDW_Settings::url() ); ?>"><?php esc_html_e( 'Go to Dashboard Widgets settings', 'advanced-dashboard-widgets' ); ?></a></p>
			<?php else : ?>
				<div class="card" style="max-width:560px">
					<p><?php esc_html_e( 'This dashboard is asking to connect to this site:', 'advanced-dashboard-widgets' ); ?></p>
					<p style="font-size:1.3em;margin:.5em 0">
						<strong><?php echo esc_html( $hub['name'] ); ?></strong><br>
						<code><?php echo esc_html( wp_parse_url( $hub['url'], PHP_URL_HOST ) ); ?></code>
					</p>
					<p><?php esc_html_e( 'Only approve this if you set up this dashboard or trust whoever runs it. Check the address above carefully.', 'advanced-dashboard-widgets' ); ?></p>
					<h2><?php esc_html_e( 'If you approve, the dashboard can:', 'advanced-dashboard-widgets' ); ?></h2>
					<ul style="list-style:disc;padding-left:1.5em">
						<li><?php esc_html_e( 'See a summary of this site: versions, update counts, error counts, health check results, SSL, domain and email status, and the admin email address.', 'advanced-dashboard-widgets' ); ?></li>
						<li><?php esc_html_e( 'Show the same full details as these dashboard widgets when someone opens this site in the dashboard. Details are fetched on request and are not stored by the dashboard.', 'advanced-dashboard-widgets' ); ?></li>
					</ul>
					<h2><?php esc_html_e( 'It can\'t:', 'advanced-dashboard-widgets' ); ?></h2>
					<ul style="list-style:disc;padding-left:1.5em">
						<li><?php esc_html_e( 'Log in, see any passwords, or change settings or content.', 'advanced-dashboard-widgets' ); ?></li>
						<li><?php esc_html_e( 'Install updates, unless you tick the box below.', 'advanced-dashboard-widgets' ); ?></li>
					</ul>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="advdw_connect_approve">
						<?php wp_nonce_field( 'advdw_connect' ); ?>
						<?php foreach ( array( 'hub', 'state', 'challenge', 'return' ) as $key ) : ?>
							<input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $params[ $key ] ); ?>">
						<?php endforeach; ?>
						<?php if ( self::updates_allowed() && self::can_grant_updates() ) : ?>
							<p>
								<label>
									<input type="checkbox" name="allow_updates" value="1" <?php checked( self::default_allows_updates() ); ?>>
									<?php esc_html_e( 'Also allow this dashboard to install updates', 'advanced-dashboard-widgets' ); ?>
								</label>
								<br><span class="description"><?php esc_html_e( 'Only updates WordPress.org already offers this site (WordPress, plugins, themes and translations), installed as you. Nothing else can be installed. You can turn this off at any time.', 'advanced-dashboard-widgets' ); ?></span>
							</p>
						<?php else : ?>
							<p><?php esc_html_e( 'Access level:', 'advanced-dashboard-widgets' ); ?> <strong><?php echo esc_html( self::access_levels()['read'] ); ?></strong></p>
						<?php endif; ?>
						<p>
							<button type="submit" name="decision" value="approve" class="button button-primary button-hero"><?php esc_html_e( 'Approve connection', 'advanced-dashboard-widgets' ); ?></button>
							<button type="submit" name="decision" value="cancel" class="button button-hero"><?php esc_html_e( 'Cancel', 'advanced-dashboard-widgets' ); ?></button>
						</p>
					</form>
					<p class="description"><?php esc_html_e( 'You can disconnect at any time under Settings → Dashboard Widgets.', 'advanced-dashboard-widgets' ); ?></p>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Approve or cancel on the approval screen. */
	public static function handle_approve() {
		check_admin_referer( 'advdw_connect' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'advanced-dashboard-widgets' ), 403 );
		}
		if ( ! self::enabled() ) {
			self::redirect_to_settings( 'error', 'disabled' );
		}
		$params = self::connect_params( $_POST );
		if ( is_wp_error( $params ) ) {
			self::redirect_to_settings( 'error', $params->get_error_code() );
		}

		$decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		if ( 'approve' !== $decision ) {
			self::redirect_to_hub( add_query_arg( array( 'error' => 'access_denied', 'state' => rawurlencode( $params['state'] ) ), $params['return'] ) );
		}

		// Fetch the hub's key again rather than trusting anything in the form.
		$hub = self::fetch_hub( $params['hub'] );
		if ( is_wp_error( $hub ) ) {
			self::redirect_to_settings( 'error', $hub->get_error_code() );
		}

		$access = ! empty( $_POST['allow_updates'] ) && self::updates_allowed() && self::can_grant_updates() ? 'update' : 'read';

		$code = ADVDW_Crypto::random( 32 );
		set_transient(
			'advdw_pc_' . ADVDW_Crypto::code_hash( $code ),
			array(
				'challenge' => $params['challenge'],
				'hub'       => $hub,
				'access'    => $access,
				'user'      => get_current_user_id(),
			),
			self::CODE_TTL
		);

		self::redirect_to_hub(
			add_query_arg(
				array(
					'code'  => rawurlencode( $code ),
					'state' => rawurlencode( $params['state'] ),
					'site'  => rawurlencode( home_url( '/' ) ),
				),
				$params['return']
			)
		);
	}

	/**
	 * The hub exchanges an approved code (REST: POST /advdw/v1/pair/exchange).
	 *
	 * @param array $params Request JSON.
	 * @return array|WP_Error Response body.
	 */
	public static function exchange_incoming( $params ) {
		$code     = isset( $params['code'] ) ? (string) $params['code'] : '';
		$verifier = isset( $params['code_verifier'] ) ? (string) $params['code_verifier'] : '';
		$hub_url  = isset( $params['hub_url'] ) ? self::normalize_url( $params['hub_url'] ) : false;

		if ( ! self::is_token( $code, 43, 43 ) ) {
			return new WP_Error( 'advdw_bad_code', 'Invalid code.', array( 'status' => 400 ) );
		}
		$key     = 'advdw_pc_' . ADVDW_Crypto::code_hash( $code );
		$pending = get_transient( $key );
		delete_transient( $key ); // Single use, even if the rest fails.

		if ( ! is_array( $pending ) || ! $hub_url || $hub_url !== $pending['hub']['url']
			|| ! self::is_token( $verifier, 43, 128 ) || ! hash_equals( $pending['challenge'], ADVDW_Crypto::challenge( $verifier ) ) ) {
			self::log( 'pair_failed', '', $hub_url ? $hub_url : '' );
			return new WP_Error( 'advdw_bad_code', 'Invalid or expired code.', array( 'status' => 400 ) );
		}

		$connection = self::create( $pending['hub'], $pending['access'], $pending['user'] );
		self::save( $connection );
		self::log( 'paired', $connection['id'], $connection['hub_url'] );
		if ( 'update' === $connection['access'] ) {
			self::log( 'access_update', $connection['id'], $connection['hub_url'] );
		}

		return self::site_details( $connection );
	}

	/** What the site tells the hub about itself when pairing. */
	private static function site_details( $connection ) {
		return array(
			'protocol'        => ADVDW_Crypto::PROTOCOL,
			'connection_id'   => $connection['id'],
			'site_url'        => home_url( '/' ),
			'site_name'       => get_bloginfo( 'name' ),
			'api'             => get_rest_url(),
			'site_public_key' => $connection['site_public'],
			'access'          => self::effective_access( $connection ),
			'adw_version'     => ADVDW_VERSION,
		);
	}

	/* ------------------------------------------------------------------
	 * Pairing started from this site
	 * ------------------------------------------------------------------ */

	public static function handle_start() {
		check_admin_referer( 'advdw_connect_start' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'advanced-dashboard-widgets' ), 403 );
		}
		if ( ! self::enabled() ) {
			self::redirect_to_settings( 'error', 'disabled' );
		}
		$input = isset( $_POST['hub'] ) ? sanitize_text_field( wp_unslash( $_POST['hub'] ) ) : '';
		$base  = self::site_root( $input );
		if ( ! $base ) {
			self::redirect_to_settings( 'error', 0 === stripos( $input, 'http://' ) ? 'insecure' : 'invalid' );
		}
		$hub = self::fetch_hub( $base );
		if ( is_wp_error( $hub ) ) {
			self::redirect_to_settings( 'error', $hub->get_error_code() );
		}

		$access   = ! empty( $_POST['allow_updates'] ) && self::updates_allowed() && self::can_grant_updates() ? 'update' : 'read';
		$state    = ADVDW_Crypto::random( 24 );
		$verifier = ADVDW_Crypto::random( 32 );
		set_transient(
			'advdw_ps_' . $state,
			array(
				'verifier' => $verifier,
				'hub'      => $hub,
				'access'   => $access,
				'user'     => get_current_user_id(),
			),
			self::START_TTL
		);

		self::redirect_to_hub(
			add_query_arg(
				array_map(
					'rawurlencode',
					array(
						'protocol'  => (string) ADVDW_Crypto::PROTOCOL,
						'site'      => home_url( '/' ),
						'site_name' => get_bloginfo( 'name' ),
						'state'     => $state,
						'challenge' => ADVDW_Crypto::challenge( $verifier ),
						'access'    => $access,
						'return'    => admin_url( 'admin-post.php?action=advdw_connect_return' ),
					)
				),
				$hub['authorize_url']
			)
		);
	}

	/**
	 * The hub sends the user back here after they approve (or cancel).
	 * The state value, tied to the user who started, stands in for a nonce.
	 */
	public static function handle_return() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'advanced-dashboard-widgets' ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Verified by the state value below.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable

		if ( ! self::is_token( $state ) ) {
			self::redirect_to_settings( 'error', 'expired' );
		}
		$pending = get_transient( 'advdw_ps_' . $state );
		delete_transient( 'advdw_ps_' . $state );
		if ( ! is_array( $pending ) || (int) $pending['user'] !== get_current_user_id() ) {
			self::redirect_to_settings( 'error', 'expired' );
		}
		if ( $error ) {
			self::redirect_to_settings( 'cancelled' );
		}
		if ( ! self::enabled() || ! self::is_token( $code, 43, 43 ) ) {
			self::redirect_to_settings( 'error', 'exchange_failed' );
		}

		// Save first, so the hub can verify the site with a signed request during the exchange.
		$hub        = $pending['hub'];
		$connection = self::create( $hub, $pending['access'], $pending['user'] );
		self::save( $connection );

		$body     = wp_json_encode( array_merge( self::site_details( $connection ), array( 'code' => $code, 'code_verifier' => $pending['verifier'] ) ) );
		$response = self::remote(
			'POST',
			$hub['exchange_url'],
			array(
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => $body,
				'timeout' => 30,
			)
		);

		$ok = ! is_wp_error( $response ) && 200 === $response['code'] && is_array( $response['body'] )
			&& isset( $response['body']['connection_id'], $response['body']['hub_public_key'] )
			&& $response['body']['connection_id'] === $connection['id']
			&& hash_equals( $hub['public_key'], (string) $response['body']['hub_public_key'] );

		if ( ! $ok ) {
			self::delete( $connection['id'] );
			self::log( 'pair_failed', $connection['id'], $hub['url'] );
			self::redirect_to_settings( 'error', 'exchange_failed' );
		}

		self::log( 'paired', $connection['id'], $hub['url'] );
		if ( 'update' === $connection['access'] ) {
			self::log( 'access_update', $connection['id'], $hub['url'] );
		}
		self::redirect_to_settings( 'connected' );
	}

	/* ------------------------------------------------------------------
	 * Disconnecting
	 * ------------------------------------------------------------------ */

	public static function handle_disconnect() {
		$id = isset( $_POST['connection'] ) ? sanitize_text_field( wp_unslash( $_POST['connection'] ) ) : '';
		check_admin_referer( 'advdw_disconnect_' . $id );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'advanced-dashboard-widgets' ), 403 );
		}
		$connection = self::get( $id );
		if ( $connection ) {
			self::delete( $id );
			self::log( 'disconnected', $id, $connection['hub_url'] );
			self::notify_hub_disconnected( $connection );
		}
		self::redirect_to_settings( 'disconnected' );
	}

	/** Turn a connection's update access on or off (settings page). */
	public static function handle_access() {
		$id = isset( $_POST['connection'] ) ? sanitize_text_field( wp_unslash( $_POST['connection'] ) ) : '';
		check_admin_referer( 'advdw_access_' . $id );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'advanced-dashboard-widgets' ), 403 );
		}
		$connection = self::get( $id );
		$access     = isset( $_POST['access'] ) ? sanitize_key( wp_unslash( $_POST['access'] ) ) : '';
		if ( ! $connection || ! in_array( $access, array( 'read', 'update' ), true ) ) {
			self::redirect_to_settings( 'error', 'invalid' );
		}
		if ( 'update' === $access && ( ! self::updates_allowed() || ! self::can_grant_updates() ) ) {
			self::redirect_to_settings( 'error', 'cant_grant' );
		}
		$connection['access']    = $access;
		$connection['update_by'] = 'update' === $access ? get_current_user_id() : 0;
		self::save( $connection );
		self::log( 'access_' . $access, $id, $connection['hub_url'] );
		self::redirect_to_settings( 'access_' . $access );
	}

	/** Lets the hub know straight away. Best effort: the hub also finds out on its next request. */
	private static function notify_hub_disconnected( $connection ) {
		$secret = ADVDW_Crypto::unseal( $connection['site_secret'] );
		if ( ! $secret ) {
			return;
		}
		$route = '/add/v1/site/disconnected';
		$body  = wp_json_encode( array( 'connection_id' => $connection['id'] ) );
		self::remote(
			'POST',
			self::rest_endpoint( $connection['hub_url'], $route ),
			array(
				'headers'  => array_merge(
					array( 'Content-Type' => 'application/json' ),
					ADVDW_Crypto::signed_headers( $secret, $connection['id'], 'POST', $route, array(), wp_parse_url( $connection['hub_url'], PHP_URL_HOST ), $body )
				),
				'body'     => $body,
				'timeout'  => 5,
				'blocking' => false,
			)
		);
	}

	/* ------------------------------------------------------------------
	 * Settings page section
	 * ------------------------------------------------------------------ */

	private static function error_message( $code ) {
		$messages = array(
			'disabled'        => __( 'Connections are turned off on this site, or this server doesn\'t support the encryption they need (libsodium).', 'advanced-dashboard-widgets' ),
			'insecure'        => __( 'The dashboard address must start with https://.', 'advanced-dashboard-widgets' ),
			'invalid'         => __( 'That connection request isn\'t valid. Start again from the dashboard.', 'advanced-dashboard-widgets' ),
			'hub_unreachable' => __( 'The dashboard couldn\'t be reached. Check the address and try again.', 'advanced-dashboard-widgets' ),
			'not_a_hub'       => __( 'No Advanced Dashboard Dashboard was found at that address.', 'advanced-dashboard-widgets' ),
			'protocol'        => __( 'That dashboard needs a different version of Advanced Dashboard Widgets. Update both and try again.', 'advanced-dashboard-widgets' ),
			'expired'         => __( 'The connection request expired or was started by someone else. Please start again.', 'advanced-dashboard-widgets' ),
			'exchange_failed' => __( 'The dashboard didn\'t complete the connection. Please try again.', 'advanced-dashboard-widgets' ),
			'cant_grant'      => __( 'Only an administrator who can install updates can allow a dashboard to install them, and remote updates must not be turned off on this site.', 'advanced-dashboard-widgets' ),
		);
		return isset( $messages[ $code ] ) ? $messages[ $code ] : $messages['invalid'];
	}

	/** Result of the last connection action, shown at the top of the settings page. */
	public static function render_messages() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Message codes only; nothing is changed.
		$msg = isset( $_GET['advdw_msg'] ) ? sanitize_key( wp_unslash( $_GET['advdw_msg'] ) ) : '';
		$err = isset( $_GET['advdw_err'] ) ? sanitize_key( wp_unslash( $_GET['advdw_err'] ) ) : '';
		// phpcs:enable
		$notices = array(
			'connected'    => array( 'success', __( 'Connected. This site now appears in your dashboard.', 'advanced-dashboard-widgets' ) ),
			'disconnected' => array( 'success', __( 'Disconnected. The dashboard can no longer request information from this site.', 'advanced-dashboard-widgets' ) ),
			'cancelled'    => array( 'info', __( 'The connection was cancelled.', 'advanced-dashboard-widgets' ) ),
			'access_update' => array( 'success', __( 'The dashboard can now install updates on this site. They run as you.', 'advanced-dashboard-widgets' ) ),
			'access_read'   => array( 'success', __( 'The dashboard is now read only.', 'advanced-dashboard-widgets' ) ),
			'error'        => array( 'error', self::error_message( $err ) ),
		);
		if ( isset( $notices[ $msg ] ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $notices[ $msg ][0] ), esc_html( $notices[ $msg ][1] ) );
		}
	}

	/**
	 * One-click login: off, or on as a chosen administrator.
	 *
	 * @param array $connection Connection.
	 */
	private static function render_login_setting( $connection ) {
		if ( ! ADVDW_Hub_Login::available() ) {
			return;
		}
		$login_user = ADVDW_Hub_Login::login_user( $connection );
		$as         = $login_user ? get_userdata( $login_user ) : null;
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:8px">
			<input type="hidden" name="action" value="advdw_connection_login">
			<input type="hidden" name="connection" value="<?php echo esc_attr( $connection['id'] ); ?>">
			<?php wp_nonce_field( 'advdw_login_' . $connection['id'] ); ?>
			<?php if ( $as ) : ?>
				<span class="description">
					<?php
					/* translators: %s: username */
					echo esc_html( sprintf( __( 'One-click login: on, as %s', 'advanced-dashboard-widgets' ), $as->user_login ) );
					?>
				</span><br>
				<input type="hidden" name="login_user" value="0">
				<button type="submit" class="button button-small"><?php esc_html_e( 'Turn off one-click login', 'advanced-dashboard-widgets' ); ?></button>
			<?php else : ?>
				<label for="advdw_login_<?php echo esc_attr( $connection['id'] ); ?>" class="description"><?php esc_html_e( 'One-click login from the dashboard, as:', 'advanced-dashboard-widgets' ); ?></label><br>
				<select name="login_user" id="advdw_login_<?php echo esc_attr( $connection['id'] ); ?>">
					<?php foreach ( ADVDW_Hub_Login::admin_users() as $admin ) : ?>
						<option value="<?php echo esc_attr( $admin->ID ); ?>" <?php selected( (int) $admin->ID, get_current_user_id() ); ?>><?php echo esc_html( $admin->user_login ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button button-small"><?php esc_html_e( 'Turn on', 'advanced-dashboard-widgets' ); ?></button>
				<?php if ( ! empty( $connection['login_user'] ) ) : ?>
					<br><span class="description"><?php esc_html_e( 'Paused: the chosen user is no longer an administrator.', 'advanced-dashboard-widgets' ); ?></span>
				<?php endif; ?>
			<?php endif; ?>
		</form>
		<?php
	}

	public static function render_settings_section() {
		$connections = self::all();
		$date_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<h2 id="advdw-connections"><?php esc_html_e( 'Connections', 'advanced-dashboard-widgets' ); ?></h2>
		<p><?php esc_html_e( 'Connect this site to an Advanced Dashboard Dashboard to see it alongside your other sites. A dashboard can only read information unless you allow it to install updates. Full details are fetched when someone views them and are not stored by the dashboard.', 'advanced-dashboard-widgets' ); ?></p>

		<?php if ( ! self::enabled() ) : ?>
			<div class="notice notice-warning inline"><p><?php echo esc_html( self::error_message( 'disabled' ) ); ?></p></div>
			<?php
			return;
		endif;
		?>

		<?php if ( $connections ) : ?>
			<table class="widefat striped" style="max-width:900px">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Dashboard', 'advanced-dashboard-widgets' ); ?></th>
						<th><?php esc_html_e( 'Access', 'advanced-dashboard-widgets' ); ?></th>
						<th><?php esc_html_e( 'Connected', 'advanced-dashboard-widgets' ); ?></th>
						<th><?php esc_html_e( 'Last request', 'advanced-dashboard-widgets' ); ?></th>
						<th></th>
					</tr>
				</thead>
				<tbody>
				<?php
				foreach ( $connections as $connection ) :
					$user   = get_userdata( (int) $connection['created_by'] );
					$levels = self::access_levels();
					?>
					<tr>
						<td><strong><?php echo esc_html( $connection['hub_name'] ); ?></strong><br><code><?php echo esc_html( wp_parse_url( $connection['hub_url'], PHP_URL_HOST ) ); ?></code></td>
						<td>
							<?php
							$effective = self::effective_access( $connection );
							echo esc_html( $levels[ $effective ] );
							if ( 'update' === $effective ) :
								$granter = get_userdata( (int) $connection['update_by'] );
								if ( $granter ) :
									?>
									<br><span class="description">
									<?php
									/* translators: %s: username */
									echo esc_html( sprintf( __( 'Updates run as %s', 'advanced-dashboard-widgets' ), $granter->user_login ) );
									?>
									</span>
									<?php
								endif;
							elseif ( 'update' === $connection['access'] ) :
								?>
								<br><span class="description"><?php esc_html_e( 'Update access is paused: the user who allowed it can no longer install updates, or remote updates are turned off.', 'advanced-dashboard-widgets' ); ?></span>
								<?php
							endif;
							$next = 'update' === $effective ? 'read' : 'update';
							if ( 'read' === $next || ( self::updates_allowed() && self::can_grant_updates() ) ) :
								?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:4px">
									<input type="hidden" name="action" value="advdw_connection_access">
									<input type="hidden" name="connection" value="<?php echo esc_attr( $connection['id'] ); ?>">
									<input type="hidden" name="access" value="<?php echo esc_attr( $next ); ?>">
									<?php wp_nonce_field( 'advdw_access_' . $connection['id'] ); ?>
									<button type="submit" class="button button-small"><?php echo 'update' === $next ? esc_html__( 'Allow updates', 'advanced-dashboard-widgets' ) : esc_html__( 'Make read only', 'advanced-dashboard-widgets' ); ?></button>
								</form>
							<?php endif; ?>
							<?php self::render_login_setting( $connection ); ?>
						</td>
						<td>
							<?php echo esc_html( wp_date( $date_format, (int) $connection['created'] ) ); ?>
							<?php if ( $user ) : ?>
								<br><span class="description">
								<?php
								/* translators: %s: username */
								echo esc_html( sprintf( __( 'by %s', 'advanced-dashboard-widgets' ), $user->user_login ) );
								?>
								</span>
							<?php endif; ?>
							<?php if ( ! ADVDW_Crypto::unseal( $connection['site_secret'] ) ) : ?>
								<br><span style="color:#b32d2e"><?php esc_html_e( 'Needs reconnecting (this site\'s security keys in wp-config.php have changed).', 'advanced-dashboard-widgets' ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo $connection['last_seen'] ? esc_html( wp_date( $date_format, (int) $connection['last_seen'] ) ) : '&mdash;'; ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="advdw_disconnect">
								<input type="hidden" name="connection" value="<?php echo esc_attr( $connection['id'] ); ?>">
								<?php wp_nonce_field( 'advdw_disconnect_' . $connection['id'] ); ?>
								<button type="submit" class="button button-link-delete"><?php esc_html_e( 'Disconnect', 'advanced-dashboard-widgets' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:1em">
			<input type="hidden" name="action" value="advdw_connect_start">
			<?php wp_nonce_field( 'advdw_connect_start' ); ?>
			<label for="advdw_hub_url"><strong><?php esc_html_e( 'Connect to a dashboard', 'advanced-dashboard-widgets' ); ?></strong></label><br>
			<input type="url" id="advdw_hub_url" name="hub" class="regular-text" placeholder="https://dashboard.example.com" required>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Connect', 'advanced-dashboard-widgets' ); ?></button>
			<?php if ( self::updates_allowed() && self::can_grant_updates() ) : ?>
				<br><label style="display:inline-block;margin-top:6px">
					<input type="checkbox" name="allow_updates" value="1" <?php checked( self::default_allows_updates() ); ?>>
					<?php esc_html_e( 'Also allow this dashboard to install updates', 'advanced-dashboard-widgets' ); ?>
				</label>
			<?php endif; ?>
			<p class="description"><?php esc_html_e( 'Enter your dashboard\'s address. You\'ll be taken there to log in and approve the connection, then brought back here.', 'advanced-dashboard-widgets' ); ?></p>
		</form>

		<?php
		$log = get_option( self::LOG_OPTION, array() );
		if ( is_array( $log ) && $log ) :
			?>
			<details style="margin-top:1.5em;max-width:900px">
				<summary><strong><?php esc_html_e( 'Connection activity', 'advanced-dashboard-widgets' ); ?></strong></summary>
				<table class="widefat striped" style="margin-top:.5em">
					<tbody>
					<?php foreach ( array_slice( $log, 0, 50 ) as $entry ) : ?>
						<tr>
							<td style="width:12em"><?php echo esc_html( wp_date( $date_format, (int) $entry['time'] ) ); ?></td>
							<td>
								<?php echo esc_html( self::event_label( $entry['event'] ) ); ?>
								<?php if ( ! empty( $entry['detail'] ) ) : ?>
									<br><span class="description"><?php echo esc_html( $entry['detail'] ); ?></span>
								<?php endif; ?>
							</td>
							<td><code><?php echo esc_html( $entry['hub'] ? wp_parse_url( $entry['hub'], PHP_URL_HOST ) : '' ); ?></code></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</details>
			<?php
		endif;
	}
}
