<?php
/**
 * REST endpoints used by Advanced Dashboard Dashboard (namespace advdw/v1).
 *
 * Only /hello and /pair/exchange are reachable without a signature; the
 * exchange needs a one-time code an administrator approved. Everything
 * else needs a request signed by a connected dashboard, and /update also
 * needs a connection an administrator here allowed to install updates.
 *
 * @package AdvancedDashboardWidgets
 */

defined( 'ABSPATH' ) || exit;

class ADVDW_Rest {

	const NS = 'advdw/v1';

	/**
	 * The connection that signed the current request.
	 *
	 * @var array|null
	 */
	private static $connection = null;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		if ( ! ADVDW_Connections::enabled() ) {
			return;
		}

		register_rest_route(
			self::NS,
			'/hello',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'hello' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/pair/exchange',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'exchange' ),
				'permission_callback' => '__return_true', // Protected by the one-time code and PKCE verifier.
			)
		);
		register_rest_route(
			self::NS,
			'/summary',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'summary' ),
				'permission_callback' => array( __CLASS__, 'verify_signature' ),
			)
		);
		register_rest_route(
			self::NS,
			'/detail',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'detail' ),
				'permission_callback' => array( __CLASS__, 'verify_signature' ),
				'args'                => array(
					'sections' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/update',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'update' ),
				'permission_callback' => array( __CLASS__, 'verify_signature' ), // Update access is checked in ADVDW_Remote_Update::run().
			)
		);
		register_rest_route(
			self::NS,
			'/disconnect',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'disconnect' ),
				'permission_callback' => array( __CLASS__, 'verify_signature' ),
			)
		);
	}

	/** Responses that must never be cached by a page or proxy cache. */
	private static function respond( $data, $status = 200 ) {
		$response = new WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/* ------------------------------------------------------------------
	 * Signature check
	 * ------------------------------------------------------------------ */

	/**
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function verify_signature( $request ) {
		self::$connection = null;

		$key_id    = (string) $request->get_header( 'x_advdw_key_id' );
		$timestamp = (string) $request->get_header( 'x_advdw_timestamp' );
		$nonce     = (string) $request->get_header( 'x_advdw_nonce' );
		$signature = (string) $request->get_header( 'x_advdw_signature' );

		$connection = $key_id ? ADVDW_Connections::get( $key_id ) : null;
		if ( ! $connection ) {
			return new WP_Error( 'advdw_unknown_key', 'Unknown connection.', array( 'status' => 401 ) );
		}
		if ( ! ctype_digit( $timestamp ) || abs( time() - (int) $timestamp ) > ADVDW_Crypto::WINDOW ) {
			return new WP_Error( 'advdw_stale', 'Request timestamp is outside the allowed window.', array( 'status' => 401 ) );
		}
		if ( strlen( $nonce ) < 16 || strlen( $nonce ) > 64 || preg_match( '/[^A-Za-z0-9\-_]/', $nonce ) ) {
			return new WP_Error( 'advdw_bad_signature', 'Invalid signature.', array( 'status' => 401 ) );
		}

		$canonical = ADVDW_Crypto::canonical(
			$request->get_method(),
			$request->get_route(),
			$request->get_query_params(),
			$key_id,
			ADVDW_Connections::audience(),
			(int) $timestamp,
			$nonce,
			$request->get_body()
		);
		if ( ! ADVDW_Crypto::verify( $canonical, $signature, $connection['hub_key'] ) ) {
			self::log_rejection( $connection );
			return new WP_Error( 'advdw_bad_signature', 'Invalid signature.', array( 'status' => 401 ) );
		}

		// Nonces are only recorded once the signature is valid, so they can't be used to fill the cache.
		$seen = 'advdw_rn_' . md5( $key_id . '|' . $nonce );
		if ( get_transient( $seen ) ) {
			return new WP_Error( 'advdw_replay', 'Request already used.', array( 'status' => 401 ) );
		}
		set_transient( $seen, 1, 2 * ADVDW_Crypto::WINDOW );

		self::$connection = $connection;
		ADVDW_Connections::touch( $connection );
		return true;
	}

	/** Logs rejected requests, at most once every 10 minutes per connection. */
	private static function log_rejection( $connection ) {
		$key = 'advdw_rj_' . md5( $connection['id'] );
		if ( ! get_transient( $key ) ) {
			set_transient( $key, 1, 10 * MINUTE_IN_SECONDS );
			ADVDW_Connections::log( 'rejected', $connection['id'], $connection['hub_url'] );
		}
	}

	/* ------------------------------------------------------------------
	 * Endpoints
	 * ------------------------------------------------------------------ */

	public static function hello() {
		return self::respond(
			array(
				'plugin'      => 'advanced-dashboard-widgets',
				'version'     => ADVDW_VERSION,
				'protocol'    => ADVDW_Crypto::PROTOCOL,
				'home'        => home_url( '/' ),
				'connect_url' => admin_url( 'options-general.php?page=' . ADVDW_Settings::PAGE ),
			)
		);
	}

	/** @param WP_REST_Request $request Request. */
	public static function exchange( $request ) {
		$params = $request->get_json_params();
		$result = ADVDW_Connections::exchange_incoming( is_array( $params ) ? $params : array() );
		return is_wp_error( $result ) ? $result : self::respond( $result );
	}

	public static function summary() {
		ADVDW_Connections::log( 'summary', self::$connection['id'], self::$connection['hub_url'] );
		return self::respond( array_merge( ADVDW_Report::summary(), array( 'access' => ADVDW_Connections::effective_access( self::$connection ), 'login' => self::login_info() ) ) );
	}

	/** @param WP_REST_Request $request Request. */
	public static function detail( $request ) {
		$sections = array_filter( array_map( 'trim', explode( ',', (string) $request->get_param( 'sections' ) ) ) );
		ADVDW_Connections::log( 'detail', self::$connection['id'], self::$connection['hub_url'] );
		return self::respond( array_merge( ADVDW_Report::detail( $sections, self::$connection ), array( 'access' => ADVDW_Connections::effective_access( self::$connection ), 'login' => self::login_info() ) ) );
	}

	/**
	 * Installs one offered update (POST /update, body {type, item}).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function update( $request ) {
		$params = $request->get_json_params();
		$params = is_array( $params ) ? $params : array();
		$result = ADVDW_Remote_Update::run(
			self::$connection,
			isset( $params['type'] ) && is_string( $params['type'] ) ? $params['type'] : '',
			isset( $params['item'] ) && is_string( $params['item'] ) ? $params['item'] : ''
		);
		return is_wp_error( $result ) ? $result : self::respond( $result );
	}

	public static function disconnect() {
		ADVDW_Connections::delete( self::$connection['id'] );
		ADVDW_Connections::log( 'disconnected_hub', self::$connection['id'], self::$connection['hub_url'] );
		return self::respond( array( 'disconnected' => true ) );
	}

	/**
	 * One-click login for this connection: the WordPress user ID the dashboard
	 * may sign tokens for, or null when it's off.
	 *
	 * @return array|null { user, login_url }
	 */
	private static function login_info() {
		$user_id = ADVDW_Hub_Login::login_user( self::$connection );
		return $user_id ? array(
			'user'      => $user_id,
			'login_url' => admin_url( 'admin-post.php?action=advdw_hub_login' ),
		) : null;
	}
}
