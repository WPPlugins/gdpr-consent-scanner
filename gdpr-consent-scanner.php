<?php
/**
 * Plugin Name: GDPR Consent Scanner
 * Description: GDPR consent banner with prior blocking that keeps the page cache anonymous. Visitors accept, reject, or choose by category. A browser recorder classifies cookies and scripts, and consent is logged on the filesystem. No external services.
 * Version: 1.0.1
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Jose Mortellaro
 * Author URI: https://www.josemortellaro.com
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: gdpr-consent-scanner
 * Domain Path: /languages
 *
 * @package GDPR_Consent_Scanner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'GDPR_CS_VERSION', '1.0.1' );
define( 'GDPR_CS_FILE', __FILE__ );
define( 'GDPR_CS_PATH', plugin_dir_path( __FILE__ ) );
define( 'GDPR_CS_URL', plugin_dir_url( __FILE__ ) );
define( 'GDPR_CS_OPTION', 'gdpr_cs_config' );
define( 'GDPR_CS_TOKEN_OPTION', 'gdpr_log_dir_token' );
define( 'GDPR_CS_COOKIE', 'gdpr_consent_status' );
define( 'GDPR_CS_TTL_DAYS', 180 );

require_once GDPR_CS_PATH . 'includes/class-consent-logger.php';
require_once GDPR_CS_PATH . 'includes/class-cookie-blocker.php';
require_once GDPR_CS_PATH . 'includes/class-rest-api.php';

register_activation_hook( __FILE__, 'gdpr_cs_activate' );
register_deactivation_hook( __FILE__, 'gdpr_cs_deactivate' );

/**
 * Create the secret log directory and the compact autoloaded config.
 */
function gdpr_cs_activate() {
	GDPR_CS_Consent_Logger::install();
	$existing = get_option( GDPR_CS_OPTION, null );
	if ( ! is_array( $existing ) ) {
		add_option( GDPR_CS_OPTION, gdpr_cs_default_config(), '', true );
	}
	GDPR_CS_Consent_Logger::seed_catalog();
}

/**
 * Keep options and consent records. Scan progress expires on its own.
 */
function gdpr_cs_deactivate() {}

add_action( 'plugins_loaded', 'gdpr_cs_boot', 1 );
add_action( 'init', 'gdpr_cs_load_textdomain', 0 );

/**
 * Register the bundled language directory. WordPress loads it when a string is translated.
 */
function gdpr_cs_load_textdomain() {
	global $wp_textdomain_registry;
	if ( $wp_textdomain_registry instanceof WP_Textdomain_Registry ) {
		$wp_textdomain_registry->set_custom_path( 'gdpr-consent-scanner', GDPR_CS_PATH . 'languages' );
	}
}

/**
 * Translate a stored English label, including durations such as "90 days".
 *
 * @param string $text English source text.
 * @return string
 */
function gdpr_cs_translate( $text ) {
	$text = (string) $text;
	if ( '' === $text ) {
		return '';
	}
	if ( preg_match( '/^(\d+) (minute|hour|day|week|month|year)s?$/', $text, $matches ) ) {
		$number = (int) $matches[1];
		switch ( $matches[2] ) {
			case 'minute':
				/* translators: %d: number of minutes. */
				return sprintf( _n( '%d minute', '%d minutes', $number, 'gdpr-consent-scanner' ), $number );
			case 'hour':
				/* translators: %d: number of hours. */
				return sprintf( _n( '%d hour', '%d hours', $number, 'gdpr-consent-scanner' ), $number );
			case 'day':
				/* translators: %d: number of days. */
				return sprintf( _n( '%d day', '%d days', $number, 'gdpr-consent-scanner' ), $number );
			case 'week':
				/* translators: %d: number of weeks. */
				return sprintf( _n( '%d week', '%d weeks', $number, 'gdpr-consent-scanner' ), $number );
			case 'month':
				/* translators: %d: number of months. */
				return sprintf( _n( '%d month', '%d months', $number, 'gdpr-consent-scanner' ), $number );
			case 'year':
				/* translators: %d: number of years. */
				return sprintf( _n( '%d year', '%d years', $number, 'gdpr-consent-scanner' ), $number );
		}
	}
	$translations = get_translations_for_domain( 'gdpr-consent-scanner' );
	$translated   = $translations->translate( $text );
	return is_string( $translated ) && '' !== $translated ? $translated : $text;
}

/**
 * Register runtime hooks. Admin and scanner classes load only when needed.
 */
function gdpr_cs_boot() {
	GDPR_CS_Consent_Logger::init();
	GDPR_CS_Cookie_Blocker::init();
	add_action( 'rest_api_init', array( 'GDPR_CS_REST_API', 'register' ) );
	add_action( 'init', 'gdpr_cs_register_shortcode' );
	add_action( 'wp_enqueue_scripts', 'gdpr_cs_enqueue_front', 20 );
	add_action( 'wp_footer', 'gdpr_cs_render_banner', 5 );
	add_filter( 'plugin_action_links_' . plugin_basename( GDPR_CS_FILE ), 'gdpr_cs_action_links' );

	if ( gdpr_cs_recording_open() ) {
		require_once GDPR_CS_PATH . 'includes/class-recorder.php';
		GDPR_CS_Recorder::front();
	}

	if ( is_admin() ) {
		require_once GDPR_CS_PATH . 'admin/class-admin-page.php';
		GDPR_CS_Admin_Page::init();
	}
}

/**
 * Settings shortcut on the plugins screen.
 *
 * @param array $links Existing links.
 * @return array
 */
function gdpr_cs_action_links( $links ) {
	$url = admin_url( 'options-general.php?page=gdpr-consent-scanner' );
	array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'gdpr-consent-scanner' ) . '</a>' );
	return $links;
}

/**
 * Compact config stored in one autoloaded option. No extra query on the front.
 *
 * @return array
 */
function gdpr_cs_default_config() {
	return array(
		'enabled'             => 1,
		'policy_version'      => '1',
		'catalog_rev'         => 1,
		'banner_title'        => '',
		'banner_text'         => '',
		'privacy_policy_url'  => '',
		'cookie_policy_url'   => '',
		'show_badge'          => 1,
		'badge_label'         => '',
		'box_background'      => '#ffffff',
		'box_color'           => '#161616',
		'box_font_size'       => '1.25',
		'block_patterns'      => gdpr_cs_default_patterns(),
		'block_cookies'       => gdpr_cs_default_cookies(),
		'click_guards'        => array(),
		'frame_guards'        => array(),
		'recording'           => array(
			'active'  => 0,
			'scope'   => 'admin',
			'expires' => 0,
			'user_id' => 0,
			'ip_hash' => '',
		),
	);
}

/**
 * Baseline blocker signatures. Matched only inside script, iframe, img and link tags.
 *
 * @return array
 */
function gdpr_cs_default_patterns() {
	return array(
		'preferences' => array(),
		'analytics'   => array(
			'google-analytics.com',
			'googleanalytics.com',
			'clarity.ms',
			'hotjar.com',
			'hotjar.io',
			'static.hotjar.com',
			'script.hotjar.com',
			'matomo.js',
			'matomo.php',
			'_paq.push',
			'plausible.io',
			'usefathom.com',
			'cloudflareinsights.com',
			'gtag(',
			'_hjsettings',
			'clarity(',
		),
		'marketing'   => array(
			'googletagmanager.com',
			'connect.facebook.net',
			'fbevents.js',
			'facebook.com/tr',
			'fbq(',
			'googleadservices.com',
			'googlesyndication.com',
			'doubleclick.net',
			'google.com/pagead',
			'youtube.com/embed',
			'youtube-nocookie.com/embed',
			'youtube.com/iframe_api',
			'player.vimeo.com',
			'google.com/maps',
			'maps.googleapis.com',
			'maps.google.',
			'platform.twitter.com',
			'platform.x.com',
			'snap.licdn.com',
			'ads.linkedin.com',
			'analytics.tiktok.com',
			'ttq.load',
			'pintrk(',
			'ct.pinterest.com',
			'static.ads-twitter.com',
			'hs-scripts.com',
			'hs-analytics.net',
			'js.hs-scripts.com',
			'widget.intercom.io',
			'instagram.com/embed',
			'open.spotify.com/embed',
		),
	);
}

/**
 * Cookie names removed from Set-Cookie on public HTML responses.
 *
 * @return array
 */
function gdpr_cs_default_cookies() {
	return array(
		'_ga',
		'_ga_*',
		'_gid',
		'_gat',
		'_gat_*',
		'_gcl_au',
		'_gcl_aw',
		'_gac_*',
		'_fbp',
		'_fbc',
		'fr',
		'_hjsessionuser_*',
		'_hjsession_*',
		'_hjabsessioninprogress',
		'_clck',
		'_clsk',
		'_ttp',
		'_pin_unauth',
		'hubspotutk',
		'__hssc',
		'__hssrc',
		'__hstc',
		'intercom-id-*',
		'intercom-session-*',
		'_uetsid',
		'_uetvid',
		'muid',
		'bcookie',
		'li_sugr',
	);
}

/**
 * Effective config. The autoloaded option is already in memory.
 *
 * @return array
 */
function gdpr_cs_config( $refresh = false ) {
	static $config = null;
	if ( $refresh ) {
		$config = null;
	}
	if ( null !== $config ) {
		return $config;
	}

	$defaults = gdpr_cs_default_config();
	$saved    = get_option( GDPR_CS_OPTION, array() );
	$config   = $defaults;
	if ( is_array( $saved ) ) {
		foreach ( $saved as $key => $value ) {
			if ( array_key_exists( $key, $defaults ) ) {
				$config[ $key ] = $value;
			}
		}
	}

	$config['enabled']     = (int) ! empty( $config['enabled'] );
	$config['show_badge']  = (int) ! empty( $config['show_badge'] );
	$config['box_background'] = gdpr_cs_hex_color( $config['box_background'] );
	$config['box_color']      = gdpr_cs_hex_color( $config['box_color'] );
	if ( '' === $config['box_background'] ) {
		$config['box_background'] = '#ffffff';
	}
	if ( '' === $config['box_color'] ) {
		$config['box_color'] = '#161616';
	}
	$config['box_font_size'] = gdpr_cs_font_size( $config['box_font_size'] );
	$config['catalog_rev'] = max( 1, (int) $config['catalog_rev'] );
	$config['policy_version'] = substr( (string) $config['policy_version'], 0, 32 );
	if ( '' === $config['policy_version'] ) {
		$config['policy_version'] = '1';
	}
	if ( ! is_array( $config['block_patterns'] ) ) {
		$config['block_patterns'] = $defaults['block_patterns'];
	}
	foreach ( array( 'preferences', 'analytics', 'marketing' ) as $category ) {
		if ( ! isset( $config['block_patterns'][ $category ] ) || ! is_array( $config['block_patterns'][ $category ] ) ) {
			$config['block_patterns'][ $category ] = array();
		}
	}
	if ( ! is_array( $config['block_cookies'] ) ) {
		$config['block_cookies'] = $defaults['block_cookies'];
	}
	$config['recording']    = gdpr_cs_sanitize_recording( $config['recording'] );
	$config['click_guards'] = gdpr_cs_sanitize_click_guards( isset( $config['click_guards'] ) ? $config['click_guards'] : array() );
	$config['frame_guards'] = gdpr_cs_sanitize_click_guards( isset( $config['frame_guards'] ) ? $config['frame_guards'] : array() );

	$config = apply_filters( 'gdpr_cs_config', $config );
	return $config;
}

/**
 * Recording flag. Expired sessions stay off without an extra option write.
 *
 * @param mixed $recording Saved value.
 * @return array
 */
function gdpr_cs_sanitize_recording( $recording ) {
	$clean = array(
		'active'  => 0,
		'scope'   => 'admin',
		'expires' => 0,
		'user_id' => 0,
		'ip_hash' => '',
	);
	if ( ! is_array( $recording ) ) {
		return $clean;
	}
	$scope = isset( $recording['scope'] ) ? (string) $recording['scope'] : 'admin';
	if ( ! in_array( $scope, array( 'admin', 'ip', 'any' ), true ) ) {
		$scope = 'admin';
	}
	$hash = isset( $recording['ip_hash'] ) ? (string) $recording['ip_hash'] : '';
	$clean['scope']   = $scope;
	$clean['expires'] = isset( $recording['expires'] ) ? (int) $recording['expires'] : 0;
	$clean['user_id'] = isset( $recording['user_id'] ) ? (int) $recording['user_id'] : 0;
	$clean['ip_hash'] = preg_match( '/^[a-f0-9]{64}$/', $hash ) ? $hash : '';
	$open             = ! empty( $recording['active'] ) && $clean['expires'] > time();
	if ( 'ip' === $scope && '' === $clean['ip_hash'] ) {
		$open = false;
	}
	if ( 'admin' === $scope && $clean['user_id'] < 1 ) {
		$open = false;
	}
	$clean['active'] = $open ? 1 : 0;
	return $clean;
}

/**
 * True only while a recording window is open. No extra query.
 *
 * @return bool
 */
function gdpr_cs_recording_open() {
	$recording = gdpr_cs_config()['recording'];
	return ! empty( $recording['active'] );
}

/**
 * Persist a full config array and keep it autoloaded.
 *
 * @param array $config Config.
 */
function gdpr_cs_update_config( $config ) {
	$clean = gdpr_cs_default_config();
	foreach ( $clean as $key => $unused ) {
		if ( array_key_exists( $key, $config ) ) {
			$clean[ $key ] = $config[ $key ];
		}
	}
	update_option( GDPR_CS_OPTION, $clean, true );
	gdpr_cs_config( true );
}

/**
 * Cache-stable CSRF token. A WordPress nonce expires in cached HTML.
 *
 * @return string
 */
function gdpr_cs_public_token() {
	return hash_hmac( 'sha256', 'gdpr-consent-log', wp_salt( 'nonce' ) );
}

/**
 * Banner copy, falling back to the built-in Italian text.
 *
 * @return array
 */
function gdpr_cs_banner_copy() {
	$config = gdpr_cs_config();
	$title  = trim( (string) $config['banner_title'] );
	$text   = trim( (string) $config['banner_text'] );
	$badge  = trim( (string) $config['badge_label'] );

	if ( '' === $title ) {
		$title = __( 'Cookie notice', 'gdpr-consent-scanner' );
	}
	if ( '' === $text ) {
		$text = __( 'We use necessary cookies to run the site. With your consent we may also use preference, statistics, and marketing cookies, including from third parties. You can accept all, reject non-essential cookies, or choose by category. Rejecting is as easy as accepting, and you can change your mind at any time.', 'gdpr-consent-scanner' );
	}
	if ( '' === $badge ) {
		$badge = __( 'Manage consent', 'gdpr-consent-scanner' );
	}

	return array(
		'title'  => $title,
		'text'   => $text,
		'badge'  => $badge,
		'privacy'=> (string) $config['privacy_policy_url'],
		'cookie' => (string) $config['cookie_policy_url'],
	);
}

/**
 * Public front view: not admin, REST, AJAX, cron, feeds or system endpoints.
 *
 * @return bool
 */
function gdpr_cs_is_public_document() {
	if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
		return false;
	}
	if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
		return false;
	}
	if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
		return false;
	}
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		return false;
	}
	if ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() ) {
		return false;
	}
	if ( function_exists( 'is_feed' ) && is_feed() ) {
		return false;
	}
	if ( function_exists( 'is_robots' ) && is_robots() ) {
		return false;
	}
	if ( function_exists( 'is_trackback' ) && is_trackback() ) {
		return false;
	}
	if ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) {
		return false;
	}

	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	if ( 'GET' !== $method && 'HEAD' !== $method ) {
		return false;
	}

	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
	if ( gdpr_cs_is_system_path( $path ) ) {
		return false;
	}

	$config = gdpr_cs_config();
	if ( empty( $config['enabled'] ) ) {
		return false;
	}

	return (bool) apply_filters( 'gdpr_cs_is_public_document', true );
}

/**
 * Paths that must never be rewritten.
 *
 * @param string $path Request path.
 * @return bool
 */
function gdpr_cs_is_system_path( $path ) {
	if ( '' === $path ) {
		return false;
	}
	$needles = array(
		'wp-login.php',
		'wp-register.php',
		'wp-cron.php',
		'wp-comments-post.php',
		'admin-ajax.php',
		'wp-json/',
		'/cookie-log-',
		'xmlrpc.php',
	);
	foreach ( $needles as $needle ) {
		if ( false !== stripos( $path, $needle ) ) {
			return true;
		}
	}
	if ( strlen( $path ) >= 4 && 0 === substr_compare( $path, '.xml', -4, 4, true ) && false !== stripos( $path, 'sitemap' ) ) {
		return true;
	}
	if ( strlen( $path ) >= 10 && 0 === substr_compare( $path, 'robots.txt', -10, 10, true ) ) {
		return true;
	}
	if ( preg_match( '#/(feed|comments/feed)/?$#i', $path ) ) {
		return true;
	}
	return false;
}

/**
 * Banner text size in rem, shared by the title and the message.
 *
 * @param mixed $size Submitted size.
 * @return string
 */
function gdpr_cs_font_size( $size ) {
	$size = str_replace( ',', '.', trim( (string) $size ) );
	if ( ! is_numeric( $size ) ) {
		return '1.25';
	}
	$number = (float) $size;
	if ( $number < 0.75 ) {
		$number = 0.75;
	}
	if ( $number > 2.5 ) {
		$number = 2.5;
	}
	$text = rtrim( rtrim( sprintf( '%.2f', $number ), '0' ), '.' );
	return '' === $text ? '1.25' : $text;
}

/**
 * Keep a #rgb or #rrggbb value. Anything else becomes an empty string.
 *
 * @param mixed $color Raw color.
 * @return string
 */
function gdpr_cs_hex_color( $color ) {
	$color = sanitize_hex_color( is_string( $color ) ? $color : '' );
	return is_string( $color ) ? strtolower( $color ) : '';
}

/**
 * One CSS selector for a classified row. Empty when it is unsafe or too broad.
 *
 * @param mixed $selector Raw selector.
 * @return string
 */
function gdpr_cs_css_selector( $selector ) {
	$selector = trim( preg_replace( '/\s+/', ' ', (string) $selector ) );
	if ( '' === $selector ) {
		return '';
	}
	$length = function_exists( 'mb_strlen' ) ? mb_strlen( $selector ) : strlen( $selector );
	if ( $length < 2 || $length > 180 ) {
		return '';
	}
	if ( preg_match( '/[\x00-\x1F\x7F<{};\\\\`]|expression\s*\(|url\s*\(/i', $selector ) ) {
		return '';
	}
	if ( ! preg_match( '/^[\p{L}0-9_#.:\[*]/u', $selector ) ) {
		return '';
	}
	$bare = strtolower( (string) preg_replace( '/\s+/', '', $selector ) );
	if ( preg_match( '/^(?:\*|html|body|:root)(?:,(?:\*|html|body|:root))*$/', $bare ) ) {
		return '';
	}
	return $selector;
}

/**
 * Click warnings stored with the autoloaded config. Only rows that actually block.
 *
 * @param array $services Catalog rows.
 * @return array
 */
function gdpr_cs_click_guards( $services ) {
	$guards = array();
	$block  = array( 'preferences', 'analytics', 'marketing' );
	if ( ! is_array( $services ) ) {
		return $guards;
	}
	foreach ( $services as $service ) {
		if ( count( $guards ) >= 40 || ! is_array( $service ) ) {
			continue;
		}
		if ( isset( $service['enabled'] ) && empty( $service['enabled'] ) ) {
			continue;
		}
		$category = isset( $service['category'] ) ? (string) $service['category'] : '';
		if ( ! in_array( $category, $block, true ) ) {
			continue;
		}
		$selector = gdpr_cs_css_selector( isset( $service['selector'] ) ? $service['selector'] : '' );
		if ( '' === $selector ) {
			continue;
		}
		$blocks = false;
		if ( ! empty( $service['patterns'] ) && is_array( $service['patterns'] ) ) {
			foreach ( $service['patterns'] as $pattern ) {
				if ( is_string( $pattern ) && strlen( trim( $pattern ) ) >= 4 ) {
					$blocks = true;
					break;
				}
			}
		}
		if ( ! $blocks && ! empty( $service['cookies'] ) && is_array( $service['cookies'] ) ) {
			foreach ( $service['cookies'] as $cookie ) {
				if ( is_array( $cookie ) && ! empty( $cookie['name'] ) ) {
					$blocks = true;
					break;
				}
			}
		}
		if ( ! $blocks ) {
			continue;
		}
		$name = sanitize_text_field( isset( $service['name'] ) ? (string) $service['name'] : '' );
		if ( function_exists( 'mb_substr' ) ) {
			$name = mb_substr( $name, 0, 160 );
		} elseif ( strlen( $name ) > 160 ) {
			$name = substr( $name, 0, 160 );
		}
		if ( '' === $name ) {
			continue;
		}
		$guards[] = array(
			'selector' => $selector,
			'category' => $category,
			'name'     => $name,
		);
	}
	return $guards;
}

/**
 * Placeholder warnings for a blocked iframe. Only rows that block a script address.
 *
 * @param array $services Catalog rows.
 * @return array
 */
function gdpr_cs_frame_guards( $services ) {
	$guards = array();
	$block  = array( 'preferences', 'analytics', 'marketing' );
	if ( ! is_array( $services ) ) {
		return $guards;
	}
	foreach ( $services as $service ) {
		if ( count( $guards ) >= 40 || ! is_array( $service ) ) {
			continue;
		}
		if ( isset( $service['enabled'] ) && empty( $service['enabled'] ) ) {
			continue;
		}
		$category = isset( $service['category'] ) ? (string) $service['category'] : '';
		if ( ! in_array( $category, $block, true ) ) {
			continue;
		}
		$selector = gdpr_cs_css_selector( isset( $service['frame_selector'] ) ? $service['frame_selector'] : '' );
		if ( '' === $selector ) {
			continue;
		}
		$blocks = false;
		if ( ! empty( $service['patterns'] ) && is_array( $service['patterns'] ) ) {
			foreach ( $service['patterns'] as $pattern ) {
				if ( is_string( $pattern ) && strlen( trim( $pattern ) ) >= 4 ) {
					$blocks = true;
					break;
				}
			}
		}
		if ( ! $blocks ) {
			continue;
		}
		$name = sanitize_text_field( isset( $service['name'] ) ? (string) $service['name'] : '' );
		if ( function_exists( 'mb_substr' ) ) {
			$name = mb_substr( $name, 0, 160 );
		} elseif ( strlen( $name ) > 160 ) {
			$name = substr( $name, 0, 160 );
		}
		if ( '' === $name ) {
			continue;
		}
		$guards[] = array(
			'selector' => $selector,
			'category' => $category,
			'name'     => $name,
		);
	}
	return $guards;
}

/**
 * Drop stored click warnings that are no longer safe.
 *
 * @param mixed $guards Saved guards.
 * @return array
 */
function gdpr_cs_sanitize_click_guards( $guards ) {
	$clean = array();
	$block = array( 'preferences', 'analytics', 'marketing' );
	if ( ! is_array( $guards ) ) {
		return $clean;
	}
	foreach ( $guards as $guard ) {
		if ( count( $clean ) >= 40 || ! is_array( $guard ) ) {
			continue;
		}
		$selector = gdpr_cs_css_selector( isset( $guard['selector'] ) ? $guard['selector'] : '' );
		$category = isset( $guard['category'] ) ? (string) $guard['category'] : '';
		$name     = sanitize_text_field( isset( $guard['name'] ) ? (string) $guard['name'] : '' );
		if ( function_exists( 'mb_substr' ) ) {
			$name = mb_substr( $name, 0, 160 );
		} elseif ( strlen( $name ) > 160 ) {
			$name = substr( $name, 0, 160 );
		}
		if ( '' === $selector || '' === $name || ! in_array( $category, $block, true ) ) {
			continue;
		}
		$clean[] = array(
			'selector' => $selector,
			'category' => $category,
			'name'     => $name,
		);
	}
	return $clean;
}

/**
 * Custom background and text for the banner box and the noscript notice.
 *
 * @param array $config Config.
 * @return string
 */
function gdpr_cs_banner_color_css( $config ) {
	$background = gdpr_cs_hex_color( isset( $config['box_background'] ) ? $config['box_background'] : '' );
	$color      = gdpr_cs_hex_color( isset( $config['box_color'] ) ? $config['box_color'] : '' );
	if ( '' === $background ) {
		$background = '#ffffff';
	}
	if ( '' === $color ) {
		$color = '#161616';
	}
	$size = gdpr_cs_font_size( isset( $config['box_font_size'] ) ? $config['box_font_size'] : '' );
	return '.gdpr-cs__box,.gdpr-cs-noscript,.gdpr-cs-click,.gdpr-cs-slot{background:' . $background . ';color:' . $color . ';border-color:' . $color . '}'
		. '.gdpr-cs__box .gdpr-cs__title,.gdpr-cs__box .gdpr-cs__text{font-size:' . $size . 'rem}'
		. '.gdpr-cs__box .gdpr-cs__title,.gdpr-cs__box .gdpr-cs__cat small{color:inherit}'
		. '.gdpr-cs__x{background:' . $color . ';color:' . $background . ';border-color:' . $color . '}'
		. '.gdpr-cs__x:hover,.gdpr-cs__x:focus-visible{background:' . $background . ';color:' . $color . ';border-color:' . $color . '}'
		. '@media (forced-colors:active){.gdpr-cs__box,.gdpr-cs-noscript,.gdpr-cs-click,.gdpr-cs-slot,.gdpr-cs__x,.gdpr-cs-click__close{background:Canvas;color:CanvasText;border-color:CanvasText}}';
}

/**
 * Front assets: one deferred file and one small stylesheet, public pages only.
 */
function gdpr_cs_enqueue_front() {
	if ( ! gdpr_cs_is_public_document() ) {
		return;
	}

	$config = gdpr_cs_config();
	$front  = array(
		'version'  => (string) $config['policy_version'],
		'days'     => (int) GDPR_CS_TTL_DAYS,
		'cookie'   => GDPR_CS_COOKIE,
		'log'      => esc_url_raw( rest_url( 'gdpr-consent/v1/log' ) ),
		'services' => esc_url_raw( rest_url( 'gdpr-consent/v1/services' ) ) . '?v=' . rawurlencode( (string) $config['catalog_rev'] ),
		'token'    => gdpr_cs_public_token(),
		'i18n'     => array(
			'loading'     => __( 'Loading list…', 'gdpr-consent-scanner' ),
			'unavailable' => __( 'List unavailable. You can still choose the categories.', 'gdpr-consent-scanner' ),
			'empty'       => __( 'No cookie or service is classified in this category.', 'gdpr-consent-scanner' ),
			'provider'    => __( 'Provider', 'gdpr-consent-scanner' ),
			'duration'    => __( 'Duration', 'gdpr-consent-scanner' ),
			'purpose'     => __( 'Purpose', 'gdpr-consent-scanner' ),
		),
	);
	$guard_rows = array();
	if ( ! empty( $config['click_guards'] ) ) {
		foreach ( $config['click_guards'] as $guard ) {
			$guard_rows[] = array(
				'selector' => $guard['selector'],
				'category' => $guard['category'],
				'name'     => gdpr_cs_translate( $guard['name'] ),
			);
		}
	}
	$frame_rows = array();
	if ( ! empty( $config['frame_guards'] ) ) {
		foreach ( $config['frame_guards'] as $guard ) {
			$frame_rows[] = array(
				'selector' => $guard['selector'],
				'category' => $guard['category'],
				'name'     => gdpr_cs_translate( $guard['name'] ),
			);
		}
	}
	if ( $guard_rows || $frame_rows ) {
		$front['i18n']['preferences'] = __( 'Preferences', 'gdpr-consent-scanner' );
		$front['i18n']['analytics']   = __( 'Statistics', 'gdpr-consent-scanner' );
		$front['i18n']['marketing']   = __( 'Marketing', 'gdpr-consent-scanner' );
		$front['i18n']['review']      = __( 'Review preferences', 'gdpr-consent-scanner' );
	}
	if ( $guard_rows ) {
		$front['guards'] = $guard_rows;
		/* translators: 1: consent category, 2: cookies and services that stay off. */
		$front['i18n']['blocked'] = __( 'What you clicked may not work because a script or cookie for %1$s is blocked. Cookies and services turned off: %2$s.', 'gdpr-consent-scanner' );
	}
	if ( $frame_rows ) {
		$front['frames'] = $frame_rows;
		/* translators: 1: consent category, 2: cookies and services that stay off. */
		$front['i18n']['slot'] = __( 'This content is not loaded because a script or cookie for %1$s is blocked. Cookies and services turned off: %2$s.', 'gdpr-consent-scanner' );
	}

	wp_enqueue_style(
		'gdpr-cs-banner',
		GDPR_CS_URL . 'assets/css/banner-1.css',
		array(),
		GDPR_CS_VERSION
	);
	$color_css = gdpr_cs_banner_color_css( $config );
	if ( '' !== $color_css ) {
		wp_add_inline_style( 'gdpr-cs-banner', $color_css );
	}

	wp_enqueue_script(
		'gdpr-cs-banner',
		GDPR_CS_URL . 'assets/js/banner-1.js',
		array(),
		GDPR_CS_VERSION,
		array(
			'in_footer' => true,
			'strategy'  => 'defer',
		)
	);

	wp_add_inline_script(
		'gdpr-cs-banner',
		'window.gdprConsentConfig=' . wp_json_encode(
			$front,
			JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		) . ';',
		'before'
	);
}

/**
 * Add defer when a WordPress version ignores the strategy argument.
 *
 * @param string $tag    Script tag.
 * @param string $handle Handle.
 * @return string
 */
function gdpr_cs_defer_banner( $tag, $handle ) {
	if ( 'gdpr-cs-banner' !== $handle || false !== strpos( $tag, ' defer' ) ) {
		return $tag;
	}
	return str_replace( '<script ', '<script defer ', $tag );
}
add_filter( 'script_loader_tag', 'gdpr_cs_defer_banner', 10, 2 );

/**
 * Banner markup in the footer. Fixed positioning, hidden until a choice is missing.
 */
function gdpr_cs_render_banner() {
	if ( ! gdpr_cs_is_public_document() ) {
		return;
	}

	$config = gdpr_cs_config();
	$copy   = gdpr_cs_banner_copy();
	$allow  = array(
		'a'      => array(
			'href'   => true,
			'title'  => true,
			'target' => true,
			'rel'    => true,
		),
		'strong' => array(),
		'em'     => array(),
		'br'     => array(),
	);

	$categories = array(
		'necessary'   => array(
			__( 'Necessary', 'gdpr-consent-scanner' ),
			__( 'Required to run the site, remember this choice, and protect forms. Always on.', 'gdpr-consent-scanner' ),
			true,
		),
		'preferences' => array(
			__( 'Preferences', 'gdpr-consent-scanner' ),
			__( 'Remember optional choices, such as language or player settings, that are not essential.', 'gdpr-consent-scanner' ),
			false,
		),
		'analytics'   => array(
			__( 'Statistics', 'gdpr-consent-scanner' ),
			__( 'Measure visits and how the site is used, in aggregate.', 'gdpr-consent-scanner' ),
			false,
		),
		'marketing'   => array(
			__( 'Marketing', 'gdpr-consent-scanner' ),
			__( 'Used for embedded content, advertising, and profiling, including by third parties.', 'gdpr-consent-scanner' ),
			false,
		),
	);
	?>
	<div id="gdpr-cs" class="gdpr-cs" hidden role="dialog" aria-labelledby="gdpr-cs-title" aria-describedby="gdpr-cs-desc" data-nosnippet>
		<div class="gdpr-cs__box">
			<button type="button" class="gdpr-cs__x" data-gdpr-action="reject" aria-label="<?php echo esc_attr__( 'Reject non-essential cookies and close', 'gdpr-consent-scanner' ); ?>">
				<span aria-hidden="true">×</span>
			</button>
			<div data-gdpr-panel="main">
				<h2 id="gdpr-cs-title" class="gdpr-cs__title"><?php echo esc_html( $copy['title'] ); ?></h2>
				<p id="gdpr-cs-desc" class="gdpr-cs__text"><?php echo wp_kses( $copy['text'], $allow ); ?></p>
				<?php if ( $copy['privacy'] || $copy['cookie'] ) : ?>
					<p class="gdpr-cs__links">
						<?php if ( $copy['privacy'] ) : ?>
							<a href="<?php echo esc_url( $copy['privacy'] ); ?>"><?php echo esc_html__( 'Privacy Policy', 'gdpr-consent-scanner' ); ?></a>
						<?php endif; ?>
						<?php if ( $copy['cookie'] ) : ?>
							<a href="<?php echo esc_url( $copy['cookie'] ); ?>"><?php echo esc_html__( 'Cookie Policy', 'gdpr-consent-scanner' ); ?></a>
						<?php endif; ?>
					</p>
				<?php endif; ?>
				<div class="gdpr-cs__actions">
					<button type="button" class="gdpr-cs__btn" data-gdpr-action="accept"><?php echo esc_html__( 'Accept all', 'gdpr-consent-scanner' ); ?></button>
					<button type="button" class="gdpr-cs__btn" data-gdpr-action="reject"><?php echo esc_html__( 'Reject all', 'gdpr-consent-scanner' ); ?></button>
					<button type="button" class="gdpr-cs__btn" data-gdpr-action="customize"><?php echo esc_html__( 'Customize', 'gdpr-consent-scanner' ); ?></button>
				</div>
			</div>
			<div data-gdpr-panel="prefs" hidden>
				<h2 class="gdpr-cs__title"><?php echo esc_html__( 'Customize consent', 'gdpr-consent-scanner' ); ?></h2>
				<p class="gdpr-cs__text"><?php echo esc_html__( 'Turn on only the categories you want to allow. Necessary cookies stay on so the site can work and remember your choice.', 'gdpr-consent-scanner' ); ?></p>
				<p id="gdpr-cs-list" class="gdpr-cs__list" hidden></p>
				<div class="gdpr-cs__cats">
					<?php foreach ( $categories as $id => $category ) : ?>
						<div class="gdpr-cs__group">
							<label class="gdpr-cs__cat">
								<input type="checkbox" data-cat="<?php echo esc_attr( $id ); ?>" <?php echo $category[2] ? 'checked disabled' : ''; ?>>
								<span>
									<strong data-cat-label="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $category[0] ); ?></strong>
									<small><?php echo esc_html( $category[1] ); ?></small>
								</span>
							</label>
							<details class="gdpr-cs__acc" hidden>
								<summary><?php esc_html_e( 'Cookies and services', 'gdpr-consent-scanner' ); ?></summary>
								<div data-acc="<?php echo esc_attr( $id ); ?>"></div>
							</details>
						</div>
					<?php endforeach; ?>
				</div>
				<div class="gdpr-cs__actions">
					<button type="button" class="gdpr-cs__btn" data-gdpr-action="save"><?php echo esc_html__( 'Save choices', 'gdpr-consent-scanner' ); ?></button>
					<button type="button" class="gdpr-cs__btn" data-gdpr-action="accept"><?php echo esc_html__( 'Accept all', 'gdpr-consent-scanner' ); ?></button>
					<button type="button" class="gdpr-cs__btn" data-gdpr-action="reject"><?php echo esc_html__( 'Reject all', 'gdpr-consent-scanner' ); ?></button>
				</div>
				<button type="button" class="gdpr-cs__back" data-gdpr-action="back"><?php echo esc_html__( 'Back', 'gdpr-consent-scanner' ); ?></button>
			</div>
		</div>
	</div>
	<?php if ( ! empty( $config['show_badge'] ) ) : ?>
		<button type="button" id="gdpr-cs-badge" class="gdpr-cs-badge" hidden data-gdpr-manage="1"><?php echo esc_html( $copy['badge'] ); ?></button>
	<?php endif; ?>
	<?php if ( ! empty( $config['click_guards'] ) ) : ?>
		<div id="gdpr-cs-click" class="gdpr-cs-click" hidden>
			<p class="gdpr-cs-click__text"></p>
			<button type="button" class="gdpr-cs__btn" data-gdpr-action="customize"><?php echo esc_html__( 'Review preferences', 'gdpr-consent-scanner' ); ?></button>
			<button type="button" class="gdpr-cs-click__close" data-gdpr-click="close" aria-label="<?php echo esc_attr__( 'Close', 'gdpr-consent-scanner' ); ?>"><span aria-hidden="true">×</span></button>
		</div>
	<?php endif; ?>
	<noscript>
		<p class="gdpr-cs-noscript">
			<?php echo esc_html__( 'Non-essential cookies stay off because JavaScript is not available.', 'gdpr-consent-scanner' ); ?>
			<?php if ( $copy['cookie'] ) : ?>
				<a href="<?php echo esc_url( $copy['cookie'] ); ?>"><?php echo esc_html__( 'Cookie Policy', 'gdpr-consent-scanner' ); ?></a>
			<?php endif; ?>
		</p>
	</noscript>
	<?php
}

/**
 * Shortcode to reopen the choice at any time.
 */
function gdpr_cs_register_shortcode() {
	add_shortcode( 'gdpr_manage_consent', 'gdpr_cs_shortcode_manage' );
}

/**
 * Button that reopens the banner. Works from cached HTML.
 *
 * @param array $atts Attributes.
 * @return string
 */
function gdpr_cs_shortcode_manage( $atts ) {
	$atts  = shortcode_atts( array( 'label' => '' ), $atts, 'gdpr_manage_consent' );
	$label = trim( (string) $atts['label'] );
	if ( '' === $label ) {
		$label = gdpr_cs_banner_copy()['badge'];
	}
	return '<button type="button" class="gdpr-cs-manage" data-gdpr-manage="1">' . esc_html( $label ) . '</button>';
}

/**
 * Same-host check used by the scanner and by pattern suggestions.
 *
 * @param string $url URL.
 * @return bool
 */
function gdpr_cs_is_same_host( $url ) {
	$url = (string) $url;
	if ( '' === $url || 0 === strpos( $url, '/' ) || 0 === strpos( $url, '#' ) || 0 === strpos( $url, '?' ) ) {
		return 0 !== strpos( $url, '//' );
	}
	if ( 0 === strpos( $url, '//' ) ) {
		$host = wp_parse_url( 'http:' . $url, PHP_URL_HOST );
	} else {
		$host = wp_parse_url( $url, PHP_URL_HOST );
	}
	if ( ! $host ) {
		return true;
	}
	$home = wp_parse_url( home_url(), PHP_URL_HOST );
	return strtolower( (string) $host ) === strtolower( (string) $home );
}

/**
 * Purge full-page caches after texts, policy version or block rules change.
 */
function gdpr_cs_purge_page_cache() {
	if ( function_exists( 'rocket_clean_domain' ) ) {
		rocket_clean_domain();
	}
	if ( class_exists( 'LiteSpeed\\Purge' ) && method_exists( 'LiteSpeed\\Purge', 'purge_all' ) ) {
		\LiteSpeed\Purge::purge_all();
	}
	if ( function_exists( 'w3tc_flush_posts' ) ) {
		w3tc_flush_posts();
	}
	if ( function_exists( 'wp_cache_clear_cache' ) ) {
		wp_cache_clear_cache();
	}
	if ( function_exists( 'cache_enabler_clear_complete_cache' ) ) {
		cache_enabler_clear_complete_cache();
	}
	if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
		sg_cachepress_purge_cache();
	}
}
