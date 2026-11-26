<?php
/**
 * Pro features for ForgeHub SMTP Mailer: Email Log, One-Click Resend & Fallback SMTP.
 *
 * @package ForgeHub_SMTP_Mailer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles Pro email logging, automatic fallback failover, and AJAX resend/cleanup.
 */
class WPFH_SMTP_Pro {

	/**
	 * Singleton instance.
	 *
	 * @var WPFH_SMTP_Pro|null
	 */
	private static $instance = null;

	/**
	 * Captured outgoing mail payload from wp_mail filter.
	 *
	 * @var array|null
	 */
	private $current_mail = null;

	/**
	 * Guard flag preventing infinite recursion during fallback retries.
	 *
	 * @var bool
	 */
	private $in_fallback = false;

	/**
	 * Return singleton instance.
	 *
	 * @return WPFH_SMTP_Pro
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
		$this->maybe_create_table();
		$this->schedule_purge();

		add_filter( 'wp_mail', array( $this, 'capture_outgoing_mail' ), 999 );
		add_action( 'wp_mail_succeeded', array( $this, 'handle_mail_succeeded' ), 10 );
		add_action( 'wp_mail_failed', array( $this, 'handle_mail_failed' ), 20 );
		add_action( 'wpfh_smtp_daily_log_purge', array( $this, 'purge_old_logs' ) );

		add_action( 'wp_ajax_wpfh_smtp_pro_resend', array( $this, 'ajax_resend_log' ) );
		add_action( 'wp_ajax_wpfh_smtp_pro_delete_log', array( $this, 'ajax_delete_log' ) );
		add_action( 'wp_ajax_wpfh_smtp_pro_clear_logs', array( $this, 'ajax_clear_logs' ) );
	}

	/**
	 * Return the custom log table name.
	 *
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'wpfh_smtp_logs';
	}

	/**
	 * Create the email log table if not yet created.
	 *
	 * @return void
	 */
	public function maybe_create_table() {
		if ( get_option( 'wpfh_smtp_db_version' ) === WPFH_SMTP_DB_VERSION ) {
			return;
		}
		global $wpdb;
		$table   = self::get_table_name();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL,
			to_email VARCHAR(255) NOT NULL DEFAULT '',
			subject VARCHAR(255) NOT NULL DEFAULT '',
			message LONGTEXT NULL,
			headers TEXT NULL,
			status VARCHAR(32) NOT NULL DEFAULT 'sent',
			mailer_used VARCHAR(32) NOT NULL DEFAULT 'primary',
			error_message TEXT NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY status (status)
		) {$charset};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		update_option( 'wpfh_smtp_db_version', WPFH_SMTP_DB_VERSION );
	}

	/**
	 * Schedule daily cron purge if not already scheduled.
	 *
	 * @return void
	 */
	private function schedule_purge() {
		if ( ! wp_next_scheduled( 'wpfh_smtp_daily_log_purge' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wpfh_smtp_daily_log_purge' );
		}
	}

	/**
	 * Capture outgoing wp_mail payload for logging and potential fallback retry.
	 *
	 * @param array $args wp_mail arguments.
	 * @return array
	 */
	public function capture_outgoing_mail( $args ) {
		if ( ! $this->in_fallback ) {
			$this->current_mail = is_array( $args ) ? $args : array();
		}
		return $args;
	}

	/**
	 * Log successful email delivery.
	 *
	 * @param array $mail_data Succeeded mail data.
	 * @return void
	 */
	public function handle_mail_succeeded( $mail_data ) {
		$pro = WPFH_SMTP_Settings::get_pro_settings();
		if ( empty( $pro['enable_email_log'] ) ) {
			return;
		}

		$source = is_array( $mail_data ) && ! empty( $mail_data ) ? $mail_data : (array) $this->current_mail;
		$this->insert_log(
			$source,
			$this->in_fallback ? 'fallback_sent' : 'sent',
			$this->in_fallback ? 'fallback' : 'primary',
			''
		);

		if ( ! $this->in_fallback ) {
			$this->current_mail = null;
		}
	}

	/**
	 * Attempt automatic fallback SMTP on primary failure, and log the outcome.
	 *
	 * @param WP_Error $wp_error Error object from wp_mail.
	 * @return void
	 */
	public function handle_mail_failed( $wp_error ) {
		$pro           = WPFH_SMTP_Settings::get_pro_settings();
		$primary_error = is_wp_error( $wp_error ) ? $wp_error->get_error_message() : __( 'Unknown mail error.', 'forgehub-smtp-mailer' );
		$mail          = is_array( $this->current_mail ) ? $this->current_mail : array();

		if ( ! $this->in_fallback && ! empty( $pro['enable_fallback'] ) && ! empty( $pro['fallback_host'] ) && ! empty( $mail['to'] ) ) {
			$this->in_fallback = true;
			$engine            = WPFH_SMTP_Engine::get_instance();
			$engine->set_override_config(
				array(
					'host'       => $pro['fallback_host'],
					'port'       => (int) $pro['fallback_port'],
					'encryption' => $pro['fallback_encryption'],
					'auto_tls'   => true,
					'auth'       => ! empty( $pro['fallback_auth'] ),
					'username'   => $pro['fallback_username'],
					'password'   => WPFH_SMTP_Settings::get_decrypted_fallback_password( $pro ),
					'timeout'    => 15,
				)
			);

			$retry_ok = wp_mail(
				$mail['to'],
				isset( $mail['subject'] ) ? $mail['subject'] : '',
				isset( $mail['message'] ) ? $mail['message'] : '',
				isset( $mail['headers'] ) ? $mail['headers'] : array(),
				isset( $mail['attachments'] ) ? $mail['attachments'] : array()
			);

			$engine->set_override_config( null );
			$this->in_fallback  = false;
			$this->current_mail = null;

			if ( $retry_ok ) {
				return;
			}
			$primary_error .= ' | Fallback failed.';
		}

		if ( ! empty( $pro['enable_email_log'] ) ) {
			$this->insert_log(
				$mail,
				'failed',
				$this->in_fallback ? 'fallback' : 'primary',
				$primary_error
			);
		}
	}

	/**
	 * Insert a log row into the custom table.
	 *
	 * @param array  $mail   Mail payload.
	 * @param string $status Status string.
	 * @param string $mailer Primary or fallback.
	 * @param string $error  Error message.
	 * @return int Insert ID.
	 */
	public function insert_log( $mail, $status, $mailer = 'primary', $error = '' ) {
		global $wpdb;
		$this->maybe_create_table();
		$pro = WPFH_SMTP_Settings::get_pro_settings();

		$to = '';
		if ( isset( $mail['to'] ) ) {
			$to = is_array( $mail['to'] ) ? implode( ', ', $mail['to'] ) : (string) $mail['to'];
		}
		$headers = '';
		if ( isset( $mail['headers'] ) ) {
			$headers = is_array( $mail['headers'] ) ? implode( "\n", $mail['headers'] ) : (string) $mail['headers'];
		}
		$message = ( ! empty( $pro['log_body'] ) && isset( $mail['message'] ) ) ? (string) $mail['message'] : '';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			self::get_table_name(),
			array(
				'created_at'    => current_time( 'mysql' ),
				'to_email'      => sanitize_text_field( substr( $to, 0, 255 ) ),
				'subject'       => sanitize_text_field( substr( isset( $mail['subject'] ) ? (string) $mail['subject'] : '', 0, 255 ) ),
				'message'       => $message,
				'headers'       => sanitize_textarea_field( $headers ),
				'status'        => sanitize_key( $status ),
				'mailer_used'   => sanitize_key( $mailer ),
				'error_message' => sanitize_text_field( $error ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Fetch recent email logs.
	 *
	 * @param int $limit Max rows to return.
	 * @return array
	 */
	public function get_recent_logs( $limit = 25 ) {
		global $wpdb;
		$this->maybe_create_table();
		$table = self::get_table_name();
		$limit = max( 1, min( 100, absint( $limit ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Purge logs older than configured retention window.
	 *
	 * @return void
	 */
	public function purge_old_logs() {
		global $wpdb;
		$pro    = WPFH_SMTP_Settings::get_pro_settings();
		$days   = max( 7, min( 365, absint( $pro['log_retention_days'] ) ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
		$table  = self::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE created_at < %s", $cutoff ) );
	}

	/**
	 * AJAX handler: Resend a logged email by ID.
	 *
	 * @return void
	 */
	public function ajax_resend_log() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'forgehub-smtp-mailer' ) ), 403 );
		}
		check_ajax_referer( 'wpfh_smtp_ajax', 'nonce' );

		$log_id = isset( $_POST['log_id'] ) ? absint( $_POST['log_id'] ) : 0;
		if ( ! $log_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid log ID.', 'forgehub-smtp-mailer' ) ) );
		}

		global $wpdb;
		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d LIMIT 1", $log_id ), ARRAY_A );
		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'Log entry not found.', 'forgehub-smtp-mailer' ) ) );
		}

		$headers = ! empty( $row['headers'] ) ? array_filter( array_map( 'trim', explode( "\n", $row['headers'] ) ) ) : array();
		$sent    = wp_mail( $row['to_email'], $row['subject'], (string) $row['message'], $headers );

		if ( $sent ) {
			wp_send_json_success( array( 'message' => __( 'Email resent successfully.', 'forgehub-smtp-mailer' ) ) );
		}
		wp_send_json_error( array( 'message' => __( 'Resend failed. Check your SMTP settings and error log.', 'forgehub-smtp-mailer' ) ) );
	}

	/**
	 * AJAX handler: Delete a single log entry.
	 *
	 * @return void
	 */
	public function ajax_delete_log() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'forgehub-smtp-mailer' ) ), 403 );
		}
		check_ajax_referer( 'wpfh_smtp_ajax', 'nonce' );

		$log_id = isset( $_POST['log_id'] ) ? absint( $_POST['log_id'] ) : 0;
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( self::get_table_name(), array( 'id' => $log_id ), array( '%d' ) );
		wp_send_json_success( array( 'deleted' => $log_id ) );
	}

	/**
	 * AJAX handler: Clear all email logs.
	 *
	 * @return void
	 */
	public function ajax_clear_logs() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'forgehub-smtp-mailer' ) ), 403 );
		}
		check_ajax_referer( 'wpfh_smtp_ajax', 'nonce' );

		global $wpdb;
		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "TRUNCATE TABLE `{$table}`" );
		wp_send_json_success( array( 'cleared' => true ) );
	}

	/**
	 * Render Pro settings card (Email Log + Fallback SMTP) inside the main form.
	 *
	 * @return void
	 */
	public function render_pro_settings_card() {
		$pro      = WPFH_SMTP_Settings::get_pro_settings();
		$has_pass = '' !== $pro['fallback_password'] || ( defined( 'WPFH_SMTP_FALLBACK_PASS' ) && '' !== WPFH_SMTP_FALLBACK_PASS );
		?>
		<div class="wpfh-card wpfh-pro-card" id="wpfh-smtp-pro-settings">
			<div class="wpfh-card-head">
				<h2><?php esc_html_e( 'Pro: Email Logging & Fallback SMTP Failover', 'forgehub-smtp-mailer' ); ?></h2>
				<span class="wpfh-badge wpfh-badge-pro"><?php esc_html_e( 'PRO', 'forgehub-smtp-mailer' ); ?></span>
			</div>

			<div class="wpfh-grid-2">
				<div class="wpfh-field wpfh-toggle-row">
					<label for="wpfh_pro_enable_log">
						<input type="checkbox" id="wpfh_pro_enable_log" name="wpfh_smtp_pro[enable_email_log]" value="1" <?php checked( ! empty( $pro['enable_email_log'] ) ); ?> />
						<strong><?php esc_html_e( 'Enable Email Delivery Log', 'forgehub-smtp-mailer' ); ?></strong>
					</label>
					<label class="wpfh-sub-check">
						<input type="checkbox" name="wpfh_smtp_pro[log_body]" value="1" <?php checked( ! empty( $pro['log_body'] ) ); ?> />
						<?php esc_html_e( 'Store email body to enable One-Click Resend', 'forgehub-smtp-mailer' ); ?>
					</label>
				</div>
				<div class="wpfh-field">
					<label for="wpfh_pro_retention" class="wpfh-label"><?php esc_html_e( 'Log Retention (days)', 'forgehub-smtp-mailer' ); ?></label>
					<input type="number" id="wpfh_pro_retention" name="wpfh_smtp_pro[log_retention_days]" class="small-text" min="7" max="365" value="<?php echo esc_attr( (string) $pro['log_retention_days'] ); ?>" />
					<span class="description"><?php esc_html_e( 'Auto-purged daily via WP-Cron (7–365 days).', 'forgehub-smtp-mailer' ); ?></span>
				</div>
			</div>

			<hr class="wpfh-divider" />

			<div class="wpfh-field wpfh-toggle-row">
				<label for="wpfh_pro_enable_fallback">
					<input type="checkbox" id="wpfh_pro_enable_fallback" name="wpfh_smtp_pro[enable_fallback]" value="1" <?php checked( ! empty( $pro['enable_fallback'] ) ); ?> />
					<strong><?php esc_html_e( 'Enable Automatic Fallback SMTP Server', 'forgehub-smtp-mailer' ); ?></strong>
				</label>
				<p class="description"><?php esc_html_e( 'If the primary SMTP server fails, automatically retry delivery through this secondary SMTP server.', 'forgehub-smtp-mailer' ); ?></p>
			</div>

			<div class="wpfh-grid-2">
				<div class="wpfh-field">
					<label for="wpfh_pro_fb_host" class="wpfh-label"><?php esc_html_e( 'Fallback SMTP Host', 'forgehub-smtp-mailer' ); ?></label>
					<input type="text" id="wpfh_pro_fb_host" name="wpfh_smtp_pro[fallback_host]" class="regular-text" value="<?php echo esc_attr( $pro['fallback_host'] ); ?>" placeholder="smtp.backup-provider.com" />
				</div>
				<div class="wpfh-field">
					<label for="wpfh_pro_fb_port" class="wpfh-label"><?php esc_html_e( 'Fallback Port & Encryption', 'forgehub-smtp-mailer' ); ?></label>
					<div class="wpfh-inline-group">
						<input type="number" id="wpfh_pro_fb_port" name="wpfh_smtp_pro[fallback_port]" class="small-text" min="1" max="65535" value="<?php echo esc_attr( (string) $pro['fallback_port'] ); ?>" />
						<select name="wpfh_smtp_pro[fallback_encryption]">
							<option value="tls" <?php selected( $pro['fallback_encryption'], 'tls' ); ?>>TLS</option>
							<option value="ssl" <?php selected( $pro['fallback_encryption'], 'ssl' ); ?>>SSL</option>
							<option value="none" <?php selected( $pro['fallback_encryption'], 'none' ); ?>>None</option>
						</select>
					</div>
				</div>
			</div>

			<div class="wpfh-grid-2">
				<div class="wpfh-field">
					<label for="wpfh_pro_fb_user" class="wpfh-label"><?php esc_html_e( 'Fallback Username', 'forgehub-smtp-mailer' ); ?></label>
					<input type="text" id="wpfh_pro_fb_user" name="wpfh_smtp_pro[fallback_username]" class="regular-text" autocomplete="off" value="<?php echo esc_attr( $pro['fallback_username'] ); ?>" />
					<label class="wpfh-sub-check">
						<input type="checkbox" name="wpfh_smtp_pro[fallback_auth]" value="1" <?php checked( ! empty( $pro['fallback_auth'] ) ); ?> />
						<?php esc_html_e( 'Require Fallback Authentication', 'forgehub-smtp-mailer' ); ?>
					</label>
				</div>
				<div class="wpfh-field">
					<label for="wpfh_pro_fb_pass" class="wpfh-label"><?php esc_html_e( 'Fallback Password', 'forgehub-smtp-mailer' ); ?></label>
					<input type="password" id="wpfh_pro_fb_pass" name="wpfh_smtp_pro[fallback_password]" class="regular-text" autocomplete="new-password" placeholder="<?php echo $has_pass ? esc_attr__( 'Saved (encrypted) — leave blank to keep', 'forgehub-smtp-mailer' ) : esc_attr__( 'Enter fallback password', 'forgehub-smtp-mailer' ); ?>" />
					<?php if ( $has_pass ) : ?>
						<label class="wpfh-sub-check">
							<input type="checkbox" name="wpfh_smtp_pro[clear_fallback_password]" value="1" />
							<?php esc_html_e( 'Clear saved fallback password', 'forgehub-smtp-mailer' ); ?>
						</label>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Pro Email Log table with Resend and Delete controls.
	 *
	 * @return void
	 */
	public function render_email_log_card() {
		$logs = $this->get_recent_logs( 25 );
		?>
		<div class="wpfh-card" id="wpfh-smtp-email-log-card">
			<div class="wpfh-card-head">
				<h2><?php esc_html_e( 'Email Delivery Log (Recent 25)', 'forgehub-smtp-mailer' ); ?></h2>
				<?php if ( ! empty( $logs ) ) : ?>
					<button type="button" class="button wpfh-btn-danger-outline" id="wpfh-smtp-clear-logs-btn">
						<?php esc_html_e( 'Clear All Logs', 'forgehub-smtp-mailer' ); ?>
					</button>
				<?php endif; ?>
			</div>

			<div id="wpfh-smtp-log-result" class="wpfh-inline-result" hidden></div>

			<?php if ( empty( $logs ) ) : ?>
				<p class="wpfh-empty-state"><?php esc_html_e( 'No emails logged yet. Send a test email to see live delivery records here.', 'forgehub-smtp-mailer' ); ?></p>
			<?php else : ?>
				<div class="wpfh-table-scroll">
					<table class="widefat striped wpfh-log-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Status', 'forgehub-smtp-mailer' ); ?></th>
								<th><?php esc_html_e( 'Date', 'forgehub-smtp-mailer' ); ?></th>
								<th><?php esc_html_e( 'Recipient', 'forgehub-smtp-mailer' ); ?></th>
								<th><?php esc_html_e( 'Subject', 'forgehub-smtp-mailer' ); ?></th>
								<th><?php esc_html_e( 'Server', 'forgehub-smtp-mailer' ); ?></th>
								<th><?php esc_html_e( 'Actions', 'forgehub-smtp-mailer' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $logs as $row ) : ?>
								<tr data-log-id="<?php echo esc_attr( (string) $row['id'] ); ?>">
									<td>
										<span class="wpfh-status-pill is-<?php echo esc_attr( $row['status'] ); ?>">
											<?php echo esc_html( strtoupper( str_replace( '_', ' ', $row['status'] ) ) ); ?>
										</span>
									</td>
									<td><?php echo esc_html( $row['created_at'] ); ?></td>
									<td><?php echo esc_html( $row['to_email'] ); ?></td>
									<td>
										<?php echo esc_html( $row['subject'] ); ?>
										<?php if ( ! empty( $row['error_message'] ) ) : ?>
											<div class="wpfh-log-error"><?php echo esc_html( $row['error_message'] ); ?></div>
										<?php endif; ?>
									</td>
									<td><?php echo esc_html( ucfirst( $row['mailer_used'] ) ); ?></td>
									<td class="wpfh-log-actions">
										<button type="button" class="button button-small wpfh-resend-btn" data-log-id="<?php echo esc_attr( (string) $row['id'] ); ?>">
											<?php esc_html_e( 'Resend', 'forgehub-smtp-mailer' ); ?>
										</button>
										<button type="button" class="button button-small wpfh-delete-log-btn" data-log-id="<?php echo esc_attr( (string) $row['id'] ); ?>">
											<?php esc_html_e( 'Delete', 'forgehub-smtp-mailer' ); ?>
										</button>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}
}
