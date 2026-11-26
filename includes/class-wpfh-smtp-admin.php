<?php
/**
 * Admin settings screen and AJAX handlers for ForgeHub SMTP Mailer.
 *
 * @package ForgeHub_SMTP_Mailer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the Settings > SMTP Mailer dashboard and processes forms & AJAX actions.
 */
class WPFH_SMTP_Admin {

	/**
	 * Singleton instance.
	 *
	 * @var WPFH_SMTP_Admin|null
	 */
	private static $instance = null;

	/**
	 * Return singleton instance.
	 *
	 * @return WPFH_SMTP_Admin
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
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_wpfh_smtp_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'wp_ajax_wpfh_smtp_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_wpfh_smtp_send_test_email', array( $this, 'ajax_send_test_email' ) );
	}

	/**
	 * Register Settings submenu page.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_options_page(
			__( 'ForgeHub SMTP Mailer', 'forgehub-smtp-mailer' ),
			__( 'SMTP Mailer', 'forgehub-smtp-mailer' ),
			'manage_options',
			'forgehub-smtp-mailer',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue admin CSS & JS with filemtime cache-busting.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_assets( $hook ) {
		if ( 'settings_page_forgehub-smtp-mailer' !== $hook ) {
			return;
		}

		$css_path = WPFH_SMTP_PATH . 'assets/admin.css';
		$js_path  = WPFH_SMTP_PATH . 'assets/admin.js';
		$css_ver  = file_exists( $css_path ) ? (string) filemtime( $css_path ) : WPFH_SMTP_VERSION;
		$js_ver   = file_exists( $js_path ) ? (string) filemtime( $js_path ) : WPFH_SMTP_VERSION;

		wp_enqueue_style( 'wpfh-smtp-admin', WPFH_SMTP_URL . 'assets/admin.css', array(), $css_ver );
		wp_enqueue_script( 'wpfh-smtp-admin', WPFH_SMTP_URL . 'assets/admin.js', array(), $js_ver, true );

		wp_localize_script(
			'wpfh-smtp-admin',
			'wpfhSmtpAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'wpfh_smtp_ajax' ),
				'presets' => WPFH_SMTP_Settings::get_presets(),
				'i18n'    => array(
					'testing'      => __( 'Testing SMTP connection...', 'forgehub-smtp-mailer' ),
					'sending'      => __( 'Sending test email...', 'forgehub-smtp-mailer' ),
					'resending'    => __( 'Resending...', 'forgehub-smtp-mailer' ),
					'confirmClear' => __( 'Delete all email logs permanently?', 'forgehub-smtp-mailer' ),
					'networkError' => __( 'Network error while contacting server.', 'forgehub-smtp-mailer' ),
				),
			)
		);
	}

	/**
	 * Process settings form submission.
	 *
	 * @return void
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to update SMTP settings.', 'forgehub-smtp-mailer' ) );
		}
		check_admin_referer( 'wpfh_smtp_save_settings', 'wpfh_smtp_nonce' );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw_free = isset( $_POST['wpfh_smtp'] ) && is_array( $_POST['wpfh_smtp'] ) ? wp_unslash( $_POST['wpfh_smtp'] ) : array();
		$clean    = WPFH_SMTP_Settings::sanitize( $raw_free );
		update_option( WPFH_SMTP_Settings::OPTION_KEY, $clean );

		// <wpfh-pro-only>
		if ( wpfh_smtp_is_pro() && isset( $_POST['wpfh_smtp_pro'] ) && is_array( $_POST['wpfh_smtp_pro'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$raw_pro   = wp_unslash( $_POST['wpfh_smtp_pro'] );
			$clean_pro = WPFH_SMTP_Settings::sanitize_pro( $raw_pro );
			update_option( WPFH_SMTP_Settings::PRO_OPTION_KEY, $clean_pro );
		}
		// </wpfh-pro-only>

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => 'forgehub-smtp-mailer',
					'updated' => '1',
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * AJAX handler: Test SMTP TCP/TLS connectivity.
	 *
	 * @return void
	 */
	public function ajax_test_connection() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'forgehub-smtp-mailer' ) ), 403 );
		}
		check_ajax_referer( 'wpfh_smtp_ajax', 'nonce' );

		$host       = isset( $_POST['host'] ) ? sanitize_text_field( wp_unslash( $_POST['host'] ) ) : '';
		$port       = isset( $_POST['port'] ) ? absint( $_POST['port'] ) : 0;
		$encryption = isset( $_POST['encryption'] ) ? sanitize_key( wp_unslash( $_POST['encryption'] ) ) : '';

		$res = WPFH_SMTP_Engine::get_instance()->test_connection( $host, $port, $encryption );
		if ( ! empty( $res['connected'] ) ) {
			wp_send_json_success( $res );
		}
		wp_send_json_error( $res );
	}

	/**
	 * AJAX handler: Send a test email via wp_mail.
	 *
	 * @return void
	 */
	public function ajax_send_test_email() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'forgehub-smtp-mailer' ) ), 403 );
		}
		check_ajax_referer( 'wpfh_smtp_ajax', 'nonce' );

		$to      = isset( $_POST['to'] ) ? sanitize_email( wp_unslash( $_POST['to'] ) ) : '';
		$subject = isset( $_POST['subject'] ) ? sanitize_text_field( wp_unslash( $_POST['subject'] ) ) : '';
		$body    = isset( $_POST['body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['body'] ) ) : '';
		$as_html = ! empty( $_POST['as_html'] );

		$res = WPFH_SMTP_Engine::get_instance()->send_test_email( $to, $subject, $body, $as_html );
		if ( ! empty( $res['sent'] ) ) {
			wp_send_json_success(
				array(
					'message' => sprintf(
						/* translators: %s: recipient email address */
						__( 'Test email sent successfully to %s.', 'forgehub-smtp-mailer' ),
						$to
					),
				)
			);
		}
		wp_send_json_error( array( 'message' => $res['error'] ) );
	}

	/**
	 * Render the Settings > SMTP Mailer admin page.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings   = WPFH_SMTP_Settings::get_settings();
		$presets    = WPFH_SMTP_Settings::get_presets();
		$is_pro     = wpfh_smtp_is_pro();
		$last_error = get_option( WPFH_SMTP_Settings::LAST_ERROR_KEY, array() );
		$has_pass   = '' !== $settings['password'] || ( defined( 'WPFH_SMTP_PASS' ) && '' !== WPFH_SMTP_PASS );
		$pass_const = defined( 'WPFH_SMTP_PASS' ) && '' !== WPFH_SMTP_PASS;
		$updated    = isset( $_GET['updated'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['updated'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$admin_mail = get_option( 'admin_email', '' );
		?>
		<div class="wrap wpfh-smtp-wrap">
			<div class="wpfh-smtp-header">
				<div>
					<h1><?php esc_html_e( 'ForgeHub SMTP Mailer', 'forgehub-smtp-mailer' ); ?></h1>
					<p class="wpfh-smtp-subtitle">
						<?php esc_html_e( 'Zero-bloat custom SMTP routing with encrypted credentials, provider presets, live diagnostics, and email delivery tools.', 'forgehub-smtp-mailer' ); ?>
					</p>
				</div>
				<div class="wpfh-smtp-header-badges">
					<span class="wpfh-badge <?php echo $is_pro ? 'wpfh-badge-pro' : 'wpfh-badge-free'; ?>">
						<?php echo $is_pro ? esc_html__( 'Pro Active', 'forgehub-smtp-mailer' ) : esc_html__( 'Free Edition', 'forgehub-smtp-mailer' ); ?>
					</span>
					<span class="wpfh-badge wpfh-badge-ver">v<?php echo esc_html( WPFH_SMTP_VERSION ); ?></span>
				</div>
			</div>

			<?php if ( $updated ) : ?>
				<div class="notice notice-success is-dismissible wpfh-smtp-notice">
					<p><strong><?php esc_html_e( 'SMTP settings saved successfully.', 'forgehub-smtp-mailer' ); ?></strong></p>
				</div>
			<?php endif; ?>

			<div class="wpfh-smtp-summary-grid">
				<div class="wpfh-summary-card">
					<span class="wpfh-summary-label"><?php esc_html_e( 'SMTP Routing', 'forgehub-smtp-mailer' ); ?></span>
					<strong class="wpfh-summary-value <?php echo ! empty( $settings['enabled'] ) && ! empty( $settings['host'] ) ? 'is-ok' : 'is-muted'; ?>">
						<?php
						if ( ! empty( $settings['enabled'] ) && ! empty( $settings['host'] ) ) {
							esc_html_e( 'Active', 'forgehub-smtp-mailer' );
						} elseif ( ! empty( $settings['enabled'] ) ) {
							esc_html_e( 'Enabled (Host Missing)', 'forgehub-smtp-mailer' );
						} else {
							esc_html_e( 'Disabled (Default PHP Mail)', 'forgehub-smtp-mailer' );
						}
						?>
					</strong>
				</div>
				<div class="wpfh-summary-card">
					<span class="wpfh-summary-label"><?php esc_html_e( 'Primary Server', 'forgehub-smtp-mailer' ); ?></span>
					<strong class="wpfh-summary-value">
						<?php
						echo '' !== $settings['host']
							? esc_html( $settings['host'] . ':' . (int) $settings['port'] . ' (' . strtoupper( $settings['encryption'] ) . ')' )
							: esc_html__( 'Not configured', 'forgehub-smtp-mailer' );
						?>
					</strong>
				</div>
				<div class="wpfh-summary-card">
					<span class="wpfh-summary-label"><?php esc_html_e( 'Last Delivery Error', 'forgehub-smtp-mailer' ); ?></span>
					<strong class="wpfh-summary-value <?php echo ! empty( $last_error['message'] ) ? 'is-warn' : 'is-ok'; ?>">
						<?php
						if ( ! empty( $last_error['message'] ) ) {
							echo esc_html( wp_html_excerpt( $last_error['message'], 64, '...' ) );
						} else {
							esc_html_e( 'None recorded', 'forgehub-smtp-mailer' );
						}
						?>
					</strong>
				</div>
			</div>

			<div class="wpfh-smtp-layout">
				<div class="wpfh-smtp-main">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wpfh-smtp-form" id="wpfh-smtp-settings-form">
						<input type="hidden" name="action" value="wpfh_smtp_save_settings" />
						<?php wp_nonce_field( 'wpfh_smtp_save_settings', 'wpfh_smtp_nonce' ); ?>

						<div class="wpfh-card">
							<div class="wpfh-card-head">
								<h2><?php esc_html_e( 'SMTP Server Configuration', 'forgehub-smtp-mailer' ); ?></h2>
								<button type="button" class="button wpfh-btn-secondary" id="wpfh-smtp-test-conn-btn">
									<?php esc_html_e( 'Test Connection', 'forgehub-smtp-mailer' ); ?>
								</button>
							</div>

							<div id="wpfh-smtp-conn-result" class="wpfh-inline-result" hidden></div>

							<div class="wpfh-field wpfh-toggle-row">
								<label for="wpfh_smtp_enabled">
									<input type="checkbox" id="wpfh_smtp_enabled" name="wpfh_smtp[enabled]" value="1" <?php checked( ! empty( $settings['enabled'] ) ); ?> />
									<strong><?php esc_html_e( 'Enable Custom SMTP Routing', 'forgehub-smtp-mailer' ); ?></strong>
								</label>
								<p class="description"><?php esc_html_e( 'Route all outgoing site emails through the SMTP server below instead of default PHP mail().', 'forgehub-smtp-mailer' ); ?></p>
							</div>

							<div class="wpfh-field">
								<label class="wpfh-label"><?php esc_html_e( 'Quick Provider Presets', 'forgehub-smtp-mailer' ); ?></label>
								<div class="wpfh-preset-grid" role="group" aria-label="<?php esc_attr_e( 'SMTP Provider Presets', 'forgehub-smtp-mailer' ); ?>">
									<?php foreach ( $presets as $key => $preset ) : ?>
										<button
											type="button"
											class="wpfh-preset-btn <?php echo $settings['preset'] === $key ? 'is-active' : ''; ?>"
											data-preset="<?php echo esc_attr( $key ); ?>"
										>
											<?php echo esc_html( $preset['label'] ); ?>
										</button>
									<?php endforeach; ?>
								</div>
								<input type="hidden" id="wpfh_smtp_preset" name="wpfh_smtp[preset]" value="<?php echo esc_attr( $settings['preset'] ); ?>" />
							</div>

							<div class="wpfh-grid-2">
								<div class="wpfh-field">
									<label for="wpfh_smtp_host" class="wpfh-label"><?php esc_html_e( 'SMTP Host', 'forgehub-smtp-mailer' ); ?></label>
									<input type="text" id="wpfh_smtp_host" name="wpfh_smtp[host]" class="regular-text" value="<?php echo esc_attr( $settings['host'] ); ?>" placeholder="smtp.example.com" />
								</div>
								<div class="wpfh-field">
									<label for="wpfh_smtp_port" class="wpfh-label"><?php esc_html_e( 'SMTP Port', 'forgehub-smtp-mailer' ); ?></label>
									<input type="number" id="wpfh_smtp_port" name="wpfh_smtp[port]" class="small-text" min="1" max="65535" value="<?php echo esc_attr( (string) $settings['port'] ); ?>" />
									<span class="description"><?php esc_html_e( 'Typical: 587 (TLS), 465 (SSL), or 25.', 'forgehub-smtp-mailer' ); ?></span>
								</div>
							</div>

							<div class="wpfh-grid-2">
								<div class="wpfh-field">
									<label for="wpfh_smtp_encryption" class="wpfh-label"><?php esc_html_e( 'Encryption', 'forgehub-smtp-mailer' ); ?></label>
									<select id="wpfh_smtp_encryption" name="wpfh_smtp[encryption]">
										<option value="tls" <?php selected( $settings['encryption'], 'tls' ); ?>><?php esc_html_e( 'TLS (STARTTLS — Recommended)', 'forgehub-smtp-mailer' ); ?></option>
										<option value="ssl" <?php selected( $settings['encryption'], 'ssl' ); ?>><?php esc_html_e( 'SSL (Implicit TLS)', 'forgehub-smtp-mailer' ); ?></option>
										<option value="none" <?php selected( $settings['encryption'], 'none' ); ?>><?php esc_html_e( 'None (Unencrypted)', 'forgehub-smtp-mailer' ); ?></option>
									</select>
								</div>
								<div class="wpfh-field">
									<label for="wpfh_smtp_timeout" class="wpfh-label"><?php esc_html_e( 'Connection Timeout (seconds)', 'forgehub-smtp-mailer' ); ?></label>
									<input type="number" id="wpfh_smtp_timeout" name="wpfh_smtp[timeout]" class="small-text" min="5" max="60" value="<?php echo esc_attr( (string) $settings['timeout'] ); ?>" />
								</div>
							</div>

							<div class="wpfh-grid-2">
								<div class="wpfh-field wpfh-toggle-row">
									<label for="wpfh_smtp_auto_tls">
										<input type="checkbox" id="wpfh_smtp_auto_tls" name="wpfh_smtp[auto_tls]" value="1" <?php checked( ! empty( $settings['auto_tls'] ) ); ?> />
										<?php esc_html_e( 'Auto TLS (upgrade when server supports STARTTLS)', 'forgehub-smtp-mailer' ); ?>
									</label>
								</div>
								<div class="wpfh-field wpfh-toggle-row">
									<label for="wpfh_smtp_auth">
										<input type="checkbox" id="wpfh_smtp_auth" name="wpfh_smtp[auth]" value="1" <?php checked( ! empty( $settings['auth'] ) ); ?> />
										<?php esc_html_e( 'Require SMTP Authentication', 'forgehub-smtp-mailer' ); ?>
									</label>
								</div>
							</div>

							<div class="wpfh-grid-2" id="wpfh-smtp-auth-fields">
								<div class="wpfh-field">
									<label for="wpfh_smtp_username" class="wpfh-label"><?php esc_html_e( 'SMTP Username', 'forgehub-smtp-mailer' ); ?></label>
									<input type="text" id="wpfh_smtp_username" name="wpfh_smtp[username]" class="regular-text" autocomplete="off" value="<?php echo esc_attr( $settings['username'] ); ?>" />
								</div>
								<div class="wpfh-field">
									<label for="wpfh_smtp_password" class="wpfh-label"><?php esc_html_e( 'SMTP Password / App Password', 'forgehub-smtp-mailer' ); ?></label>
									<?php if ( $pass_const ) : ?>
										<input type="text" id="wpfh_smtp_password" class="regular-text" value="•••••••• (Defined via WPFH_SMTP_PASS)" disabled />
									<?php else : ?>
										<input type="password" id="wpfh_smtp_password" name="wpfh_smtp[password]" class="regular-text" autocomplete="new-password" placeholder="<?php echo $has_pass ? esc_attr__( 'Saved (encrypted) — leave blank to keep', 'forgehub-smtp-mailer' ) : esc_attr__( 'Enter SMTP password', 'forgehub-smtp-mailer' ); ?>" />
										<?php if ( $has_pass ) : ?>
											<label class="wpfh-sub-check">
												<input type="checkbox" name="wpfh_smtp[clear_password]" value="1" />
												<?php esc_html_e( 'Clear saved password', 'forgehub-smtp-mailer' ); ?>
											</label>
										<?php endif; ?>
									<?php endif; ?>
								</div>
							</div>
						</div>

						<div class="wpfh-card">
							<h2><?php esc_html_e( 'Sender Identity (From & Reply-To)', 'forgehub-smtp-mailer' ); ?></h2>
							<div class="wpfh-grid-2">
								<div class="wpfh-field">
									<label for="wpfh_smtp_from_email" class="wpfh-label"><?php esc_html_e( 'From Email', 'forgehub-smtp-mailer' ); ?></label>
									<input type="email" id="wpfh_smtp_from_email" name="wpfh_smtp[from_email]" class="regular-text" value="<?php echo esc_attr( $settings['from_email'] ); ?>" placeholder="noreply@yourdomain.com" />
									<label class="wpfh-sub-check">
										<input type="checkbox" name="wpfh_smtp[force_from_email]" value="1" <?php checked( ! empty( $settings['force_from_email'] ) ); ?> />
										<?php esc_html_e( 'Force From Email across all plugins', 'forgehub-smtp-mailer' ); ?>
									</label>
								</div>
								<div class="wpfh-field">
									<label for="wpfh_smtp_from_name" class="wpfh-label"><?php esc_html_e( 'From Name', 'forgehub-smtp-mailer' ); ?></label>
									<input type="text" id="wpfh_smtp_from_name" name="wpfh_smtp[from_name]" class="regular-text" value="<?php echo esc_attr( $settings['from_name'] ); ?>" />
									<label class="wpfh-sub-check">
										<input type="checkbox" name="wpfh_smtp[force_from_name]" value="1" <?php checked( ! empty( $settings['force_from_name'] ) ); ?> />
										<?php esc_html_e( 'Force From Name across all plugins', 'forgehub-smtp-mailer' ); ?>
									</label>
								</div>
							</div>
							<div class="wpfh-field">
								<label for="wpfh_smtp_reply_to" class="wpfh-label"><?php esc_html_e( 'Default Reply-To Email (Optional)', 'forgehub-smtp-mailer' ); ?></label>
								<input type="email" id="wpfh_smtp_reply_to" name="wpfh_smtp[reply_to]" class="regular-text" value="<?php echo esc_attr( $settings['reply_to'] ); ?>" placeholder="support@yourdomain.com" />
							</div>
						</div>

						<?php
						// <wpfh-pro-only>
						if ( $is_pro && class_exists( 'WPFH_SMTP_Pro' ) ) {
							WPFH_SMTP_Pro::get_instance()->render_pro_settings_card();
						}
						// </wpfh-pro-only>
						?>

						<div class="wpfh-submit-bar">
							<button type="submit" class="button button-primary wpfh-btn-primary" id="wpfh-smtp-save-btn">
								<?php esc_html_e( 'Save SMTP Settings', 'forgehub-smtp-mailer' ); ?>
							</button>
						</div>
					</form>

					<?php
					// <wpfh-pro-only>
					if ( $is_pro && class_exists( 'WPFH_SMTP_Pro' ) ) {
						WPFH_SMTP_Pro::get_instance()->render_email_log_card();
					}
					// </wpfh-pro-only>
					?>
				</div>

				<div class="wpfh-smtp-sidebar">
					<div class="wpfh-card">
						<h2><?php esc_html_e( 'Send Test Email', 'forgehub-smtp-mailer' ); ?></h2>
						<p class="description"><?php esc_html_e( 'Verify end-to-end delivery and inspect exact SMTP errors immediately.', 'forgehub-smtp-mailer' ); ?></p>
						<div class="wpfh-field">
							<label for="wpfh_test_to" class="wpfh-label"><?php esc_html_e( 'Recipient Email', 'forgehub-smtp-mailer' ); ?></label>
							<input type="email" id="wpfh_test_to" class="regular-text" value="<?php echo esc_attr( $admin_mail ); ?>" />
						</div>
						<div class="wpfh-field">
							<label for="wpfh_test_subject" class="wpfh-label"><?php esc_html_e( 'Subject', 'forgehub-smtp-mailer' ); ?></label>
							<input type="text" id="wpfh_test_subject" class="regular-text" value="<?php esc_attr_e( 'ForgeHub SMTP Mailer — Test Email', 'forgehub-smtp-mailer' ); ?>" />
						</div>
						<div class="wpfh-field">
							<label for="wpfh_test_body" class="wpfh-label"><?php esc_html_e( 'Message', 'forgehub-smtp-mailer' ); ?></label>
							<textarea id="wpfh_test_body" rows="3" class="large-text"><?php esc_html_e( 'This is a live test email sent from ForgeHub SMTP Mailer.', 'forgehub-smtp-mailer' ); ?></textarea>
						</div>
						<div class="wpfh-field wpfh-toggle-row">
							<label for="wpfh_test_html">
								<input type="checkbox" id="wpfh_test_html" value="1" checked />
								<?php esc_html_e( 'Send as formatted HTML email', 'forgehub-smtp-mailer' ); ?>
							</label>
						</div>
						<button type="button" class="button button-primary wpfh-btn-primary wpfh-btn-full" id="wpfh-smtp-send-test-btn">
							<?php esc_html_e( 'Send Test Email', 'forgehub-smtp-mailer' ); ?>
						</button>
						<div id="wpfh-smtp-test-result" class="wpfh-inline-result" hidden></div>
					</div>

					<?php if ( ! $is_pro ) : ?>
						<div class="wpfh-card wpfh-pro-upsell">
							<span class="wpfh-badge wpfh-badge-pro"><?php esc_html_e( 'PRO EDITION', 'forgehub-smtp-mailer' ); ?></span>
							<h3><?php esc_html_e( 'Never Lose a Critical Email', 'forgehub-smtp-mailer' ); ?></h3>
							<ul class="wpfh-feature-list">
								<li><?php esc_html_e( 'Complete Email Delivery Log (Sent, Failed & Fallback)', 'forgehub-smtp-mailer' ); ?></li>
								<li><?php esc_html_e( 'One-Click Resend for Failed Order & Contact Emails', 'forgehub-smtp-mailer' ); ?></li>
								<li><?php esc_html_e( 'Automatic Fallback SMTP Server Failover', 'forgehub-smtp-mailer' ); ?></li>
								<li><?php esc_html_e( 'Configurable Log Retention & Automated Daily Purge', 'forgehub-smtp-mailer' ); ?></li>
							</ul>
							<a href="<?php echo esc_url( wpfh_smtp_get_upgrade_url() ); ?>" target="_blank" rel="noopener noreferrer" class="button wpfh-btn-upgrade wpfh-btn-full">
								<?php esc_html_e( 'Upgrade to Pro', 'forgehub-smtp-mailer' ); ?>
							</a>
						</div>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}
}
