<?php
/**
 * Plugin Name:       ForgeHub SMTP Mailer
 * Plugin URI:        https://wpforgehub.com/product/smtp-mailer/
 * Description:       Route outgoing site emails through any custom SMTP server with one-click presets, encrypted credentials, live connection tests, and email logging.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            WPForgeHub
 * Author URI:        https://wpforgehub.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       forgehub-smtp-mailer
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPFH_SMTP_VERSION', '1.0.0' );
define( 'WPFH_SMTP_DB_VERSION', '1.0.0' );
define( 'WPFH_SMTP_FILE', __FILE__ );
define( 'WPFH_SMTP_PATH', plugin_dir_path( __FILE__ ) );
define( 'WPFH_SMTP_URL', plugin_dir_url( __FILE__ ) );

// <wpfh-pro-only>
/**
 * Freemius SDK helper wrapper (included only in the Pro build).
 *
 * @return object
 */
if ( ! function_exists( 'wpfh_smtp_fs' ) ) {
	function wpfh_smtp_fs() {
		global $wpfh_smtp_fs;

		if ( ! isset( $wpfh_smtp_fs ) ) {
			$fs_config = apply_filters(
				'wpfh_smtp_fs_config',
				array(
					'id'         => get_option( 'wpfh_smtp_fs_id', '' ),
					'public_key' => get_option( 'wpfh_smtp_fs_public_key', '' ),
				)
			);
			$force_pro = defined( 'WPFH_SMTP_FORCE_PRO' ) && WPFH_SMTP_FORCE_PRO;
			$fs_path   = WPFH_SMTP_PATH . 'freemius/start.php';

			if ( ! $force_pro && ! empty( $fs_config['id'] ) && ! empty( $fs_config['public_key'] ) && file_exists( $fs_path ) ) {
				require_once $fs_path;
				$wpfh_smtp_fs = fs_dynamic_init(
					array(
						'id'             => (string) $fs_config['id'],
						'slug'           => 'forgehub-smtp-mailer',
						'type'           => 'plugin',
						'public_key'     => (string) $fs_config['public_key'],
						'is_premium'     => false,
						'has_addons'     => false,
						'has_paid_plans' => true,
						'menu'           => array(
							'slug'       => 'forgehub-smtp-mailer',
							'first-path' => 'options-general.php?page=forgehub-smtp-mailer',
							'parent'     => array(
								'slug' => 'options-general.php',
							),
						),
					)
				);
				$wpfh_smtp_fs->add_action( 'after_uninstall', 'wpfh_smtp_uninstall_cleanup' );
			} else {
				$wpfh_smtp_fs = new class( $force_pro ) {
					private $force_pro;

					public function __construct( $force_pro = false ) {
						$this->force_pro = (bool) $force_pro;
					}

					public function can_use_premium_code() {
						if ( $this->force_pro ) {
							return true;
						}
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
						return (bool) apply_filters( 'fs_can_use_premium_code__forgehub-smtp-mailer', false );
					}

					public function is__premium_only() {
						return $this->can_use_premium_code();
					}

					public function is_plan( $plan ) {
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
						return (bool) apply_filters( 'fs_is_plan__forgehub-smtp-mailer', false, $plan );
					}

					public function get_upgrade_url() {
						return 'https://wpforgehub.com/product/smtp-mailer/#pricing';
					}
				};
			}
		}

		return $wpfh_smtp_fs;
	}

	wpfh_smtp_fs();
}

/**
 * Cleanup plugin data on uninstall (Pro build via after_uninstall hook).
 *
 * @return void
 */
function wpfh_smtp_uninstall_cleanup() {
	global $wpdb;
	delete_option( 'wpfh_smtp_settings' );
	delete_option( 'wpfh_smtp_pro_settings' );
	delete_option( 'wpfh_smtp_last_error' );
	delete_option( 'wpfh_smtp_db_version' );
	wp_clear_scheduled_hook( 'wpfh_smtp_daily_log_purge' );
	$table = $wpdb->prefix . 'wpfh_smtp_logs';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
}
// </wpfh-pro-only>

/**
 * Return the canonical upgrade URL.
 *
 * @return string
 */
function wpfh_smtp_get_upgrade_url() {
	$url = 'https://wpforgehub.com/product/smtp-mailer/#pricing';
	// <wpfh-pro-only>
	if ( function_exists( 'wpfh_smtp_fs' ) ) {
		$url = wpfh_smtp_fs()->get_upgrade_url();
	}
	// </wpfh-pro-only>
	return $url;
}

/**
 * Check whether Pro features are available and licensed.
 *
 * @return bool
 */
function wpfh_smtp_is_pro() {
	$is_pro = false;
	// <wpfh-pro-only>
	$is_pro = file_exists( WPFH_SMTP_PATH . 'includes/pro/class-wpfh-smtp-pro.php' )
		&& function_exists( 'wpfh_smtp_fs' )
		&& wpfh_smtp_fs()->can_use_premium_code();
	// </wpfh-pro-only>
	return $is_pro;
}

/**
 * Main Plugin Bootstrap Class.
 */
final class WPFH_SMTP_Mailer {

	/**
	 * Singleton instance.
	 *
	 * @var WPFH_SMTP_Mailer|null
	 */
	private static $instance = null;

	/**
	 * Return singleton instance.
	 *
	 * @return WPFH_SMTP_Mailer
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
		add_action( 'plugins_loaded', array( $this, 'init' ), 10 );
		add_filter( 'plugin_action_links_' . plugin_basename( WPFH_SMTP_FILE ), array( $this, 'action_links' ) );
		register_deactivation_hook( WPFH_SMTP_FILE, array( $this, 'on_deactivate' ) );
	}

	/**
	 * Initialize plugin modules.
	 *
	 * @return void
	 */
	public function init() {
		require_once WPFH_SMTP_PATH . 'includes/class-wpfh-smtp-crypto.php';
		require_once WPFH_SMTP_PATH . 'includes/class-wpfh-smtp-settings.php';
		require_once WPFH_SMTP_PATH . 'includes/class-wpfh-smtp-engine.php';
		require_once WPFH_SMTP_PATH . 'includes/class-wpfh-smtp-admin.php';

		WPFH_SMTP_Engine::get_instance();
		WPFH_SMTP_Admin::get_instance();

		// <wpfh-pro-only>
		if ( wpfh_smtp_is_pro() ) {
			$pro_file = WPFH_SMTP_PATH . 'includes/pro/class-wpfh-smtp-pro.php';
			if ( file_exists( $pro_file ) ) {
				require_once $pro_file;
				WPFH_SMTP_Pro::get_instance();
			}
		}
		// </wpfh-pro-only>
	}

	/**
	 * Clear scheduled hooks on plugin deactivation.
	 *
	 * @return void
	 */
	public function on_deactivate() {
		wp_clear_scheduled_hook( 'wpfh_smtp_daily_log_purge' );
	}

	/**
	 * Add Settings and Upgrade links to the Plugins screen.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function action_links( $links ) {
		$settings_url = admin_url( 'options-general.php?page=forgehub-smtp-mailer' );
		$custom_links = array(
			'<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Settings', 'forgehub-smtp-mailer' ) . '</a>',
		);

		if ( ! wpfh_smtp_is_pro() ) {
			$custom_links[] = '<a href="' . esc_url( wpfh_smtp_get_upgrade_url() ) . '" target="_blank" rel="noopener noreferrer" style="color:#047857;font-weight:600;">' . esc_html__( 'Upgrade to Pro', 'forgehub-smtp-mailer' ) . '</a>';
		}

		return array_merge( $custom_links, $links );
	}
}

WPFH_SMTP_Mailer::get_instance();
