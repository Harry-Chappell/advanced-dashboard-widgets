<?php
/**
 * Error log discovery, parsing, and the Tools → Error Log viewer.
 *
 * @package AdvancedDashboardWidgets
 */

defined( 'ABSPATH' ) || exit;

class ADVDW_Error_Log {

	const PAGE = 'advdw-error-log';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ) );
		add_action( 'admin_post_advdw_download_log', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_advdw_clear_log', array( __CLASS__, 'clear_from_page' ) );
	}

	/* ------------------------------------------------------------------
	 * Discovery & reading
	 * ------------------------------------------------------------------ */

	/**
	 * Path of the log PHP is currently writing to (or a leftover debug.log).
	 *
	 * @return string Empty string if no readable log exists.
	 */
	public static function path() {
		$candidates = array();

		// wp_debug_mode() points error_log at WP_DEBUG_LOG, so this is usually the live log.
		$ini = ini_get( 'error_log' );
		if ( $ini && 'syslog' !== $ini ) {
			$candidates[] = $ini;
		}

		if ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) && ! in_array( strtolower( WP_DEBUG_LOG ), array( 'true', 'false', '1', '0', '' ), true ) ) {
			$candidates[] = WP_DEBUG_LOG;
		}

		$candidates[] = WP_CONTENT_DIR . '/debug.log';

		$found = '';
		foreach ( $candidates as $candidate ) {
			if ( @is_file( $candidate ) && @is_readable( $candidate ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$found = $candidate;
				break;
			}
		}

		return (string) apply_filters( 'advdw_error_log_path', $found );
	}

	public static function info() {
		$path = self::path();
		if ( ! $path ) {
			return null;
		}

		return array(
			'path'     => $path,
			'size'     => (int) filesize( $path ),
			'modified' => (int) filemtime( $path ),
			'writable' => wp_is_writable( $path ),
			'url'      => self::public_url( $path ),
		);
	}

	/**
	 * If the log lives inside the web root, the URL it would be served from.
	 *
	 * @param string $path Log path.
	 * @return string
	 */
	public static function public_url( $path ) {
		$real = realpath( $path );
		$root = realpath( ABSPATH );
		if ( ! $real || ! $root ) {
			return '';
		}
		$real = wp_normalize_path( $real );
		$root = trailingslashit( wp_normalize_path( $root ) );
		if ( 0 !== strpos( $real, $root ) ) {
			return '';
		}
		return site_url( '/' . substr( $real, strlen( $root ) ) );
	}

	/**
	 * Reads the last $bytes of the log, starting at a line boundary.
	 *
	 * @param int $bytes Max bytes.
	 * @return string
	 */
	public static function tail( $bytes = 262144 ) {
		$path = self::path();
		if ( ! $path ) {
			return '';
		}

		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		if ( ! $handle ) {
			return '';
		}

		$size = filesize( $path );
		if ( $size > $bytes ) {
			fseek( $handle, -$bytes, SEEK_END );
			fgets( $handle ); // Discard the partial first line.
		}

		$data = stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		return (string) $data;
	}

	/**
	 * Parses log text into entries (multi-line stack traces are kept together).
	 *
	 * @param string $raw Log text.
	 * @return array Oldest first.
	 */
	public static function parse( $raw ) {
		$entries = array();
		$current = null;

		foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}

			if ( preg_match( '/^\[(\d{1,2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2}(?: [^\]]+)?)\]\s?(.*)$/', $line, $m ) ) {
				if ( $current ) {
					$entries[] = $current;
				}
				$message = $m[2];
				$current = array(
					'time'    => strtotime( $m[1] ),
					'raw'     => $m[1],
					'level'   => self::classify( $message ),
					'message' => $message,
					'detail'  => '',
				);
			} elseif ( $current ) {
				$current['detail'] .= $line . "\n";
			} else {
				$current = array(
					'time'    => 0,
					'raw'     => '',
					'level'   => self::classify( $line ),
					'message' => $line,
					'detail'  => '',
				);
			}
		}

		if ( $current ) {
			$entries[] = $current;
		}

		return $entries;
	}

	public static function classify( $message ) {
		if ( preg_match( '/^PHP (Fatal error|Parse error|Recoverable fatal error|Catchable fatal error)/i', $message ) ) {
			return 'fatal';
		}
		if ( preg_match( '/^PHP (Warning|User Warning)/i', $message ) ) {
			return 'warning';
		}
		if ( preg_match( '/^PHP (Deprecated|User Deprecated)/i', $message ) ) {
			return 'deprecated';
		}
		if ( preg_match( '/^PHP (Notice|User Notice|Strict Standards)/i', $message ) ) {
			return 'notice';
		}
		if ( 0 === stripos( $message, 'WordPress database error' ) ) {
			return 'database';
		}
		return 'other';
	}

	public static function levels() {
		return array(
			'fatal'      => __( 'Fatal', 'advanced-dashboard-widgets' ),
			'warning'    => __( 'Warning', 'advanced-dashboard-widgets' ),
			'notice'     => __( 'Notice', 'advanced-dashboard-widgets' ),
			'deprecated' => __( 'Deprecated', 'advanced-dashboard-widgets' ),
			'database'   => __( 'Database', 'advanced-dashboard-widgets' ),
			'other'      => __( 'Other', 'advanced-dashboard-widgets' ),
		);
	}

	/**
	 * Summary for the dashboard widget: counts plus the most recent unique messages.
	 *
	 * @param int $limit Max unique messages.
	 * @return array
	 */
	public static function summary( $limit = 8 ) {
		static $cache = array();
		if ( isset( $cache[ $limit ] ) ) {
			return $cache[ $limit ];
		}

		$entries = self::parse( self::tail( 512 * KB_IN_BYTES ) );
		$counts  = array_fill_keys( array_keys( self::levels() ), 0 );
		$day     = 0;
		$groups  = array();
		$cutoff  = time() - DAY_IN_SECONDS;

		foreach ( $entries as $entry ) {
			++$counts[ $entry['level'] ];
			if ( $entry['time'] >= $cutoff ) {
				++$day;
			}

			$key = md5( $entry['message'] );
			if ( isset( $groups[ $key ] ) ) {
				++$groups[ $key ]['count'];
				$groups[ $key ]['time']   = $entry['time'];
				$groups[ $key ]['detail'] = $entry['detail'];
			} else {
				$groups[ $key ] = $entry + array( 'count' => 1 );
			}
		}

		uasort(
			$groups,
			function ( $a, $b ) {
				return $b['time'] - $a['time'];
			}
		);

		$cache[ $limit ] = array(
			'total'  => count( $entries ),
			'day'    => $day,
			'counts' => $counts,
			'recent' => array_slice( array_values( $groups ), 0, $limit ),
		);

		return $cache[ $limit ];
	}

	/**
	 * Is the log downloadable by anyone over HTTP? Cached for 6 hours.
	 *
	 * @param bool $force Skip cache.
	 * @return bool|null Null when it can't be determined.
	 */
	public static function is_exposed( $force = false ) {
		$info = self::info();
		if ( ! $info || ! $info['url'] ) {
			return false;
		}

		$key    = 'advdw_log_exposed_' . md5( $info['url'] );
		$cached = get_site_transient( $key );
		if ( ! $force && false !== $cached ) {
			return 'unknown' === $cached ? null : ( 'yes' === $cached );
		}

		$response = wp_remote_head(
			$info['url'],
			array(
				'timeout'     => 4,
				'redirection' => 0,
				'sslverify'   => false,
			)
		);

		if ( is_wp_error( $response ) ) {
			$result = 'unknown';
		} else {
			$result = 200 === wp_remote_retrieve_response_code( $response ) ? 'yes' : 'no';
		}

		set_site_transient( $key, $result, 6 * HOUR_IN_SECONDS );

		return 'unknown' === $result ? null : ( 'yes' === $result );
	}

	public static function clear() {
		$path = self::path();
		if ( ! $path || ! wp_is_writable( $path ) ) {
			return false;
		}
		return false !== file_put_contents( $path, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/* ------------------------------------------------------------------
	 * URLs
	 * ------------------------------------------------------------------ */

	public static function page_url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'tools.php' ) );
	}

	public static function download_url() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=advdw_download_log' ), 'advdw_download_log' );
	}

	/* ------------------------------------------------------------------
	 * Tools → Error Log page
	 * ------------------------------------------------------------------ */

	public static function register_page() {
		add_management_page(
			__( 'Error Log', 'advanced-dashboard-widgets' ),
			__( 'Error Log', 'advanced-dashboard-widgets' ),
			advdw_capability(),
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function download() {
		if ( ! current_user_can( advdw_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'advanced-dashboard-widgets' ), 403 );
		}
		check_admin_referer( 'advdw_download_log' );

		$path = self::path();
		if ( ! $path ) {
			wp_die( esc_html__( 'No error log was found.', 'advanced-dashboard-widgets' ), 404 );
		}

		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( wp_parse_url( home_url(), PHP_URL_HOST ) . '-' . basename( $path ) ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	public static function clear_from_page() {
		if ( ! current_user_can( advdw_capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'advanced-dashboard-widgets' ), 403 );
		}
		check_admin_referer( 'advdw_clear_log' );

		$cleared = self::clear();
		wp_safe_redirect( self::page_url( array( 'cleared' => $cleared ? 1 : 0 ) ) );
		exit;
	}

	public static function render_page() {
		$info   = self::info();
		$levels = self::levels();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view filters.
		$level = isset( $_GET['level'] ) ? sanitize_key( $_GET['level'] ) : '';
		$view  = isset( $_GET['view'] ) && 'raw' === $_GET['view'] ? 'raw' : 'entries';
		$limit = isset( $_GET['limit'] ) ? min( 2000, max( 50, absint( $_GET['limit'] ) ) ) : 200;
		$cleared = isset( $_GET['cleared'] ) ? (int) $_GET['cleared'] : null;
		// phpcs:enable
		?>
		<div class="wrap advdw-log-page">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Error Log', 'advanced-dashboard-widgets' ); ?></h1>
			<?php if ( $info ) : ?>
				<a href="<?php echo esc_url( self::download_url() ); ?>" class="page-title-action"><?php esc_html_e( 'Download', 'advanced-dashboard-widgets' ); ?></a>
			<?php endif; ?>
			<hr class="wp-header-end">

			<?php if ( 1 === $cleared ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'The error log was cleared.', 'advanced-dashboard-widgets' ); ?></p></div>
			<?php elseif ( 0 === $cleared ) : ?>
				<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The error log could not be cleared. Check the file permissions.', 'advanced-dashboard-widgets' ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! $info ) : ?>
				<div class="notice notice-info inline"><p>
					<?php esc_html_e( 'No readable error log was found. Enable logging by adding the following to wp-config.php:', 'advanced-dashboard-widgets' ); ?>
				</p><p><code>define( 'WP_DEBUG', true );</code><br><code>define( 'WP_DEBUG_LOG', true );</code><br><code>define( 'WP_DEBUG_DISPLAY', false );</code></p></div>
				</div>
				<?php
				return;
			endif;
			?>

			<p class="advdw-log-meta">
				<code><?php echo esc_html( $info['path'] ); ?></code>
				&middot; <?php echo esc_html( size_format( $info['size'], 1 ) ); ?>
				&middot;
				<?php
				/* translators: %s: human time diff */
				printf( esc_html__( 'last written %s ago', 'advanced-dashboard-widgets' ), esc_html( human_time_diff( $info['modified'] ) ) );
				?>
			</p>

			<?php if ( self::is_exposed() ) : ?>
				<div class="notice notice-error inline"><p>
					<strong><?php esc_html_e( 'This log file is publicly accessible:', 'advanced-dashboard-widgets' ); ?></strong>
					<a href="<?php echo esc_url( $info['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $info['url'] ); ?></a>.
					<?php esc_html_e( 'Anyone can read it. Move it outside the web root by setting WP_DEBUG_LOG to a path, or block access in your server config.', 'advanced-dashboard-widgets' ); ?>
				</p></div>
			<?php endif; ?>

			<ul class="subsubsub">
				<li><a href="<?php echo esc_url( self::page_url( array( 'limit' => $limit ) ) ); ?>" class="<?php echo 'entries' === $view && ! $level ? 'current' : ''; ?>"><?php esc_html_e( 'All entries', 'advanced-dashboard-widgets' ); ?></a> |</li>
				<?php foreach ( $levels as $key => $label ) : ?>
					<li><a href="<?php echo esc_url( self::page_url( array( 'level' => $key, 'limit' => $limit ) ) ); ?>" class="<?php echo $level === $key ? 'current' : ''; ?>"><?php echo esc_html( $label ); ?></a> |</li>
				<?php endforeach; ?>
				<li><a href="<?php echo esc_url( self::page_url( array( 'view' => 'raw' ) ) ); ?>" class="<?php echo 'raw' === $view ? 'current' : ''; ?>"><?php esc_html_e( 'Raw', 'advanced-dashboard-widgets' ); ?></a></li>
			</ul>

			<div class="tablenav top">
				<form method="get" class="alignleft actions">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
					<?php if ( $level ) : ?>
						<input type="hidden" name="level" value="<?php echo esc_attr( $level ); ?>">
					<?php endif; ?>
					<?php if ( 'raw' === $view ) : ?>
						<input type="hidden" name="view" value="raw">
					<?php endif; ?>
					<label for="advdw-limit" class="screen-reader-text"><?php esc_html_e( 'Entries to show', 'advanced-dashboard-widgets' ); ?></label>
					<select name="limit" id="advdw-limit">
						<?php foreach ( array( 50, 200, 500, 1000, 2000 ) as $option ) : ?>
							<option value="<?php echo esc_attr( $option ); ?>" <?php selected( $limit, $option ); ?>>
								<?php
								/* translators: %s: number */
								printf( esc_html__( 'Last %s', 'advanced-dashboard-widgets' ), esc_html( number_format_i18n( $option ) ) );
								?>
							</option>
						<?php endforeach; ?>
					</select>
					<?php submit_button( __( 'Apply', 'advanced-dashboard-widgets' ), '', '', false ); ?>
				</form>
				<?php if ( $info['writable'] ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="alignright" onsubmit="return confirm('<?php echo esc_js( __( 'Permanently clear the error log? This cannot be undone.', 'advanced-dashboard-widgets' ) ); ?>');">
						<input type="hidden" name="action" value="advdw_clear_log">
						<?php wp_nonce_field( 'advdw_clear_log' ); ?>
						<?php submit_button( __( 'Clear log', 'advanced-dashboard-widgets' ), 'delete', '', false ); ?>
					</form>
				<?php endif; ?>
				<br class="clear">
			</div>

			<?php
			if ( 'raw' === $view ) :
				$raw   = self::tail( 2 * MB_IN_BYTES );
				$lines = preg_split( '/\r\n|\r|\n/', rtrim( $raw ) );
				$lines = array_slice( $lines, -$limit );
				?>
				<textarea class="large-text code advdw-raw-log" rows="30" readonly><?php echo esc_textarea( implode( "\n", $lines ) ); ?></textarea>
				<?php
			else :
				$entries = array_reverse( self::parse( self::tail( 2 * MB_IN_BYTES ) ) );
				if ( $level ) {
					$entries = wp_list_filter( $entries, array( 'level' => $level ) );
				}
				$entries = array_slice( $entries, 0, $limit );
				?>
				<table class="widefat striped advdw-log-table">
					<thead>
						<tr>
							<th scope="col" class="column-time"><?php esc_html_e( 'Time', 'advanced-dashboard-widgets' ); ?></th>
							<th scope="col" class="column-level"><?php esc_html_e( 'Type', 'advanced-dashboard-widgets' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Message', 'advanced-dashboard-widgets' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( ! $entries ) : ?>
							<tr><td colspan="3"><?php esc_html_e( 'No matching entries. 🎉', 'advanced-dashboard-widgets' ); ?></td></tr>
						<?php endif; ?>
						<?php foreach ( $entries as $entry ) : ?>
							<tr>
								<td class="column-time">
									<?php if ( $entry['time'] ) : ?>
										<span title="<?php echo esc_attr( $entry['raw'] ); ?>">
											<?php echo esc_html( wp_date( 'Y-m-d H:i:s', $entry['time'] ) ); ?>
										</span>
									<?php endif; ?>
								</td>
								<td class="column-level"><span class="advdw-level advdw-level-<?php echo esc_attr( $entry['level'] ); ?>"><?php echo esc_html( $levels[ $entry['level'] ] ); ?></span></td>
								<td>
									<code class="advdw-log-message"><?php echo esc_html( $entry['message'] ); ?></code>
									<?php if ( $entry['detail'] ) : ?>
										<details><summary><?php esc_html_e( 'Stack trace', 'advanced-dashboard-widgets' ); ?></summary><pre><?php echo esc_html( $entry['detail'] ); ?></pre></details>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}
}
