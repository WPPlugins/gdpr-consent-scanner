<?php
/**
 * Classifies cookies and script addresses reported by the browser recorder.
 *
 * @package GDPR_Consent_Scanner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Matches a browser observation against the local service list.
 */
class GDPR_CS_Domain_Scanner {

	/**
	 * Classify one embed. Local theme scripts are ignored unless they are known.
	 *
	 * @param string $type   script|iframe.
	 * @param string $src    Source.
	 * @param string $inline Inline code.
	 * @param string $page   Page URL.
	 * @return array|null
	 */
	private static function item_from_embed( $type, $src, $inline, $page ) {
		$hay     = strtolower( $src . ' ' . $inline );
		$matched = self::match_known( $hay, 'patterns' );
		if ( $matched ) {
			return self::service_item( $matched, $type, $page );
		}
		if ( '' === $src ) {
			return null;
		}
		$host = strtolower( (string) wp_parse_url( $src, PHP_URL_HOST ) );
		if ( '' === $host || gdpr_cs_is_same_host( $src ) || self::ignored_host( $host ) ) {
			return null;
		}
		$pattern = strlen( $host ) >= 4 ? $host : '';
		return array(
			'id'       => 'ext_' . substr( hash( 'sha256', $type . '|' . $host . '|' . (string) wp_parse_url( $src, PHP_URL_PATH ) ), 0, 12 ),
			'name'     => $host,
			'provider' => '',
			'category' => 'uncategorized',
			'type'     => $type,
			'duration' => '',
			'purpose'  => '',
			'patterns' => $pattern ? array( $pattern ) : array(),
			'cookies'  => array(),
			'pages'    => array( $page ),
			'known'    => false,
			'enabled'  => true,
		);
	}

	/**
	 * Classify one cookie name.
	 *
	 * @param string $name     Cookie name.
	 * @param string $duration Observed lifetime.
	 * @param string $page     Page URL.
	 * @return array|null
	 */
	private static function item_from_cookie( $name, $duration, $page ) {
		$matched = self::match_cookie( $name );
		if ( $matched ) {
			$item = self::service_item( $matched, 'cookie', $page );
			if ( '' === $item['duration'] ) {
				$item['duration'] = $duration;
			}
			return $item;
		}
		if ( self::is_technical_name( $name ) ) {
			return array(
				'id'       => 'tech_' . substr( hash( 'sha256', strtolower( $name ) ), 0, 12 ),
				'name'     => $name,
				'provider' => 'Site',
				'category' => 'necessary',
				'type'     => 'cookie',
				'duration' => $duration,
				'purpose'  => 'Technical site cookie.',
				'patterns' => array(),
				'cookies'  => array(
					array(
						'name'     => $name,
						'duration' => $duration,
						'purpose'  => 'Technical site cookie.',
					),
				),
				'pages'    => array( $page ),
				'known'    => true,
				'enabled'  => true,
			);
		}
		return array(
			'id'       => 'cookie_' . substr( hash( 'sha256', strtolower( $name ) ), 0, 12 ),
			'name'     => $name,
			'provider' => '',
			'category' => 'uncategorized',
			'type'     => 'cookie',
			'duration' => $duration,
			'purpose'  => '',
			'patterns' => array(),
			'cookies'  => array(
				array(
					'name'     => $name,
					'duration' => $duration,
					'purpose'  => '',
				),
			),
			'pages'    => array( $page ),
			'known'    => false,
			'enabled'  => true,
		);
	}

	/**
	 * Known service row.
	 *
	 * @param array  $service Service.
	 * @param string $type    Observed type.
	 * @param string $page    Page URL.
	 * @return array
	 */
	private static function service_item( $service, $type, $page ) {
		$cookies = array();
		if ( ! empty( $service['cookies'] ) && is_array( $service['cookies'] ) ) {
			foreach ( $service['cookies'] as $cookie ) {
				if ( is_array( $cookie ) && ! empty( $cookie['name'] ) ) {
					$cookies[] = array(
						'name'     => (string) $cookie['name'],
						'duration' => isset( $cookie['duration'] ) ? (string) $cookie['duration'] : '',
						'purpose'  => isset( $cookie['purpose'] ) ? (string) $cookie['purpose'] : '',
					);
				}
			}
		}
		$patterns = array();
		if ( ! empty( $service['patterns'] ) && is_array( $service['patterns'] ) ) {
			foreach ( $service['patterns'] as $pattern ) {
				$pattern = strtolower( trim( (string) $pattern ) );
				if ( strlen( $pattern ) >= 4 ) {
					$patterns[] = $pattern;
				}
			}
		}
		return array(
			'id'       => isset( $service['id'] ) ? sanitize_key( $service['id'] ) : substr( hash( 'sha256', wp_json_encode( $service ) ), 0, 12 ),
			'name'     => isset( $service['name'] ) ? (string) $service['name'] : '',
			'provider' => isset( $service['provider'] ) ? (string) $service['provider'] : '',
			'category' => isset( $service['category'] ) ? (string) $service['category'] : 'uncategorized',
			'type'     => $type,
			'duration' => isset( $service['duration'] ) ? (string) $service['duration'] : '',
			'purpose'  => isset( $service['purpose'] ) ? (string) $service['purpose'] : '',
			'patterns' => $patterns,
			'cookies'  => $cookies,
			'pages'    => array( $page ),
			'known'    => true,
			'enabled'  => true,
		);
	}

	/**
	 * Longest pattern match against the local database.
	 *
	 * @param string $haystack Lowercase source.
	 * @param string $field    patterns.
	 * @return array|null
	 */
	private static function match_known( $haystack, $field ) {
		$best = null;
		$len  = 0;
		foreach ( GDPR_CS_Consent_Logger::known_services() as $service ) {
			if ( empty( $service[ $field ] ) || ! is_array( $service[ $field ] ) ) {
				continue;
			}
			foreach ( $service[ $field ] as $pattern ) {
				$pattern = strtolower( (string) $pattern );
				$plen    = strlen( $pattern );
				if ( $plen > $len && $plen >= 4 && false !== strpos( $haystack, $pattern ) ) {
					$best = $service;
					$len  = $plen;
				}
			}
		}
		return $best;
	}

	/**
	 * Match a cookie name, preferring an exact rule over a wildcard.
	 *
	 * @param string $name Cookie name.
	 * @return array|null
	 */
	private static function match_cookie( $name ) {
		$exact = null;
		$wild  = null;
		$score = 0;
		foreach ( GDPR_CS_Consent_Logger::known_services() as $service ) {
			if ( empty( $service['cookies'] ) || ! is_array( $service['cookies'] ) ) {
				continue;
			}
			foreach ( $service['cookies'] as $cookie ) {
				if ( empty( $cookie['name'] ) ) {
					continue;
				}
				$rule = (string) $cookie['name'];
				if ( '*' === substr( $rule, -1 ) ) {
					$prefix = substr( $rule, 0, -1 );
					if ( '' !== $prefix && 0 === stripos( $name, $prefix ) && strlen( $prefix ) > $score ) {
						$wild  = $service;
						$score = strlen( $prefix );
					}
					continue;
				}
				if ( 0 === strcasecmp( $rule, $name ) ) {
					$exact = $service;
				}
			}
		}
		return $exact ? $exact : $wild;
	}

	/**
	 * Names that belong to the site even when they are not in the database.
	 *
	 * @param string $name Cookie name.
	 * @return bool
	 */
	private static function is_technical_name( $name ) {
		$n = strtolower( $name );
		if ( false !== strpos( $n, 'wordpress' ) || false !== strpos( $n, 'woocommerce' ) ) {
			return true;
		}
		if ( 0 === strpos( $n, 'wp-' ) || 0 === strpos( $n, 'wp_' ) || 0 === strpos( $n, 'comment_' ) ) {
			return true;
		}
		return 'phpsessid' === $n || 'gdpr_consent_status' === $n || '__cf_bm' === $n || 'cf_clearance' === $n;
	}

	/**
	 * Hosts that are not trackers and would only add noise.
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	private static function ignored_host( $host ) {
		$list = apply_filters(
			'gdpr_cs_scanner_ignored_hosts',
			array(
				'fonts.googleapis.com',
				'fonts.gstatic.com',
				'www.w3.org',
				'schema.org',
				's.' . 'w.org',
				'secure.gravatar.com',
				'0.gravatar.com',
				'1.gravatar.com',
				'2.gravatar.com',
			)
		);
		return is_array( $list ) && in_array( strtolower( $host ), $list, true );
	}

	/**
	 * Classify one browser observation. Technical cookies and local files are ignored.
	 *
	 * @param string $type  script|iframe|pixel|cookie.
	 * @param string $value URL or cookie name.
	 * @param string $page  Page URL.
	 * @return array|null
	 */
	public static function observe( $type, $value, $page ) {
		if ( 'cookie' === $type ) {
			$name = trim( (string) $value );
			if ( '' === $name || self::is_technical_name( $name ) ) {
				return null;
			}
			return self::item_from_cookie( $name, '', $page );
		}
		if ( ! in_array( $type, array( 'script', 'iframe', 'pixel' ), true ) ) {
			$type = 'script';
		}
		return self::item_from_embed( $type, (string) $value, '', $page );
	}
}
