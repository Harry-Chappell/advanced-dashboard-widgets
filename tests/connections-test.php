<?php
/**
 * Standalone tests for the connection security code (no WordPress needed).
 * Run: php tests/connections-test.php
 *
 * Minimal WordPress stubs below; excluded from the plugin zip by .distignore.
 *
 * @package AdvancedDashboardWidgets
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );
define( 'ADVDW_VERSION', '1.1.0' );

$GLOBALS['opts'] = array();
$GLOBALS['trans'] = array();
$GLOBALS['env'] = 'production';
$GLOBALS['salt'] = 'salt-one';

class WP_Error {
	private $code;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; }
	public function get_error_code() { return $this->code; }
}
class WP_REST_Response {
	public $data;
	public function __construct( $data, $status = 200 ) { $this->data = $data; }
	public function header( $k, $v ) {}
}
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function __( $s ) { return $s; }
function wp_salt( $s ) { return $GLOBALS['salt']; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function untrailingslashit( $s ) { return rtrim( $s, '/\\' ); }
function trailingslashit( $s ) { return untrailingslashit( $s ) . '/'; }
function apply_filters( $h, $v ) { return $v; }
function wp_get_environment_type() { return $GLOBALS['env']; }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function get_transient( $k ) { return isset( $GLOBALS['trans'][ $k ] ) ? $GLOBALS['trans'][ $k ] : false; }
function set_transient( $k, $v, $t = 0 ) { $GLOBALS['trans'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['trans'][ $k ] ); return true; }
function wp_generate_uuid4() { return sprintf( '%04x%04x-%04x-4%03x-a%03x-%04x%04x%04x', mt_rand( 0, 65535 ), mt_rand( 0, 65535 ), mt_rand( 0, 65535 ), mt_rand( 0, 4095 ), mt_rand( 0, 4095 ), mt_rand( 0, 65535 ), mt_rand( 0, 65535 ), mt_rand( 0, 65535 ) ); }
function get_current_user_id() { return 1; }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $k ) ); }
function home_url( $p = '' ) { return 'https://client.example.com' . $p; }
function get_bloginfo( $k ) { return 'Client Site'; }
function get_rest_url() { return 'https://client.example.com/wp-json/'; }
function sanitize_text_field( $s ) { return trim( $s ); }
function esc_url_raw( $s ) { return $s; }
function wp_unslash( $s ) { return $s; }
function wp_json_encode( $x ) { return json_encode( $x ); }
// Users: 1 = admin who can update, 2 = admin who can't install updates, 3 = editor.
$GLOBALS['caps'] = array(
	1 => array( 'manage_options', 'update_plugins', 'update_themes', 'update_core', 'update_languages' ),
	2 => array( 'manage_options' ),
	3 => array( 'edit_posts' ),
);
function user_can( $u, $cap ) { return isset( $GLOBALS['caps'][ $u ] ) && in_array( $cap, $GLOBALS['caps'][ $u ], true ); }

require __DIR__ . '/../includes/class-advdw-crypto.php';
require __DIR__ . '/../includes/class-advdw-connections.php';
require __DIR__ . '/../includes/class-advdw-rest.php';
require __DIR__ . '/../includes/class-advdw-remote-update.php';

$pass = 0;
$fail = 0;
function check( $name, $cond ) {
	global $pass, $fail;
	if ( $cond ) { $pass++; } else { $fail++; echo "FAIL: $name\n"; }
}

/* ---------- Encoding ---------- */
$bin = random_bytes( 40 );
check( 'b64url round trip', ADVDW_Crypto::b64url_decode( ADVDW_Crypto::b64url_encode( $bin ) ) === $bin );
check( 'b64url has no + / =', ! preg_match( '#[+/=]#', ADVDW_Crypto::b64url_encode( str_repeat( "\xff", 31 ) ) ) );
check( 'b64url rejects bad chars', '' === ADVDW_Crypto::b64url_decode( 'abc+def' ) );
check( 'PKCE challenge is 43 chars', 43 === strlen( ADVDW_Crypto::challenge( ADVDW_Crypto::random( 32 ) ) ) );
check( 'random(32) is 43 chars', 43 === strlen( ADVDW_Crypto::random( 32 ) ) );

/* ---------- Signatures ---------- */
$hub  = ADVDW_Crypto::keypair();
$evil = ADVDW_Crypto::keypair();
check( 'public key detected', ADVDW_Crypto::is_public_key( $hub['public'] ) );
check( 'secret key is not a public key', ! ADVDW_Crypto::is_public_key( $hub['secret'] ) );
$sig = ADVDW_Crypto::sign( 'hello', $hub['secret'] );
check( 'verify good', ADVDW_Crypto::verify( 'hello', $sig, $hub['public'] ) );
check( 'verify tampered message', ! ADVDW_Crypto::verify( 'hellO', $sig, $hub['public'] ) );
check( 'verify wrong key', ! ADVDW_Crypto::verify( 'hello', $sig, $evil['public'] ) );
check( 'verify garbage signature', ! ADVDW_Crypto::verify( 'hello', 'abc', $hub['public'] ) );
check( 'verify empty signature', ! ADVDW_Crypto::verify( 'hello', '', $hub['public'] ) );

$c1 = ADVDW_Crypto::canonical( 'get', '/advdw/v1/detail', array( 'b' => '2', 'a' => '1', 'rest_route' => '/x' ), 'id', 'Client.Example.com', 100, 'n', '' );
$c2 = ADVDW_Crypto::canonical( 'GET', 'advdw/v1/detail', array( 'a' => '1', 'b' => '2' ), 'id', 'client.example.com', 100, 'n', '' );
check( 'canonical ignores query order, rest_route, case', $c1 === $c2 );
check( 'canonical differs by audience', $c2 !== ADVDW_Crypto::canonical( 'GET', '/advdw/v1/detail', array( 'a' => '1', 'b' => '2' ), 'id', 'other.example.com', 100, 'n', '' ) );
check( 'canonical differs by body', $c2 !== ADVDW_Crypto::canonical( 'GET', '/advdw/v1/detail', array( 'a' => '1', 'b' => '2' ), 'id', 'client.example.com', 100, 'n', 'x' ) );

/* ---------- Sealed secrets ---------- */
$sealed = ADVDW_Crypto::seal( $hub['secret'] );
check( 'unseal round trip', ADVDW_Crypto::unseal( $sealed ) === $hub['secret'] );
check( 'sealed differs each time', $sealed !== ADVDW_Crypto::seal( $hub['secret'] ) );
$GLOBALS['salt'] = 'salt-two';
check( 'unseal fails with changed salts', '' === ADVDW_Crypto::unseal( $sealed ) );
$GLOBALS['salt'] = 'salt-one';
check( 'unseal garbage', '' === ADVDW_Crypto::unseal( 'nonsense' ) );

/* ---------- URL validation ---------- */
check( 'adds https', 'https://add.example.com' === ADVDW_Connections::normalize_url( 'add.example.com' ) );
check( 'strips trailing slash, lowercases host', 'https://add.example.com/hub' === ADVDW_Connections::normalize_url( 'https://ADD.example.com/hub/' ) );
check( 'keeps port', 'https://add.example.com:8443' === ADVDW_Connections::normalize_url( 'https://add.example.com:8443/' ) );
check( 'rejects http in production', false === ADVDW_Connections::normalize_url( 'http://add.example.com' ) );
check( 'rejects credentials', false === ADVDW_Connections::normalize_url( 'https://u:p@add.example.com' ) );
check( 'rejects javascript:', false === ADVDW_Connections::normalize_url( 'javascript:alert(1)' ) );
check( 'rejects ftp', false === ADVDW_Connections::normalize_url( 'ftp://add.example.com' ) );
check( 'rejects empty', false === ADVDW_Connections::normalize_url( '' ) );
$GLOBALS['env'] = 'local';
check( 'allows http when local', 'http://add.local' === ADVDW_Connections::normalize_url( 'http://add.local' ) );
check( 'site_root strips /wp-admin/', 'http://agma.local' === ADVDW_Connections::site_root( 'http://agma.local/wp-admin/' ) );
check( 'site_root strips admin page and query', 'http://localhost:10059' === ADVDW_Connections::site_root( 'http://localhost:10059/wp-admin/plugins.php?x=1' ) );
check( 'site_root strips wp-login.php', 'https://example.com' === ADVDW_Connections::site_root( 'example.com/wp-login.php' ) );
check( 'site_root keeps a subfolder install', 'https://example.com/blog' === ADVDW_Connections::site_root( 'https://example.com/blog/wp-admin/' ) );
check( 'site_root strips wp-json', 'https://example.com' === ADVDW_Connections::site_root( 'https://example.com/wp-json/advdw/v1/hello' ) );
check( 'site_root leaves look-alike paths', 'https://example.com/wp-admins' === ADVDW_Connections::site_root( 'https://example.com/wp-admins' ) );
check( 'site_root still rejects bad input', false === ADVDW_Connections::site_root( 'javascript:alert(1)' ) );
$GLOBALS['env'] = 'production';

/* ---------- Hub-started pairing: code exchange ---------- */
$verifier = ADVDW_Crypto::random( 32 );
$hubinfo  = array( 'name' => 'Agency', 'url' => 'https://add.example.com', 'public_key' => $hub['public'], 'authorize_url' => '', 'exchange_url' => '' );
$make_code = function () use ( $verifier, $hubinfo ) {
	$code = ADVDW_Crypto::random( 32 );
	set_transient( 'advdw_pc_' . ADVDW_Crypto::code_hash( $code ), array( 'challenge' => ADVDW_Crypto::challenge( $verifier ), 'hub' => $hubinfo, 'access' => 'read', 'user' => 1 ), 300 );
	return $code;
};

$code = $make_code();
$r    = ADVDW_Connections::exchange_incoming( array( 'code' => $code, 'code_verifier' => ADVDW_Crypto::random( 32 ), 'hub_url' => 'https://add.example.com' ) );
check( 'wrong verifier rejected', is_wp_error( $r ) );
$r = ADVDW_Connections::exchange_incoming( array( 'code' => $code, 'code_verifier' => $verifier, 'hub_url' => 'https://add.example.com' ) );
check( 'code is single use even after a failed attempt', is_wp_error( $r ) );

$code = $make_code();
$r    = ADVDW_Connections::exchange_incoming( array( 'code' => $code, 'code_verifier' => $verifier, 'hub_url' => 'https://evil.example.com' ) );
check( 'wrong hub rejected', is_wp_error( $r ) );

check( 'malformed code rejected', is_wp_error( ADVDW_Connections::exchange_incoming( array( 'code' => 'short', 'code_verifier' => $verifier, 'hub_url' => 'https://add.example.com' ) ) ) );
check( 'unknown code rejected', is_wp_error( ADVDW_Connections::exchange_incoming( array( 'code' => ADVDW_Crypto::random( 32 ), 'code_verifier' => $verifier, 'hub_url' => 'https://add.example.com' ) ) ) );

$code = $make_code();
$r    = ADVDW_Connections::exchange_incoming( array( 'code' => $code, 'code_verifier' => $verifier, 'hub_url' => 'https://add.example.com' ) );
check( 'good exchange succeeds', is_array( $r ) && ! empty( $r['connection_id'] ) );
check( 'exchange returns site public key', is_array( $r ) && ADVDW_Crypto::is_public_key( $r['site_public_key'] ) );
check( 'exchange never returns the secret', is_array( $r ) && false === strpos( json_encode( $r ), 'secret' ) );
$conn = ADVDW_Connections::get( $r['connection_id'] );
check( 'connection saved with hub key', $conn && $conn['hub_key'] === $hub['public'] );
check( 'site secret stored sealed and usable', $conn && 64 === strlen( ADVDW_Crypto::b64url_decode( ADVDW_Crypto::unseal( $conn['site_secret'] ) ) ) );
check( 'pairing logged', 'paired' === get_option( 'advdw_connection_log' )[0]['event'] );
check( 'replayed code rejected', is_wp_error( ADVDW_Connections::exchange_incoming( array( 'code' => $code, 'code_verifier' => $verifier, 'hub_url' => 'https://add.example.com' ) ) ) );

/* ---------- Signed requests ---------- */
class FakeRequest {
	public $h, $m, $route, $q, $body;
	public function __construct( $h, $m, $route, $q, $body ) { $this->h = $h; $this->m = $m; $this->route = $route; $this->q = $q; $this->body = $body; }
	public function get_header( $k ) { $k = strtolower( str_replace( '_', '-', $k ) ); foreach ( $this->h as $n => $v ) { if ( strtolower( $n ) === $k ) { return $v; } } return null; }
	public function get_method() { return $this->m; }
	public function get_route() { return $this->route; }
	public function get_query_params() { return $this->q; }
	public function get_body() { return $this->body; }
}
$id    = $conn['id'];
$route = '/advdw/v1/detail';
$q     = array( 'sections' => 'core,plugins' );
$req   = function ( $secret, $audience = 'client.example.com', $key = null, $query = null, $method = 'GET' ) use ( $id, $route, $q ) {
	$headers = ADVDW_Crypto::signed_headers( $secret, $key ? $key : $id, $method, $route, $q, $audience, '' );
	return new FakeRequest( $headers, $method, $route, null === $query ? $q + array( 'rest_route' => $route ) : $query, '' );
};

$good = $req( $hub['secret'] );
check( 'valid signature accepted', true === ADVDW_Rest::verify_signature( $good ) );
$r = ADVDW_Rest::verify_signature( $good );
check( 'replayed request rejected', is_wp_error( $r ) && 'advdw_replay' === $r->get_error_code() );
$r = ADVDW_Rest::verify_signature( $req( $evil['secret'] ) );
check( 'signature from another key rejected', is_wp_error( $r ) && 'advdw_bad_signature' === $r->get_error_code() );
check( 'rejection logged', 'rejected' === get_option( 'advdw_connection_log' )[0]['event'] );
$r = ADVDW_Rest::verify_signature( $req( $hub['secret'], 'other-site.example.com' ) );
check( 'request signed for another site rejected', is_wp_error( $r ) && 'advdw_bad_signature' === $r->get_error_code() );
$r = ADVDW_Rest::verify_signature( $req( $hub['secret'], 'client.example.com', 'not-a-connection' ) );
check( 'unknown key id rejected', is_wp_error( $r ) && 'advdw_unknown_key' === $r->get_error_code() );
$r = ADVDW_Rest::verify_signature( $req( $hub['secret'], 'client.example.com', null, array( 'sections' => 'errors' ) ) );
check( 'tampered query rejected', is_wp_error( $r ) && 'advdw_bad_signature' === $r->get_error_code() );
$post = $req( $hub['secret'] );
$post->m = 'POST';
$r = ADVDW_Rest::verify_signature( $post );
check( 'method change rejected', is_wp_error( $r ) && 'advdw_bad_signature' === $r->get_error_code() );

$stale = $req( $hub['secret'] );
$stale->h['X-ADVDW-Timestamp'] = (string) ( time() - 400 );
$r = ADVDW_Rest::verify_signature( $stale );
check( 'stale timestamp rejected', is_wp_error( $r ) && 'advdw_stale' === $r->get_error_code() );

$nohead = new FakeRequest( array(), 'GET', $route, $q, '' );
check( 'unsigned request rejected', is_wp_error( ADVDW_Rest::verify_signature( $nohead ) ) );

ADVDW_Connections::delete( $id );
$r = ADVDW_Rest::verify_signature( $req( $hub['secret'] ) );
check( 'deleted connection rejected', is_wp_error( $r ) && 'advdw_unknown_key' === $r->get_error_code() );

/* ---------- Update access ---------- */
check( 'admin with update caps can grant', ADVDW_Connections::can_grant_updates( 1 ) );
check( 'admin without update caps cannot grant', ! ADVDW_Connections::can_grant_updates( 2 ) );
check( 'editor cannot grant', ! ADVDW_Connections::can_grant_updates( 3 ) );
check( 'nobody cannot grant', ! ADVDW_Connections::can_grant_updates( 0 ) );
$conn = array( 'id' => 'c1', 'hub_url' => 'https://add.example.com', 'access' => 'update', 'update_by' => 1 );
check( 'granted connection can update', 'update' === ADVDW_Connections::effective_access( $conn ) );
check( 'read connection is read', 'read' === ADVDW_Connections::effective_access( array_merge( $conn, array( 'access' => 'read' ) ) ) );
check( 'update without granter is read', 'read' === ADVDW_Connections::effective_access( array_merge( $conn, array( 'update_by' => 0 ) ) ) );
check( 'granter who lost caps pauses access', 'read' === ADVDW_Connections::effective_access( array_merge( $conn, array( 'update_by' => 2 ) ) ) );
check( 'old connection without update_by is read', 'read' === ADVDW_Connections::effective_access( array( 'id' => 'x', 'access' => 'read' ) ) );

$r = ADVDW_Remote_Update::run( array_merge( $conn, array( 'access' => 'read' ) ), 'plugin', 'akismet/akismet.php' );
check( 'read-only connection refused', is_wp_error( $r ) && 'advdw_no_update_access' === $r->get_error_code() );
check( 'refusal logged', 'update_refused' === get_option( 'advdw_connection_log' )[0]['event'] );
$r = ADVDW_Remote_Update::run( $conn, 'install', 'evil/evil.php' );
check( 'unknown type refused', is_wp_error( $r ) && 'advdw_bad_update' === $r->get_error_code() );
$r = ADVDW_Remote_Update::run( $conn, 'plugin', '../../wp-config.php' );
check( 'path traversal refused', is_wp_error( $r ) && 'advdw_bad_update' === $r->get_error_code() );
$r = ADVDW_Remote_Update::run( $conn, 'plugin', 'https://evil.example.com/x.zip' );
check( 'URL as item refused', is_wp_error( $r ) && 'advdw_bad_update' === $r->get_error_code() );
$r = ADVDW_Remote_Update::run( $conn, 'plugin', '' );
check( 'empty item refused', is_wp_error( $r ) && 'advdw_bad_update' === $r->get_error_code() );
$GLOBALS['trans']['advdw_remote_update_lock'] = 1;
$r = ADVDW_Remote_Update::run( $conn, 'plugin', 'akismet/akismet.php' );
check( 'second update while one runs refused', is_wp_error( $r ) && 'advdw_update_busy' === $r->get_error_code() );
unset( $GLOBALS['trans']['advdw_remote_update_lock'] );

/* ---------- Welcome banner: allow updates for every connection ---------- */
$GLOBALS['opts']['advdw_connections'] = array(
	'a' => array( 'id' => 'a', 'hub_url' => 'https://one.example.com', 'access' => 'read', 'update_by' => 0 ),
	'b' => array( 'id' => 'b', 'hub_url' => 'https://two.example.com', 'access' => 'update', 'update_by' => 1 ),
);
check( 'not all allow updates yet', ! ADVDW_Connections::all_allow_updates() );
check( 'granting changes only the read-only one', 1 === ADVDW_Connections::apply_update_choice( true ) );
check( 'now all allow updates', ADVDW_Connections::all_allow_updates() );
check( 'granted as the current user', 1 === ADVDW_Connections::get( 'a' )['update_by'] );
check( 'default for new connections is on', ADVDW_Connections::default_allows_updates() );
check( 'granting again changes nothing', 0 === ADVDW_Connections::apply_update_choice( true ) );
check( 'revoking changes both', 2 === ADVDW_Connections::apply_update_choice( false ) );
check( 'revoked connections are read', 'read' === ADVDW_Connections::effective_access( ADVDW_Connections::get( 'b' ) ) );
check( 'default for new connections is off', ! ADVDW_Connections::default_allows_updates() );
$GLOBALS['opts']['advdw_connections'] = array();
check( 'no connections: not all allow', ! ADVDW_Connections::all_allow_updates() );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
