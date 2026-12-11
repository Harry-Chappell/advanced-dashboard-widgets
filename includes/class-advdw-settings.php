<?php
/**
 * Settings → Advanced Dashboard Widgets.
 *
 * Everything that talks to a third-party service, or changes WordPress's
 * default dashboard, is opt-in and off by default.
 *
 * @package AdvancedDashboardWidgets
 */

defined( 'ABSPATH' ) || exit;

class ADVDW_Settings {

	const OPTION = 'advdw_settings';
	const PAGE   = 'advanced-dashboard-widgets';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ADVDW_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Setting definitions: key => [ label, description ].
	 *
	 * @return array
	 */
	public static function fields() {
		return array(
			'hide_core_widgets' => array(
				'section'     => 'dashboard',
				'label'       => __( 'Hide default dashboard widgets', 'advanced-dashboard-widgets' ),
				'description' => __( 'Hides WordPress\'s At a Glance, Activity, Quick Draft, Site Health Status and Events & News widgets, since this plugin covers the same information. The Welcome panel and widgets from other plugins are not affected.', 'advanced-dashboard-widgets' ),
			),
			'disable_comments'  => array(
				'section'     => 'cleanup',
				'label'       => __( 'Disable comments site-wide', 'advanced-dashboard-widgets' ),
				'description' => __( 'Closes comments and pingbacks on every post type, hides existing comments on the site, and removes Comments from the admin menu and toolbar. Existing comments are kept, so turning this off brings everything back.', 'advanced-dashboard-widgets' ),
			),
			'hide_settings_widget' => array(
				'section'     => 'dashboard',
				'label'       => __( 'Hide the welcome banner', 'advanced-dashboard-widgets' ),
				'description' => __( 'Hides the welcome banner at the top of the dashboard. Untick this to show it again.', 'advanced-dashboard-widgets' ),
			),
			'ip_lookup'         => array(
				'section'     => 'services',
				'label'       => __( 'Hosting location', 'advanced-dashboard-widgets' ),
				'description' => sprintf(
					/* translators: %s: service name */
					__( 'Looks up your server\'s public IP address, location and network provider using %s. Your server\'s IP address is shared with this service.', 'advanced-dashboard-widgets' ),
					'<a href="https://ipinfo.io/" target="_blank" rel="noopener">ipinfo.io</a>'
				),
			),
			'rdap_lookup'       => array(
				'section'     => 'services',
				'label'       => __( 'Domain registration details', 'advanced-dashboard-widgets' ),
				'description' => sprintf(
					/* translators: %s: service name */
					__( 'Fetches registrar, registration and expiry dates for your domain using %s, which forwards the request to your domain registry. Your site\'s domain name is shared.', 'advanced-dashboard-widgets' ),
					'<a href="https://about.rdap.org/" target="_blank" rel="noopener">rdap.org</a>'
				),
			),
			'php_releases'      => array(
				'section'     => 'services',
				'label'       => __( 'Latest PHP releases', 'advanced-dashboard-widgets' ),
				'description' => sprintf(
					/* translators: %s: service name */
					__( 'Checks your PHP version against the latest release and support dates for its branch, using %s. No site details are sent, but php.net receives your server\'s IP address with the request.', 'advanced-dashboard-widgets' ),
					'<a href="https://www.php.net/supported-versions.php" target="_blank" rel="noopener">php.net</a>'
				),
			),
			'doh_fallback'      => array(
				'section'     => 'services',
				'label'       => __( 'DNS lookup fallback', 'advanced-dashboard-widgets' ),
				'description' => sprintf(
					/* translators: %s: service name */
					__( 'DNS records are normally looked up with your server\'s own resolver. If that isn\'t available, use %s instead. Your site\'s domain and email sending domain are shared.', 'advanced-dashboard-widgets' ),
					'<a href="https://one.one.one.one/" target="_blank" rel="noopener">Cloudflare DNS-over-HTTPS</a>'
				),
			),
		);
	}

	/**
	 * Section titles: key => title.
	 *
	 * @return array
	 */
	public static function sections() {
		return array(
			'dashboard' => __( 'Dashboard', 'advanced-dashboard-widgets' ),
			'cleanup'   => __( 'Clean-up', 'advanced-dashboard-widgets' ),
			'services'  => __( 'External services', 'advanced-dashboard-widgets' ),
		);
	}

	/**
	 * Everything is off by default except hiding WordPress's own dashboard
	 * widgets. External services stay off until an admin opts in.
	 */
	/**
	 * Setting keys, without their labels. defaults() runs on every request,
	 * before init, so it must not touch translated strings.
	 */
	const KEYS = array( 'hide_core_widgets', 'disable_comments', 'hide_settings_widget', 'ip_lookup', 'rdap_lookup', 'php_releases', 'doh_fallback' );

	public static function defaults() {
		$defaults                      = array_fill_keys( self::KEYS, false );
		$defaults['hide_core_widgets'] = true;
		return $defaults;
	}

	/**
	 * Whether a setting is on. Each can also be forced with a filter,
	 * e.g. add_filter( 'advdw_enable_ip_lookup', '__return_true' ).
	 *
	 * @param string $key Setting key.
	 * @return bool
	 */
	public static function enabled( $key ) {
		$settings = wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
		$value    = ! empty( $settings[ $key ] );

		switch ( $key ) {
			case 'hide_core_widgets':
				return (bool) apply_filters( 'advdw_hide_core_widgets', $value );
			case 'disable_comments':
				return (bool) apply_filters( 'advdw_disable_comments', $value );
			case 'hide_settings_widget':
				return (bool) apply_filters( 'advdw_hide_settings_widget', $value );
			case 'ip_lookup':
				return (bool) apply_filters( 'advdw_enable_ip_lookup', $value );
			case 'rdap_lookup':
				return (bool) apply_filters( 'advdw_enable_rdap_lookup', $value );
			case 'php_releases':
				return (bool) apply_filters( 'advdw_enable_php_releases', $value );
			case 'doh_fallback':
				return (bool) apply_filters( 'advdw_enable_doh_fallback', $value );
		}

		return $value;
	}

	/* ------------------------------------------------------------------
	 * "Enable for": everyone, one user, or one IP address
	 * ------------------------------------------------------------------ */

	/**
	 * Who the plugin is switched on for.
	 *
	 * @return array{scope:string,user:int,ip:string} scope is 'admins' (default), 'user' or 'ip'.
	 */
	public static function access() {
		$settings = (array) get_option( self::OPTION, array() );
		$scope    = isset( $settings['enabled_for'] ) && in_array( $settings['enabled_for'], array( 'user', 'ip' ), true ) ? $settings['enabled_for'] : 'admins';
		return array(
			'scope' => $scope,
			'user'  => isset( $settings['enabled_user'] ) ? (int) $settings['enabled_user'] : 0,
			'ip'    => isset( $settings['enabled_ip'] ) ? (string) $settings['enabled_ip'] : '',
		);
	}

	/**
	 * The visitor's IP address. Uses REMOTE_ADDR only, since forwarded
	 * headers can be faked. Behind a proxy, filter 'advdw_client_ip'.
	 *
	 * @return string
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip = (string) apply_filters( 'advdw_client_ip', $ip );
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Whether the plugin is switched on for the current request.
	 *
	 * @return bool
	 */
	public static function active_for_current() {
		$access = self::access();
		switch ( $access['scope'] ) {
			case 'user':
				$active = $access['user'] && get_current_user_id() === $access['user'];
				break;
			case 'ip':
				$active = $access['ip'] && self::client_ip() === $access['ip'];
				break;
			default:
				$active = true;
		}
		return (bool) apply_filters( 'advdw_active_for_current', $active, $access );
	}

	/**
	 * Choices for the "Enable for" radios: value => label. Values carry the
	 * user ID or IP address, so saving keeps the current choice as it is.
	 * "Only me" and "Only my IP" use whoever is saving the form.
	 *
	 * @return array
	 */
	private static function access_choices() {
		$access  = self::access();
		$me      = wp_get_current_user();
		$ip      = self::client_ip();
		$choices = array( 'admins' => __( 'Administrators only', 'advanced-dashboard-widgets' ) );

		/* translators: %s: username */
		$choices[ 'user:' . $me->ID ] = sprintf( __( 'Only me (%s)', 'advanced-dashboard-widgets' ), $me->user_login );
		if ( 'user' === $access['scope'] && $access['user'] !== $me->ID ) {
			$other = get_userdata( $access['user'] );
			/* translators: %s: username */
			$choices[ 'user:' . $access['user'] ] = sprintf( __( 'Only %s', 'advanced-dashboard-widgets' ), $other ? $other->user_login : '#' . $access['user'] );
		}
		if ( $ip ) {
			/* translators: %s: IP address */
			$choices[ 'ip:' . $ip ] = sprintf( __( 'Only my IP address (%s)', 'advanced-dashboard-widgets' ), $ip );
		}
		if ( 'ip' === $access['scope'] && $access['ip'] !== $ip ) {
			/* translators: %s: IP address */
			$choices[ 'ip:' . $access['ip'] ] = sprintf( __( 'Only IP address %s', 'advanced-dashboard-widgets' ), $access['ip'] );
		}
		return $choices;
	}

	/** @return string The checked "Enable for" value. */
	private static function access_value() {
		$access = self::access();
		if ( 'user' === $access['scope'] ) {
			return 'user:' . $access['user'];
		}
		if ( 'ip' === $access['scope'] ) {
			return 'ip:' . $access['ip'];
		}
		return $access['scope'];
	}

	/**
	 * Radios for "Enable for", shared by the settings page and the welcome banner.
	 *
	 * @param string $id_prefix Prefix for input IDs.
	 * @param bool   $breaks    Line breaks between choices (settings page, where the plugin CSS isn't loaded).
	 */
	public static function render_access_radios( $id_prefix, $breaks = false ) {
		$current = self::access_value();
		$i       = 0;
		foreach ( self::access_choices() as $value => $label ) {
			$id = $id_prefix . '_' . ( $i++ );
			printf(
				'<label class="advdw-access-choice" for="%1$s"><input type="radio" id="%1$s" name="%2$s" value="%3$s" %4$s> %5$s</label>',
				esc_attr( $id ),
				esc_attr( self::OPTION . '[enabled_for]' ),
				esc_attr( $value ),
				checked( $current, $value, false ),
				esc_html( $label )
			);
			if ( $breaks ) {
				echo '<br>';
			}
		}
	}

	public static function render_access_field() {
		?>
		<fieldset>
			<legend class="screen-reader-text"><?php esc_html_e( 'Enable for', 'advanced-dashboard-widgets' ); ?></legend>
			<?php self::render_access_radios( 'advdw_enabled_for', true ); ?>
		</fieldset>
		<p class="description"><?php esc_html_e( 'Everyone else sees the standard WordPress dashboard, without this plugin\'s widgets, tools or welcome banner. This settings page stays available to all administrators, so access can always be changed here. If your IP address changes, the plugin switches off until you choose your new one.', 'advanced-dashboard-widgets' ); ?></p>
		<?php
	}

	/**
	 * Parse a posted "Enable for" value. Only "everyone", the person saving
	 * (or their IP), or the choice already saved are accepted.
	 *
	 * @param string $value Posted value.
	 * @return array{scope:string,user:int,ip:string}
	 */
	private static function sanitize_access( $value ) {
		$value = is_string( $value ) ? $value : 'admins';
		$old   = self::access();
		if ( 0 === strpos( $value, 'user:' ) ) {
			$id = (int) substr( $value, 5 );
			if ( $id && ( get_current_user_id() === $id || ( 'user' === $old['scope'] && $old['user'] === $id ) ) ) {
				return array( 'scope' => 'user', 'user' => $id, 'ip' => '' );
			}
		} elseif ( 0 === strpos( $value, 'ip:' ) ) {
			$ip = substr( $value, 3 );
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) && ( self::client_ip() === $ip || ( 'ip' === $old['scope'] && $old['ip'] === $ip ) ) ) {
				return array( 'scope' => 'ip', 'user' => 0, 'ip' => $ip );
			}
		} elseif ( 'admins' === $value ) {
			return array( 'scope' => 'admins', 'user' => 0, 'ip' => '' );
		}
		return $old;
	}

	public static function url() {
		return admin_url( 'options-general.php?page=' . self::PAGE );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'advanced-dashboard-widgets' ) . '</a>' );
		return $links;
	}

	/* ------------------------------------------------------------------
	 * Settings API
	 * ------------------------------------------------------------------ */

	public static function register_page() {
		add_options_page(
			__( 'Advanced Dashboard Widgets', 'advanced-dashboard-widgets' ),
			__( 'Dashboard Widgets', 'advanced-dashboard-widgets' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function register_settings() {
		register_setting(
			self::PAGE,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);

		$sections = self::sections();

		foreach ( $sections as $section => $title ) {
			add_settings_section(
				$section,
				$title,
				'services' === $section ? array( __CLASS__, 'render_services_intro' ) : '__return_false',
				self::PAGE
			);
		}

		add_settings_field(
			'advdw_enabled_for',
			__( 'Enable for', 'advanced-dashboard-widgets' ),
			array( __CLASS__, 'render_access_field' ),
			self::PAGE,
			'dashboard'
		);

		foreach ( self::fields() as $key => $field ) {
			add_settings_field(
				'advdw_' . $key,
				$field['label'],
				array( __CLASS__, 'render_field' ),
				self::PAGE,
				$field['section'],
				array(
					'key'       => $key,
					'label_for' => 'advdw_' . $key,
				)
			);
		}
	}

	/**
	 * Keys of the settings that contact a third-party service.
	 *
	 * @return string[]
	 */
	public static function service_keys() {
		return array_keys( wp_list_filter( self::fields(), array( 'section' => 'services' ) ) );
	}

	public static function sanitize( $input ) {
		$clean = self::defaults();
		foreach ( array_keys( $clean ) as $key ) {
			$clean[ $key ] = ! empty( $input[ $key ] );
		}

		// "Enable for" (kept as it is if the form didn't include it).
		if ( isset( $input['enabled_for'], $input['enabled_user'], $input['enabled_ip'] ) && in_array( $input['enabled_for'], array( 'admins', 'user', 'ip' ), true ) ) {
			// Already clean (WordPress can sanitize twice when the option is first added).
			$access = array(
				'scope' => $input['enabled_for'],
				'user'  => (int) $input['enabled_user'],
				'ip'    => filter_var( $input['enabled_ip'], FILTER_VALIDATE_IP ) ? $input['enabled_ip'] : '',
			);
		} else {
			$access = isset( $input['enabled_for'] ) ? self::sanitize_access( $input['enabled_for'] ) : self::access();
		}
		$clean['enabled_for']  = $access['scope'];
		$clean['enabled_user'] = $access['user'];
		$clean['enabled_ip']   = $access['ip'];

		// The welcome banner has one switch for all external services.
		if ( ! empty( $input['from_welcome'] ) ) {
			foreach ( self::service_keys() as $key ) {
				$clean[ $key ] = ! empty( $input['external_services'] );
			}
			// And one for remote updates, stored with the connections rather than here.
			if ( ! empty( $input['remote_updates_shown'] ) && current_user_can( 'manage_options' ) ) {
				ADVDW_Connections::apply_update_choice( ! empty( $input['remote_updates'] ) );
			}
		}

		// Drop cached lookups so the dashboard reflects the new settings straight away.
		delete_site_transient( 'advdw_geo' );
		delete_site_transient( 'advdw_php_branches' );
		delete_site_transient( 'advdw_domain_' . md5( ADVDW_DNS::site_host() ) );

		return $clean;
	}

	public static function render_services_intro() {
		echo '<p>' . esc_html__( 'These optional features send a small amount of information to a third-party service. They are all off by default. Results are cached for 12 hours, and nothing is sent until a dashboard widget needs the data.', 'advanced-dashboard-widgets' ) . '</p>';
	}

	public static function render_field( $args ) {
		$key    = $args['key'];
		$fields = self::fields();
		$value  = self::enabled( $key );
		?>
		<label for="<?php echo esc_attr( $args['label_for'] ); ?>">
			<input type="checkbox" id="<?php echo esc_attr( $args['label_for'] ); ?>" name="<?php echo esc_attr( self::OPTION . '[' . $key . ']' ); ?>" value="1" <?php checked( $value ); ?>>
			<?php esc_html_e( 'Enable', 'advanced-dashboard-widgets' ); ?>
		</label>
		<p class="description"><?php echo wp_kses( $fields[ $key ]['description'], array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true ) ) ); ?></p>
		<?php
	}

	/**
	 * The settings form inside the dashboard welcome banner, laid out as one
	 * row: hide core widgets, one switch for all external services, who
	 * it's enabled for, then the
	 * buttons. It posts to options.php, which redirects back to the dashboard.
	 * "Save and close" also turns on hide_settings_widget, so the banner goes away.
	 */
	public static function render_welcome_form() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$fields   = self::fields();
		$services = self::service_keys();
		$all_on   = count( array_filter( array_map( array( __CLASS__, 'enabled' ), $services ) ) ) === count( $services );
		$link     = '<a href="%1$s" target="_blank" rel="noopener">%2$s</a>';
		$services_desc = sprintf(
			/* translators: 1: ipinfo.io link, 2: rdap.org link, 3: php.net link, 4: Cloudflare link */
			__( 'Adds hosting location, domain registration and expiry dates, latest PHP release checks, and a DNS fallback. Your server\'s IP address and domain are shared with %1$s, %2$s, %3$s and %4$s. Results are cached for 12 hours.', 'advanced-dashboard-widgets' ),
			sprintf( $link, 'https://ipinfo.io/', 'ipinfo.io' ),
			sprintf( $link, 'https://about.rdap.org/', 'rdap.org' ),
			sprintf( $link, 'https://www.php.net/', 'php.net' ),
			sprintf( $link, 'https://one.one.one.one/', 'Cloudflare' )
		);
		$allow   = array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true ) );
		$updates = ADVDW_Connections::enabled() && ADVDW_Connections::updates_allowed() && ADVDW_Connections::can_grant_updates();
		if ( $updates ) {
			$connected = count( ADVDW_Connections::all() );
			$checked   = $connected ? ADVDW_Connections::all_allow_updates() : ADVDW_Connections::default_allows_updates();
		}
		?>
		<form class="advdw-welcome-form<?php echo $updates ? ' has-updates' : ''; ?>" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>" method="post">
			<?php settings_fields( self::PAGE ); ?>
			<input type="hidden" name="<?php echo esc_attr( self::OPTION . '[from_welcome]' ); ?>" value="1">
			<?php
			// Settings the banner doesn't show keep their current values.
			foreach ( array_keys( $fields ) as $key ) {
				if ( ! in_array( $key, array_merge( array( 'hide_core_widgets', 'hide_settings_widget' ), $services ), true ) && self::enabled( $key ) ) {
					printf( '<input type="hidden" name="%s" value="1">', esc_attr( self::OPTION . '[' . $key . ']' ) );
				}
			}
			?>
			<div class="advdw-welcome-setting">
				<input type="checkbox" id="advdw_welcome_hide_core_widgets" name="<?php echo esc_attr( self::OPTION . '[hide_core_widgets]' ); ?>" value="1" <?php checked( self::enabled( 'hide_core_widgets' ) ); ?>>
				<label for="advdw_welcome_hide_core_widgets">
					<strong><?php echo esc_html( $fields['hide_core_widgets']['label'] ); ?></strong>
					<span><?php esc_html_e( 'Removes At a Glance, Activity, Quick Draft, Site Health Status and Events & News, which this plugin replaces. Other plugins\' widgets stay.', 'advanced-dashboard-widgets' ); ?></span>
				</label>
			</div>
			<div class="advdw-welcome-setting">
				<input type="checkbox" id="advdw_welcome_external_services" name="<?php echo esc_attr( self::OPTION . '[external_services]' ); ?>" value="1" <?php checked( $all_on ); ?>>
				<label for="advdw_welcome_external_services">
					<strong><?php esc_html_e( 'Enable external lookups', 'advanced-dashboard-widgets' ); ?></strong>
					<span><?php echo wp_kses( $services_desc, $allow ); ?></span>
				</label>
			</div>
			<fieldset class="advdw-welcome-setting advdw-welcome-access">
				<legend><strong><?php esc_html_e( 'Enable for', 'advanced-dashboard-widgets' ); ?></strong></legend>
				<?php self::render_access_radios( 'advdw_welcome_enabled_for' ); ?>
				<span><?php esc_html_e( 'Everyone else sees the standard WordPress dashboard.', 'advanced-dashboard-widgets' ); ?></span>
			</fieldset>
			<?php if ( $updates ) : ?>
				<div class="advdw-welcome-setting advdw-welcome-updates">
					<input type="hidden" name="<?php echo esc_attr( self::OPTION . '[remote_updates_shown]' ); ?>" value="1">
					<input type="checkbox" id="advdw_welcome_remote_updates" name="<?php echo esc_attr( self::OPTION . '[remote_updates]' ); ?>" value="1" <?php checked( $checked ); ?>>
					<label for="advdw_welcome_remote_updates">
						<strong><?php esc_html_e( 'Allow dashboard updates', 'advanced-dashboard-widgets' ); ?></strong>
						<span>
							<?php
							if ( $connected ) {
								printf(
									/* translators: %d: number of connected dashboards */
									esc_html( _n( 'Lets your connected Advanced Dashboard Dashboard install the updates WordPress.org offers this site, as you, one at a time.', 'Lets your %d connected Advanced Dashboard Dashboards install the updates WordPress.org offers this site, as you, one at a time.', $connected, 'advanced-dashboard-widgets' ) ),
									(int) $connected
								);
							} else {
								esc_html_e( 'If you connect this site to an Advanced Dashboard Dashboard, let it install the updates WordPress.org offers this site, as you, one at a time. You still approve each connection.', 'advanced-dashboard-widgets' );
							}
							?>
						</span>
					</label>
				</div>
			<?php endif; ?>
			<div class="advdw-welcome-actions">
				<button type="submit" class="button button-hero advdw-welcome-primary" name="<?php echo esc_attr( self::OPTION . '[hide_settings_widget]' ); ?>" value="1"><?php esc_html_e( 'Save and close', 'advanced-dashboard-widgets' ); ?></button>
				<a class="advdw-welcome-secondary" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'More settings', 'advanced-dashboard-widgets' ); ?> &rarr;</a>
			</div>
		</form>
		<?php
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ADVDW_Connections::is_connect_screen() ) {
			ADVDW_Connections::render_connect_screen();
			return;
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Advanced Dashboard Widgets', 'advanced-dashboard-widgets' ); ?></h1>
			<?php ADVDW_Connections::render_messages(); ?>
			<form action="options.php" method="post">
				<?php
				settings_fields( self::PAGE );
				do_settings_sections( self::PAGE );
				submit_button();
				?>
			</form>
			<hr>
			<?php ADVDW_Connections::render_settings_section(); ?>
		</div>
		<?php
	}
}
