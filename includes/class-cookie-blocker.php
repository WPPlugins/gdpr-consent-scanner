<?php
/**
 * Prior blocking of known trackers. The cached HTML is always the blocked
 * version; the visitor's choice is applied in the browser, so page cache
 * stays anonymous and is never bypassed.
 *
 * @package GDPR_Consent_Scanner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rewrites script, iframe, pixel and preconnect tags before they reach the browser.
 */
class GDPR_CS_Cookie_Blocker {

	const MAX_HTML = 1500000;

	/**
	 * True when WordPress 6.9+ opened the template enhancement buffer.
	 *
	 * @var bool
	 */
	private static $core_buffer_started = false;

	/**
	 * ob_get_level() of our legacy buffer, or 0 when inactive.
	 *
	 * @var int
	 */
	private static $legacy_buffer_level = 0;

	/**
	 * Hooks. Prefer the WP 6.9 template enhancement buffer; fall back to a
	 * legacy buffer that is always closed explicitly on shutdown.
	 */
	public static function init() {
		add_action( 'wp_head', array( __CLASS__, 'head_guard' ), -10000 );
		add_action( 'shutdown', array( __CLASS__, 'strip_tracker_cookies' ), -1 );
		add_action( 'template_redirect', array( __CLASS__, 'register_cache_filters' ), PHP_INT_MAX );

		if ( function_exists( 'wp_start_template_enhancement_output_buffer' ) ) {
			add_filter( 'wp_template_enhancement_output_buffer', array( __CLASS__, 'filter_template_buffer' ), 100 );
			add_action( 'wp_template_enhancement_output_buffer_started', array( __CLASS__, 'mark_core_buffer_started' ) );
			add_action( 'wp_before_include_template', array( __CLASS__, 'maybe_start_legacy_buffer' ), 1001 );
			return;
		}

		add_action( 'template_redirect', array( __CLASS__, 'start_legacy_buffer' ), PHP_INT_MAX );
	}

	/**
	 * Remember that core owns the full-page buffer for this request.
	 */
	public static function mark_core_buffer_started() {
		self::$core_buffer_started = true;
	}

	/**
	 * WP 6.9+ path: rewrite through the standardised template buffer.
	 *
	 * @param string $html Filtered HTML.
	 * @return string
	 */
	public static function filter_template_buffer( $html ) {
		if ( ! gdpr_cs_is_public_document() ) {
			return $html;
		}
		return self::rewrite( $html );
	}

	/**
	 * If a site opted out of the core template buffer, use the legacy path.
	 */
	public static function maybe_start_legacy_buffer() {
		if ( self::$core_buffer_started ) {
			return;
		}
		self::start_legacy_buffer();
	}

	/**
	 * Open a plain buffer that this class closes on shutdown (never left open).
	 */
	public static function start_legacy_buffer() {
		if ( self::$legacy_buffer_level > 0 || ! gdpr_cs_is_public_document() ) {
			return;
		}
		if ( ! ob_start() ) {
			return;
		}
		self::$legacy_buffer_level = ob_get_level();
		add_action( 'shutdown', array( __CLASS__, 'close_legacy_buffer' ), 0 );
	}

	/**
	 * Close the legacy buffer in the same request and emit rewritten HTML.
	 * Runs before wp_ob_end_flush_all() (shutdown priority 1).
	 */
	public static function close_legacy_buffer() {
		$target = self::$legacy_buffer_level;
		self::$legacy_buffer_level = 0;
		if ( $target < 1 ) {
			return;
		}

		while ( ob_get_level() > $target ) {
			ob_end_flush();
		}
		if ( ob_get_level() !== $target ) {
			return;
		}

		$html = ob_get_clean();
		if ( ! is_string( $html ) ) {
			return;
		}
		echo self::rewrite( $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- full HTML document rewrite.
	}

	/**
	 * Hook page-cache buffers so cached HTML is also rewritten.
	 */
	public static function register_cache_filters() {
		if ( ! gdpr_cs_is_public_document() ) {
			return;
		}
		if ( has_filter( 'litespeed_buffer_after' ) ) {
			add_filter( 'litespeed_buffer_after', array( __CLASS__, 'rewrite' ), 100 );
		}
		if ( function_exists( 'rocket_buffer' ) ) {
			add_filter( 'rocket_buffer', array( __CLASS__, 'rewrite' ), PHP_INT_MAX );
		}
	}

	/**
	 * Replace tracker tags. Idempotent: a second pass does not double-wrap.
	 *
	 * @param string $html Full response.
	 * @return string
	 */
	public static function rewrite( $html ) {
		if ( ! is_string( $html ) || '' === $html ) {
			return '';
		}
		$trim = ltrim( $html );
		if ( '' === $trim || '{' === $trim[0] || '[' === $trim[0] ) {
			return $html;
		}
		if ( strlen( $html ) > self::MAX_HTML ) {
			return $html;
		}
		if ( false === stripos( $html, '<script' ) && false === stripos( $html, '<iframe' ) && false === stripos( $html, '<img' ) && false === stripos( $html, '<link' ) ) {
			return $html;
		}
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) && false === stripos( $header, 'html' ) ) {
				return $html;
			}
		}

		$rules = self::rules();
		if ( ! $rules['needles'] || ! self::has_needle( $html, $rules['needles'] ) ) {
			return $html;
		}

		$html = self::rewrite_scripts( $html, $rules );
		$html = self::rewrite_void(
			$html,
			'<iframe',
			function ( $attrs ) use ( $rules ) {
				return self::transform_src_tag( 'iframe', $attrs, $rules, true );
			}
		);
		$html = self::rewrite_void(
			$html,
			'<link',
			function ( $attrs ) use ( $rules ) {
				return self::transform_link( $attrs, $rules );
			}
		);
		$html = self::rewrite_void(
			$html,
			'<img',
			function ( $attrs ) use ( $rules ) {
				return self::transform_src_tag( 'img', $attrs, $rules, false );
			}
		);

		return $html;
	}

	/**
	 * Compiled patterns for this request.
	 *
	 * @return array
	 */
	private static function rules() {
		static $rules = null;
		if ( null !== $rules ) {
			return $rules;
		}

		$config   = gdpr_cs_config();
		$source   = isset( $config['block_patterns'] ) && is_array( $config['block_patterns'] ) ? $config['block_patterns'] : array();
		$by_cat   = array();
		$needles  = array();
		$allowed  = array( 'marketing', 'analytics', 'preferences' );

		foreach ( $allowed as $category ) {
			$list  = isset( $source[ $category ] ) && is_array( $source[ $category ] ) ? $source[ $category ] : array();
			$clean = array();
			foreach ( $list as $pattern ) {
				$pattern = strtolower( trim( (string) $pattern ) );
				$length  = strlen( $pattern );
				if ( $length < 4 || $length > 120 || false !== strpbrk( $pattern, "<>\"'" ) ) {
					continue;
				}
				$clean[]  = $pattern;
				$needles[] = $pattern;
			}
			usort(
				$clean,
				function ( $a, $b ) {
					return strlen( $b ) <=> strlen( $a );
				}
			);
			$by_cat[ $category ] = $clean;
		}

		$cookies = array();
		if ( ! empty( $config['block_cookies'] ) && is_array( $config['block_cookies'] ) ) {
			foreach ( $config['block_cookies'] as $name ) {
				$name = strtolower( trim( (string) $name ) );
				if ( '' !== $name && strlen( $name ) <= 80 && false === strpbrk( $name, "<>\"' \t" ) ) {
					$cookies[] = $name;
				}
			}
		}

		$rules = array(
			'by_cat'  => $by_cat,
			'needles' => array_values( array_unique( $needles ) ),
			'cookies' => array_values( array_unique( $cookies ) ),
		);
		return $rules;
	}

	/**
	 * Fast reject when this response contains none of the signatures.
	 *
	 * @param string $html    HTML.
	 * @param array  $needles Needles.
	 * @return bool
	 */
	private static function has_needle( $html, $needles ) {
		foreach ( $needles as $needle ) {
			if ( false !== stripos( $html, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Longest matching category, or an empty string.
	 *
	 * @param string $haystack Source or inline code.
	 * @param array  $by_cat   Patterns by category, longest first.
	 * @return string
	 */
	private static function match_category( $haystack, $by_cat ) {
		$hay = strtolower( (string) $haystack );
		if ( '' === $hay ) {
			return '';
		}
		$best_cat = '';
		$best_len = 0;
		foreach ( $by_cat as $category => $list ) {
			foreach ( $list as $pattern ) {
				$length = strlen( $pattern );
				if ( $length <= $best_len ) {
					break;
				}
				if ( false !== strpos( $hay, $pattern ) ) {
					$best_cat = $category;
					$best_len = $length;
					break;
				}
			}
		}
		return $best_cat;
	}

	/**
	 * Inline script match. A bare address blocks the script only when the
	 * script actually loads it. A mention inside theme data does not.
	 *
	 * @param string $haystack Script body.
	 * @param array  $by_cat   Patterns by category, longest first.
	 * @return string
	 */
	private static function match_inline( $haystack, $by_cat ) {
		$hay = strtolower( (string) $haystack );
		if ( '' === $hay ) {
			return '';
		}
		$best_cat = '';
		$best_len = 0;
		foreach ( $by_cat as $category => $list ) {
			foreach ( $list as $pattern ) {
				$length = strlen( $pattern );
				if ( $length <= $best_len ) {
					break;
				}
				if ( ! self::inline_pattern_hits( $hay, $pattern ) ) {
					continue;
				}
				$best_cat = $category;
				$best_len = $length;
				break;
			}
		}
		return $best_cat;
	}

	/**
	 * True when an inline pattern is a call, or a URL the script loads.
	 *
	 * @param string $hay     Lowercase script body.
	 * @param string $pattern Lowercase pattern.
	 * @return bool
	 */
	private static function inline_pattern_hits( $hay, $pattern ) {
		if ( false !== strpos( $pattern, '(' ) || false === strpos( $pattern, '.' ) ) {
			return false !== strpos( $hay, $pattern );
		}
		$offset = 0;
		$length = strlen( $pattern );
		while ( false !== ( $pos = strpos( $hay, $pattern, $offset ) ) ) {
			$from  = max( 0, $pos - 400 );
			$slice = substr( $hay, $from, $length + 480 );
			if ( preg_match( '/\.src|src\s*=|createelement|document\.write|insertbefore|appendchild|import\s*\(|sendbeacon|new\s+image/', $slice ) ) {
				return true;
			}
			$offset = $pos + $length;
		}
		return false;
	}

	/**
	 * Walk script elements without a backtracking regular expression.
	 *
	 * @param string $html  HTML.
	 * @param array  $rules Rules.
	 * @return string
	 */
	private static function rewrite_scripts( $html, $rules ) {
		$parts  = array();
		$offset = 0;
		$length = strlen( $html );
		while ( $offset < $length ) {
			$start = stripos( $html, '<script', $offset );
			if ( false === $start ) {
				$parts[] = substr( $html, $offset );
				break;
			}
			$next = ( $start + 7 < $length ) ? $html[ $start + 7 ] : '';
			if ( '>' !== $next && '/' !== $next && ! ctype_space( $next ) ) {
				$parts[] = substr( $html, $offset, $start - $offset + 7 );
				$offset  = $start + 7;
				continue;
			}
			$gt  = strpos( $html, '>', $start );
			$end = stripos( $html, '</script>', $start );
			if ( false === $gt || false === $end || $end < $gt ) {
				$parts[] = substr( $html, $offset );
				break;
			}
			$parts[]  = substr( $html, $offset, $start - $offset );
			$attrs    = substr( $html, $start + 7, $gt - ( $start + 7 ) );
			$body     = substr( $html, $gt + 1, $end - ( $gt + 1 ) );
			$original = substr( $html, $start, ( $end + 9 ) - $start );
			$new      = self::transform_script( $attrs, $body, $rules );
			$parts[]  = '' === $new ? $original : $new;
			$offset   = $end + 9;
		}
		return implode( '', $parts );
	}

	/**
	 * Walk a void or open tag.
	 *
	 * @param string   $html     HTML.
	 * @param string   $token    Lower tag prefix, including "<".
	 * @param callable $callback Returns replacement or an empty string to keep.
	 * @return string
	 */
	private static function rewrite_void( $html, $token, $callback ) {
		$parts     = array();
		$offset    = 0;
		$length    = strlen( $html );
		$token_len = strlen( $token );
		while ( $offset < $length ) {
			$start = stripos( $html, $token, $offset );
			if ( false === $start ) {
				$parts[] = substr( $html, $offset );
				break;
			}
			$next = ( $start + $token_len < $length ) ? $html[ $start + $token_len ] : '';
			if ( '>' !== $next && '/' !== $next && ! ctype_space( $next ) ) {
				$parts[] = substr( $html, $offset, $start - $offset + $token_len );
				$offset  = $start + $token_len;
				continue;
			}
			$gt = strpos( $html, '>', $start );
			if ( false === $gt ) {
				$parts[] = substr( $html, $offset );
				break;
			}
			$parts[]  = substr( $html, $offset, $start - $offset );
			$attrs    = substr( $html, $start + $token_len, $gt - ( $start + $token_len ) );
			$original = substr( $html, $start, $gt - $start + 1 );
			$new      = call_user_func( $callback, $attrs );
			$parts[]  = ( is_string( $new ) && '' !== $new ) ? $new : $original;
			$offset   = $gt + 1;
		}
		return implode( '', $parts );
	}

	/**
	 * Parse a short attribute string. Tags are small, so this stays linear.
	 *
	 * @param string $raw Raw attributes.
	 * @return array
	 */
	private static function parse_attrs( $raw ) {
		$attrs  = array();
		$length = strlen( $raw );
		$i      = 0;
		while ( $i < $length ) {
			while ( $i < $length && ctype_space( $raw[ $i ] ) ) {
				$i++;
			}
			if ( $i >= $length || '/' === $raw[ $i ] ) {
				break;
			}
			$start = $i;
			while ( $i < $length && '=' !== $raw[ $i ] && ! ctype_space( $raw[ $i ] ) && '/' !== $raw[ $i ] && '>' !== $raw[ $i ] ) {
				$i++;
			}
			$name = strtolower( substr( $raw, $start, $i - $start ) );
			if ( '' === $name ) {
				break;
			}
			while ( $i < $length && ctype_space( $raw[ $i ] ) ) {
				$i++;
			}
			$value = '';
			if ( $i < $length && '=' === $raw[ $i ] ) {
				$i++;
				while ( $i < $length && ctype_space( $raw[ $i ] ) ) {
					$i++;
				}
				if ( $i < $length && ( '"' === $raw[ $i ] || "'" === $raw[ $i ] ) ) {
					$quote = $raw[ $i ];
					$i++;
					$start = $i;
					while ( $i < $length && $raw[ $i ] !== $quote ) {
						$i++;
					}
					$value = substr( $raw, $start, $i - $start );
					if ( $i < $length ) {
						$i++;
					}
				} else {
					$start = $i;
					while ( $i < $length && ! ctype_space( $raw[ $i ] ) && '>' !== $raw[ $i ] ) {
						$i++;
					}
					$value = substr( $raw, $start, $i - $start );
				}
			}
			$attrs[ $name ] = html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
		}
		return $attrs;
	}

	/**
	 * Rebuild attributes. Boolean flags stay unquoted.
	 *
	 * @param array $attrs Attributes.
	 * @return string
	 */
	private static function render_attrs( $attrs ) {
		$html  = '';
		$flags = array( 'async', 'defer', 'nomodule', 'checked', 'disabled' );
		foreach ( $attrs as $name => $value ) {
			$name = strtolower( (string) $name );
			if ( '' === $name || false !== strpbrk( $name, "<>\"' =/" ) ) {
				continue;
			}
			if ( '' === (string) $value && in_array( $name, $flags, true ) ) {
				$html .= ' ' . $name;
				continue;
			}
			$html .= ' ' . $name . '="' . esc_attr( (string) $value ) . '"';
		}
		return $html;
	}

	/**
	 * Turn a tracker script into an inert text/plain node.
	 *
	 * @param string $raw   Attributes.
	 * @param string $body  Inline source.
	 * @param array  $rules Rules.
	 * @return string Empty string keeps the original tag.
	 */
	private static function transform_script( $raw, $body, $rules ) {
		$attrs = self::parse_attrs( $raw );
		if ( isset( $attrs['data-gdpr-ignore'] ) ) {
			return '';
		}
		if ( isset( $attrs['data-consent-category'] ) && isset( $attrs['type'] ) && 'text/plain' === strtolower( $attrs['type'] ) ) {
			return '';
		}
		$type = isset( $attrs['type'] ) ? strtolower( $attrs['type'] ) : '';
		$skip = array( 'application/ld+json', 'application/json', 'importmap', 'speculationrules', 'text/template', 'text/plain' );
		if ( in_array( $type, $skip, true ) ) {
			return '';
		}
		$src = isset( $attrs['src'] ) ? $attrs['src'] : '';
		if ( '' !== $src ) {
			$category = self::match_category( $src, $rules['by_cat'] );
		} else {
			$category = self::match_inline( substr( $body, 0, 8000 ), $rules['by_cat'] );
		}
		if ( '' === $category ) {
			return '';
		}
		unset( $attrs['type'], $attrs['src'] );
		if ( 'module' === $type ) {
			$attrs['data-consent-type'] = 'module';
		}
		$attrs['type'] = 'text/plain';
		$attrs['data-consent-category'] = $category;
		if ( '' !== $src ) {
			$attrs['data-consent-src'] = $src;
		}
		return '<script' . self::render_attrs( $attrs ) . '>' . $body . '</script>';
	}

	/**
	 * Neutralize an iframe or tracking pixel.
	 *
	 * @param string $tag     iframe or img.
	 * @param string $raw     Attributes.
	 * @param array  $rules   Rules.
	 * @param bool   $blank   Use about:blank to keep the iframe box.
	 * @return string
	 */
	private static function transform_src_tag( $tag, $raw, $rules, $blank ) {
		$attrs = self::parse_attrs( $raw );
		if ( isset( $attrs['data-gdpr-ignore'] ) || isset( $attrs['data-consent-category'] ) ) {
			return '';
		}
		$src  = isset( $attrs['src'] ) ? $attrs['src'] : '';
		$lazy = '';
		foreach ( array( 'data-litespeed-src', 'data-lazy-src', 'data-src' ) as $lazy_key ) {
			if ( ! empty( $attrs[ $lazy_key ] ) ) {
				$lazy = $attrs[ $lazy_key ];
				break;
			}
		}
		if ( self::placeholder_src( $src ) && '' !== $lazy ) {
			$src = $lazy;
		}
		$category = self::match_category( $src . ' ' . ( isset( $attrs['srcset'] ) ? $attrs['srcset'] : '' ), $rules['by_cat'] );
		if ( '' === $category ) {
			return '';
		}
		$attrs['data-consent-category'] = $category;
		$attrs['data-gdpr-blocked']     = '1';
		if ( '' !== $src ) {
			$attrs['data-consent-src'] = $src;
		}
		unset( $attrs['src'], $attrs['data-src'], $attrs['data-lazy-src'], $attrs['data-litespeed-src'] );
		if ( $blank ) {
			$attrs['src'] = 'about:blank';
		}
		if ( isset( $attrs['srcset'] ) ) {
			$attrs['data-consent-srcset'] = $attrs['srcset'];
			unset( $attrs['srcset'] );
		}
		$closing = ( '/' === substr( rtrim( $raw ), -1 ) ) ? ' />' : '>';
		return '<' . $tag . self::render_attrs( $attrs ) . $closing;
	}

	/**
	 * True when a src is empty or only a stand-in used by lazy loaders.
	 *
	 * @param string $src Source.
	 * @return bool
	 */
	private static function placeholder_src( $src ) {
		$src = strtolower( trim( (string) $src ) );
		if ( '' === $src || '#' === $src ) {
			return true;
		}
		return 0 === strpos( $src, 'about:blank' ) || 0 === strpos( $src, 'data:' ) || 0 === strpos( $src, 'javascript:' );
	}

	/**
	 * Drop preconnect and preload hints that would contact a tracker early.
	 *
	 * @param string $raw   Attributes.
	 * @param array  $rules Rules.
	 * @return string
	 */
	private static function transform_link( $raw, $rules ) {
		$attrs = self::parse_attrs( $raw );
		if ( isset( $attrs['data-gdpr-ignore'] ) || empty( $attrs['href'] ) ) {
			return '';
		}
		$rel = isset( $attrs['rel'] ) ? strtolower( $attrs['rel'] ) : '';
		if ( ! preg_match( '/(?:^|\s)(?:preconnect|dns-prefetch|preload|modulepreload|prefetch)(?:\s|$)/', $rel ) ) {
			return '';
		}
		$category = self::match_category( $attrs['href'], $rules['by_cat'] );
		if ( '' === $category ) {
			return '';
		}
		$attrs['data-consent-href']     = $attrs['href'];
		$attrs['data-consent-category'] = $category;
		unset( $attrs['href'] );
		return '<link' . self::render_attrs( $attrs ) . '>';
	}

	/**
	 * Tiny head script. It only arms itself when consent is missing or partial,
	 * so a returning visitor who already accepted everything pays for a storage read.
	 */
	public static function head_guard() {
		if ( ! gdpr_cs_is_public_document() ) {
			return;
		}
		$rules = self::rules();
		if ( ! $rules['needles'] ) {
			return;
		}
		$config  = gdpr_cs_config();
		$payload = wp_json_encode(
			$rules['by_cat'],
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS
		);
		$version = wp_json_encode( (string) $config['policy_version'] );
		if ( ! is_string( $payload ) || ! is_string( $version ) ) {
			return;
		}

		$js  = 'window.__gdprCsRules=' . $payload . ';';
		$js .= '(function(w,d){var KEY=' . wp_json_encode( GDPR_CS_COOKIE ) . ',VER=' . $version . ',DAYS=' . (int) GDPR_CS_TTL_DAYS . ',raw="",st=null,m;';
		$js .= 'try{raw=w.localStorage.getItem(KEY)||"";}catch(e){}';
		$js .= 'if(!raw){m=d.cookie.match(/(?:^|; )' . GDPR_CS_COOKIE . '=([^;]*)/);if(m){try{raw=decodeURIComponent(m[1]);}catch(e){raw="";}}}';
		$js .= 'if(raw){try{st=JSON.parse(raw);}catch(e){st=null;}}';
		$js .= 'if(!st||st.v!==VER||!st.c||!st.t||(Date.now()-st.t)>DAYS*86400000){st=null;}';
		$js .= 'w.__gdprCsState=st;';
		$js .= 'if(st&&st.c.preferences&&st.c.analytics&&st.c.marketing){return;}';
		$js .= 'var rules=w.__gdprCsRules||{},k,i;for(k in rules){if(!Object.prototype.hasOwnProperty.call(rules,k))continue;for(i=0;i<rules[k].length;i++){rules[k][i]=String(rules[k][i]).toLowerCase();}}';
		$js .= 'function allowed(cat){var s=w.__gdprCsState;return !!(s&&s.c&&s.c[cat]);}';
		$js .= 'function loads(hay,p){var from=0,at,slice;while((at=hay.indexOf(p,from))!==-1){slice=hay.substring(Math.max(0,at-400),at+p.length+80);if(/\\.src|src\\s*=|createelement|document\\.write|insertbefore|appendchild|import\\(|sendbeacon|new image/.test(slice))return true;from=at+p.length;}return false;}';
		$js .= 'function category(hay,inline){if(!hay)return"";hay=String(hay).toLowerCase();var best="",len=0,list,p,n,hit;for(k in rules){if(!Object.prototype.hasOwnProperty.call(rules,k)||allowed(k))continue;list=rules[k];for(i=0;i<list.length;i++){p=list[i];n=p.length;if(n<=len)continue;hit=hay.indexOf(p)!==-1;if(hit&&inline&&p.indexOf("(")===-1&&p.indexOf(".")!==-1)hit=loads(hay,p);if(hit){best=k;len=n;}}}return best;}';
		$js .= 'function blank(v){v=String(v||"").replace(/^[\\s\\u0000]+/,"").toLowerCase();return !v||v==="#"||v.indexOf("about:blank")===0||v.indexOf("data:")===0||v.indexOf("javascript:")===0;}';
		$js .= 'function frameUrl(node){var src=node.getAttribute("src")||"";if(!blank(src))return src;return node.getAttribute("data-litespeed-src")||node.getAttribute("data-lazy-src")||node.getAttribute("data-src")||"";}';
		$js .= 'function holdFrame(node,url,cat){node.setAttribute("data-consent-src",url);node.setAttribute("data-consent-category",cat);node.removeAttribute("data-src");node.removeAttribute("data-lazy-src");node.removeAttribute("data-litespeed-src");node.setAttribute("src","about:blank");}';
		$js .= 'function neuter(node){if(!node||node.nodeType!==1)return node;var tag=node.tagName,src,cat,type;if(tag!=="SCRIPT"&&tag!=="IFRAME")return node;if(node.getAttribute("data-gdpr-ignore")==="1")return node;type=(node.getAttribute("type")||"").toLowerCase();if(tag==="SCRIPT"&&(type==="application/ld+json"||type==="application/json"||type==="importmap"||type==="speculationrules"||type==="text/plain"))return node;if(tag==="IFRAME"){src=frameUrl(node);cat=category(src);if(!cat)return node;holdFrame(node,src,cat);return node;}src=node.getAttribute("src")||"";cat=src?category(src):category(node.textContent,true);if(!cat)return node;if(src){node.setAttribute("data-consent-src",src);node.removeAttribute("src");}if(type==="module")node.setAttribute("data-consent-type","module");node.type="text/plain";node.setAttribute("data-consent-category",cat);return node;}';
		$js .= 'var sa=Element.prototype.setAttribute;Element.prototype.setAttribute=function(name,value){if((name==="src"||name==="data-src"||name==="data-lazy-src"||name==="data-litespeed-src")&&this.tagName==="IFRAME"&&value&&!blank(value)){var cat=category(value);if(cat){sa.call(this,"data-consent-src",value);sa.call(this,"data-consent-category",cat);this.removeAttribute("data-src");this.removeAttribute("data-lazy-src");this.removeAttribute("data-litespeed-src");sa.call(this,"src","about:blank");return;}}return sa.apply(this,arguments);};';
		$js .= 'var proto=w.HTMLIFrameElement&&w.HTMLIFrameElement.prototype,desc=proto&&Object.getOwnPropertyDescriptor(proto,"src");if(desc&&desc.set&&desc.get){Object.defineProperty(proto,"src",{configurable:true,enumerable:desc.enumerable,get:function(){return desc.get.call(this);},set:function(value){if(value&&!blank(value)){var cat=category(value);if(cat){sa.call(this,"data-consent-src",value);sa.call(this,"data-consent-category",cat);this.removeAttribute("data-src");this.removeAttribute("data-lazy-src");this.removeAttribute("data-litespeed-src");desc.set.call(this,"about:blank");return;}}desc.set.call(this,value);}});}';
		$js .= 'var np=Node.prototype,ac=np.appendChild,ib=np.insertBefore,rc=np.replaceChild;';
		$js .= 'np.appendChild=function(n){return ac.call(this,neuter(n));};';
		$js .= 'np.insertBefore=function(n,r){return ib.call(this,neuter(n),r);};';
		$js .= 'np.replaceChild=function(n,o){return rc.call(this,neuter(n),o);};';
		$js .= 'if(Element.prototype.insertAdjacentHTML){var ih=Element.prototype.insertAdjacentHTML;Element.prototype.insertAdjacentHTML=function(pos,html){if(typeof html!=="string"||!category(html,true)){return ih.call(this,pos,html);}var tpl=d.createElement("template");tpl.innerHTML=html;var nodes=tpl.content.querySelectorAll("script,iframe"),i2;for(i2=0;i2<nodes.length;i2++){neuter(nodes[i2]);}if(pos==="afterbegin"){this.insertBefore(tpl.content,this.firstChild);}else if(pos==="beforebegin"&&this.parentNode){this.parentNode.insertBefore(tpl.content,this);}else if(pos==="afterend"&&this.parentNode){this.parentNode.insertBefore(tpl.content,this.nextSibling);}else{this.appendChild(tpl.content);}};}';
		$js .= '})(window,document);';

		if ( function_exists( 'wp_get_inline_script_tag' ) ) {
			$tag = wp_get_inline_script_tag(
				$js,
				array(
					'id'               => 'gdpr-cs-guard',
					'data-gdpr-ignore' => '1',
				)
			);
			if ( is_string( $tag ) && '' !== $tag ) {
				echo $tag; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON is hex-escaped and the script is ours.
				return;
			}
		}
		echo '<script id="gdpr-cs-guard" data-gdpr-ignore="1">' . $js . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Drop tracker Set-Cookie headers on public HTML responses. The decision
	 * does not depend on the visitor's consent, so the response stays cacheable.
	 */
	public static function strip_tracker_cookies() {
		if ( headers_sent() || ! gdpr_cs_is_public_document() ) {
			return;
		}
		$rules = self::rules();
		if ( ! $rules['cookies'] ) {
			return;
		}
		$keep    = array();
		$removed = false;
		foreach ( headers_list() as $header ) {
			if ( 0 !== stripos( $header, 'set-cookie:' ) ) {
				continue;
			}
			$cookie = trim( substr( $header, 11 ) );
			$name   = $cookie;
			$eq     = strpos( $cookie, '=' );
			if ( false !== $eq ) {
				$name = substr( $cookie, 0, $eq );
			}
			$name = trim( $name );
			if ( self::is_tracker_cookie( $name, $rules['cookies'] ) ) {
				$removed = true;
				continue;
			}
			$keep[] = str_replace( array( "\r", "\n" ), '', $cookie );
		}
		if ( ! $removed ) {
			return;
		}
		header_remove( 'Set-Cookie' );
		foreach ( $keep as $cookie ) {
			if ( '' !== $cookie ) {
				header( 'Set-Cookie: ' . $cookie, false );
			}
		}
	}

	/**
	 * Technical cookies are never removed, even if a rule is too broad.
	 *
	 * @param string $name Cookie name.
	 * @return bool
	 */
	private static function is_protected_cookie( $name ) {
		$n = strtolower( $name );
		if ( false !== strpos( $n, 'wordpress' ) || false !== strpos( $n, 'woocommerce' ) ) {
			return true;
		}
		if ( 0 === strpos( $n, 'wp-' ) || 0 === strpos( $n, 'wp_' ) || 0 === strpos( $n, 'comment_' ) ) {
			return true;
		}
		return 'phpsessid' === $n || GDPR_CS_COOKIE === $n;
	}

	/**
	 * Exact or prefix match. A trailing * is the only wildcard.
	 *
	 * @param string $name  Cookie name.
	 * @param array  $rules Rules.
	 * @return bool
	 */
	private static function is_tracker_cookie( $name, $rules ) {
		if ( '' === $name || self::is_protected_cookie( $name ) ) {
			return false;
		}
		$name = strtolower( $name );
		foreach ( $rules as $rule ) {
			if ( '*' === substr( $rule, -1 ) ) {
				$prefix = substr( $rule, 0, -1 );
				if ( '' !== $prefix && 0 === strpos( $name, $prefix ) ) {
					return true;
				}
				continue;
			}
			if ( $name === $rule ) {
				return true;
			}
		}
		return false;
	}
}
