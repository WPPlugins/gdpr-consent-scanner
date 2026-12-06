<?php
/**
 * Filesystem consent log. No database tables and no queries on page views.
 *
 * @package GDPR_Consent_Scanner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Secret directory, monthly NDJSON log, public-access blocks.
 */
class GDPR_CS_Consent_Logger {

	/**
	 * Block direct requests that still reach WordPress.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'block_direct_access' ), 0 );
	}

	/**
	 * Create the token and the protected directory.
	 */
	public static function install() {
		$token = get_option( GDPR_CS_TOKEN_OPTION, '' );
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			try {
				$token = bin2hex( random_bytes( 16 ) );
			} catch ( Exception $exception ) {
				$token = bin2hex( openssl_random_pseudo_bytes( 16 ) );
			}
			if ( ! preg_match( '/^[a-f0-9]{32}$/', (string) $token ) ) {
				$token = hash( 'sha256', uniqid( 'gdpr', true ) );
				$token = substr( $token, 0, 32 );
			}
			update_option( GDPR_CS_TOKEN_OPTION, $token, true );
		}
		self::ensure_dir( self::base_dir() );
		self::ensure_dir( self::month_dir( gmdate( 'Y-m' ) ) );
	}

	/**
	 * Create an empty catalog the first time, without inventing services not found on the site.
	 */
	public static function seed_catalog() {
		$path = self::catalog_path();
		if ( is_file( $path ) ) {
			return;
		}
		self::write_catalog( array() );
	}

	/**
	 * Return 403 for any URL under uploads/cookie-log-*.
	 */
	public static function block_direct_access() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? rawurldecode( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) : '';
		if ( '' === $uri || false === stripos( $uri, '/cookie-log-' ) ) {
			return;
		}
		if ( false === stripos( $uri, '/uploads/cookie-log-' ) ) {
			return;
		}
		status_header( 403 );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex' );
		echo 'Forbidden';
		exit;
	}

	/**
	 * Cryptographic directory token.
	 *
	 * @return string
	 */
	public static function token() {
		$token = get_option( GDPR_CS_TOKEN_OPTION, '' );
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			self::install();
			$token = get_option( GDPR_CS_TOKEN_OPTION, '' );
		}
		return is_string( $token ) ? $token : '';
	}

	/**
	 * Absolute path of the secret directory.
	 *
	 * @return string
	 */
	public static function base_dir() {
		$uploads = wp_upload_dir( null, false );
		$basedir = ! empty( $uploads['basedir'] ) ? $uploads['basedir'] : WP_CONTENT_DIR . '/uploads';
		return trailingslashit( $basedir ) . 'cookie-log-' . self::token();
	}

	/**
	 * Public URL of the directory, used only to tell the admin what to deny.
	 *
	 * @return string
	 */
	public static function base_url() {
		$uploads = wp_upload_dir( null, false );
		$baseurl = ! empty( $uploads['baseurl'] ) ? $uploads['baseurl'] : content_url( '/uploads' );
		return trailingslashit( $baseurl ) . 'cookie-log-' . self::token() . '/';
	}

	/**
	 * Monthly directory.
	 *
	 * @param string $month YYYY-MM.
	 * @return string
	 */
	public static function month_dir( $month ) {
		return self::base_dir() . '/' . $month;
	}

	/**
	 * Monthly NDJSON file.
	 *
	 * @param string $month YYYY-MM.
	 * @return string
	 */
	public static function log_file( $month ) {
		return self::month_dir( $month ) . '/consents-' . $month . '.ndjson';
	}

	/**
	 * Catalog used by the banner list and by the admin scanner.
	 *
	 * @return string
	 */
	public static function catalog_path() {
		return self::base_dir() . '/config.json';
	}

	/**
	 * Create a directory and its access blocks.
	 *
	 * @param string $dir Directory.
	 * @return bool
	 */
	public static function ensure_dir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! is_dir( $dir ) ) {
			return false;
		}
		self::protect_dir( $dir );
		return true;
	}

	/**
	 * Apache 2.2, Apache 2.4, IIS and a silent index.
	 *
	 * @param string $dir Directory.
	 */
	public static function protect_dir( $dir ) {
		$htaccess = "# Apache 2.4+\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n# Apache 2.2\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\nOptions -Indexes\n";
		$web      = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<security>\n\t\t\t<authorization>\n\t\t\t\t<remove users=\"*\" roles=\"\" verbs=\"\" />\n\t\t\t\t<add accessType=\"Deny\" users=\"*\" />\n\t\t\t</authorization>\n\t\t</security>\n\t</system.webServer>\n</configuration>\n";
		self::put_if_different( $dir . '/.htaccess', $htaccess );
		self::put_if_different( $dir . '/web.config', $web );
		self::put_if_different( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
	}

	/**
	 * Avoid rewriting identical protection files.
	 *
	 * @param string $path    File.
	 * @param string $content Contents.
	 */
	private static function put_if_different( $path, $content ) {
		$current = is_file( $path ) ? file_get_contents( $path ) : null;
		if ( $current === $content ) {
			return;
		}
		file_put_contents( $path, $content, LOCK_EX );
	}

	/**
	 * Nginx snippet for the admin screen.
	 *
	 * @return string
	 */
	public static function nginx_snippet() {
		return 'location ~* /wp-content/uploads/cookie-log-.* { deny all; return 403; }';
	}

	/**
	 * Client IP. REMOTE_ADDR only, unless a trusted proxy filter replaces it.
	 *
	 * @return string
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip = apply_filters( 'gdpr_cs_client_ip', $ip );
		if ( ! is_string( $ip ) || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return '0.0.0.0';
		}
		return $ip;
	}

	/**
	 * Salted SHA-256. The raw value is never stored.
	 *
	 * @param string $value IP or user agent.
	 * @return string
	 */
	public static function hash_value( $value ) {
		return hash( 'sha256', (string) $value . '|' . wp_salt( 'auth' ) );
	}

	/**
	 * UUID v4.
	 *
	 * @return string
	 */
	public static function uuid4() {
		try {
			$bytes = random_bytes( 16 );
		} catch ( Exception $exception ) {
			$bytes = openssl_random_pseudo_bytes( 16 );
		}
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		$hex      = bin2hex( $bytes );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20, 12 );
	}

	/**
	 * Local filesystem for rename and writability checks.
	 *
	 * @return WP_Filesystem_Direct
	 */
	public static function direct_filesystem() {
		static $filesystem = null;
		if ( $filesystem instanceof WP_Filesystem_Direct ) {
			return $filesystem;
		}
		if ( ! class_exists( 'WP_Filesystem_Direct' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		}
		$filesystem = new WP_Filesystem_Direct( false );
		return $filesystem;
	}

	/**
	 * Replace a small file while holding an exclusive lock.
	 *
	 * The callback receives the current contents. Return a string to store it, or null to leave the file unchanged.
	 *
	 * @param string   $path     File.
	 * @param callable $callback Editor.
	 * @return bool Whether the callback returned a string and it was stored.
	 */
	public static function update_locked( $path, $callback ) {
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		try {
			$handle = new SplFileObject( $path, 'c+' );
		} catch ( Exception $exception ) {
			return false;
		}
		if ( ! $handle->flock( LOCK_EX ) ) {
			return false;
		}
		$size = $handle->getSize();
		$raw  = '';
		if ( is_int( $size ) && $size > 0 ) {
			$raw = $handle->fread( $size );
		}
		if ( ! is_string( $raw ) ) {
			$handle->flock( LOCK_UN );
			return false;
		}
		$next = call_user_func( $callback, $raw );
		if ( ! is_string( $next ) ) {
			$handle->flock( LOCK_UN );
			return false;
		}
		$handle->ftruncate( 0 );
		$handle->rewind();
		$written = $handle->fwrite( $next );
		$handle->fflush();
		$handle->flock( LOCK_UN );
		return false !== $written;
	}

	/**
	 * File rate limit: 8 events per IP and 600 events globally, each 10 minutes.
	 *
	 * @param string $ip_hash IP hash.
	 * @return bool
	 */
	public static function rate_limit_ok( $ip_hash ) {
		$limits = apply_filters(
			'gdpr_cs_rate_limits',
			array(
				'ip'     => 8,
				'global' => 600,
			)
		);
		$ip_max = isset( $limits['ip'] ) ? (int) $limits['ip'] : 8;
		$global = isset( $limits['global'] ) ? (int) $limits['global'] : 600;
		$dir    = self::base_dir();
		if ( ! self::ensure_dir( $dir ) ) {
			return false;
		}

		$path    = $dir . '/.rate.json';
		$allowed = false;
		self::update_locked(
			$path,
			function ( $raw ) use ( $ip_hash, $ip_max, $global, &$allowed ) {
				$data   = json_decode( (string) $raw, true );
				$bucket = gmdate( 'YmdH' ) . (string) floor( ( (int) gmdate( 'i' ) ) / 10 );
				if ( ! is_array( $data ) || ! isset( $data['b'] ) || $data['b'] !== $bucket ) {
					$data = array(
						'b'  => $bucket,
						'g'  => 0,
						'ip' => array(),
					);
				}
				$key   = substr( $ip_hash, 0, 16 );
				$count = isset( $data['ip'][ $key ] ) ? (int) $data['ip'][ $key ] : 0;
				if ( (int) $data['g'] >= $global || $count >= $ip_max ) {
					return null;
				}
				$data['g']          = (int) $data['g'] + 1;
				$data['ip'][ $key ] = $count + 1;
				if ( count( $data['ip'] ) > 5000 ) {
					$data['ip'] = array_slice( $data['ip'], -4000, 4000, true );
				}
				$json = wp_json_encode( $data );
				if ( ! is_string( $json ) ) {
					return null;
				}
				$allowed = true;
				return $json;
			}
		);
		return $allowed;
	}

	/**
	 * Append one consent event. Returns the consent id or a WP_Error.
	 *
	 * @param array $input Sanitized request fields.
	 * @return string|WP_Error
	 */
	public static function write_consent( $input ) {
		$actions = array( 'accept_all', 'reject_all', 'custom', 'revoke' );
		$action  = isset( $input['action'] ) ? (string) $input['action'] : '';
		if ( ! in_array( $action, $actions, true ) ) {
			return new WP_Error( 'invalid_action', __( 'Invalid action.', 'gdpr-consent-scanner' ), array( 'status' => 400 ) );
		}

		$incoming   = isset( $input['categories'] ) && is_array( $input['categories'] ) ? $input['categories'] : array();
		$categories = array(
			'necessary'   => true,
			'preferences' => ! empty( $incoming['preferences'] ),
			'analytics'   => ! empty( $incoming['analytics'] ),
			'marketing'   => ! empty( $incoming['marketing'] ),
		);
		if ( 'accept_all' === $action ) {
			$categories = array(
				'necessary'   => true,
				'preferences' => true,
				'analytics'   => true,
				'marketing'   => true,
			);
		} elseif ( 'reject_all' === $action ) {
			$categories = array(
				'necessary'   => true,
				'preferences' => false,
				'analytics'   => false,
				'marketing'   => false,
			);
		}

		$config = gdpr_cs_config();
		$policy = isset( $input['policy_version'] ) ? substr( sanitize_text_field( (string) $input['policy_version'] ), 0, 32 ) : '';
		if ( '' === $policy ) {
			$policy = (string) $config['policy_version'];
		}
		$page   = isset( $input['page_url'] ) ? esc_url_raw( (string) $input['page_url'] ) : '';
		$page   = substr( $page, 0, 500 );
		$home   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$host   = strtolower( (string) wp_parse_url( $page, PHP_URL_HOST ) );
		if ( '' === $page || '' === $host || $host !== $home ) {
			$page = '';
		}

		$ip_hash = self::hash_value( self::client_ip() );
		if ( ! self::rate_limit_ok( $ip_hash ) ) {
			return new WP_Error( 'rate_limited', __( 'Too many requests.', 'gdpr-consent-scanner' ), array( 'status' => 429 ) );
		}

		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 512 ) : '';
		$month = gmdate( 'Y-m' );
		if ( ! self::ensure_dir( self::month_dir( $month ) ) ) {
			return new WP_Error( 'log_dir', __( 'Log is unavailable.', 'gdpr-consent-scanner' ), array( 'status' => 500 ) );
		}

		$entry = array(
			'consent_id'       => self::uuid4(),
			'timestamp_utc'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'action'           => $action,
			'categories'       => $categories,
			'policy_version'   => $policy,
			'page_url'         => $page,
			'ip_hash'          => $ip_hash,
			'user_agent_hash'  => self::hash_value( $agent ),
		);
		$line = wp_json_encode( $entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $line ) ) {
			return new WP_Error( 'encode', __( 'Could not record consent.', 'gdpr-consent-scanner' ), array( 'status' => 500 ) );
		}
		$written = file_put_contents( self::log_file( $month ), $line . "\n", FILE_APPEND | LOCK_EX );
		if ( false === $written ) {
			return new WP_Error( 'write', __( 'Log is unavailable.', 'gdpr-consent-scanner' ), array( 'status' => 500 ) );
		}
		return $entry['consent_id'];
	}

	/**
	 * Read a page of log rows without loading the file into memory.
	 *
	 * @param string $month   YYYY-MM.
	 * @param string $search  Consent id or empty.
	 * @param int    $page    Zero-based page.
	 * @param int    $per_page Rows.
	 * @return array
	 */
	public static function query_logs( $month, $search, $page, $per_page ) {
		$file = self::log_file( $month );
		if ( ! is_readable( $file ) ) {
			return array(
				'rows'     => array(),
				'has_more' => false,
			);
		}
		$skip     = max( 0, (int) $page ) * (int) $per_page;
		$seen     = 0;
		$rows     = array();
		$has_more = false;
		$checked  = 0;

		self::each_line_reverse(
			$file,
			function ( $line ) use ( $search, $skip, $per_page, &$seen, &$rows, &$has_more, &$checked ) {
				if ( ++$checked > 200000 ) {
					return false;
				}
				if ( '' !== $search && false === strpos( $line, $search ) ) {
					return true;
				}
				$row = json_decode( $line, true );
				if ( ! is_array( $row ) ) {
					return true;
				}
				if ( '' !== $search && ( ! isset( $row['consent_id'] ) || $row['consent_id'] !== $search ) ) {
					return true;
				}
				if ( $seen++ < $skip ) {
					return true;
				}
				if ( count( $rows ) >= $per_page ) {
					$has_more = true;
					return false;
				}
				$rows[] = $row;
				return true;
			}
		);

		return array(
			'rows'     => $rows,
			'has_more' => $has_more,
		);
	}

	/**
	 * Stream a monthly file to a callback, newest line first.
	 *
	 * @param string   $path     File.
	 * @param callable $callback Return false to stop.
	 */
	public static function each_line_reverse( $path, $callback ) {
		try {
			$handle = new SplFileObject( $path, 'rb' );
		} catch ( Exception $exception ) {
			return;
		}
		if ( 0 !== $handle->fseek( 0, SEEK_END ) ) {
			return;
		}
		$pos = $handle->ftell();
		if ( ! is_int( $pos ) ) {
			return;
		}
		$carry = '';
		while ( $pos > 0 ) {
			$step = ( $pos >= 8192 ) ? 8192 : $pos;
			$pos -= $step;
			if ( 0 !== $handle->fseek( $pos ) ) {
				break;
			}
			$chunk = $handle->fread( $step );
			if ( ! is_string( $chunk ) || '' === $chunk ) {
				break;
			}
			$lines = explode( "\n", $chunk . $carry );
			$carry = ( $pos > 0 ) ? (string) array_shift( $lines ) : '';
			for ( $i = count( $lines ) - 1; $i >= 0; $i-- ) {
				$line = $lines[ $i ];
				if ( '' !== $line && "\r" === substr( $line, -1 ) ) {
					$line = substr( $line, 0, -1 );
				}
				if ( '' === $line ) {
					continue;
				}
				if ( false === call_user_func( $callback, $line ) ) {
					return;
				}
			}
		}
		if ( '' !== $carry ) {
			call_user_func( $callback, $carry );
		}
	}

	/**
	 * Stream the monthly log as CSV or a JSON array.
	 *
	 * @param string $month  YYYY-MM.
	 * @param string $format csv|json.
	 */
	public static function stream_export( $month, $format ) {
		$file   = self::log_file( $month );
		$source = null;
		if ( is_readable( $file ) ) {
			try {
				$source = new SplFileObject( $file, 'rb' );
			} catch ( Exception $exception ) {
				$source = null;
			}
		}
		$out = new SplFileObject( 'php://output', 'wb' );
		if ( 'json' === $format ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="consents-' . $month . '.json"' );
			$out->fwrite( "[\n" );
			$first = true;
			if ( $source ) {
				while ( false !== ( $line = $source->fgets() ) ) {
					$row = json_decode( trim( $line ), true );
					if ( ! is_array( $row ) ) {
						continue;
					}
					$encoded = wp_json_encode( self::export_row( $row ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
					if ( ! is_string( $encoded ) ) {
						continue;
					}
					if ( ! $first ) {
						$out->fwrite( ",\n" );
					}
					$out->fwrite( $encoded );
					$first = false;
				}
			}
			$out->fwrite( "\n]\n" );
			return;
		}
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="consents-' . $month . '.csv"' );
		$out->fwrite( "\xEF\xBB\xBF" );
		$out->fputcsv(
			array(
				'consent_id',
				'timestamp_utc',
				'action',
				'necessary',
				'preferences',
				'analytics',
				'marketing',
				'policy_version',
				'page_url',
				'ip_hash',
				'user_agent_hash',
			)
		);
		if ( $source ) {
			while ( false !== ( $line = $source->fgets() ) ) {
				$row = json_decode( trim( $line ), true );
				if ( ! is_array( $row ) ) {
					continue;
				}
				$flat = self::export_row( $row );
				$out->fputcsv(
					array(
						self::csv_cell( $flat['consent_id'] ),
						self::csv_cell( $flat['timestamp_utc'] ),
						self::csv_cell( $flat['action'] ),
						$flat['necessary'] ? '1' : '0',
						$flat['preferences'] ? '1' : '0',
						$flat['analytics'] ? '1' : '0',
						$flat['marketing'] ? '1' : '0',
						self::csv_cell( $flat['policy_version'] ),
						self::csv_cell( $flat['page_url'] ),
						self::csv_cell( $flat['ip_hash'] ),
						self::csv_cell( $flat['user_agent_hash'] ),
					)
				);
			}
		}
	}

	/**
	 * Normalize one log object for export.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	private static function export_row( $row ) {
		$categories = isset( $row['categories'] ) && is_array( $row['categories'] ) ? $row['categories'] : array();
		return array(
			'consent_id'      => isset( $row['consent_id'] ) ? (string) $row['consent_id'] : '',
			'timestamp_utc'   => isset( $row['timestamp_utc'] ) ? (string) $row['timestamp_utc'] : '',
			'action'          => isset( $row['action'] ) ? (string) $row['action'] : '',
			'necessary'       => ! empty( $categories['necessary'] ),
			'preferences'     => ! empty( $categories['preferences'] ),
			'analytics'       => ! empty( $categories['analytics'] ),
			'marketing'       => ! empty( $categories['marketing'] ),
			'policy_version'  => isset( $row['policy_version'] ) ? (string) $row['policy_version'] : '',
			'page_url'        => isset( $row['page_url'] ) ? (string) $row['page_url'] : '',
			'ip_hash'         => isset( $row['ip_hash'] ) ? (string) $row['ip_hash'] : '',
			'user_agent_hash' => isset( $row['user_agent_hash'] ) ? (string) $row['user_agent_hash'] : '',
		);
	}

	/**
	 * Neutralize spreadsheet formulas.
	 *
	 * @param string $value Cell.
	 * @return string
	 */
	private static function csv_cell( $value ) {
		$value = (string) $value;
		if ( '' !== $value && false !== strpos( "=+-@\t\r", $value[0] ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Months that already have a directory, newest first.
	 *
	 * @return array
	 */
	public static function available_months() {
		$base = self::base_dir();
		if ( ! is_dir( $base ) ) {
			return array( gmdate( 'Y-m' ) );
		}
		$found = array();
		$list  = scandir( $base );
		if ( ! is_array( $list ) ) {
			return array( gmdate( 'Y-m' ) );
		}
		foreach ( $list as $entry ) {
			if ( preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $entry ) && is_dir( $base . '/' . $entry ) ) {
				$found[] = $entry;
			}
		}
		rsort( $found, SORT_STRING );
		$current = gmdate( 'Y-m' );
		if ( ! in_array( $current, $found, true ) ) {
			array_unshift( $found, $current );
		}
		return $found;
	}

	/**
	 * Read the service catalog.
	 *
	 * @return array
	 */
	public static function read_catalog() {
		$path = self::catalog_path();
		if ( ! is_readable( $path ) ) {
			return array(
				'updated'  => '',
				'services' => array(),
			);
		}
		$data = json_decode( (string) file_get_contents( $path ), true );
		if ( ! is_array( $data ) ) {
			return array(
				'updated'  => '',
				'services' => array(),
			);
		}
		if ( ! isset( $data['services'] ) || ! is_array( $data['services'] ) ) {
			$data['services'] = array();
		}
		return $data;
	}

	/**
	 * Replace the catalog.
	 *
	 * @param array $services Services.
	 * @return bool
	 */
	public static function write_catalog( $services ) {
		if ( ! self::ensure_dir( self::base_dir() ) ) {
			return false;
		}
		$payload = array(
			'updated'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'services' => array_values( $services ),
		);
		$json = wp_json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
		if ( ! is_string( $json ) ) {
			return false;
		}
		$tmp  = self::catalog_path() . '.tmp';
		$done = file_put_contents( $tmp, $json, LOCK_EX );
		if ( false === $done ) {
			return false;
		}
		$moved = self::direct_filesystem()->move( $tmp, self::catalog_path(), true );
		if ( ! $moved ) {
			wp_delete_file( $tmp );
		}
		return $moved;
	}

	/**
	 * Public list for the customize panel. No block patterns.
	 *
	 * @return array
	 */
	public static function public_services() {
		$catalog = self::read_catalog();
		$public  = array();
		$allowed = array( 'necessary', 'preferences', 'analytics', 'marketing' );
		foreach ( $catalog['services'] as $service ) {
			if ( ! is_array( $service ) || isset( $service['enabled'] ) && empty( $service['enabled'] ) ) {
				continue;
			}
			$category = isset( $service['category'] ) ? (string) $service['category'] : '';
			if ( ! in_array( $category, $allowed, true ) ) {
				continue;
			}
			$cookies = array();
			if ( ! empty( $service['cookies'] ) && is_array( $service['cookies'] ) ) {
				foreach ( $service['cookies'] as $cookie ) {
					if ( ! is_array( $cookie ) || empty( $cookie['name'] ) ) {
						continue;
					}
					$cookies[] = array(
						'name'     => (string) $cookie['name'],
						'duration' => gdpr_cs_translate( isset( $cookie['duration'] ) ? $cookie['duration'] : '' ),
						'purpose'  => gdpr_cs_translate( isset( $cookie['purpose'] ) ? $cookie['purpose'] : '' ),
					);
				}
			}
			$public[] = array(
				'name'     => gdpr_cs_translate( isset( $service['name'] ) ? $service['name'] : '' ),
				'provider' => gdpr_cs_translate( isset( $service['provider'] ) ? $service['provider'] : '' ),
				'category' => $category,
				'duration' => gdpr_cs_translate( isset( $service['duration'] ) ? $service['duration'] : '' ),
				'purpose'  => gdpr_cs_translate( isset( $service['purpose'] ) ? $service['purpose'] : '' ),
				'cookies'  => $cookies,
			);
		}
		return $public;
	}

	/**
	 * Merge saved services into the block rules without deleting the baseline when the catalog is empty.
	 *
	 * @param array $services Services.
	 */
	public static function sync_rules( $services ) {
		$config   = gdpr_cs_config();
		$patterns = $config['block_patterns'];
		$cookies  = $config['block_cookies'];
		$block    = array( 'preferences', 'analytics', 'marketing' );

		$remove_patterns = array();
		$remove_cookies  = array();
		$add             = array();
		foreach ( $services as $service ) {
			if ( ! is_array( $service ) ) {
				continue;
			}
			$category = isset( $service['category'] ) ? (string) $service['category'] : '';
			$enabled  = ! isset( $service['enabled'] ) || ! empty( $service['enabled'] );
			$own      = array();
			if ( ! empty( $service['patterns'] ) && is_array( $service['patterns'] ) ) {
				foreach ( $service['patterns'] as $pattern ) {
					$pattern = strtolower( trim( (string) $pattern ) );
					if ( strlen( $pattern ) >= 4 && strlen( $pattern ) <= 120 && false === strpbrk( $pattern, "<>\"'" ) ) {
						$own[] = $pattern;
					}
				}
			}
			$names = array();
			if ( ! empty( $service['cookies'] ) && is_array( $service['cookies'] ) ) {
				foreach ( $service['cookies'] as $cookie ) {
					if ( is_array( $cookie ) && ! empty( $cookie['name'] ) ) {
						$names[] = strtolower( trim( (string) $cookie['name'] ) );
					}
				}
			}
			if ( $enabled && in_array( $category, $block, true ) ) {
				$add[] = array(
					'category' => $category,
					'patterns' => $own,
					'cookies'  => $names,
				);
				continue;
			}
			$remove_patterns = array_merge( $remove_patterns, $own );
			$remove_cookies  = array_merge( $remove_cookies, $names );
		}
		foreach ( $patterns as $key => $list ) {
			$patterns[ $key ] = array_values( array_diff( $list, $remove_patterns ) );
		}
		$cookies = array_values( array_diff( array_map( 'strtolower', $cookies ), $remove_cookies ) );
		foreach ( $add as $row ) {
			$patterns[ $row['category'] ] = array_values( array_unique( array_merge( $patterns[ $row['category'] ], $row['patterns'] ) ) );
			$cookies                      = array_values( array_unique( array_merge( $cookies, $row['cookies'] ) ) );
		}

		$config['block_patterns'] = $patterns;
		$config['block_cookies']  = array_values( array_filter( $cookies ) );
		$config['click_guards']   = gdpr_cs_click_guards( $services );
		$config['frame_guards']   = gdpr_cs_frame_guards( $services );
		$config['catalog_rev']    = (int) $config['catalog_rev'] + 1;
		gdpr_cs_update_config( $config );
	}

	/**
	 * Known-service database, read only by the scanner.
	 *
	 * @return array
	 */
	public static function known_services() {
		static $services = null;
		if ( null !== $services ) {
			return $services;
		}
		$file = GDPR_CS_PATH . 'data/known-cookies.json';
		$raw  = is_readable( $file ) ? file_get_contents( $file ) : '';
		$data = json_decode( (string) $raw, true );
		$services = ( is_array( $data ) && isset( $data['services'] ) && is_array( $data['services'] ) ) ? $data['services'] : array();
		return $services;
	}
}
