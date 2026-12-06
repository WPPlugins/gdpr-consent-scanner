<?php
/**
 * Uninstall. Consent records stay on disk: they are accountability evidence.
 *
 * @package GDPR_Consent_Scanner
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'gdpr_cs_config' );
delete_option( 'gdpr_log_dir_token' );
