=== Advanced Dashboard Widgets ===
Contributors: HarryChapp
Tags: dashboard, updates, site health, error log, email
Requires at least: 5.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A complete site overview on your dashboard: updates, plugins, themes, content, server, domain, email delivery, health checks and the PHP error log.

== Description ==

Advanced Dashboard Widgets replaces guesswork with a clear, at-a-glance picture of your WordPress site, built entirely with native WordPress admin styling.

**System Overview**

* WordPress version, active theme and plugin count, each with its update status
* Admin email address and search engine visibility
* WordPress, theme, plugin and translation updates listed separately
* "Update all" shows exactly what will be updated (with version numbers) before anything runs, then updates each item in turn without leaving the dashboard
* Changelog tooltips on every available update

**Plugins and Themes**

* Every installed plugin and theme with its version, status and available update
* Update, activate, deactivate, delete (with confirmation) and auto-update toggles for each item
* Filter box for long plugin lists; must-use plugins and drop-ins listed separately
* The active theme is shown first, with other installed themes in a collapsible list

**Content**

* Totals for every post type, including custom post types, with published, draft, pending, scheduled, private and trashed counts
* When each type was last edited, what was edited and by whom
* Media library totals by type, unattached files and total size on disk
* Users by role, and comment moderation counts

**Server, PHP and Database**

* Web server, operating system, disk space and timezone
* PHP version (with recommended-version check), memory and upload limits, OPcache and missing extensions
* Database server, version, name, host, size, table count and character set
* Domain details: DNS records (A, AAAA, CNAME, MX, NS, TXT, CAA, SOA) and SSL certificate issuer, expiry and validity
* Optional: hosting location and provider, and domain registration and expiry dates (see External services below)

**Email Delivery**

* Detects which plugin is sending your email (WP Mail SMTP, FluentSMTP, Post SMTP and many more) and shows its mailer, host, port and encryption. Passwords are never read.
* Records failed emails and shows errors reported by your SMTP plugin
* Checks your sending domain's SPF, DKIM and DMARC records
* Send a test email and see the result, including the SMTP conversation with credentials removed

**Debugging and Error Log**

* Error counts for the last 24 hours and by type (fatal, warning, notice, deprecated, database)
* Recent errors grouped by message, with stack traces
* View, download or clear the log; a full log viewer lives under Tools → Error Log
* Warns you if your debug.log can be downloaded by anyone from the web
* All debug-related settings (WP_DEBUG, WP_DEBUG_LOG, WP_DEBUG_DISPLAY and more) at a glance

**Health Checks**

* Your latest WordPress Site Health results, plus extra checks for HTTPS, object caching, autoloaded options, overdue cron events, background updates, the file editor, administrator accounts, unused plugins and themes, and disk space
* Passed checks are tucked away so problems stand out

**Connect to Advanced Dashboard Dashboard (optional)**

* See this site alongside your other sites in Advanced Dashboard Dashboard, a hub you host yourself
* Off until an administrator approves a connection. Connections are read only unless an administrator also allows the dashboard to install updates. A dashboard can never log in, see passwords, or change settings or content
* Every request from the dashboard is signed and checked, and appears in a connection activity log
* Disconnect at any time under Settings → Dashboard Widgets

The widgets are only shown to users who can manage options, and every action checks the matching WordPress capability, so `DISALLOW_FILE_MODS` and similar settings are respected.

== External services ==

This plugin can connect to the following third-party services. **The optional services are all turned off by default** and can be turned on under Settings → Dashboard Widgets. Nothing is sent until a dashboard widget needs the data, and results are cached for 12 hours.

= ipinfo.io (optional, off by default) =

Used to show the hosting location, network provider and public IP address of your server in the "Server, PHP & Database" widget. When enabled, your server makes a request to `https://ipinfo.io/json`. No data is included in the request, but ipinfo.io necessarily receives your server's public IP address.

* Terms of service: https://ipinfo.io/terms-of-service
* Privacy policy: https://ipinfo.io/privacy-policy

= rdap.org (optional, off by default) =

Used to show your domain's registrar, registration date, expiry date, nameservers and status. When enabled, your site's domain name is sent to `https://rdap.org/domain/{your-domain}`, which redirects the request to the official RDAP service run by your domain's registry.

* About and privacy: https://about.rdap.org/

= php.net (optional, off by default) =

Used to check whether your server is running the latest PHP release for its branch (for example 8.5.12 rather than 8.5.3), and whether that branch still receives security fixes. When enabled, your server requests `https://www.php.net/releases/branches.php`. No site details are included, but php.net necessarily receives your server's public IP address.

* Privacy policy: https://www.php.net/privacy.php

= Cloudflare DNS-over-HTTPS (optional, off by default) =

DNS records for the domain panel and the SPF/DKIM/DMARC email checks are normally looked up using your own server's DNS resolver, and no third party is contacted. Only if your server cannot perform DNS lookups, and this option is enabled, the plugin queries `https://cloudflare-dns.com/dns-query` instead. The host names being looked up (your site's domain and your email sending domain) are sent to Cloudflare.

* Privacy policy: https://developers.cloudflare.com/1.1.1.1/privacy/public-dns-resolver/
* Terms of use: https://www.cloudflare.com/website-terms/

= Advanced Dashboard Dashboard (optional, off until you connect) =

Advanced Dashboard Dashboard is a hub that shows many sites running this plugin in one place. You host it on your own server; it is not a third-party service. Nothing is sent until an administrator approves a connection, either from the dashboard or under Settings → Dashboard Widgets → Connections.

When connected, only the dashboard you approved can request information, and every request must be signed with that dashboard's key. It can request:

* A summary: WordPress, PHP and plugin versions, update counts, error counts, health check results, SSL, domain and email status, the site icon, and the site's admin email address. It contains no other email addresses, usernames or log contents, and the dashboard may keep it.
* Full details, the same as these widgets show, when someone opens this site in the dashboard. These are not stored by the dashboard. Database names, hosts and usernames, and the error log's location on the server, are never sent.

Connections are read only. An administrator who can install updates can also let a dashboard install them, with the "Allow dashboard updates" switch in the welcome banner (which also pre-ticks it for dashboards connected later), a tick box when approving, or "Allow updates" under Settings → Dashboard Widgets → Connections. The dashboard can then ask this site to install updates WordPress.org already offers it (WordPress, plugins, themes and translations), one at a time. Nothing else can be installed. The updates run as the administrator who allowed them, and stop if that user can no longer install updates. Each update is recorded in the connection activity log, and you can switch back to read only at any time. To turn remote updates off for every connection, add `define( 'ADVDW_DISABLE_REMOTE_UPDATES', true );` to wp-config.php (`DISALLOW_FILE_MODS` also turns them off).

While connecting, this site contacts the dashboard's address you entered or approved, to fetch its name and public key. When you disconnect, this site tells the dashboard. You can see every request in the connection activity log, and disconnect at any time. To turn connections off entirely, add `define( 'ADVDW_DISABLE_CONNECTIONS', true );` to wp-config.php.

= WordPress.org =

When you open a changelog tooltip for an available update, the plugin requests that plugin's or theme's details from the WordPress.org API (`https://api.wordpress.org`), exactly as WordPress's own "View details" links do. The plugin or theme slug is sent. Update checks themselves are performed by WordPress core.

* Privacy policy: https://wordpress.org/about/privacy/

= Your own site =

To check whether your SSL certificate is valid and whether your debug.log file is publicly downloadable, the plugin makes requests to your own site's address. No third party is involved.

== Installation ==

1. Upload the `advanced-dashboard-widgets` folder to `/wp-content/plugins/`, or install the plugin through the Plugins screen in WordPress.
2. Activate the plugin through the Plugins screen.
3. Visit your Dashboard. WordPress's default widgets are hidden automatically. Use the welcome banner (or Settings → Dashboard Widgets) to bring them back or enable the external lookups, then click Save and close.

You can rearrange, collapse or hide any widget using the dashboard's Screen Options, just like WordPress's own widgets.

== Frequently Asked Questions ==

= Who can see the widgets? =

Users with the `manage_options` capability (Administrators by default). Change this with the `advdw_capability` filter. Individual actions such as updating or deleting also require the matching WordPress capability.

= Why is the error log section empty? =

WordPress only writes a log when logging is enabled. Add `define( 'WP_DEBUG', true );` and `define( 'WP_DEBUG_LOG', true );` to wp-config.php. To avoid showing errors to visitors, also add `define( 'WP_DEBUG_DISPLAY', false );`.

= Does the "Update all" button update WordPress itself? =

Yes, if you select it. Plugins and themes are updated first, then translations, then WordPress core last. The site is briefly in maintenance mode while core files are replaced, exactly as when you update from Dashboard → Updates. Always keep a recent backup.

= DKIM shows as not found, but I know it's set up. Why? =

DKIM keys are stored under a "selector" chosen by your email provider, and DNS doesn't allow listing them. The plugin checks around 30 common selectors. If yours uses a custom one, it can't be detected automatically. You can add selectors with the `advdw_dkim_selectors` filter.

= Is the test email safe to send? =

Yes. It sends one short message to the address you enter, using whatever email setup your site already has. Any SMTP transcript shown has passwords and message contents removed.

= What can a connected dashboard do? =

By default, only read information: a summary, and full details while someone is viewing this site in the dashboard. If an administrator allows it, it can also install the updates WordPress.org offers this site. It can never change settings or content, install anything else, log in or see passwords. Connecting needs an administrator's approval on this site, and only HTTPS addresses are accepted.

= What happens if I change the security keys in wp-config.php? =

This site's connection key is encrypted with them, so existing connections stop working and are marked "Needs reconnecting". Disconnect and connect again.

= Can I turn the external lookups on without the settings screen? =

Yes, each has a filter: `advdw_enable_ip_lookup`, `advdw_enable_rdap_lookup` and `advdw_enable_doh_fallback`. For example: `add_filter( 'advdw_enable_ip_lookup', '__return_true' );`

== Screenshots ==

1. System Overview with update status, admin email and search engine visibility.
2. The "Update all" review window, showing every update with its version numbers.
3. Plugins widget with per-plugin update, deactivate and delete actions.
4. Content widget with post type, media and user summaries.
5. Server, PHP & Database widget with domain and DNS details.
6. Email Delivery widget with SPF, DKIM and DMARC checks and a test email.
7. Debugging & Error Log widget.

== Changelog ==

= 1.1.0 =
* New: optional connections to Advanced Dashboard Dashboard, a self-hosted hub for many sites. Off until an administrator approves a connection. Read only, unless an administrator also allows the dashboard to install updates.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.1.0 =
Adds optional connections to Advanced Dashboard Dashboard, read only unless you allow updates. Nothing changes until you connect a dashboard.

= 1.0.0 =
Initial release.
