<?php
/**
 * Main plugin class
 *
 * @package Oli_Cron_Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bootstraps Oli Cron Jobs.
 */
class Oli_CJ_Plugin {

	/**
	 * Single instance
	 *
	 * @var Oli_CJ_Plugin
	 */
	private static $instance = null;

	/**
	 * Get singleton instance
	 *
	 * @return Oli_CJ_Plugin
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		$this->load_dependencies();
		self::maybe_upgrade();
		$this->init_hooks();
	}

	/**
	 * Load plugin dependencies
	 */
	private function load_dependencies() {
		require_once OLI_CJ_PLUGIN_DIR . 'includes/oli-cj-ownership.php';
		require_once OLI_CJ_PLUGIN_DIR . 'includes/oli-cj-paused-events.php';
		require_once OLI_CJ_PLUGIN_DIR . 'includes/class-oli-cj-cron-manager.php';
		require_once OLI_CJ_PLUGIN_DIR . 'includes/class-oli-cj-schedule-manager.php';
		require_once OLI_CJ_PLUGIN_DIR . 'includes/class-oli-cj-logger.php';
		require_once OLI_CJ_PLUGIN_DIR . 'includes/class-oli-cj-site-health.php';
		require_once OLI_CJ_PLUGIN_DIR . 'includes/class-oli-cj-notices.php';

		if ( is_admin() ) {
			require_once OLI_CJ_PLUGIN_DIR . 'admin/class-oli-cj-admin.php';
			require_once OLI_CJ_PLUGIN_DIR . 'admin/class-oli-cj-list-table.php';
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once OLI_CJ_PLUGIN_DIR . 'includes/class-oli-cj-cli.php';
		}
	}

	/**
	 * Initialize hooks
	 */
	private function init_hooks() {
		add_action( 'init', array( $this, 'init' ) );

		// Register URL handlers and paused-event filters now, not on a later init callback.
		Oli_CJ_Cron_Manager::init();
	}

	/**
	 * Initialize plugin components
	 */
	public function init() {
		Oli_CJ_Cron_Manager::register_event_handlers();
		Oli_CJ_Logger::get_instance();
		Oli_CJ_Site_Health::get_instance();
		Oli_CJ_Notices::get_instance();

		if ( is_admin() ) {
			Oli_CJ_Admin::get_instance();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'oli-cron', 'Oli_CJ_CLI' );
		}
	}

	/**
	 * Plugin activation
	 */
	public static function activate() {
		require_once OLI_CJ_PLUGIN_DIR . 'includes/class-oli-cj-logger.php';

		if ( false === get_option( 'oli_cj_log_retention_days' ) ) {
			update_option( 'oli_cj_log_retention_days', 30 );
		}

		self::maybe_upgrade();

		// Events restored on deactivation are paused again.
		Oli_CJ_Cron_Manager::sync_paused_events();

		flush_rewrite_rules();
	}

	/**
	 * Run versioned upgrades and copy any legacy options to oli_cj_* keys.
	 */
	public static function maybe_upgrade() {
		$stored = get_option( 'oli_cj_version', '' );

		if ( version_compare( (string) $stored, OLI_CJ_VERSION, '>=' ) ) {
			return;
		}

		require_once OLI_CJ_PLUGIN_DIR . 'includes/class-oli-cj-logger.php';
		Oli_CJ_Logger::create_table();

		self::migrate_legacy_options();
		self::remove_php_events();
		self::migrate_managed_hooks();

		// Up to 0.2.12, paused hooks kept their events in the cron array.
		Oli_CJ_Cron_Manager::reset_option_cache();
		Oli_CJ_Cron_Manager::sync_paused_events();

		update_option( 'oli_cj_version', OLI_CJ_VERSION );
	}

	/**
	 * Copy pre-prefix options onto oli_cj_* keys, then delete the old keys.
	 *
	 * Options have used the oli_cj_ prefix since 0.1.0. This keeps upgrades
	 * lossless if an older unprefixed or alternate key is still present.
	 */
	private static function migrate_legacy_options() {
		$map = array(
			'oli_cron_jobs_log_retention_days' => 'oli_cj_log_retention_days',
			'oli_cron_jobs_paused_hooks'       => 'oli_cj_paused_hooks',
			'oli_cron_jobs_managed_hooks'      => 'oli_cj_managed_hooks',
			'oli_cron_jobs_url_events'         => 'oli_cj_url_events',
			'oli_cron_jobs_custom_schedules'   => 'oli_cj_custom_schedules',
		);

		foreach ( $map as $old_key => $new_key ) {
			$old_value = get_option( $old_key, '__oli_cj_missing__' );

			if ( '__oli_cj_missing__' === $old_value ) {
				continue;
			}

			if ( '__oli_cj_missing__' === get_option( $new_key, '__oli_cj_missing__' ) ) {
				update_option( $new_key, $old_value );
			}

			delete_option( $old_key );
		}
	}

	/**
	 * Unschedule and delete leftover PHP cron events from older versions.
	 *
	 * Inline so upgrades never require the removed PHP events class.
	 */
	private static function remove_php_events() {
		$current = get_option( 'oli_cj_php_events', array() );
		$legacy  = get_option( 'oli_cron_jobs_php_events', array() );

		if ( ! is_array( $current ) ) {
			$current = array();
		}
		if ( ! is_array( $legacy ) ) {
			$legacy = array();
		}

		$hooks = array_values(
			array_unique(
				array_filter(
					array_merge( array_keys( $current ), array_keys( $legacy ) )
				)
			)
		);

		foreach ( $hooks as $hook ) {
			wp_clear_scheduled_hook( (string) $hook );
		}

		delete_option( 'oli_cj_php_events' );
		delete_option( 'oli_cron_jobs_php_events' );

		if ( ! empty( $hooks ) ) {
			foreach ( array( 'oli_cj_paused_hooks', 'oli_cj_managed_hooks', 'oli_cj_created_hooks' ) as $option_key ) {
				$list = get_option( $option_key, array() );
				if ( ! is_array( $list ) ) {
					continue;
				}

				$filtered = array_values( array_diff( $list, $hooks ) );
				update_option( $option_key, $filtered );

				if ( class_exists( 'Oli_CJ_Cron_Manager' ) ) {
					Oli_CJ_Cron_Manager::update_plugin_option( $option_key, $filtered );
				}
			}
		}

		if ( function_exists( 'wp_roles' ) ) {
			$roles = wp_roles();
			if ( $roles && ! empty( $roles->role_objects ) ) {
				foreach ( $roles->role_objects as $role ) {
					if ( $role->has_cap( 'oli_cj_manage_php_events' ) ) {
						$role->remove_cap( 'oli_cj_manage_php_events' );
					}
				}
			}
		}

		if ( class_exists( 'Oli_CJ_Cron_Manager' ) ) {
			Oli_CJ_Cron_Manager::reset_option_cache();
		}
	}

	/**
	 * Keep only clearly plugin-created names in oli_cj_managed_hooks.
	 *
	 * Older versions marked every edited or imported hook as managed.
	 * Names we cannot prove we created are dropped so uninstall leaves them.
	 */
	private static function migrate_managed_hooks() {
		require_once OLI_CJ_PLUGIN_DIR . 'includes/oli-cj-ownership.php';

		$url_events = get_option( 'oli_cj_url_events', array() );
		$php_events = get_option( 'oli_cj_php_events', array() );
		$managed    = get_option( 'oli_cj_managed_hooks', array() );
		$kept       = oli_cj_migrate_managed_hooks(
			is_array( $managed ) ? $managed : array(),
			is_array( $url_events ) ? $url_events : array(),
			is_array( $php_events ) ? $php_events : array()
		);

		$existing_created = get_option( 'oli_cj_created_hooks', array() );
		if ( ! is_array( $existing_created ) ) {
			$existing_created = array();
		}

		$created = array_values( array_unique( array_merge( $kept, $existing_created ) ) );

		update_option( 'oli_cj_managed_hooks', $kept );
		update_option( 'oli_cj_created_hooks', $created );
		if ( class_exists( 'Oli_CJ_Cron_Manager' ) ) {
			Oli_CJ_Cron_Manager::update_plugin_option( 'oli_cj_managed_hooks', $kept );
			Oli_CJ_Cron_Manager::update_plugin_option( 'oli_cj_created_hooks', $created );
		}
	}

	/**
	 * Plugin deactivation
	 */
	public static function deactivate() {
		// Paused events go back to the cron array so none are lost while inactive.
		Oli_CJ_Cron_Manager::restore_all_paused_events();

		flush_rewrite_rules();
	}
}
