<?php
/**
 * Uninstall cleanup for ForgeHub SMTP Mailer (Free build).
 *
 * @package ForgeHub_SMTP_Mailer
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'wpfh_smtp_settings' );
delete_option( 'wpfh_smtp_pro_settings' );
delete_option( 'wpfh_smtp_last_error' );
delete_option( 'wpfh_smtp_db_version' );
wp_clear_scheduled_hook( 'wpfh_smtp_daily_log_purge' );
