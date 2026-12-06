<?php
/**
 * REST routes. The public log endpoint does not use the WordPress nonce:
 * a nonce in cached HTML expires, so the page would stop recording consent.
 * A cache-stable HMAC token plus a filesystem rate limit is used instead.
 * Admin routes use the standard REST nonce and manage_options.
 *
 * @package GDPR_Consent_Scanner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Consent log, service list and recorder control.
 */
class GDPR_CS_REST_API {

	/**
	 * Register routes.
	 */
	public static function register() {
		register_rest_route(
			'gdpr-consent/v1',
			'/log',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'log' ),
				'permission_callback' => array( __CLASS__, 'can_log' ),
			)
		);
		register_rest_route(
			'gdpr-consent/v1',
			'/services',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'services' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'gdpr-consent/v1',
			'/record',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'record' ),
				'permission_callback' => array( __CLASS__, 'can_record' ),
			)
		);
		register_rest_route(
			'gdpr-consent/v1',
			'/record/start',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'record_start' ),
				'permission_callback' => array( __CLASS__, 'can_admin' ),
			)
		);
		register_rest_route(
			'gdpr-consent/v1',
			'/record/stop',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'record_stop' ),
				'permission_callback' => array( __CLASS__, 'can_admin' ),
			)
		);
		register_rest_route(
			'gdpr-consent/v1',
			'/record/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'record_status' ),
				'permission_callback' => array( __CLASS__, 'can_admin' ),
			)
		);
		register_rest_route(
			'gdpr-consent/v1',
			'/catalog',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'save_catalog' ),
				'permission_callback' => array( __CLASS__, 'can_admin' ),
			)
		);
	}

	/**
	 * Public log permission: HMAC token and same-origin when Origin is sent.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public static function can_log( $request ) {
		$length = isset( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
		if ( $length > 4096 ) {
			return new WP_Error( 'too_large', __( 'Request is too large.', 'gdpr-consent-scanner' ), array( 'status' => 413 ) );
		}
		$data  = self::payload( $request );
		$token = (string) $request->get_header( 'x-gdpr-token' );
		if ( '' === $token && isset( $data['token'] ) ) {
			$token = (string) $data['token'];
		}
		$expected = gdpr_cs_public_token();
		if ( '' === $token || ! hash_equals( $expected, $token ) ) {
			return new WP_Error( 'forbidden', __( 'Invalid token.', 'gdpr-consent-scanner' ), array( 'status' => 403 ) );
		}
		$origin = (string) $request->get_header( 'origin' );
		if ( '' !== $origin ) {
			$origin_host = strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) );
			$home_host   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			if ( '' === $origin_host || $origin_host !== $home_host ) {
				return new WP_Error( 'forbidden', __( 'Invalid origin.', 'gdpr-consent-scanner' ), array( 'status' => 403 ) );
			}
		}
		return true;
	}

	/**
	 * Public recording permission. The window, scope, and rate limit are checked in the callback.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public static function can_record( $request ) {
		$length = isset( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
		if ( $length > 8192 ) {
			return new WP_Error( 'too_large', __( 'Request is too large.', 'gdpr-consent-scanner' ), array( 'status' => 413 ) );
		}
		$data  = self::payload( $request );
		$token = (string) $request->get_header( 'x-gdpr-token' );
		if ( '' === $token && isset( $data['token'] ) ) {
			$token = (string) $data['token'];
		}
		$expected = gdpr_cs_public_token();
		if ( '' === $token || ! hash_equals( $expected, $token ) ) {
			return new WP_Error( 'forbidden', __( 'Invalid token.', 'gdpr-consent-scanner' ), array( 'status' => 403 ) );
		}
		$origin = (string) $request->get_header( 'origin' );
		if ( '' !== $origin ) {
			$origin_host = strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) );
			$home_host   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			if ( '' === $origin_host || $origin_host !== $home_host ) {
				return new WP_Error( 'forbidden', __( 'Invalid origin.', 'gdpr-consent-scanner' ), array( 'status' => 403 ) );
			}
		}
		return true;
	}

	/**
	 * Administrators only. Core also checks the REST nonce for cookie auth.
	 *
	 * @return bool|WP_Error
	 */
	public static function can_admin() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'forbidden', __( 'Insufficient permissions.', 'gdpr-consent-scanner' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Store one consent event.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function log( $request ) {
		$data   = self::payload( $request );
		$result = GDPR_CS_Consent_Logger::write_consent( $data );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$response = new WP_REST_Response(
			array(
				'consent_id' => $result,
			),
			201
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Service list for the customize panel. Loaded only when that panel opens.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function services( $request ) {
		$path = GDPR_CS_Consent_Logger::catalog_path();
		$stat = is_readable( $path ) ? filemtime( $path ) : 0;
		$size = is_readable( $path ) ? filesize( $path ) : 0;
		$etag = '"' . md5( $stat . '|' . $size ) . '"';
		$if   = trim( (string) $request->get_header( 'if_none_match' ) );
		if ( '' !== $if && $if === $etag ) {
			$response = new WP_REST_Response( null, 304 );
			$response->header( 'ETag', $etag );
			$response->header( 'Cache-Control', 'public, max-age=3600' );
			return $response;
		}
		$response = new WP_REST_Response(
			array(
				'services' => GDPR_CS_Consent_Logger::public_services(),
			)
		);
		$response->header( 'ETag', $etag );
		$response->header( 'Cache-Control', 'public, max-age=3600' );
		return $response;
	}

	/**
	 * Store one browser report.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function record( $request ) {
		require_once GDPR_CS_PATH . 'includes/class-recorder.php';
		$result = GDPR_CS_Recorder::ingest( self::payload( $request ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$response = new WP_REST_Response( $result );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Start a recording window.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function record_start( $request ) {
		require_once GDPR_CS_PATH . 'includes/class-recorder.php';
		$data   = self::payload( $request );
		$scope  = isset( $data['scope'] ) ? sanitize_key( $data['scope'] ) : 'admin';
		$result = GDPR_CS_Recorder::start( $scope );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$response = new WP_REST_Response( $result );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Stop the recording window.
	 *
	 * @return WP_REST_Response
	 */
	public static function record_stop() {
		require_once GDPR_CS_PATH . 'includes/class-recorder.php';
		$response = new WP_REST_Response( GDPR_CS_Recorder::stop() );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Rows found in the current or last window.
	 *
	 * @return WP_REST_Response
	 */
	public static function record_status() {
		require_once GDPR_CS_PATH . 'includes/class-recorder.php';
		$response = new WP_REST_Response( GDPR_CS_Recorder::status() );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Save the reviewed catalog and refresh block rules.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_catalog( $request ) {
		$data = self::payload( $request );
		if ( empty( $data['services'] ) || ! is_array( $data['services'] ) ) {
			$data['services'] = array();
		}
		if ( count( $data['services'] ) > 400 ) {
			return new WP_Error( 'too_many', __( 'Too many items.', 'gdpr-consent-scanner' ), array( 'status' => 400 ) );
		}
		$services = array();
		foreach ( $data['services'] as $service ) {
			$clean = self::sanitize_service( $service );
			if ( $clean ) {
				$services[] = $clean;
			}
		}
		if ( ! GDPR_CS_Consent_Logger::write_catalog( $services ) ) {
			return new WP_Error( 'write', __( 'Could not save the catalog.', 'gdpr-consent-scanner' ), array( 'status' => 500 ) );
		}
		GDPR_CS_Consent_Logger::sync_rules( $services );
		gdpr_cs_purge_page_cache();
		return new WP_REST_Response(
			array(
				'saved' => count( $services ),
			)
		);
	}

	/**
	 * JSON body, including sendBeacon payloads.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	private static function payload( $request ) {
		$data = $request->get_json_params();
		if ( ! is_array( $data ) || ! $data ) {
			$data = json_decode( (string) $request->get_body(), true );
		}
		return is_array( $data ) ? $data : array();
	}

	/**
	 * One catalog row.
	 *
	 * @param mixed $service Raw row.
	 * @return array|null
	 */
	private static function sanitize_service( $service ) {
		if ( ! is_array( $service ) ) {
			return null;
		}
		$categories = array( 'necessary', 'preferences', 'analytics', 'marketing', 'uncategorized' );
		$types      = array( 'script', 'iframe', 'cookie', 'pixel' );
		$category   = isset( $service['category'] ) ? sanitize_key( $service['category'] ) : 'uncategorized';
		$type       = isset( $service['type'] ) ? sanitize_key( $service['type'] ) : 'script';
		if ( ! in_array( $category, $categories, true ) ) {
			$category = 'uncategorized';
		}
		if ( ! in_array( $type, $types, true ) ) {
			$type = 'script';
		}
		$name = self::clip( isset( $service['name'] ) ? $service['name'] : '', 160 );
		if ( '' === $name ) {
			return null;
		}
		$id = sanitize_key( isset( $service['id'] ) ? $service['id'] : '' );
		if ( '' === $id ) {
			$id = substr( hash( 'sha256', $type . '|' . strtolower( $name ) ), 0, 12 );
		}

		$patterns = array();
		if ( ! empty( $service['patterns'] ) && is_array( $service['patterns'] ) ) {
			foreach ( array_slice( $service['patterns'], 0, 20 ) as $pattern ) {
				$pattern = strtolower( trim( sanitize_text_field( (string) $pattern ) ) );
				if ( strlen( $pattern ) >= 4 && strlen( $pattern ) <= 120 && false === strpbrk( $pattern, "<>\"'" ) ) {
					$patterns[] = $pattern;
				}
			}
		}
		$cookies = array();
		if ( ! empty( $service['cookies'] ) && is_array( $service['cookies'] ) ) {
			foreach ( array_slice( $service['cookies'], 0, 30 ) as $cookie ) {
				if ( ! is_array( $cookie ) || empty( $cookie['name'] ) ) {
					continue;
				}
				$cookie_name = self::clip( $cookie['name'], 80 );
				if ( '' === $cookie_name || false !== strpbrk( $cookie_name, "<>\"' ;," ) ) {
					continue;
				}
				$cookies[] = array(
					'name'     => $cookie_name,
					'duration' => self::clip( isset( $cookie['duration'] ) ? $cookie['duration'] : '', 80 ),
					'purpose'  => self::clip( isset( $cookie['purpose'] ) ? $cookie['purpose'] : '', 240 ),
				);
			}
		}
		$pages = array();
		if ( ! empty( $service['pages'] ) && is_array( $service['pages'] ) ) {
			foreach ( array_slice( $service['pages'], 0, 8 ) as $page ) {
				$page = esc_url_raw( (string) $page );
				if ( $page && gdpr_cs_is_same_host( $page ) ) {
					$pages[] = $page;
				}
			}
		}

		return array(
			'id'       => $id,
			'name'     => $name,
			'provider' => self::clip( isset( $service['provider'] ) ? $service['provider'] : '', 160 ),
			'category' => $category,
			'type'     => $type,
			'duration' => self::clip( isset( $service['duration'] ) ? $service['duration'] : '', 80 ),
			'purpose'  => self::clip( isset( $service['purpose'] ) ? $service['purpose'] : '', 300 ),
			'patterns' => array_values( array_unique( $patterns ) ),
			'cookies'  => $cookies,
			'pages'    => array_values( array_unique( $pages ) ),
			'selector'       => gdpr_cs_css_selector( isset( $service['selector'] ) ? $service['selector'] : '' ),
			'frame_selector' => gdpr_cs_css_selector( isset( $service['frame_selector'] ) ? $service['frame_selector'] : '' ),
			'known'    => ! empty( $service['known'] ),
			'enabled'  => ! isset( $service['enabled'] ) || ! empty( $service['enabled'] ),
		);
	}

	/**
	 * Single-line plain text with a hard length.
	 *
	 * @param mixed $value Value.
	 * @param int   $limit Limit.
	 * @return string
	 */
	private static function clip( $value, $limit ) {
		$value = sanitize_text_field( (string) $value );
		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
			if ( mb_strlen( $value ) > $limit ) {
				return mb_substr( $value, 0, $limit );
			}
			return $value;
		}
		if ( strlen( $value ) > $limit ) {
			return substr( $value, 0, $limit );
		}
		return $value;
	}
}
