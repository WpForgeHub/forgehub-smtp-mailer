<?php
/**
 * Core PHPMailer SMTP routing, connection tester, and test email engine.
 *
 * @package ForgeHub_SMTP_Mailer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Configures PHPMailer for custom SMTP delivery and provides diagnostics.
 */
class WPFH_SMTP_Engine {

	/**
	 * Singleton instance.
	 *
	 * @var WPFH_SMTP_Engine|null
	 */
	private static $instance = null;

	/**
	 * Optional override configuration used during Pro fallback retry.
	 *
	 * @var array|null
	 */
	private $override_config = null;

	/**
	 * Capture last error triggered during a test email send.
	 *
	 * @var string
	 */
	private $last_test_error = '';

	/**
	 * Return singleton instance.
	 *
	 * @return WPFH_SMTP_Engine
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'phpmailer_init', array( $this, 'configure_phpmailer' ), 999 );
		add_filter( 'wp_mail_from', array( $this, 'filter_mail_from' ), 999 );
		add_filter( 'wp_mail_from_name', array( $this, 'filter_mail_from_name' ), 999 );
		add_action( 'wp_mail_failed', array( $this, 'record_mail_failure' ), 10 );
	}

	/**
	 * Temporarily override SMTP settings (used by Pro fallback server).
	 *
	 * @param array|null $config Override config array or null to reset.
	 * @return void
	 */
	public function set_override_config( $config ) {
		$this->override_config = is_array( $config ) ? $config : null;
	}

	/**
	 * Check whether SMTP routing is active and has a host configured.
	 *
	 * @return bool
	 */
	public function is_active() {
		if ( is_array( $this->override_config ) && ! empty( $this->override_config['host'] ) ) {
			return true;
		}
		$settings = WPFH_SMTP_Settings::get_settings();
		return ! empty( $settings['enabled'] ) && ! empty( $settings['host'] );
	}

	/**
	 * Configure the PHPMailer instance for SMTP delivery.
	 *
	 * @param object $phpmailer PHPMailer instance.
	 * @return void
	 */
	public function configure_phpmailer( $phpmailer ) {
		$settings = WPFH_SMTP_Settings::get_settings();
		$config   = is_array( $this->override_config ) ? $this->override_config : null;

		if ( null === $config ) {
			if ( empty( $settings['enabled'] ) || empty( $settings['host'] ) ) {
				return;
			}
			$config = array(
				'host'       => $settings['host'],
				'port'       => (int) $settings['port'],
				'encryption' => $settings['encryption'],
				'auto_tls'   => ! empty( $settings['auto_tls'] ),
				'auth'       => ! empty( $settings['auth'] ),
				'username'   => $settings['username'],
				'password'   => WPFH_SMTP_Settings::get_decrypted_password( $settings ),
				'timeout'    => (int) $settings['timeout'],
			);
		}

		$phpmailer->isSMTP();
		$phpmailer->Host        = (string) $config['host']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->Port        = (int) $config['port']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->Timeout     = isset( $config['timeout'] ) ? (int) $config['timeout'] : 15; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$phpmailer->SMTPAutoTLS = ! empty( $config['auto_tls'] ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		if ( 'ssl' === $config['encryption'] ) {
			$phpmailer->SMTPSecure = 'ssl'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		} elseif ( 'tls' === $config['encryption'] ) {
			$phpmailer->SMTPSecure = 'tls'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		} else {
			$phpmailer->SMTPSecure  = ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$phpmailer->SMTPAutoTLS = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		if ( ! empty( $config['auth'] ) ) {
			$phpmailer->SMTPAuth = true; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$phpmailer->Username = (string) $config['username']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$phpmailer->Password = (string) $config['password']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		} else {
			$phpmailer->SMTPAuth = false; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		if ( ! empty( $settings['reply_to'] ) && is_email( $settings['reply_to'] ) ) {
			try {
				$phpmailer->addReplyTo( $settings['reply_to'] );
			} catch ( Exception $e ) {
				// Ignore invalid reply-to exceptions cleanly.
				unset( $e );
			}
		}
	}

	/**
	 * Filter outgoing From Email when configured.
	 *
	 * @param string $from Original From email.
	 * @return string
	 */
	public function filter_mail_from( $from ) {
		$settings = WPFH_SMTP_Settings::get_settings();
		if ( ! empty( $settings['enabled'] ) && ! empty( $settings['force_from_email'] ) && ! empty( $settings['from_email'] ) && is_email( $settings['from_email'] ) ) {
			return $settings['from_email'];
		}
		return $from;
	}

	/**
	 * Filter outgoing From Name when configured.
	 *
	 * @param string $name Original From name.
	 * @return string
	 */
	public function filter_mail_from_name( $name ) {
		$settings = WPFH_SMTP_Settings::get_settings();
		if ( ! empty( $settings['enabled'] ) && ! empty( $settings['force_from_name'] ) && '' !== $settings['from_name'] ) {
			return $settings['from_name'];
		}
		return $name;
	}

	/**
	 * Record the latest wp_mail failure for admin diagnostics.
	 *
	 * @param WP_Error $wp_error Error returned by wp_mail.
	 * @return void
	 */
	public function record_mail_failure( $wp_error ) {
		if ( ! is_wp_error( $wp_error ) ) {
			return;
		}
		$msg                   = $wp_error->get_error_message();
		$this->last_test_error = $msg;

		update_option(
			WPFH_SMTP_Settings::LAST_ERROR_KEY,
			array(
				'time'    => current_time( 'mysql' ),
				'message' => sanitize_text_field( $msg ),
			),
			false
		);
	}

	/**
	 * Run a live TCP/TLS connectivity test against the configured SMTP server.
	 *
	 * @param string $host       SMTP hostname.
	 * @param int    $port       SMTP port.
	 * @param string $encryption Encryption mode (tls|ssl|none).
	 * @param int    $timeout    Timeout in seconds.
	 * @return array
	 */
	public function test_connection( $host = '', $port = 0, $encryption = '', $timeout = 8 ) {
		$settings   = WPFH_SMTP_Settings::get_settings();
		$host       = '' !== $host ? sanitize_text_field( $host ) : $settings['host'];
		$port       = $port > 0 ? absint( $port ) : (int) $settings['port'];
		$encryption = '' !== $encryption ? sanitize_key( $encryption ) : $settings['encryption'];
		$timeout    = max( 3, min( 20, absint( $timeout ) ) );

		if ( '' === $host ) {
			return array(
				'connected' => false,
				'latency'   => 0,
				'banner'    => '',
				'error'     => __( 'SMTP Host is empty. Enter a server hostname before testing.', 'forgehub-smtp-mailer' ),
			);
		}

		$scheme = ( 'ssl' === $encryption ) ? 'ssl://' : 'tcp://';
		$target = $scheme . $host . ':' . $port;
		$errno  = 0;
		$errstr = '';
		$start  = microtime( true );

		$context = stream_context_create(
			array(
				'ssl' => array(
					'verify_peer'      => true,
					'verify_peer_name' => true,
				),
			)
		);

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$socket = @stream_socket_client( $target, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context );
		$ms     = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( ! $socket ) {
			return array(
				'connected' => false,
				'latency'   => $ms,
				'banner'    => '',
				'error'     => sprintf(
					/* translators: 1: SMTP host and port, 2: error code, 3: socket error message */
					__( 'Could not connect to %1$s (Error %2$d: %3$s)', 'forgehub-smtp-mailer' ),
					$host . ':' . $port,
					$errno,
					$errstr ? $errstr : __( 'Connection timed out or refused.', 'forgehub-smtp-mailer' )
				),
			);
		}

		stream_set_timeout( $socket, 5 );
		$banner = trim( (string) fgets( $socket, 512 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $socket );

		return array(
			'connected' => true,
			'latency'   => $ms,
			'banner'    => sanitize_text_field( $banner ),
			'error'     => '',
		);
	}

	/**
	 * Send a diagnostic test email via wp_mail and capture exact errors.
	 *
	 * @param string $to      Recipient email address.
	 * @param string $subject Email subject.
	 * @param string $body    Email body.
	 * @param bool   $as_html Whether to send as HTML.
	 * @return array
	 */
	public function send_test_email( $to, $subject = '', $body = '', $as_html = true ) {
		$to = sanitize_email( $to );
		if ( ! is_email( $to ) ) {
			return array(
				'sent'  => false,
				'error' => __( 'Please enter a valid recipient email address.', 'forgehub-smtp-mailer' ),
			);
		}

		$site_name = get_bloginfo( 'name' );
		if ( '' === trim( $subject ) ) {
			$subject = sprintf(
				/* translators: %s: site name */
				__( '[%s] ForgeHub SMTP Mailer Test Email', 'forgehub-smtp-mailer' ),
				$site_name
			);
		}
		if ( '' === trim( $body ) ) {
			$body = sprintf(
				/* translators: 1: site URL, 2: timestamp */
				__( 'Success! Your SMTP configuration on %1$s delivered this test email at %2$s.', 'forgehub-smtp-mailer' ),
				home_url(),
				current_time( 'mysql' )
			);
		}

		$headers = array();
		if ( $as_html ) {
			$headers[] = 'Content-Type: text/html; charset=UTF-8';
			$body      = '<div style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;max-width:560px;padding:20px;border:1px solid #e2e8f0;border-radius:10px;color:#0f172a;">'
				. '<h2 style="margin-top:0;color:#047857;">' . esc_html__( 'ForgeHub SMTP Mailer — Test Successful', 'forgehub-smtp-mailer' ) . '</h2>'
				. '<p>' . nl2br( esc_html( $body ) ) . '</p>'
				. '<p style="font-size:12px;color:#475569;margin-bottom:0;">' . esc_html( home_url() ) . '</p>'
				. '</div>';
		}

		$this->last_test_error = '';
		$sent                  = wp_mail( $to, $subject, $body, $headers );

		if ( $sent ) {
			return array(
				'sent'  => true,
				'error' => '',
			);
		}

		return array(
			'sent'  => false,
			'error' => '' !== $this->last_test_error
				? $this->last_test_error
				: __( 'wp_mail() returned false. Verify your SMTP host, port, encryption, and credentials.', 'forgehub-smtp-mailer' ),
		);
	}
}
