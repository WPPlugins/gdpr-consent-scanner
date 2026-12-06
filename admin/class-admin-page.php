<?php
/**
 * Settings, scanner and consent-log screens.
 *
 * @package GDPR_Consent_Scanner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress admin UI. Assets load only on this screen.
 */
class GDPR_CS_Admin_Page {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_gdpr_cs_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_gdpr_cs_save_rules', array( __CLASS__, 'save_rules' ) );
		add_action( 'admin_post_gdpr_cs_export', array( __CLASS__, 'export' ) );
	}

	/**
	 * Settings submenu.
	 */
	public static function menu() {
		add_options_page(
			__( 'GDPR Consent & Cookie Scanner', 'gdpr-consent-scanner' ),
			__( 'GDPR and cookies', 'gdpr-consent-scanner' ),
			'manage_options',
			'gdpr-consent-scanner',
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Admin CSS, and the scanner script only on its tab.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		if ( 'settings_page_gdpr-consent-scanner' !== $hook ) {
			return;
		}
		wp_enqueue_style(
			'gdpr-cs-admin',
			GDPR_CS_URL . 'assets/css/admin.css',
			array(),
			GDPR_CS_VERSION
		);
		$tab = self::tab();
		if ( 'settings' === $tab ) {
			wp_enqueue_script(
				'gdpr-cs-colors',
				GDPR_CS_URL . 'assets/js/admin-colors.js',
				array(),
				GDPR_CS_VERSION,
				true
			);
			return;
		}
		if ( 'scanner' !== $tab ) {
			return;
		}
		require_once GDPR_CS_PATH . 'includes/class-recorder.php';
		wp_enqueue_script(
			'gdpr-cs-admin',
			GDPR_CS_URL . 'assets/js/admin.js',
			array(),
			GDPR_CS_VERSION,
			true
		);
		$catalog = GDPR_CS_Consent_Logger::read_catalog();
		wp_add_inline_script(
			'gdpr-cs-admin',
			'window.gdprCsAdmin=' . wp_json_encode(
				array(
					'root'    => esc_url_raw( rest_url( 'gdpr-consent/v1/' ) ),
					'nonce'   => wp_create_nonce( 'wp_rest' ),
					'catalog'   => isset( $catalog['services'] ) ? $catalog['services'] : array(),
					'recording' => GDPR_CS_Recorder::status(),
					'categories' => array(
						array( 'necessary', __( 'Necessary', 'gdpr-consent-scanner' ) ),
						array( 'preferences', __( 'Preferences', 'gdpr-consent-scanner' ) ),
						array( 'analytics', __( 'Statistics', 'gdpr-consent-scanner' ) ),
						array( 'marketing', __( 'Marketing', 'gdpr-consent-scanner' ) ),
						array( 'uncategorized', __( 'Uncategorized', 'gdpr-consent-scanner' ) ),
					),
					'types'      => array(
						array( 'script', __( 'Script', 'gdpr-consent-scanner' ) ),
						array( 'iframe', __( 'Iframe', 'gdpr-consent-scanner' ) ),
						array( 'cookie', __( 'Cookie', 'gdpr-consent-scanner' ) ),
						array( 'pixel', __( 'Pixel', 'gdpr-consent-scanner' ) ),
					),
					'i18n'       => array(
						'saved'    => __( 'Catalog saved. Blocking rules are updated.', 'gdpr-consent-scanner' ),
						'error'    => __( 'The operation failed.', 'gdpr-consent-scanner' ),
						'confirm'  => __( 'Delete this row?', 'gdpr-consent-scanner' ),
						'empty'    => __( 'No items. Start a recording or add one.', 'gdpr-consent-scanner' ),
						'remove'   => __( 'Remove', 'gdpr-consent-scanner' ),
					),
				),
				JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
			) . ';',
			'before'
		);
	}

	/**
	 * Screen router.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'gdpr-consent-scanner' ) );
		}
		GDPR_CS_Consent_Logger::install();
		$tab = self::tab();
		$base = admin_url( 'options-general.php?page=gdpr-consent-scanner' );
		echo '<div class="wrap gdpr-cs-admin">';
		echo '<h1>' . esc_html__( 'GDPR Consent & Cookie Scanner', 'gdpr-consent-scanner' ) . '</h1>';
		if ( ! empty( $_GET['updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Changes saved. If you use a page cache, a purge was requested.', 'gdpr-consent-scanner' ) . '</p></div>';
		}
		self::writable_notice();
		echo '<nav class="nav-tab-wrapper">';
		$tabs = array(
			'settings' => __( 'Settings', 'gdpr-consent-scanner' ),
			'scanner'  => __( 'Scanner', 'gdpr-consent-scanner' ),
			'logs'     => __( 'Consent log', 'gdpr-consent-scanner' ),
		);
		foreach ( $tabs as $id => $label ) {
			$url   = esc_url( add_query_arg( 'tab', $id, $base ) );
			$class = $id === $tab ? ' nav-tab-active' : '';
			echo '<a class="nav-tab' . esc_attr( $class ) . '" href="' . $url . '">' . esc_html( $label ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</nav>';
		if ( 'scanner' === $tab ) {
			self::render_scanner();
		} elseif ( 'logs' === $tab ) {
			self::render_logs();
		} else {
			self::render_settings();
		}
		echo '</div>';
	}

	/**
	 * Hex color control. The format select starts on Hex.
	 *
	 * @param string $id      Field id.
	 * @param string $name    Field name.
	 * @param string $label   Visible label.
	 * @param string $value   Current hex color.
	 * @param string $default Plugin default hex color.
	 */
	private static function color_picker( $id, $name, $label, $value, $default ) {
		?>
		<div class="gdpr-cs-picker" data-default="<?php echo esc_attr( $default ); ?>">
			<button type="button" class="gdpr-cs-picker__swatch" style="background:<?php echo esc_attr( $value ); ?>" aria-expanded="false" aria-controls="<?php echo esc_attr( $id ); ?>-panel"></button>
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
			<select class="gdpr-cs-picker__mode" aria-label="<?php esc_attr_e( 'Color format', 'gdpr-consent-scanner' ); ?>">
				<option value="hex" selected><?php esc_html_e( 'Hex', 'gdpr-consent-scanner' ); ?></option>
				<option value="rgb"><?php esc_html_e( 'RGB', 'gdpr-consent-scanner' ); ?></option>
			</select>
			<input id="<?php echo esc_attr( $id ); ?>" class="gdpr-cs-picker__hex" name="<?php echo esc_attr( $name ); ?>" type="text" value="<?php echo esc_attr( $value ); ?>" maxlength="7" spellcheck="false" autocomplete="off" inputmode="text">
			<span class="gdpr-cs-picker__rgb" hidden>
				<input class="gdpr-cs-picker__r" type="number" min="0" max="255" step="1" aria-label="<?php esc_attr_e( 'Red', 'gdpr-consent-scanner' ); ?>">
				<input class="gdpr-cs-picker__g" type="number" min="0" max="255" step="1" aria-label="<?php esc_attr_e( 'Green', 'gdpr-consent-scanner' ); ?>">
				<input class="gdpr-cs-picker__b" type="number" min="0" max="255" step="1" aria-label="<?php esc_attr_e( 'Blue', 'gdpr-consent-scanner' ); ?>">
			</span>
			<div id="<?php echo esc_attr( $id ); ?>-panel" class="gdpr-cs-picker__panel" hidden>
				<div class="gdpr-cs-picker__sv"><span class="gdpr-cs-picker__cursor"></span></div>
				<input class="gdpr-cs-picker__hue" type="range" min="0" max="360" step="1" value="0" aria-label="<?php esc_attr_e( 'Hue', 'gdpr-consent-scanner' ); ?>">
			</div>
		</div>
		<?php
	}

	/**
	 * Banner copy.
	 */
	private static function render_settings() {
		$config = gdpr_cs_config();
		$copy   = gdpr_cs_banner_copy();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="gdpr-cs-card">
			<?php wp_nonce_field( 'gdpr_cs_save_settings' ); ?>
			<input type="hidden" name="action" value="gdpr_cs_save_settings">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Banner enabled', 'gdpr-consent-scanner' ); ?></th>
					<td><label><input type="checkbox" name="enabled" value="1" <?php checked( ! empty( $config['enabled'] ) ); ?>> <?php esc_html_e( 'Show the banner and apply prior blocking', 'gdpr-consent-scanner' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="gdpr-cs-title"><?php esc_html_e( 'Title', 'gdpr-consent-scanner' ); ?></label></th>
					<td><input class="regular-text" id="gdpr-cs-title" name="banner_title" type="text" value="<?php echo esc_attr( $copy['title'] ); ?>" maxlength="160"></td>
				</tr>
				<tr>
					<th scope="row"><label for="gdpr-cs-text"><?php esc_html_e( 'Text', 'gdpr-consent-scanner' ); ?></label></th>
					<td><textarea id="gdpr-cs-text" name="banner_text" rows="5" class="large-text" maxlength="2000"><?php echo esc_textarea( $copy['text'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Only links, bold, and italic are allowed. The three buttons stay equal: Accept all, Reject all, and Customize.', 'gdpr-consent-scanner' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="gdpr-cs-privacy"><?php esc_html_e( 'Privacy Policy', 'gdpr-consent-scanner' ); ?></label></th>
					<td><input class="regular-text" id="gdpr-cs-privacy" name="privacy_policy_url" type="url" value="<?php echo esc_attr( $config['privacy_policy_url'] ); ?>" placeholder="https://"></td>
				</tr>
				<tr>
					<th scope="row"><label for="gdpr-cs-cookie"><?php esc_html_e( 'Cookie Policy', 'gdpr-consent-scanner' ); ?></label></th>
					<td><input class="regular-text" id="gdpr-cs-cookie" name="cookie_policy_url" type="url" value="<?php echo esc_attr( $config['cookie_policy_url'] ); ?>" placeholder="https://"></td>
				</tr>
				<tr>
					<th scope="row"><label for="gdpr-cs-version"><?php esc_html_e( 'Policy version', 'gdpr-consent-scanner' ); ?></label></th>
					<td>
						<input class="small-text" id="gdpr-cs-version" name="policy_version" type="text" value="<?php echo esc_attr( $config['policy_version'] ); ?>" maxlength="32">
						<label><input type="checkbox" name="bump_policy" value="1"> <?php esc_html_e( 'Ask for consent again', 'gdpr-consent-scanner' ); ?></label>
						<p class="description"><?php esc_html_e( 'Consent lasts 180 days, or until this version changes. Changing it shows the banner again.', 'gdpr-consent-scanner' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Revoke', 'gdpr-consent-scanner' ); ?></th>
					<td>
						<label><input type="checkbox" name="show_badge" value="1" <?php checked( ! empty( $config['show_badge'] ) ); ?>> <?php esc_html_e( 'Fixed button at the bottom left', 'gdpr-consent-scanner' ); ?></label>
						<p><input class="regular-text" name="badge_label" type="text" value="<?php echo esc_attr( $copy['badge'] ); ?>" maxlength="40"></p>
						<p class="description"><?php esc_html_e( 'Alternative shortcode: [gdpr_manage_consent]', 'gdpr-consent-scanner' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Colors', 'gdpr-consent-scanner' ); ?></th>
					<td>
						<div class="gdpr-cs-colors">
							<?php self::color_picker( 'gdpr-cs-bg', 'box_background', __( 'Background', 'gdpr-consent-scanner' ), $config['box_background'], '#ffffff' ); ?>
							<?php self::color_picker( 'gdpr-cs-fg', 'box_color', __( 'Text', 'gdpr-consent-scanner' ), $config['box_color'], '#161616' ); ?>
						</div>
						<p class="description"><?php esc_html_e( 'Background and text of the banner box and of the notice shown when JavaScript is off. The close button uses these two colors swapped.', 'gdpr-consent-scanner' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="gdpr-cs-font-size"><?php esc_html_e( 'Text size', 'gdpr-consent-scanner' ); ?></label></th>
					<td>
						<input class="small-text" id="gdpr-cs-font-size" name="box_font_size" type="number" min="0.75" max="2.5" step="0.05" value="<?php echo esc_attr( $config['box_font_size'] ); ?>"> rem
						<p class="description"><?php esc_html_e( 'Title and message use this size.', 'gdpr-consent-scanner' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save settings', 'gdpr-consent-scanner' ) ); ?>
		</form>
		<div class="gdpr-cs-card">
			<h2><?php esc_html_e( 'Cache and performance', 'gdpr-consent-scanner' ); ?></h2>
			<p><?php esc_html_e( 'The banner reads the choice in the browser. The cached page is always the same and is not excluded from the cache. Non-essential scripts start only after consent, without a reload, unless a previously accepted category is revoked.', 'gdpr-consent-scanner' ); ?></p>
			<p><?php esc_html_e( 'After changing the text or the version, also purge the Nginx, Varnish, or Cloudflare cache if it is not connected to WordPress.', 'gdpr-consent-scanner' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Scanner and block-rule editor.
	 */
	private static function render_scanner() {
		$config    = gdpr_cs_config();
		$recording = $config['recording'];
		$scope     = isset( $recording['scope'] ) ? $recording['scope'] : 'admin';
		$active    = ! empty( $recording['active'] );
		?>
		<div class="gdpr-cs-card">
			<fieldset class="gdpr-cs-recorder">
				<legend><?php esc_html_e( 'Browser recorder', 'gdpr-consent-scanner' ); ?></legend>
				<p><?php esc_html_e( 'Start the recorder, browse the site, then stop it. Only cookie names and script addresses are stored, never cookie values. It stops by itself after 20 minutes.', 'gdpr-consent-scanner' ); ?></p>
				<label><input type="radio" name="gdpr-cs-rec-scope" value="admin" <?php checked( $scope, 'admin' ); ?> <?php disabled( $active ); ?>> <?php esc_html_e( 'This browser only', 'gdpr-consent-scanner' ); ?></label>
				<p class="description"><?php esc_html_e( 'The administrator who presses Start recording.', 'gdpr-consent-scanner' ); ?></p>
				<label><input type="radio" name="gdpr-cs-rec-scope" value="ip" <?php checked( $scope, 'ip' ); ?> <?php disabled( $active ); ?>> <?php esc_html_e( 'Browsers on this IP address', 'gdpr-consent-scanner' ); ?></label>
				<p class="description"><?php esc_html_e( 'Every browser that reaches the site from the IP address you have right now.', 'gdpr-consent-scanner' ); ?></p>
				<label><input type="radio" name="gdpr-cs-rec-scope" value="any" <?php checked( $scope, 'any' ); ?> <?php disabled( $active ); ?>> <?php esc_html_e( 'Any browser that visits the site', 'gdpr-consent-scanner' ); ?></label>
				<p class="description"><?php esc_html_e( 'Every browser that opens the site is included. Stop the recorder as soon as the rows you need are in the table.', 'gdpr-consent-scanner' ); ?></p>
				<p>
					<button type="button" class="button button-primary" id="gdpr-cs-rec-start" <?php echo $active ? 'hidden' : ''; ?>><?php esc_html_e( 'Start recording', 'gdpr-consent-scanner' ); ?></button>
					<button type="button" class="button" id="gdpr-cs-rec-stop" <?php echo $active ? '' : 'hidden'; ?>><?php esc_html_e( 'Stop recording', 'gdpr-consent-scanner' ); ?></button>
				</p>
				<p id="gdpr-cs-rec-status" role="status"></p>
			</fieldset>
		</div>
		<div class="gdpr-cs-card">
			<p><?php esc_html_e( 'Known services are classified. The others stay “Uncategorized” and are not blocked until you assign a category.', 'gdpr-consent-scanner' ); ?></p>
			<p class="description"><?php esc_html_e( 'Google Tag Manager is classified as marketing because it can also load advertising tags. Move it to Statistics only if the container does not load marketing.', 'gdpr-consent-scanner' ); ?></p>
			<p>
				<button type="button" class="button" id="gdpr-cs-add"><?php esc_html_e( 'Add row', 'gdpr-consent-scanner' ); ?></button>
				<button type="button" class="button button-primary" id="gdpr-cs-save"><?php esc_html_e( 'Save classification', 'gdpr-consent-scanner' ); ?></button>
			</p>
			<p id="gdpr-cs-status" role="status"></p>
			<div class="gdpr-cs-table-wrap">
				<table class="widefat striped" id="gdpr-cs-table">
					<thead>
						<tr>
							<th class="gdpr-cs-check"><span class="screen-reader-text"><?php esc_html_e( 'Active', 'gdpr-consent-scanner' ); ?></span></th>
							<th><?php esc_html_e( 'Name', 'gdpr-consent-scanner' ); ?></th>
							<th><?php esc_html_e( 'Type', 'gdpr-consent-scanner' ); ?></th>
							<th><?php esc_html_e( 'Provider', 'gdpr-consent-scanner' ); ?></th>
							<th><?php esc_html_e( 'Category', 'gdpr-consent-scanner' ); ?></th>
							<th><?php esc_html_e( 'Duration', 'gdpr-consent-scanner' ); ?></th>
							<th class="gdpr-cs-wide"><?php esc_html_e( 'Purpose', 'gdpr-consent-scanner' ); ?></th>
							<th class="gdpr-cs-wide"><?php esc_html_e( 'Patterns / cookies', 'gdpr-consent-scanner' ); ?></th>
							<th><?php esc_html_e( 'Click selector', 'gdpr-consent-scanner' ); ?></th>
							<th><?php esc_html_e( 'Not loaded', 'gdpr-consent-scanner' ); ?></th>
						</tr>
					</thead>
					<tbody></tbody>
				</table>
			</div>
			<div class="gdpr-cs-example">
				<p><?php esc_html_e( 'Example. A recording can find Google Analytics on the home page and fill one row like this:', 'gdpr-consent-scanner' ); ?></p>
				<ul>
					<li><strong><?php esc_html_e( 'Active', 'gdpr-consent-scanner' ); ?>:</strong> <?php esc_html_e( 'checked', 'gdpr-consent-scanner' ); ?></li>
					<li><strong><?php esc_html_e( 'Name', 'gdpr-consent-scanner' ); ?>:</strong> Google Analytics</li>
					<li><strong><?php esc_html_e( 'Type', 'gdpr-consent-scanner' ); ?>:</strong> <?php esc_html_e( 'Script', 'gdpr-consent-scanner' ); ?></li>
					<li><strong><?php esc_html_e( 'Provider', 'gdpr-consent-scanner' ); ?>:</strong> Google Ireland Limited</li>
					<li><strong><?php esc_html_e( 'Category', 'gdpr-consent-scanner' ); ?>:</strong> <?php esc_html_e( 'Statistics', 'gdpr-consent-scanner' ); ?></li>
					<li><strong><?php esc_html_e( 'Duration', 'gdpr-consent-scanner' ); ?>:</strong> 2 years</li>
					<li><strong><?php esc_html_e( 'Purpose', 'gdpr-consent-scanner' ); ?>:</strong> <?php esc_html_e( 'Measures visits, traffic sources, and how the site is used.', 'gdpr-consent-scanner' ); ?></li>
					<li><strong><?php esc_html_e( 'Patterns / cookies', 'gdpr-consent-scanner' ); ?>:</strong> <?php esc_html_e( 'First box: google-analytics.com. Second box: _ga', 'gdpr-consent-scanner' ); ?></li>
					<li><strong><?php esc_html_e( 'Click selector', 'gdpr-consent-scanner' ); ?>:</strong> <?php esc_html_e( 'A CSS selector such as .newsletter, or a descendant selector such as .video-wrapper .video. A visitor who clicks the matched element while this category is off is told that it may not work, and can review the preferences. Nothing is shown if the category is already on, or if the row is inactive, necessary, uncategorized, or has no pattern and no cookie.', 'gdpr-consent-scanner' ); ?></li>
					<li><strong><?php esc_html_e( 'Not loaded', 'gdpr-consent-scanner' ); ?>:</strong> <?php esc_html_e( 'A CSS selector for the element that stays empty when this iframe is blocked, such as .video, .video-wrapper .video, or .video-wrapper iframe. The same kind of notice appears inside it, naming the category that is off. Nothing is shown when the category is on, or when the row has no script pattern.', 'gdpr-consent-scanner' ); ?></li>
				</ul>
				<p><?php esc_html_e( 'After Save classification, the visitor sees Google Analytics inside Statistics, with duration “2 years” and the purpose above. google-analytics.com and the cookie _ga stay off until the visitor turns Statistics on.', 'gdpr-consent-scanner' ); ?></p>
				<p><?php esc_html_e( 'If you clear Active and save, Google Analytics leaves the banner and the script is allowed to run.', 'gdpr-consent-scanner' ); ?></p>
				<p><?php esc_html_e( 'If you set Category to Uncategorized and save, the row stays in this table only. The visitor does not see it, and the script runs.', 'gdpr-consent-scanner' ); ?></p>
			</div>
		</div>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="gdpr-cs-card">
			<?php wp_nonce_field( 'gdpr_cs_save_rules' ); ?>
			<input type="hidden" name="action" value="gdpr_cs_save_rules">
			<h2><?php esc_html_e( 'Blocking rules', 'gdpr-consent-scanner' ); ?></h2>
			<p class="description"><?php esc_html_e( 'One signature per line. They are compared only with scripts, iframes, pixels, and preconnect hints, not with the page text. Saving the classification adds signatures from enabled services. Remove one here if it blocks something necessary.', 'gdpr-consent-scanner' ); ?></p>
			<?php
			$labels = array(
				'preferences' => __( 'Preferences', 'gdpr-consent-scanner' ),
				'analytics'   => __( 'Statistics', 'gdpr-consent-scanner' ),
				'marketing'   => __( 'Marketing', 'gdpr-consent-scanner' ),
			);
			foreach ( $labels as $id => $label ) :
				$list = isset( $config['block_patterns'][ $id ] ) ? $config['block_patterns'][ $id ] : array();
				?>
				<p><label for="gdpr-cs-pattern-<?php echo esc_attr( $id ); ?>"><strong><?php echo esc_html( $label ); ?></strong></label></p>
				<textarea id="gdpr-cs-pattern-<?php echo esc_attr( $id ); ?>" name="patterns[<?php echo esc_attr( $id ); ?>]" rows="6" class="large-text code"><?php echo esc_textarea( implode( "\n", $list ) ); ?></textarea>
			<?php endforeach; ?>
			<p><label for="gdpr-cs-cookie-rules"><strong><?php esc_html_e( 'Cookies to drop from HTTP responses', 'gdpr-consent-scanner' ); ?></strong></label></p>
			<textarea id="gdpr-cs-cookie-rules" name="cookies" rows="6" class="large-text code"><?php echo esc_textarea( implode( "\n", $config['block_cookies'] ) ); ?></textarea>
			<p class="description"><?php esc_html_e( 'One name per line. A trailing asterisk is a prefix. WordPress, WooCommerce, and the technical consent cookie are never removed.', 'gdpr-consent-scanner' ); ?></p>
			<?php submit_button( __( 'Save rules', 'gdpr-consent-scanner' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Monthly consent register.
	 */
	private static function render_logs() {
		$month = isset( $_GET['month'] ) ? sanitize_text_field( wp_unslash( $_GET['month'] ) ) : gmdate( 'Y-m' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) ) {
			$month = gmdate( 'Y-m' );
		}
		$search = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' !== $search && ! preg_match( '/^[a-f0-9-]{8,64}$/i', $search ) ) {
			$search = '';
		}
		$page = isset( $_GET['paged'] ) ? max( 0, (int) $_GET['paged'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$result = GDPR_CS_Consent_Logger::query_logs( $month, $search, $page, 50 );
		$base   = admin_url( 'options-general.php?page=gdpr-consent-scanner&tab=logs' );
		$dir    = GDPR_CS_Consent_Logger::base_dir();
		?>
		<div class="gdpr-cs-card">
			<p><?php esc_html_e( 'Each consent is one JSON line. The IP address and user agent are stored only as a SHA-256 hash with the WordPress salt.', 'gdpr-consent-scanner' ); ?></p>
			<p><code><?php echo esc_html( $dir ); ?></code></p>
			<form method="get">
				<input type="hidden" name="page" value="gdpr-consent-scanner">
				<input type="hidden" name="tab" value="logs">
				<label for="gdpr-cs-month"><?php esc_html_e( 'Month', 'gdpr-consent-scanner' ); ?></label>
				<select id="gdpr-cs-month" name="month">
					<?php foreach ( GDPR_CS_Consent_Logger::available_months() as $available ) : ?>
						<option value="<?php echo esc_attr( $available ); ?>" <?php selected( $available, $month ); ?>><?php echo esc_html( $available ); ?></option>
					<?php endforeach; ?>
				</select>
				<label for="gdpr-cs-q"><?php esc_html_e( 'Consent ID', 'gdpr-consent-scanner' ); ?></label>
				<input id="gdpr-cs-q" type="search" name="q" value="<?php echo esc_attr( $search ); ?>" maxlength="64">
				<?php submit_button( __( 'Filter', 'gdpr-consent-scanner' ), 'secondary', '', false ); ?>
			</form>
			<p>
				<?php
				$csv  = wp_nonce_url( admin_url( 'admin-post.php?action=gdpr_cs_export&format=csv&month=' . rawurlencode( $month ) ), 'gdpr_cs_export_' . $month );
				$json = wp_nonce_url( admin_url( 'admin-post.php?action=gdpr_cs_export&format=json&month=' . rawurlencode( $month ) ), 'gdpr_cs_export_' . $month );
				?>
				<a class="button" href="<?php echo esc_url( $csv ); ?>"><?php esc_html_e( 'Export CSV', 'gdpr-consent-scanner' ); ?></a>
				<a class="button" href="<?php echo esc_url( $json ); ?>"><?php esc_html_e( 'Export JSON', 'gdpr-consent-scanner' ); ?></a>
			</p>
			<div class="gdpr-cs-table-wrap">
				<table class="widefat striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'UTC date', 'gdpr-consent-scanner' ); ?></th>
							<th><?php esc_html_e( 'ID', 'gdpr-consent-scanner' ); ?></th>
							<th><?php esc_html_e( 'Action', 'gdpr-consent-scanner' ); ?></th>
							<th><?php esc_html_e( 'Categories', 'gdpr-consent-scanner' ); ?></th>
							<th><?php esc_html_e( 'Policy', 'gdpr-consent-scanner' ); ?></th>
							<th><?php esc_html_e( 'Page', 'gdpr-consent-scanner' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( ! $result['rows'] ) : ?>
							<tr><td colspan="6"><?php esc_html_e( 'No consents in this month.', 'gdpr-consent-scanner' ); ?></td></tr>
						<?php else : ?>
							<?php foreach ( $result['rows'] as $row ) : ?>
								<?php $cats = isset( $row['categories'] ) && is_array( $row['categories'] ) ? $row['categories'] : array(); ?>
								<tr>
									<td><?php echo esc_html( isset( $row['timestamp_utc'] ) ? $row['timestamp_utc'] : '' ); ?></td>
									<td><code><?php echo esc_html( isset( $row['consent_id'] ) ? $row['consent_id'] : '' ); ?></code></td>
									<td><?php echo esc_html( isset( $row['action'] ) ? $row['action'] : '' ); ?></td>
									<td><?php echo esc_html( self::category_summary( $cats ) ); ?></td>
									<td><?php echo esc_html( isset( $row['policy_version'] ) ? $row['policy_version'] : '' ); ?></td>
									<td><?php echo esc_html( isset( $row['page_url'] ) ? $row['page_url'] : '' ); ?></td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>
			<p class="gdpr-cs-pager">
				<?php if ( $page > 0 ) : ?>
					<a class="button" href="<?php echo esc_url( add_query_arg( array( 'month' => $month, 'q' => $search, 'paged' => $page - 1 ), $base ) ); ?>"><?php esc_html_e( 'Newer', 'gdpr-consent-scanner' ); ?></a>
				<?php endif; ?>
				<?php if ( ! empty( $result['has_more'] ) ) : ?>
					<a class="button" href="<?php echo esc_url( add_query_arg( array( 'month' => $month, 'q' => $search, 'paged' => $page + 1 ), $base ) ); ?>"><?php esc_html_e( 'Older', 'gdpr-consent-scanner' ); ?></a>
				<?php endif; ?>
			</p>
		</div>
		<div class="gdpr-cs-card">
			<h2><?php esc_html_e( 'Public access', 'gdpr-consent-scanner' ); ?></h2>
			<p><?php esc_html_e( 'The folder contains .htaccess (Apache 2.2 and 2.4), web.config, and index.php. WordPress returns 403 if a request still reaches the application. On Nginx add:', 'gdpr-consent-scanner' ); ?></p>
			<pre class="gdpr-cs-code"><?php echo esc_html( GDPR_CS_Consent_Logger::nginx_snippet() ); ?></pre>
			<p class="description"><?php esc_html_e( 'Uninstalling the plugin removes the options but leaves the logs on the filesystem. They are the record of consent.', 'gdpr-consent-scanner' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Save banner settings.
	 */
	public static function save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'gdpr-consent-scanner' ), 403 );
		}
		check_admin_referer( 'gdpr_cs_save_settings' );
		$config = gdpr_cs_config();
		$config['enabled']            = empty( $_POST['enabled'] ) ? 0 : 1;
		$config['show_badge']         = empty( $_POST['show_badge'] ) ? 0 : 1;
		$config['box_background']     = gdpr_cs_hex_color( sanitize_text_field( wp_unslash( $_POST['box_background'] ?? '' ) ) );
		$config['box_color']          = gdpr_cs_hex_color( sanitize_text_field( wp_unslash( $_POST['box_color'] ?? '' ) ) );
		$config['box_font_size']      = gdpr_cs_font_size( sanitize_text_field( wp_unslash( $_POST['box_font_size'] ?? '' ) ) );
		$config['banner_title']       = substr( sanitize_text_field( wp_unslash( $_POST['banner_title'] ?? '' ) ), 0, 160 );
		$config['badge_label']        = substr( sanitize_text_field( wp_unslash( $_POST['badge_label'] ?? '' ) ), 0, 40 );
		$config['privacy_policy_url'] = esc_url_raw( wp_unslash( $_POST['privacy_policy_url'] ?? '' ) );
		$config['cookie_policy_url']  = esc_url_raw( wp_unslash( $_POST['cookie_policy_url'] ?? '' ) );
		$text = wp_kses(
			wp_unslash( $_POST['banner_text'] ?? '' ),
			array(
				'a'      => array(
					'href'   => true,
					'title'  => true,
					'target' => true,
					'rel'    => true,
				),
				'strong' => array(),
				'em'     => array(),
				'br'     => array(),
			)
		);
		$config['banner_text'] = substr( $text, 0, 2000 );
		if ( ! empty( $_POST['bump_policy'] ) ) {
			$config['policy_version'] = gmdate( 'YmdHis' );
		} else {
			$version = substr( sanitize_text_field( wp_unslash( $_POST['policy_version'] ?? '' ) ), 0, 32 );
			if ( '' !== $version ) {
				$config['policy_version'] = $version;
			}
		}
		gdpr_cs_update_config( $config );
		gdpr_cs_purge_page_cache();
		wp_safe_redirect( admin_url( 'options-general.php?page=gdpr-consent-scanner&tab=settings&updated=1' ) );
		exit;
	}

	/**
	 * Replace block signatures from the textareas.
	 */
	public static function save_rules() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'gdpr-consent-scanner' ), 403 );
		}
		check_admin_referer( 'gdpr_cs_save_rules' );
		$config   = gdpr_cs_config();
		$posted   = isset( $_POST['patterns'] ) && is_array( $_POST['patterns'] ) ? map_deep( wp_unslash( $_POST['patterns'] ), 'sanitize_textarea_field' ) : array();
		$patterns = array();
		foreach ( array( 'preferences', 'analytics', 'marketing' ) as $category ) {
			$raw = isset( $posted[ $category ] ) ? (string) $posted[ $category ] : '';
			$patterns[ $category ] = self::pattern_lines( $raw );
		}
		$config['block_patterns'] = $patterns;
		$config['block_cookies']  = self::cookie_lines( sanitize_textarea_field( wp_unslash( $_POST['cookies'] ?? '' ) ) );
		$config['catalog_rev']    = (int) $config['catalog_rev'] + 1;
		gdpr_cs_update_config( $config );
		gdpr_cs_purge_page_cache();
		wp_safe_redirect( admin_url( 'options-general.php?page=gdpr-consent-scanner&tab=scanner&updated=1' ) );
		exit;
	}

	/**
	 * Stream a monthly export.
	 */
	public static function export() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'gdpr-consent-scanner' ), 403 );
		}
		$month = isset( $_GET['month'] ) ? sanitize_text_field( wp_unslash( $_GET['month'] ) ) : '';
		if ( ! preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) ) {
			wp_die( esc_html__( 'Invalid month.', 'gdpr-consent-scanner' ), 400 );
		}
		check_admin_referer( 'gdpr_cs_export_' . $month );
		$format = ( isset( $_GET['format'] ) && 'json' === $_GET['format'] ) ? 'json' : 'csv';
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		GDPR_CS_Consent_Logger::stream_export( $month, $format );
		exit;
	}

	/**
	 * Current tab.
	 *
	 * @return string
	 */
	private static function tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return in_array( $tab, array( 'settings', 'scanner', 'logs' ), true ) ? $tab : 'settings';
	}

	/**
	 * Warn when the log directory cannot be created.
	 */
	private static function writable_notice() {
		$dir = GDPR_CS_Consent_Logger::base_dir();
		if ( is_dir( $dir ) && GDPR_CS_Consent_Logger::direct_filesystem()->is_writable( $dir ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'The log folder is not writable. Check the permissions of wp-content/uploads.', 'gdpr-consent-scanner' ) . '</p></div>';
	}

	/**
	 * Compact category flags.
	 *
	 * @param array $categories Flags.
	 * @return string
	 */
	private static function category_summary( $categories ) {
		$labels = array(
			'necessary'   => 'N',
			'preferences' => 'P',
			'analytics'   => 'S',
			'marketing'   => 'M',
		);
		$parts = array();
		foreach ( $labels as $key => $label ) {
			$parts[] = $label . ':' . ( empty( $categories[ $key ] ) ? '0' : '1' );
		}
		return implode( ' ', $parts );
	}

	/**
	 * Block signatures.
	 *
	 * @param string $raw Text.
	 * @return array
	 */
	private static function pattern_lines( $raw ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $raw ) as $line ) {
			$line = strtolower( trim( sanitize_text_field( $line ) ) );
			if ( strlen( $line ) < 4 || strlen( $line ) > 120 || false !== strpbrk( $line, "<>\"'" ) ) {
				continue;
			}
			$out[] = $line;
			if ( count( $out ) >= 200 ) {
				break;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Cookie names, with an optional trailing wildcard.
	 *
	 * @param string $raw Text.
	 * @return array
	 */
	private static function cookie_lines( $raw ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $raw ) as $line ) {
			$line = strtolower( trim( sanitize_text_field( $line ) ) );
			if ( strlen( $line ) < 2 || strlen( $line ) > 80 || ! preg_match( '/^[a-z0-9_\-.*]+$/', $line ) ) {
				continue;
			}
			$out[] = $line;
			if ( count( $out ) >= 200 ) {
				break;
			}
		}
		return array_values( array_unique( $out ) );
	}
}
