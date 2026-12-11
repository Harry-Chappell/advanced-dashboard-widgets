<?php
/**
 * One-click login from a connected dashboard.
 *
 * Off by default for every connection. A site administrator turns it on
 * and chooses which administrator account the dashboard logs in as. The
 * dashboard then sends the person's browser here with a token it signed
 * with its pairing key: bound to this site, the connection, that WordPress
 * user and the dashboard user, valid for 60 seconds and usable once. No
 * password is stored or sent. Turning it off, disconnecting, or the chosen
 * user losing administrator rights stops it at once.
 *
 * @package AdvancedDashboardWidgets
 */

defined( 'ABSPATH' ) || exit;

class ADVDW_Hub_Login {

	/** How long a token is valid. */
	const TTL = 60;

	/** Token version prefix, part of what's signed. */
	const CONTEXT = "advdw-login-v1\n";

	public static function init() {
		add_action( 'admin_post_nopriv_advdw_hub_login', array( __CLASS__, 'handle_login' ) );
		add_action( 'admin_post_advdw_hub_login', array( __CLASS__, 'handle_login' ) );
		add_action( 'admin_post_advdw_connection_login', array( __CLASS__, 'handle_setting' ) );
	}

	/**
	 * Whether one-click login can be used on this site at all. Turn it off for
	 * every connection with define( 'ADVDW_DISABLE_HUB_LOGIN', true ).
	 *
	 * @return bool
	 */
	public static function available() {
		return ADVDW_Connections::enabled() && ! ( defined( 'ADVDW_DISABLE_HUB_LOGIN' ) && ADVDW_DISABLE_HUB_LOGIN );
	}

	/**
	 * The user a connection may log in as, or 0 when login is off or the
	 * chosen user is no longer an administrator.
	 *
	 * @param array $connection Connection.
	 * @return int
	 */
	public static function login_user( $connection ) {
		$user_id = isset( $connection['login_user'] ) ? (int) $connection['login_user'] : 0;
		if ( ! $user_id || ! self::available() || ! self::is_admin_user( $user_id ) ) {
			return 0;
		}
		return $user_id;
	}

	private static function is_admin_user( $user_id ) {
		$user = get_userdata( $user_id );
		return $user && user_can( $user, 'manage_options' );
	}

	/** Administrators who can be chosen. */
	public static function admin_users() {
		return get_users(
			array(
				'capability' => 'manage_options',
				'fields'     => array( 'ID', 'user_login', 'display_name' ),
				'number'     => 100,
			)
		);
	}

	/** Settings → Connections: turn login on (choosing the user) or off. */
	public static function handle_setting() {
		$id = isset( $_POST['connection'] ) ? sanitize_text_field( wp_unslash( $_POST['connection'] ) ) : '';
		check_admin_referer( 'advdw_login_' . $id );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'advanced-dashboard-widgets' ), 403 );
		}
		$connection = ADVDW_Connections::get( $id );
		$user_id    = isset( $_POST['login_user'] ) ? absint( $_POST['login_user'] ) : 0;
		$back       = admin_url( 'options-general.php?page=advanced-dashboard-widgets#advdw-connections' );
		if ( ! $connection || ( $user_id && ( ! self::available() || ! self::is_admin_user( $user_id ) ) ) ) {
			wp_safe_redirect( $back );
			exit;
		}
		$connection['login_user'] = $user_id;
		$connection['login_by']   = $user_id ? get_current_user_id() : 0;
		ADVDW_Connections::save( $connection );
		ADVDW_Connections::log( $user_id ? 'login_on' : 'login_off', $id, $connection['hub_url'], $user_id ? get_userdata( $user_id )->user_login : '' );
		wp_safe_redirect( $back );
		exit;
	}

	/* ------------------------------------------------------------------
	 * Tokens
	 * ------------------------------------------------------------------ */

	/**
	 * Builds a token (the dashboard does this; here for tests and symmetry).
	 *
	 * @param array  $payload    c, u, a, h, n, e, j.
	 * @param string $secret_key Signer's secret key.
	 * @return string
	 */
	public static function make_token( $payload, $secret_key ) {
		$body = ADVDW_Crypto::b64url_encode( wp_json_encode( $payload ) );
		return $body . '.' . ADVDW_Crypto::sign( self::CONTEXT . $body, $secret_key );
	}

	/**
	 * Checks a token.
	 *
	 * @param string $token Token.
	 * @return array|WP_Error { connection, user_id, hub_user }
	 */
	public static function verify( $token ) {
		$fail = new WP_Error( 'advdw_login_invalid', __( 'This login link isn\'t valid. Open WP Admin from the dashboard again.', 'advanced-dashboard-widgets' ) );
		if ( ! self::available() || ! preg_match( '/^([A-Za-z0-9_\-]{20,1000})\.([A-Za-z0-9_\-]{80,100})$/', (string) $token, $m ) ) {
			return $fail;
		}
		$payload = json_decode( (string) ADVDW_Crypto::b64url_decode( $m[1] ), true );
		if ( ! is_array( $payload ) || ! isset( $payload['c'], $payload['u'], $payload['a'], $payload['e'], $payload['j'] ) ) {
			return $fail;
		}
		$connection = ADVDW_Connections::get( (string) $payload['c'] );
		if ( ! $connection || ! ADVDW_Crypto::verify( self::CONTEXT . $m[1], $m[2], $connection['hub_key'] ) ) {
			return $fail;
		}
		// Signed for this site, not replayed from another.
		if ( ADVDW_Connections::audience() !== strtolower( (string) $payload['a'] ) ) {
			return $fail;
		}
		$expires = (int) $payload['e'];
		if ( $expires < time() || $expires > time() + self::TTL + 30 ) {
			return new WP_Error( 'advdw_login_expired', __( 'This login link has expired. Open WP Admin from the dashboard again.', 'advanced-dashboard-widgets' ) );
		}
		$user_id = self::login_user( $connection );
		if ( ! $user_id || (int) $payload['u'] !== $user_id ) {
			return new WP_Error( 'advdw_login_off', __( 'One-click login from the dashboard is turned off on this site.', 'advanced-dashboard-widgets' ) );
		}
		if ( ! preg_match( '/^[A-Za-z0-9_\-]{16,64}$/', (string) $payload['j'] ) ) {
			return $fail;
		}
		$used = 'advdw_hl_' . md5( $connection['id'] . '|' . $payload['j'] );
		if ( get_transient( $used ) ) {
			return new WP_Error( 'advdw_login_used', __( 'This login link has already been used. Open WP Admin from the dashboard again.', 'advanced-dashboard-widgets' ) );
		}
		set_transient( $used, 1, 2 * self::TTL + 60 );
		return array(
			'connection' => $connection,
			'user_id'    => $user_id,
			'hub_user'   => mb_substr( sanitize_text_field( (string) ( $payload['n'] ?? '' ) ), 0, 100 ),
		);
	}

	/** admin-post.php?action=advdw_hub_login&token=… */
	public static function handle_login() {
		nocache_headers();
		$token  = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The signed token is the check.
		$result = self::verify( $token );
		if ( is_wp_error( $result ) ) {
			if ( 'advdw_login_invalid' === $result->get_error_code() ) {
				ADVDW_Connections::log( 'login_rejected', '', '', $result->get_error_message() );
			}
			wp_die( esc_html( $result->get_error_message() ), esc_html__( 'Login link', 'advanced-dashboard-widgets' ), array( 'response' => 403 ) );
		}
		$user = get_userdata( $result['user_id'] );
		wp_clear_auth_cookie();
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, false, is_ssl() );
		// Not 'wp_login': the dashboard already confirmed the person with 2FA or a
		// passkey, and a site-side 2FA prompt would break the one-click flow.
		do_action( 'advdw_hub_login', $user, $result['connection'], $result['hub_user'] );
		ADVDW_Connections::log(
			'login',
			$result['connection']['id'],
			$result['connection']['hub_url'],
			/* translators: 1: dashboard user's name, 2: WordPress username */
			sprintf( __( '%1$s logged in as %2$s', 'advanced-dashboard-widgets' ), $result['hub_user'] ? $result['hub_user'] : __( 'Someone', 'advanced-dashboard-widgets' ), $user->user_login )
		);
		wp_safe_redirect( admin_url() );
		exit;
	}
}
