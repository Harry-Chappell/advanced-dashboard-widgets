<?php
/**
 * DNS, domain registration (RDAP), SSL certificate and email-authentication lookups.
 *
 * All results are cached for 12 hours; they're fetched over AJAX so the
 * dashboard itself never waits on the network.
 *
 * @package AdvancedDashboardWidgets
 */

defined( 'ABSPATH' ) || exit;

class ADVDW_DNS {

	const TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Common DKIM selectors used by mail providers and SMTP plugins.
	 *
	 * @var string[]
	 */
	private static $dkim_selectors = array(
		'default', 'google', 'selector1', 'selector2', 'k1', 'k2', 'k3', 's1', 's2', 'mail', 'dkim',
		'smtp', 'mandrill', 'mxvault', 'fm1', 'fm2', 'fm3', 'pm', 'mg', 'mta', 'zoho', 'zmail',
		'protonmail', 'hs1', 'hs2', 'sib', 'mailjet', 'mailo', 'everlytickey1', 'cm',
	);

	/* ------------------------------------------------------------------
	 * Domain helpers
	 * ------------------------------------------------------------------ */

	public static function site_host() {
		return (string) apply_filters( 'advdw_domain', wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Is this a domain that can't have public DNS (localhost, .local, IPs…)?
	 *
	 * @param string $host Host name.
	 * @return bool
	 */
	public static function is_local( $host ) {
		$host = strtolower( (string) $host );
		return '' === $host
			|| 'localhost' === $host
			|| false !== filter_var( $host, FILTER_VALIDATE_IP )
			|| false === strpos( $host, '.' )
			|| (bool) preg_match( '/\.(local|localhost|test|invalid|example|lan|internal|home\.arpa)$/', $host );
	}

	/**
	 * Best-effort registrable domain (example.co.uk from www.shop.example.co.uk).
	 *
	 * @param string $host Host name.
	 * @return string
	 */
	public static function registrable( $host ) {
		$host  = strtolower( preg_replace( '/^www\./i', '', (string) $host ) );
		$parts = explode( '.', $host );
		if ( count( $parts ) <= 2 ) {
			return $host;
		}

		$second_level = array(
			'co.uk', 'org.uk', 'ac.uk', 'gov.uk', 'ltd.uk', 'plc.uk', 'me.uk', 'net.uk', 'sch.uk',
			'com.au', 'net.au', 'org.au', 'edu.au', 'gov.au', 'co.nz', 'org.nz', 'net.nz',
			'co.za', 'org.za', 'com.br', 'net.br', 'co.jp', 'ne.jp', 'or.jp', 'co.in', 'net.in', 'org.in',
			'com.mx', 'com.sg', 'com.hk', 'co.il', 'com.tr', 'com.cn', 'com.ar', 'co.kr', 'com.my', 'com.ph',
		);

		$last_two = implode( '.', array_slice( $parts, -2 ) );
		return in_array( $last_two, $second_level, true ) ? implode( '.', array_slice( $parts, -3 ) ) : $last_two;
	}

	/* ------------------------------------------------------------------
	 * DNS queries
	 * ------------------------------------------------------------------ */

	/**
	 * Returns records of one type as [ [ 'value' => string, 'ttl' => int ], … ].
	 *
	 * Uses the server resolver, falling back to DNS-over-HTTPS (Cloudflare)
	 * when dns_get_record() is unavailable or fails.
	 *
	 * @param string $name Host name.
	 * @param string $type A, AAAA, CNAME, MX, NS, TXT, SOA or CAA.
	 * @return array
	 */
	public static function query( $name, $type ) {
		$type = strtoupper( $type );

		if ( function_exists( 'dns_get_record' ) && defined( 'DNS_' . $type ) ) {
			$records = @dns_get_record( $name, constant( 'DNS_' . $type ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( is_array( $records ) ) {
				$out = array();
				foreach ( $records as $record ) {
					if ( isset( $record['type'] ) && $record['type'] === $type ) {
						$out[] = array(
							'value' => self::format_native( $record ),
							'ttl'   => isset( $record['ttl'] ) ? (int) $record['ttl'] : 0,
						);
					}
				}
				return $out;
			}
		}

		return ADVDW_Settings::enabled( 'doh_fallback' ) ? self::query_doh( $name, $type ) : array();
	}

	private static function format_native( $r ) {
		switch ( $r['type'] ) {
			case 'A':
				return $r['ip'];
			case 'AAAA':
				return $r['ipv6'];
			case 'MX':
				return $r['pri'] . ' ' . $r['target'];
			case 'TXT':
				return isset( $r['entries'] ) ? implode( '', $r['entries'] ) : $r['txt'];
			case 'SOA':
				return $r['mname'] . ' ' . $r['rname'] . ' (serial ' . $r['serial'] . ')';
			case 'CAA':
				return $r['flags'] . ' ' . $r['tag'] . ' "' . $r['value'] . '"';
			default:
				return isset( $r['target'] ) ? $r['target'] : '';
		}
	}

	private static function query_doh( $name, $type ) {
		$response = wp_remote_get(
			add_query_arg(
				array(
					'name' => rawurlencode( $name ),
					'type' => $type,
				),
				'https://cloudflare-dns.com/dns-query'
			),
			array(
				'timeout' => 5,
				'headers' => array( 'Accept' => 'application/dns-json' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array();
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		$ids  = array(
			'A'     => 1,
			'NS'    => 2,
			'CNAME' => 5,
			'SOA'   => 6,
			'MX'    => 15,
			'TXT'   => 16,
			'AAAA'  => 28,
			'CAA'   => 257,
		);
		$out  = array();

		foreach ( isset( $body['Answer'] ) ? (array) $body['Answer'] : array() as $answer ) {
			if ( isset( $ids[ $type ] ) && (int) $answer['type'] === $ids[ $type ] ) {
				$value = (string) $answer['data'];
				if ( 'TXT' === $type ) {
					// DoH returns TXT as quoted chunks: "v=spf1 " "include:…".
					$value = preg_replace( '/"\s*"/', '', trim( $value ) );
					$value = trim( $value, '"' );
				}
				$out[] = array(
					'value' => rtrim( $value, '.' ),
					'ttl'   => (int) $answer['TTL'],
				);
			}
		}

		return $out;
	}

	/* ------------------------------------------------------------------
	 * Domain details: DNS + RDAP + SSL
	 * ------------------------------------------------------------------ */

	/**
	 * @param bool $force Bypass cache.
	 * @return array
	 */
	public static function domain_details( $force = false ) {
		$host   = self::site_host();
		$domain = self::registrable( $host );
		$key    = 'advdw_domain_' . md5( $host );

		$cached = get_site_transient( $key );
		if ( ! $force && is_array( $cached ) ) {
			return $cached;
		}

		$resolved = gethostbyname( $host );

		$data = array(
			'host'     => $host,
			'domain'   => $domain,
			'local'    => self::is_local( $host ),
			'resolved' => $resolved !== $host ? $resolved : '',
			'dns'      => array(),
			'rdap'     => null,
			'ssl'      => null,
			'fetched'  => time(),
		);

		if ( ! $data['local'] ) {
			$data['dns']  = self::dns_records( $host, $domain );
			$data['rdap'] = self::rdap( $domain );
		}

		if ( 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ) || ! $data['local'] ) {
			$data['ssl'] = self::ssl( $host );
		}

		set_site_transient( $key, $data, self::TTL );
		return $data;
	}

	private static function dns_records( $host, $domain ) {
		$sets = array();

		if ( $host !== $domain ) {
			$sets[ $host ] = array( 'CNAME', 'A', 'AAAA' );
		}
		$sets[ $domain ] = array( 'A', 'AAAA', 'MX', 'NS', 'TXT', 'CAA', 'SOA' );
		if ( 'www.' . $domain !== $host ) {
			$sets[ 'www.' . $domain ] = array( 'CNAME', 'A' );
		}

		$out = array();
		foreach ( $sets as $name => $types ) {
			foreach ( $types as $type ) {
				foreach ( self::query( $name, $type ) as $record ) {
					$out[] = array(
						'name'  => $name,
						'type'  => $type,
						'value' => $record['value'],
						'ttl'   => $record['ttl'],
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Registration data via RDAP (the modern replacement for WHOIS).
	 *
	 * @param string $domain Registrable domain.
	 * @return array|null
	 */
	public static function rdap( $domain ) {
		if ( ! ADVDW_Settings::enabled( 'rdap_lookup' ) ) {
			return array(
				'error'    => __( 'Registration lookup is turned off.', 'advanced-dashboard-widgets' ),
				'disabled' => true,
			);
		}

		$response = wp_remote_get(
			'https://rdap.org/domain/' . rawurlencode( $domain ),
			array(
				'timeout'     => 8,
				'redirection' => 5,
				'headers'     => array( 'Accept' => 'application/rdap+json, application/json' ),
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return array( 'error' => is_wp_error( $response ) ? $response->get_error_message() : __( 'Registration data unavailable for this domain.', 'advanced-dashboard-widgets' ) );
		}

		$json = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $json ) ) {
			return array( 'error' => __( 'Registration data unavailable for this domain.', 'advanced-dashboard-widgets' ) );
		}

		$out = array(
			'registrar'   => '',
			'registered'  => 0,
			'expires'     => 0,
			'updated'     => 0,
			'status'      => isset( $json['status'] ) ? array_map( 'sanitize_text_field', (array) $json['status'] ) : array(),
			'nameservers' => array(),
			'dnssec'      => ! empty( $json['secureDNS']['delegationSigned'] ),
		);

		foreach ( isset( $json['events'] ) ? (array) $json['events'] : array() as $event ) {
			$time = isset( $event['eventDate'] ) ? strtotime( $event['eventDate'] ) : 0;
			switch ( isset( $event['eventAction'] ) ? $event['eventAction'] : '' ) {
				case 'registration':
					$out['registered'] = $time;
					break;
				case 'expiration':
					$out['expires'] = $time;
					break;
				case 'last changed':
					$out['updated'] = $time;
					break;
			}
		}

		foreach ( isset( $json['entities'] ) ? (array) $json['entities'] : array() as $entity ) {
			if ( in_array( 'registrar', isset( $entity['roles'] ) ? (array) $entity['roles'] : array(), true ) && isset( $entity['vcardArray'][1] ) ) {
				foreach ( (array) $entity['vcardArray'][1] as $field ) {
					if ( isset( $field[0], $field[3] ) && 'fn' === $field[0] ) {
						$out['registrar'] = sanitize_text_field( $field[3] );
					}
				}
			}
		}

		foreach ( isset( $json['nameservers'] ) ? (array) $json['nameservers'] : array() as $ns ) {
			if ( ! empty( $ns['ldhName'] ) ) {
				$out['nameservers'][] = strtolower( sanitize_text_field( $ns['ldhName'] ) );
			}
		}

		return $out;
	}

	/**
	 * Reads the TLS certificate presented on port 443.
	 *
	 * @param string $host Host name.
	 * @return array|null
	 */
	public static function ssl( $host ) {
		if ( ! function_exists( 'stream_socket_client' ) || ! function_exists( 'openssl_x509_parse' ) ) {
			return null;
		}

		$context = stream_context_create(
			array(
				'ssl' => array(
					'capture_peer_cert' => true,
					'verify_peer'       => false,
					'verify_peer_name'  => false,
					'SNI_enabled'       => true,
					'peer_name'         => $host,
				),
			)
		);

		$socket = @stream_socket_client( 'ssl://' . $host . ':443', $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $socket ) {
			return array( 'error' => $errstr ? $errstr : __( 'No HTTPS certificate could be read.', 'advanced-dashboard-widgets' ) );
		}

		$params = stream_context_get_params( $socket );
		fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$cert = isset( $params['options']['ssl']['peer_certificate'] ) ? openssl_x509_parse( $params['options']['ssl']['peer_certificate'] ) : false;
		if ( ! $cert ) {
			return array( 'error' => __( 'No HTTPS certificate could be read.', 'advanced-dashboard-widgets' ) );
		}

		// Second connection with verification on, to tell whether browsers will trust it.
		$verify_ctx = stream_context_create(
			array(
				'ssl' => array(
					'verify_peer'      => true,
					'verify_peer_name' => true,
					'peer_name'        => $host,
					'cafile'           => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
				),
			)
		);
		$verified   = @stream_socket_client( 'ssl://' . $host . ':443', $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $verify_ctx ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( $verified ) {
			fclose( $verified ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		$sans = array();
		if ( ! empty( $cert['extensions']['subjectAltName'] ) ) {
			foreach ( explode( ',', $cert['extensions']['subjectAltName'] ) as $san ) {
				$sans[] = trim( str_replace( 'DNS:', '', $san ) );
			}
		}

		$issuer = isset( $cert['issuer']['O'] ) ? $cert['issuer']['O'] : ( isset( $cert['issuer']['CN'] ) ? $cert['issuer']['CN'] : '' );

		return array(
			'subject' => isset( $cert['subject']['CN'] ) ? $cert['subject']['CN'] : '',
			'issuer'  => is_array( $issuer ) ? implode( ', ', $issuer ) : $issuer,
			'from'    => (int) $cert['validFrom_time_t'],
			'to'      => (int) $cert['validTo_time_t'],
			'sans'    => $sans,
			'trusted' => (bool) $verified,
		);
	}

	/* ------------------------------------------------------------------
	 * Email authentication: SPF / DKIM / DMARC / MX
	 * ------------------------------------------------------------------ */

	/**
	 * @param string $domain Sending domain (from the From address).
	 * @param bool   $force  Bypass cache.
	 * @return array
	 */
	public static function email_auth( $domain, $force = false ) {
		$domain = strtolower( $domain );
		$key    = 'advdw_mailauth_' . md5( $domain );

		$cached = get_site_transient( $key );
		if ( ! $force && is_array( $cached ) ) {
			return $cached;
		}

		$data = array(
			'domain'  => $domain,
			'local'   => self::is_local( $domain ),
			'mx'      => array(),
			'spf'     => array( 'status' => 'critical', 'records' => array() ),
			'dmarc'   => array( 'status' => 'critical', 'record' => '', 'policy' => '' ),
			'dkim'    => array( 'status' => 'recommended', 'found' => array() ),
			'fetched' => time(),
		);

		if ( $data['local'] ) {
			return $data;
		}

		$data['mx'] = wp_list_pluck( self::query( $domain, 'MX' ), 'value' );

		// SPF.
		foreach ( self::query( $domain, 'TXT' ) as $txt ) {
			if ( 0 === stripos( $txt['value'], 'v=spf1' ) ) {
				$data['spf']['records'][] = $txt['value'];
			}
		}
		if ( 1 === count( $data['spf']['records'] ) ) {
			$spf                   = $data['spf']['records'][0];
			$data['spf']['status'] = preg_match( '/[-~]all\b/i', $spf ) ? 'good' : 'recommended';
			$data['spf']['note']   = preg_match( '/\+all\b/i', $spf ) ? __( '"+all" lets anyone send as this domain', 'advanced-dashboard-widgets' ) : ( preg_match( '/\?all\b/i', $spf ) ? __( 'Neutral "?all" policy offers little protection', 'advanced-dashboard-widgets' ) : '' );
			if ( preg_match( '/\+all\b/i', $spf ) ) {
				$data['spf']['status'] = 'critical';
			}
		} elseif ( count( $data['spf']['records'] ) > 1 ) {
			$data['spf']['note'] = __( 'Multiple SPF records — this is invalid and causes SPF to fail. Merge them into one.', 'advanced-dashboard-widgets' );
		}

		// DMARC.
		foreach ( self::query( '_dmarc.' . $domain, 'TXT' ) as $txt ) {
			if ( 0 === stripos( $txt['value'], 'v=DMARC1' ) ) {
				$data['dmarc']['record'] = $txt['value'];
				if ( preg_match( '/\bp=(\w+)/i', $txt['value'], $m ) ) {
					$data['dmarc']['policy'] = strtolower( $m[1] );
				}
				$data['dmarc']['status'] = in_array( $data['dmarc']['policy'], array( 'quarantine', 'reject' ), true ) ? 'good' : 'recommended';
			}
		}

		// DKIM — selectors can't be listed, so probe the common ones (plus any a plugin tells us about).
		$selectors = array_unique( apply_filters( 'advdw_dkim_selectors', self::$dkim_selectors, $domain ) );
		foreach ( $selectors as $selector ) {
			$name    = $selector . '._domainkey.' . $domain;
			$records = self::query( $name, 'TXT' );
			if ( ! $records ) {
				$records = self::query( $name, 'CNAME' );
			}
			foreach ( $records as $record ) {
				if ( false !== stripos( $record['value'], 'p=' ) || false !== stripos( $record['value'], 'domainkey' ) ) {
					$data['dkim']['found'][] = $selector;
					break;
				}
			}
		}
		$data['dkim']['status'] = $data['dkim']['found'] ? 'good' : 'recommended';

		set_site_transient( $key, $data, self::TTL );
		return $data;
	}
}
