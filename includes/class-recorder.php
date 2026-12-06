<?php
/**
 * Short browser recording. The administrator starts and stops it.
 * The cached HTML is the same for every visitor while a window is open;
 * the server drops reports outside the chosen scope. Cookie values,
 * query strings, and IP addresses are not stored.
 *
 * @package GDPR_Consent_Scanner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Collects cookie names and external script addresses for at most 20 minutes.
 */
class GDPR_CS_Recorder {

	const TTL = 1200;

	const MAX_ITEMS = 250;

	/**
	 * Front hooks. Called only while a window is open.
	 */
	public static function front() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 30 );
		add_filter( 'script_loader_tag', array( __CLASS__, 'script_tag' ), 10, 2 );
		add_action( 'shutdown', array( __CLASS__, 'capture_response_cookies' ), 0 );
	}

	/**
	 * Recorder script on public pages. It does nothing after the server refuses the scope.
	 */
	public static function enqueue() {
		if ( ! gdpr_cs_is_public_document() || ! gdpr_cs_recording_open() ) {
			return;
		}
		wp_enqueue_script(
			'gdpr-cs-recorder',
			GDPR_CS_URL . 'assets/js/recorder.js',
			array(),
			GDPR_CS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script(
			'gdpr-cs-recorder',
			'window.gdprCsRec=' . wp_json_encode(
				array(
					'url'   => esc_url_raw( rest_url( 'gdpr-consent/v1/record' ) ),
					'token' => gdpr_cs_public_token(),
					'until' => (int) gdpr_cs_config()['recording']['expires'],
				),
				JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
			) . ';',
			'before'
		);
	}

	/**
	 * Keep the recorder out of the consent blocker.
	 *
	 * @param string $tag    Script tag.
	 * @param string $handle Handle.
	 * @return string
	 */
	public static function script_tag( $tag, $handle ) {
		if ( 'gdpr-cs-recorder' !== $handle || false !== strpos( $tag, 'data-gdpr-ignore' ) ) {
			return $tag;
		}
		return str_replace( '<script ', '<script data-gdpr-ignore="1" ', $tag );
	}

	/**
	 * Open a window and purge the page cache so the recorder is in the HTML.
	 *
	 * @param string $scope admin|ip|any.
	 * @return array|WP_Error
	 */
	public static function start( $scope ) {
		if ( ! in_array( $scope, array( 'admin', 'ip', 'any' ), true ) ) {
			return new WP_Error( 'scope', __( 'Unknown recording scope.', 'gdpr-consent-scanner' ), array( 'status' => 400 ) );
		}
		$expires = time() + self::TTL;
		$user_id = get_current_user_id();
		$ip_hash = 'ip' === $scope ? GDPR_CS_Consent_Logger::hash_value( GDPR_CS_Consent_Logger::client_ip() ) : '';
		$config  = gdpr_cs_config();
		$config['recording'] = array(
			'active'  => 1,
			'scope'   => $scope,
			'expires' => $expires,
			'user_id' => $user_id,
			'ip_hash' => $ip_hash,
		);
		gdpr_cs_update_config( $config );
		self::write_items( array() );
		self::set_cookie( $user_id, $expires );
		gdpr_cs_purge_page_cache();
		return self::status();
	}

	/**
	 * Close the window, purge the cache, and return what was found.
	 *
	 * @return array
	 */
	public static function stop() {
		$config = gdpr_cs_config();
		$config['recording'] = array(
			'active'  => 0,
			'scope'   => 'admin',
			'expires' => 0,
			'user_id' => 0,
			'ip_hash' => '',
		);
		gdpr_cs_update_config( $config );
		self::clear_cookie();
		gdpr_cs_purge_page_cache();
		$status = self::status();
		$status['active']  = false;
		$status['message'] = __( 'Recording stopped.', 'gdpr-consent-scanner' );
		return $status;
	}

	/**
	 * Current window and the rows found so far.
	 *
	 * @return array
	 */
	public static function status() {
		$recording = gdpr_cs_config()['recording'];
		$items     = self::read_items();
		$active    = ! empty( $recording['active'] );
		$labels    = array(
			'admin' => __( 'This browser', 'gdpr-consent-scanner' ),
			'ip'    => __( 'This IP address', 'gdpr-consent-scanner' ),
			'any'   => __( 'Any visitor', 'gdpr-consent-scanner' ),
		);
		$scope     = isset( $recording['scope'] ) ? $recording['scope'] : 'admin';
		$label     = isset( $labels[ $scope ] ) ? $labels[ $scope ] : $labels['admin'];
		$count     = count( $items );
		if ( $active ) {
			$message = sprintf(
				/* translators: 1: scope label, 2: number of rows, 3: local stop time. */
				__( 'Recording is on (%1$s). Items found: %2$d. It stops at %3$s.', 'gdpr-consent-scanner' ),
				$label,
				$count,
				wp_date( 'H:i', (int) $recording['expires'] )
			);
		} else {
			$message = $count
				? sprintf(
					/* translators: %d: number of recorded rows. */
					__( 'Recording is off. Items found: %d. Save the classification to keep them.', 'gdpr-consent-scanner' ),
					$count
				)
				: __( 'Recording is off.', 'gdpr-consent-scanner' );
		}
		return array(
			'active'  => $active,
			'scope'   => $scope,
			'count'   => $count,
			'message' => $message,
			'items'   => $items,
		);
	}

	/**
	 * Accept one browser report.
	 *
	 * @param array $data Cookies and URLs.
	 * @return array|WP_Error
	 */
	public static function ingest( $data ) {
		if ( ! gdpr_cs_recording_open() ) {
			return array( 'accept' => false );
		}
		if ( ! self::scope_matches() ) {
			return array( 'accept' => false );
		}
		if ( ! self::rate_ok() ) {
			return new WP_Error( 'rate_limited', __( 'Too many requests.', 'gdpr-consent-scanner' ), array( 'status' => 429 ) );
		}
		$page    = self::page_url( isset( $data['page'] ) ? (string) $data['page'] : '' );
		$cookies = array();
		$urls    = array();
		if ( ! empty( $data['cookies'] ) && is_array( $data['cookies'] ) ) {
			foreach ( array_slice( $data['cookies'], 0, 40 ) as $name ) {
				$name = is_string( $name ) ? trim( $name ) : '';
				if ( preg_match( '/^[A-Za-z0-9_!#$%&\'*+.^`|~-]{1,80}$/', $name ) ) {
					$cookies[] = $name;
				}
			}
		}
		if ( ! empty( $data['urls'] ) && is_array( $data['urls'] ) ) {
			foreach ( array_slice( $data['urls'], 0, 30 ) as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$type = isset( $row['type'] ) ? sanitize_key( $row['type'] ) : 'script';
				$url  = self::resource_url( isset( $row['url'] ) ? (string) $row['url'] : '' );
				if ( '' !== $url ) {
					$urls[] = array(
						'type' => $type,
						'url'  => $url,
					);
				}
			}
		}
		if ( $cookies || $urls ) {
			self::store( $urls, $cookies, $page );
		}
		return array(
			'accept' => true,
			'count'  => count( self::read_items() ),
		);
	}

	/**
	 * Cookie names already on the response. Runs only for a matching public view.
	 */
	public static function capture_response_cookies() {
		if ( ! gdpr_cs_is_public_document() || ! gdpr_cs_recording_open() || ! self::scope_matches() ) {
			return;
		}
		$names = array();
		foreach ( headers_list() as $header ) {
			if ( 0 !== stripos( $header, 'Set-Cookie:' ) ) {
				continue;
			}
			$value = trim( substr( $header, 11 ) );
			$name  = strstr( $value, '=', true );
			if ( ! is_string( $name ) || ! preg_match( '/^[A-Za-z0-9_!#$%&\'*+.^`|~-]{1,80}$/', $name ) ) {
				continue;
			}
			if ( 'gdpr_cs_rec' === $name ) {
				continue;
			}
			$names[] = $name;
			if ( count( $names ) >= 20 ) {
				break;
			}
		}
		if ( ! $names ) {
			return;
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		self::store( array(), $names, home_url( $path ? $path : '/' ) );
	}

	/**
	 * True when this request belongs to the chosen scope.
	 *
	 * @return bool
	 */
	private static function scope_matches() {
		$recording = gdpr_cs_config()['recording'];
		if ( empty( $recording['active'] ) ) {
			return false;
		}
		if ( 'any' === $recording['scope'] ) {
			return true;
		}
		if ( 'ip' === $recording['scope'] ) {
			$hash = GDPR_CS_Consent_Logger::hash_value( GDPR_CS_Consent_Logger::client_ip() );
			return is_string( $recording['ip_hash'] ) && hash_equals( $recording['ip_hash'], $hash );
		}
		$cookie = isset( $_COOKIE['gdpr_cs_rec'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['gdpr_cs_rec'] ) ) : '';
		$expect = self::cookie_value( (int) $recording['user_id'], (int) $recording['expires'] );
		return '' !== $cookie && hash_equals( $expect, $cookie );
	}

	/**
	 * Merge observations into the recording file.
	 *
	 * @param array  $urls    External addresses.
	 * @param array  $cookies Cookie names.
	 * @param string $page    Page URL.
	 */
	private static function store( $urls, $cookies, $page ) {
		require_once GDPR_CS_PATH . 'includes/class-domain-scanner.php';
		GDPR_CS_Consent_Logger::update_locked(
			self::file(),
			function ( $raw ) use ( $urls, $cookies, $page ) {
				$items = json_decode( (string) $raw, true );
				if ( ! is_array( $items ) ) {
					$items = array();
				}
				$found = array();
				foreach ( $cookies as $name ) {
					$row = GDPR_CS_Domain_Scanner::observe( 'cookie', $name, $page );
					if ( $row ) {
						$found[] = $row;
					}
				}
				foreach ( $urls as $url ) {
					$row = GDPR_CS_Domain_Scanner::observe( $url['type'], $url['url'], $page );
					if ( ! $row ) {
						continue;
					}
					array_unshift( $row['pages'], $url['url'] );
					$found[] = $row;
				}
				if ( ! $found ) {
					return null;
				}
				foreach ( $found as $row ) {
					if ( ! isset( $row['id'] ) ) {
						continue;
					}
					$id = (string) $row['id'];
					if ( isset( $items[ $id ] ) && is_array( $items[ $id ] ) ) {
						$pages = isset( $items[ $id ]['pages'] ) && is_array( $items[ $id ]['pages'] ) ? $items[ $id ]['pages'] : array();
						foreach ( (array) $row['pages'] as $seen ) {
							if ( is_string( $seen ) && '' !== $seen && ! in_array( $seen, $pages, true ) ) {
								$pages[] = $seen;
							}
						}
						$items[ $id ]['pages'] = array_slice( $pages, 0, 8 );
						continue;
					}
					if ( count( $items ) >= self::MAX_ITEMS ) {
						break;
					}
					$row['pages'] = array_slice( array_values( array_unique( array_filter( (array) $row['pages'] ) ) ), 0, 8 );
					$items[ $id ] = $row;
				}
				$json = wp_json_encode( $items );
				return is_string( $json ) ? $json : null;
			}
		);
	}

	/**
	 * Replace the recording file.
	 *
	 * @param array $items Items keyed by id.
	 */
	private static function write_items( $items ) {
		$path = self::file();
		$dir  = dirname( $path );
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		file_put_contents( $path, wp_json_encode( $items ), LOCK_EX );
	}

	/**
	 * Rows for the scanner table.
	 *
	 * @return array
	 */
	private static function read_items() {
		$path = self::file();
		if ( ! is_readable( $path ) ) {
			return array();
		}
		$items = json_decode( (string) file_get_contents( $path ), true );
		if ( ! is_array( $items ) ) {
			return array();
		}
		return array_values( $items );
	}

	/**
	 * Recording file inside the secret log directory.
	 *
	 * @return string
	 */
	private static function file() {
		return GDPR_CS_Consent_Logger::base_dir() . '/recording.json';
	}

	/**
	 * Separate from the consent log limit: 60 reports per IP and 800 overall, each 10 minutes.
	 *
	 * @return bool
	 */
	private static function rate_ok() {
		$ok = false;
		GDPR_CS_Consent_Logger::update_locked(
			GDPR_CS_Consent_Logger::base_dir() . '/record-rate.json',
			function ( $raw ) use ( &$ok ) {
				$now  = time();
				$data = json_decode( (string) $raw, true );
				if ( ! is_array( $data ) || empty( $data['reset'] ) || $now - (int) $data['reset'] > 600 ) {
					$data = array(
						'reset'  => $now,
						'global' => 0,
						'ips'    => array(),
					);
				}
				$ip   = GDPR_CS_Consent_Logger::hash_value( GDPR_CS_Consent_Logger::client_ip() );
				$used = isset( $data['ips'][ $ip ] ) ? (int) $data['ips'][ $ip ] : 0;
				if ( $data['global'] >= 800 || $used >= 60 || count( $data['ips'] ) >= 2000 ) {
					return null;
				}
				$data['global']++;
				$data['ips'][ $ip ] = $used + 1;
				$json = wp_json_encode( $data );
				if ( ! is_string( $json ) ) {
					return null;
				}
				$ok = true;
				return $json;
			}
		);
		return $ok;
	}

	/**
	 * Same-host page without a query string.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function page_url( $url ) {
		$url = esc_url_raw( strtok( (string) $url, '#' ) );
		$ask = strpos( $url, '?' );
		if ( false !== $ask ) {
			$url = substr( $url, 0, $ask );
		}
		if ( '' === $url || ! gdpr_cs_is_same_host( $url ) ) {
			return home_url( '/' );
		}
		return $url;
	}

	/**
	 * External http(s) address without a query string.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function resource_url( $url ) {
		$url = esc_url_raw( strtok( (string) $url, '#' ) );
		$ask = strpos( $url, '?' );
		if ( false !== $ask ) {
			$url = substr( $url, 0, $ask );
		}
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return '';
		}
		if ( ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return '';
		}
		if ( gdpr_cs_is_same_host( $url ) ) {
			return '';
		}
		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		if ( strlen( $path ) > 180 ) {
			$path = substr( $path, 0, 180 );
		}
		return strtolower( $parts['scheme'] ) . '://' . strtolower( $parts['host'] ) . $path;
	}

	/**
	 * HttpOnly marker for the administrator's browser.
	 *
	 * @param int $user_id User id.
	 * @param int $expires Unix time.
	 */
	private static function set_cookie( $user_id, $expires ) {
		setcookie(
			'gdpr_cs_rec',
			self::cookie_value( $user_id, $expires ),
			array(
				'expires'  => $expires,
				'path'     => self::cookie_path(),
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Drop the marker.
	 */
	private static function clear_cookie() {
		setcookie(
			'gdpr_cs_rec',
			'',
			array(
				'expires'  => time() - 3600,
				'path'     => self::cookie_path(),
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * @param int $user_id User id.
	 * @param int $expires Unix time.
	 * @return string
	 */
	private static function cookie_value( $user_id, $expires ) {
		return hash_hmac( 'sha256', $user_id . '|' . $expires . '|admin', wp_salt( 'auth' ) );
	}

	/**
	 * @return string
	 */
	private static function cookie_path() {
		$path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		return $path ? $path : '/';
	}
}
