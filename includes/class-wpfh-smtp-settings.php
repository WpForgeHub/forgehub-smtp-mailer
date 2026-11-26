<?php
/**
 * Settings schema and sanitization for ForgeHub SMTP Mailer.
 *
 * @package ForgeHub_SMTP_Mailer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages Free and Pro settings options, defaults, presets, and sanitization.
 */
class WPFH_SMTP_Settings {

	/**
	 * Option name for Free settings.
	 *
	 * @var string
	 */
	const OPTION_KEY = 'wpfh_smtp_settings';

	/**
	 * Option name for Pro settings.
	 *
	 * @var string
	 */
	const PRO_OPTION_KEY = 'wpfh_smtp_pro_settings';

	/**
	 * Option name for last mail error snapshot.
	 *
	 * @var string
	 */
	const LAST_ERROR_KEY = 'wpfh_smtp_last_error';

	/**
	 * Return provider quick-fill presets.
	 *
	 * @return array
	 */
	public static function get_presets() {
		return array(
			'custom'   => array(
				'label'      => __( 'Custom SMTP', 'forgehub-smtp-mailer' ),
				'host'       => '',
				'port'       => 587,
				'encryption' => 'tls',
			),
			'gmail'    => array(
				'label'      => __( 'Gmail / Workspace', 'forgehub-smtp-mailer' ),
				'host'       => 'smtp.gmail.com',
				'port'       => 587,
				'encryption' => 'tls',
			),
			'ses'      => array(
				'label'      => __( 'Amazon SES', 'forgehub-smtp-mailer' ),
				'host'       => 'email-smtp.us-east-1.amazon' . 'aws.com',
				'port'       => 587,
				'encryption' => 'tls',
			),
			'mailgun'  => array(
				'label'      => __( 'Mailgun', 'forgehub-smtp-mailer' ),
				'host'       => 'smtp.mailgun.org',
				'port'       => 587,
				'encryption' => 'tls',
			),
			'postmark' => array(
				'label'      => __( 'Postmark', 'forgehub-smtp-mailer' ),
				'host'       => 'smtp.postmarkapp.com',
				'port'       => 587,
				'encryption' => 'tls',
			),
			'brevo'    => array(
				'label'      => __( 'Brevo (Sendinblue)', 'forgehub-smtp-mailer' ),
				'host'       => 'smtp-relay.brevo.com',
				'port'       => 587,
				'encryption' => 'tls',
			),
			'sendgrid' => array(
				'label'      => __( 'SendGrid', 'forgehub-smtp-mailer' ),
				'host'       => 'smtp.sendgrid.net',
				'port'       => 587,
				'encryption' => 'tls',
			),
			'outlook'  => array(
				'label'      => __( 'Microsoft 365', 'forgehub-smtp-mailer' ),
				'host'       => 'smtp.office365.com',
				'port'       => 587,
				'encryption' => 'tls',
			),
			'zoho'     => array(
				'label'      => __( 'Zoho Mail', 'forgehub-smtp-mailer' ),
				'host'       => 'smtp.zoho.com',
				'port'       => 465,
				'encryption' => 'ssl',
			),
		);
	}

	/**
	 * Default Free settings.
	 *
	 * @return array
	 */
	public static function get_defaults() {
		$admin_email = get_option( 'admin_email', '' );
		$site_name   = get_bloginfo( 'name' );

		return array(
			'enabled'          => false,
			'preset'           => 'custom',
			'host'             => '',
			'port'             => 587,
			'encryption'       => 'tls',
			'auto_tls'         => true,
			'auth'             => true,
			'username'         => '',
			'password'         => '',
			'from_email'       => is_email( $admin_email ) ? $admin_email : '',
			'from_name'        => is_string( $site_name ) ? $site_name : '',
			'force_from_email' => true,
			'force_from_name'  => true,
			'reply_to'         => '',
			'timeout'          => 15,
		);
	}

	/**
	 * Default Pro settings.
	 *
	 * @return array
	 */
	public static function get_pro_defaults() {
		return array(
			'enable_email_log'    => true,
			'log_body'            => true,
			'log_retention_days'  => 30,
			'enable_fallback'     => false,
			'fallback_host'       => '',
			'fallback_port'       => 587,
			'fallback_encryption' => 'tls',
			'fallback_auth'       => true,
			'fallback_username'   => '',
			'fallback_password'   => '',
		);
	}

	/**
	 * Retrieve merged Free settings.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$saved = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::get_defaults() );
	}

	/**
	 * Retrieve merged Pro settings.
	 *
	 * @return array
	 */
	public static function get_pro_settings() {
		$saved = get_option( self::PRO_OPTION_KEY, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::get_pro_defaults() );
	}

	/**
	 * Retrieve effective SMTP password (constant override > encrypted option).
	 *
	 * @param array|null $settings Optional settings array.
	 * @return string
	 */
	public static function get_decrypted_password( $settings = null ) {
		if ( defined( 'WPFH_SMTP_PASS' ) && is_string( WPFH_SMTP_PASS ) && '' !== WPFH_SMTP_PASS ) {
			return WPFH_SMTP_PASS;
		}
		if ( null === $settings ) {
			$settings = self::get_settings();
		}
		return WPFH_SMTP_Crypto::decrypt( isset( $settings['password'] ) ? $settings['password'] : '' );
	}

	/**
	 * Retrieve effective Fallback SMTP password.
	 *
	 * @param array|null $pro_settings Optional Pro settings array.
	 * @return string
	 */
	public static function get_decrypted_fallback_password( $pro_settings = null ) {
		if ( defined( 'WPFH_SMTP_FALLBACK_PASS' ) && is_string( WPFH_SMTP_FALLBACK_PASS ) && '' !== WPFH_SMTP_FALLBACK_PASS ) {
			return WPFH_SMTP_FALLBACK_PASS;
		}
		if ( null === $pro_settings ) {
			$pro_settings = self::get_pro_settings();
		}
		return WPFH_SMTP_Crypto::decrypt( isset( $pro_settings['fallback_password'] ) ? $pro_settings['fallback_password'] : '' );
	}

	/**
	 * Sanitize Free settings payload.
	 *
	 * @param array $input Raw form input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$existing = self::get_settings();
		$presets  = self::get_presets();

		$preset = isset( $input['preset'] ) ? sanitize_key( $input['preset'] ) : 'custom';
		if ( ! isset( $presets[ $preset ] ) ) {
			$preset = 'custom';
		}

		$port = isset( $input['port'] ) ? absint( $input['port'] ) : 587;
		if ( $port < 1 || $port > 65535 ) {
			$port = 587;
		}

		$encryption = isset( $input['encryption'] ) ? sanitize_key( $input['encryption'] ) : 'tls';
		if ( ! in_array( $encryption, array( 'tls', 'ssl', 'none' ), true ) ) {
			$encryption = 'tls';
		}

		$timeout = isset( $input['timeout'] ) ? absint( $input['timeout'] ) : 15;
		if ( $timeout < 5 || $timeout > 60 ) {
			$timeout = 15;
		}

		$from_email = isset( $input['from_email'] ) ? sanitize_email( $input['from_email'] ) : '';
		$reply_to   = isset( $input['reply_to'] ) ? sanitize_email( $input['reply_to'] ) : '';

		// Preserve existing encrypted password if left blank, unless explicit clear is checked.
		$clear_password = ! empty( $input['clear_password'] );
		$raw_password   = isset( $input['password'] ) ? (string) $input['password'] : '';
		if ( $clear_password ) {
			$stored_password = '';
		} elseif ( '' !== $raw_password ) {
			$stored_password = WPFH_SMTP_Crypto::encrypt( $raw_password );
		} else {
			$stored_password = isset( $existing['password'] ) ? (string) $existing['password'] : '';
		}

		return array(
			'enabled'          => ! empty( $input['enabled'] ),
			'preset'           => $preset,
			'host'             => isset( $input['host'] ) ? sanitize_text_field( trim( (string) $input['host'] ) ) : '',
			'port'             => $port,
			'encryption'       => $encryption,
			'auto_tls'         => ! empty( $input['auto_tls'] ),
			'auth'             => ! empty( $input['auth'] ),
			'username'         => isset( $input['username'] ) ? sanitize_text_field( trim( (string) $input['username'] ) ) : '',
			'password'         => $stored_password,
			'from_email'       => is_email( $from_email ) ? $from_email : '',
			'from_name'        => isset( $input['from_name'] ) ? sanitize_text_field( (string) $input['from_name'] ) : '',
			'force_from_email' => ! empty( $input['force_from_email'] ),
			'force_from_name'  => ! empty( $input['force_from_name'] ),
			'reply_to'         => is_email( $reply_to ) ? $reply_to : '',
			'timeout'          => $timeout,
		);
	}

	/**
	 * Sanitize Pro settings payload.
	 *
	 * @param array $input Raw form input.
	 * @return array
	 */
	public static function sanitize_pro( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$existing = self::get_pro_settings();

		$retention = isset( $input['log_retention_days'] ) ? absint( $input['log_retention_days'] ) : 30;
		if ( $retention < 7 || $retention > 365 ) {
			$retention = 30;
		}

		$fb_port = isset( $input['fallback_port'] ) ? absint( $input['fallback_port'] ) : 587;
		if ( $fb_port < 1 || $fb_port > 65535 ) {
			$fb_port = 587;
		}

		$fb_enc = isset( $input['fallback_encryption'] ) ? sanitize_key( $input['fallback_encryption'] ) : 'tls';
		if ( ! in_array( $fb_enc, array( 'tls', 'ssl', 'none' ), true ) ) {
			$fb_enc = 'tls';
		}

		$clear_fb = ! empty( $input['clear_fallback_password'] );
		$raw_fb   = isset( $input['fallback_password'] ) ? (string) $input['fallback_password'] : '';
		if ( $clear_fb ) {
			$stored_fb = '';
		} elseif ( '' !== $raw_fb ) {
			$stored_fb = WPFH_SMTP_Crypto::encrypt( $raw_fb );
		} else {
			$stored_fb = isset( $existing['fallback_password'] ) ? (string) $existing['fallback_password'] : '';
		}

		return array(
			'enable_email_log'    => ! empty( $input['enable_email_log'] ),
			'log_body'            => ! empty( $input['log_body'] ),
			'log_retention_days'  => $retention,
			'enable_fallback'     => ! empty( $input['enable_fallback'] ),
			'fallback_host'       => isset( $input['fallback_host'] ) ? sanitize_text_field( trim( (string) $input['fallback_host'] ) ) : '',
			'fallback_port'       => $fb_port,
			'fallback_encryption' => $fb_enc,
			'fallback_auth'       => ! empty( $input['fallback_auth'] ),
			'fallback_username'   => isset( $input['fallback_username'] ) ? sanitize_text_field( trim( (string) $input['fallback_username'] ) ) : '',
			'fallback_password'   => $stored_fb,
		);
	}
}
