<?php
/**
 * Cron Manager Class
 *
 * @package Oli_Cron_Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages WP-Cron events
 */
class Oli_CJ_Cron_Manager {

	/**
	 * In-request cache of plugin options.
	 *
	 * @var array
	 */
	private static $option_cache = array();

	/**
	 * Whether a plugin option is currently being read from the database.
	 *
	 * @var bool
	 */
	private static $reading_option = false;

	/**
	 * Upper bound of events kept for one paused hook when other code schedules it again.
	 *
	 * @var int
	 */
	const MAX_DIVERTED_PER_HOOK = 100;

	/**
	 * Whether this class is moving events between the cron array and the paused store.
	 *
	 * @var bool
	 */
	private static $moving_paused_events = false;

	/**
	 * Register URL handlers and the paused-event scheduling filters immediately.
	 *
	 * Must not wait for a later `init` hook: Plugin::init() already runs on
	 * `init` priority 10, so an `init` priority 1 callback would never fire.
	 */
	public static function init() {
		self::register_event_handlers();

		if ( ! has_filter( 'pre_schedule_event', array( __CLASS__, 'divert_paused_schedule' ) ) ) {
			add_filter( 'pre_schedule_event', array( __CLASS__, 'divert_paused_schedule' ), 10, 2 );
			add_filter( 'pre_clear_scheduled_hook', array( __CLASS__, 'forget_cleared_paused_events' ), 10, 3 );
			add_filter( 'pre_unschedule_hook', array( __CLASS__, 'forget_unscheduled_paused_hook' ), 10, 2 );
		}
	}

	/**
	 * Get a plugin option with a static cache and a re-entry guard.
	 *
	 * The guard prevents get_option() from re-entering this class when an
	 * option read fires `pre_option_*` / `all` callbacks.
	 *
	 * @param string $key           Option name.
	 * @param mixed  $default_value Default value.
	 * @return mixed
	 */
	public static function get_plugin_option( $key, $default_value = array() ) {
		if ( array_key_exists( $key, self::$option_cache ) ) {
			return self::$option_cache[ $key ];
		}

		if ( self::$reading_option ) {
			return $default_value;
		}

		self::$reading_option = true;
		$value                = get_option( $key, $default_value );
		self::$reading_option = false;

		if ( is_array( $default_value ) && ! is_array( $value ) ) {
			$value = $default_value;
		}

		self::$option_cache[ $key ] = $value;

		return $value;
	}

	/**
	 * Update a plugin option and keep the static cache in sync.
	 *
	 * @param string $key   Option name.
	 * @param mixed  $value Option value.
	 * @return bool
	 */
	public static function update_plugin_option( $key, $value ) {
		self::$option_cache[ $key ] = $value;
		return update_option( $key, $value );
	}

	/**
	 * Drop the in-request option cache.
	 */
	public static function reset_option_cache() {
		self::$option_cache = array();
	}

	/**
	 * Register handlers for URL events.
	 */
	public static function register_event_handlers() {
		$url_events = self::get_plugin_option( 'oli_cj_url_events', array() );
		if ( is_array( $url_events ) ) {
			foreach ( array_keys( $url_events ) as $hook ) {
				self::register_url_event_handler( $hook );
			}
		}
	}

	/**
	 * Attach the URL execution callback to a hook once.
	 *
	 * @param string $hook Hook name.
	 */
	public static function register_url_event_handler( $hook ) {
		if ( ! is_string( $hook ) || '' === $hook ) {
			return;
		}

		if ( ! has_action( $hook, array( __CLASS__, 'execute_url_event_wrapper' ) ) ) {
			add_action( $hook, array( __CLASS__, 'execute_url_event_wrapper' ) );
		}
	}

	/**
	 * Wrapper for executing URL events
	 */
	public static function execute_url_event_wrapper() {
		$hook = current_filter();
		self::execute_url_event( $hook );
	}

	/**
	 * Get all cron events
	 *
	 * @return array
	 */
	public static function get_all_events() {
		$crons  = _get_cron_array();
		$events = array();

		if ( empty( $crons ) ) {
			return $events;
		}

		foreach ( $crons as $timestamp => $cron ) {
			foreach ( $cron as $hook => $dings ) {
				foreach ( $dings as $sig => $data ) {
					$events[] = array(
						'hook'      => $hook,
						'timestamp' => $timestamp,
						'sig'       => $sig,
						'args'      => $data['args'],
						'schedule'  => isset( $data['schedule'] ) ? $data['schedule'] : false,
						'interval'  => isset( $data['interval'] ) ? $data['interval'] : 0,
					);
				}
			}
		}

		return $events;
	}

	/**
	 * Get event details
	 *
	 * @param string $hook Event hook.
	 * @param int    $timestamp Event timestamp.
	 * @param string $sig Event signature.
	 * @return array|false
	 */
	public static function get_event( $hook, $timestamp, $sig ) {
		$crons = _get_cron_array();

		if ( ! isset( $crons[ $timestamp ][ $hook ][ $sig ] ) ) {
			return false;
		}

		$event              = $crons[ $timestamp ][ $hook ][ $sig ];
		$event['hook']      = $hook;
		$event['timestamp'] = $timestamp;
		$event['sig']       = $sig;

		return $event;
	}

	/**
	 * Add a new cron event
	 *
	 * @param string    $hook              Event hook.
	 * @param int       $timestamp         Event timestamp.
	 * @param array     $args              Event arguments.
	 * @param string    $schedule          Schedule name (false for single event).
	 * @param bool|null $created_by_plugin True when this plugin created the hook, false when it only
	 *                                     touched an existing hook, null to detect from the cron array.
	 * @return bool
	 */
	public static function add_event( $hook, $timestamp, $args = array(), $schedule = false, $created_by_plugin = null ) {
		$already_scheduled = self::hook_has_scheduled_event( $hook );

		if ( self::is_hook_paused( $hook ) ) {
			$result = self::add_paused_event( $hook, $timestamp, $args, $schedule );
		} elseif ( $schedule ) {
			$result = wp_schedule_event( $timestamp, $schedule, $hook, $args );
		} else {
			$result = wp_schedule_single_event( $timestamp, $hook, $args );
		}

		if ( false !== $result ) {
			$is_owned = false !== self::get_url( $hook );
			if ( true === $created_by_plugin || $is_owned ) {
				self::mark_managed( $hook );
			} elseif ( false !== $created_by_plugin ) {
				// Auto: only claim hooks that did not already exist.
				if ( ! $already_scheduled ) {
					self::mark_managed( $hook );
				}
			}
		}

		return $result;
	}

	/**
	 * Whether any event is already scheduled for a hook.
	 *
	 * @param string $hook Hook name.
	 * @return bool
	 */
	public static function hook_has_scheduled_event( $hook ) {
		if ( self::has_paused_events( $hook ) ) {
			return true;
		}

		$crons = _get_cron_array();
		if ( empty( $crons ) ) {
			return false;
		}

		foreach ( $crons as $cron ) {
			if ( isset( $cron[ $hook ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Remember a hook created through this plugin.
	 *
	 * @param string $hook Hook name.
	 */
	public static function mark_managed( $hook ) {
		foreach ( array( 'oli_cj_managed_hooks', 'oli_cj_created_hooks' ) as $option ) {
			$list = self::get_plugin_option( $option, array() );
			if ( ! in_array( $hook, $list, true ) ) {
				$list[] = $hook;
				self::update_plugin_option( $option, $list );
			}
		}
	}

	/**
	 * Forget a hook this plugin no longer owns.
	 *
	 * @param string $hook Hook name.
	 */
	public static function unmark_managed( $hook ) {
		foreach ( array( 'oli_cj_managed_hooks', 'oli_cj_created_hooks' ) as $option ) {
			$list = self::get_plugin_option( $option, array() );
			$key  = array_search( $hook, $list, true );
			if ( false === $key ) {
				continue;
			}

			unset( $list[ $key ] );
			self::update_plugin_option( $option, array_values( $list ) );
		}
	}

	/**
	 * Whether this plugin created the hook (URL, oli_cj_*, or a new hook).
	 *
	 * Passes any leftover oli_cj_php_events map for uninstall/upgrade safety;
	 * after maybe_upgrade() removes that option the map is empty.
	 *
	 * @param string $hook Hook name.
	 * @return bool
	 */
	public static function is_plugin_created_hook( $hook ) {
		require_once OLI_CJ_PLUGIN_DIR . 'includes/oli-cj-ownership.php';

		return oli_cj_is_plugin_created_hook(
			$hook,
			self::get_plugin_option( 'oli_cj_created_hooks', array() ),
			self::get_plugin_option( 'oli_cj_url_events', array() ),
			self::get_plugin_option( 'oli_cj_php_events', array() )
		);
	}

	/**
	 * Whether this plugin created or owns the hook.
	 *
	 * @param string $hook Hook name.
	 * @return bool
	 */
	public static function is_managed( $hook ) {
		return self::is_plugin_created_hook( $hook );
	}

	/**
	 * Classify a hook for filters: url, core, plugin, or custom.
	 *
	 * @param string $hook Hook name.
	 * @return string
	 */
	public static function get_event_kind( $hook ) {
		if ( false !== self::get_url( $hook ) ) {
			return 'url';
		}

		$callbacks  = self::get_hook_callbacks( $hook );
		$has_plugin = false;
		$has_core   = false;

		foreach ( $callbacks as $callback ) {
			if ( in_array( $callback['source_type'], array( 'plugin', 'mu-plugin' ), true ) ) {
				$has_plugin = true;
			}
			if ( 'core' === $callback['source_type'] ) {
				$has_core = true;
			}
		}

		if ( $has_plugin ) {
			return 'plugin';
		}

		if ( $has_core ) {
			return 'core';
		}

		if ( self::is_managed( $hook ) ) {
			return 'custom';
		}

		$core_hooks = array(
			'wp_version_check',
			'wp_update_plugins',
			'wp_update_themes',
			'wp_scheduled_delete',
			'delete_expired_transients',
			'wp_scheduled_auto_draft_delete',
			'wp_privacy_delete_old_export_files',
			'recovery_mode_clean_expired_keys',
			'wp_site_health_scheduled_check',
			'publish_future_post',
		);

		if ( in_array( $hook, $core_hooks, true ) ) {
			return 'core';
		}

		return 'custom';
	}

	/**
	 * Delete a cron event
	 *
	 * @param string $hook Event hook.
	 * @param int    $timestamp Event timestamp.
	 * @param string $sig Event signature.
	 * @return bool
	 */
	public static function delete_event( $hook, $timestamp, $sig ) {
		$crons = _get_cron_array();

		if ( ! isset( $crons[ $timestamp ][ $hook ][ $sig ] ) ) {
			if ( ! self::remove_paused_events( $hook, $timestamp, $sig ) ) {
				return false;
			}

			self::maybe_cleanup_hook( $hook );
			return true;
		}

		$args = $crons[ $timestamp ][ $hook ][ $sig ]['args'];
		wp_unschedule_event( $timestamp, $hook, $args );
		self::maybe_cleanup_hook( $hook );

		return true;
	}

	/**
	 * Delete all instances of a hook
	 *
	 * @param string $hook Event hook.
	 * @return int Number of events deleted.
	 */
	public static function delete_all_hook_events( $hook ) {
		$count = self::remove_paused_events( $hook );
		$crons = _get_cron_array();

		if ( empty( $crons ) ) {
			$crons = array();
		}

		foreach ( $crons as $timestamp => $cron ) {
			if ( isset( $cron[ $hook ] ) ) {
				foreach ( $cron[ $hook ] as $data ) {
					wp_unschedule_event( $timestamp, $hook, $data['args'] );
					++$count;
				}
			}
		}

		self::maybe_cleanup_hook( $hook );

		return $count;
	}

	/**
	 * Run a cron event now
	 *
	 * @param string $hook Event hook.
	 * @param array  $args Event arguments.
	 * @return mixed Result of the action.
	 */
	public static function run_event_now( $hook, $args = array() ) {
		if ( self::is_hook_paused( $hook ) ) {
			Oli_CJ_Logger::log_event( $hook, $args, 'blocked', 0, 'Hook is paused' );
			return false;
		}

		$start_time = microtime( true );

		// Run the event.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Runs the selected cron hook.
		do_action_ref_array( $hook, $args );

		$duration = microtime( true ) - $start_time;

		if ( false !== self::get_url( $hook ) ) {
			return true;
		}

		Oli_CJ_Logger::log_event( $hook, $args, 'manual', $duration );

		return true;
	}

	/**
	 * Edit a cron event
	 *
	 * @param string $old_hook Old hook name.
	 * @param int    $old_timestamp Old timestamp.
	 * @param string $old_sig Old signature.
	 * @param string $new_hook New hook name.
	 * @param int    $new_timestamp New timestamp.
	 * @param array  $new_args New arguments.
	 * @param string $new_schedule New schedule name.
	 * @return bool
	 */
	public static function edit_event( $old_hook, $old_timestamp, $old_sig, $new_hook, $new_timestamp, $new_args, $new_schedule ) {
		$was_created = self::is_plugin_created_hook( $old_hook );

		// Delete old event.
		self::delete_event( $old_hook, $old_timestamp, $old_sig );

		// Keep creation only when the original hook was created by this plugin.
		return self::add_event( $new_hook, $new_timestamp, $new_args, $new_schedule, $was_created );
	}

	/**
	 * Get callbacks attached to a hook
	 *
	 * @param string $hook Hook name.
	 * @return array
	 */
	public static function get_hook_callbacks( $hook ) {
		global $wp_filter;

		if ( ! isset( $wp_filter[ $hook ] ) ) {
			return array();
		}

		$callbacks = array();
		foreach ( $wp_filter[ $hook ]->callbacks as $priority => $functions ) {
			foreach ( $functions as $function ) {
				if ( self::is_internal_callback( $function['function'] ) ) {
					continue;
				}

				$source        = self::get_callback_source( $function['function'] );
				$callback_info = array(
					'priority'      => $priority,
					'function'      => self::format_callback( $function['function'] ),
					'accepted_args' => $function['accepted_args'],
					'source'        => $source['label'],
					'source_type'   => $source['type'],
				);
				$callbacks[]   = $callback_info;
			}
		}

		return $callbacks;
	}

	/**
	 * Get the source (plugin/theme) of a callback
	 *
	 * @param mixed $callback Callback function.
	 * @return array
	 */
	private static function get_callback_source( $callback ) {
		$reflection = null;

		try {
			if ( is_string( $callback ) && function_exists( $callback ) ) {
				$reflection = new ReflectionFunction( $callback );
			} elseif ( is_array( $callback ) && method_exists( $callback[0], $callback[1] ) ) {
				$reflection = new ReflectionMethod( $callback[0], $callback[1] );
			} elseif ( is_object( $callback ) && is_callable( $callback ) ) {
				if ( $callback instanceof Closure ) {
					$reflection = new ReflectionFunction( $callback );
				} else {
					$reflection = new ReflectionMethod( $callback, '__invoke' );
				}
			}

			if ( $reflection ) {
				$file = $reflection->getFileName();
				if ( $file ) {
					return self::determine_file_source( $file );
				}
			}
		} catch ( Exception $exception ) {
			unset( $exception );
		}

		return array(
			'type'  => 'unknown',
			'label' => __( 'Unknown', 'oli-cron-jobs' ),
		);
	}

	/**
	 * Determine the source of a file (plugin, theme, or core)
	 *
	 * @param string $file File path.
	 * @return array
	 */
	private static function determine_file_source( $file ) {
		$file = wp_normalize_path( $file );

		$core_dirs = array(
			trailingslashit( wp_normalize_path( ABSPATH . WPINC ) ),
			trailingslashit( wp_normalize_path( ABSPATH . 'wp-admin' ) ),
		);
		foreach ( $core_dirs as $core_dir ) {
			if ( self::path_is_inside( $file, $core_dir ) ) {
				return array(
					'type'  => 'core',
					'label' => __( 'WordPress Core', 'oli-cron-jobs' ),
				);
			}
		}

		// plugin_basename() strips the mu-plugins directory too, so check it first.
		$mu_plugin_dir = trailingslashit( wp_normalize_path( WPMU_PLUGIN_DIR ) );
		if ( self::path_is_inside( $file, $mu_plugin_dir ) ) {
			$mu_plugin_file = explode( '/', substr( $file, strlen( $mu_plugin_dir ) ) )[0];
			return array(
				'type'  => 'mu-plugin',
				'label' => sprintf(
					/* translators: %s: mu-plugin file name */
					__( 'MU-Plugin: %s', 'oli-cron-jobs' ),
					$mu_plugin_file
				),
			);
		}

		// plugin_basename() returns the path relative to the plugins directory
		// (resolving symlinked plugins) and leaves other paths unchanged.
		$relative_path = plugin_basename( $file );
		if ( '' !== $relative_path && trim( $file, '/' ) !== $relative_path ) {
			$plugin_slug = explode( '/', $relative_path )[0];

			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$all_plugins = get_plugins();
			foreach ( $all_plugins as $plugin_file => $plugin_data ) {
				if ( strpos( $plugin_file, $plugin_slug . '/' ) === 0 || $plugin_file === $plugin_slug ) {
					return array(
						'type'  => 'plugin',
						'label' => sprintf(
							/* translators: %s: plugin name or slug */
							__( 'Plugin: %s', 'oli-cron-jobs' ),
							$plugin_data['Name']
						),
					);
				}
			}

			return array(
				'type'  => 'plugin',
				'label' => sprintf(
					/* translators: %s: plugin name or slug */
					__( 'Plugin: %s', 'oli-cron-jobs' ),
					$plugin_slug
				),
			);
		}

		$theme_roots = array(
			get_theme_root( get_stylesheet() ),
			get_theme_root( get_template() ),
			get_theme_root(),
		);

		foreach ( array_unique( $theme_roots ) as $theme_root ) {
			$theme_root = trailingslashit( wp_normalize_path( $theme_root ) );
			if ( ! self::path_is_inside( $file, $theme_root ) ) {
				continue;
			}

			$theme_slug = explode( '/', substr( $file, strlen( $theme_root ) ) )[0];
			$theme      = wp_get_theme( $theme_slug );
			$label      = $theme->exists() ? $theme->get( 'Name' ) : $theme_slug;

			return array(
				'type'  => 'theme',
				'label' => sprintf(
					/* translators: %s: theme name */
					__( 'Theme: %s', 'oli-cron-jobs' ),
					$label
				),
			);
		}

		return array(
			'type'  => 'unknown',
			'label' => __( 'Unknown', 'oli-cron-jobs' ),
		);
	}

	/**
	 * Whether a normalized file path is inside a normalized directory.
	 *
	 * The directory must end with a slash so a sibling like `wp-includes-foo`
	 * cannot match `wp-includes`.
	 *
	 * @param string $file Normalized file path.
	 * @param string $dir  Normalized directory path with a trailing slash.
	 * @return bool
	 */
	private static function path_is_inside( $file, $dir ) {
		return '/' !== $dir && 0 === strpos( $file, $dir );
	}

	/**
	 * Format callback for display
	 *
	 * @param mixed $callback Callback function.
	 * @return string
	 */
	private static function format_callback( $callback ) {
		if ( is_string( $callback ) ) {
			return $callback;
		} elseif ( is_array( $callback ) ) {
			if ( is_object( $callback[0] ) ) {
				return get_class( $callback[0] ) . '->' . $callback[1];
			} else {
				return $callback[0] . '::' . $callback[1];
			}
		} elseif ( is_object( $callback ) && is_callable( $callback ) ) {
			if ( $callback instanceof Closure ) {
				return 'Closure';
			} else {
				return get_class( $callback ) . '->__invoke';
			}
		}

		return 'Unknown';
	}

	/**
	 * Get the list of paused hooks.
	 *
	 * @return array
	 */
	public static function get_paused_hooks() {
		$paused_hooks = self::get_plugin_option( 'oli_cj_paused_hooks', array() );
		return is_array( $paused_hooks ) ? array_values( $paused_hooks ) : array();
	}

	/**
	 * Check if a hook is paused
	 *
	 * @param string $hook Hook name.
	 * @return bool
	 */
	public static function is_hook_paused( $hook ) {
		return in_array( $hook, self::get_paused_hooks(), true );
	}

	/**
	 * Pause a hook.
	 *
	 * Its scheduled events are taken out of the cron array and kept in the
	 * oli_cj_paused_events option until the hook is resumed. Action callbacks
	 * attached to the hook are never touched.
	 *
	 * @param string $hook Hook name.
	 * @return bool
	 */
	public static function pause_hook( $hook ) {
		if ( ! is_string( $hook ) || '' === $hook ) {
			return false;
		}

		$paused_hooks = self::get_paused_hooks();
		if ( ! in_array( $hook, $paused_hooks, true ) ) {
			$paused_hooks[] = $hook;
			self::update_plugin_option( 'oli_cj_paused_hooks', $paused_hooks );
		}

		return self::move_scheduled_events_to_paused( $hook );
	}

	/**
	 * Resume a hook and put its paused events back in the cron array.
	 *
	 * When an event cannot be scheduled again (for example its custom schedule
	 * was deleted), the hook stays paused with that event kept.
	 *
	 * @param string $hook Hook name.
	 * @return bool
	 */
	public static function resume_hook( $hook ) {
		if ( ! is_string( $hook ) || '' === $hook ) {
			return false;
		}

		$failed = self::reschedule_paused_events( $hook );
		if ( ! empty( $failed ) ) {
			return false;
		}

		$paused_hooks = self::get_paused_hooks();
		$key          = array_search( $hook, $paused_hooks, true );
		if ( false !== $key ) {
			unset( $paused_hooks[ $key ] );
			self::update_plugin_option( 'oli_cj_paused_hooks', array_values( $paused_hooks ) );
		}

		return true;
	}

	/**
	 * Move every scheduled event of each paused hook into the paused store.
	 *
	 * Used on activation and on upgrade from versions that kept paused events
	 * in the cron array.
	 */
	public static function sync_paused_events() {
		foreach ( self::get_paused_hooks() as $hook ) {
			if ( is_string( $hook ) && '' !== $hook ) {
				self::move_scheduled_events_to_paused( $hook );
			}
		}
	}

	/**
	 * Put every paused event back in the cron array, keeping the list of paused hooks.
	 *
	 * Runs on deactivation so no event is lost while the plugin is inactive;
	 * sync_paused_events() pauses them again on activation.
	 */
	public static function restore_all_paused_events() {
		foreach ( array_keys( self::get_paused_event_map() ) as $hook ) {
			self::reschedule_paused_events( $hook );
		}
	}

	/**
	 * Paused events stored for each hook.
	 *
	 * @return array<string, array[]>
	 */
	public static function get_paused_event_map() {
		return oli_cj_normalize_paused_events( self::get_plugin_option( 'oli_cj_paused_events', array() ) );
	}

	/**
	 * Paused events in the same shape as get_all_events(), flagged with 'paused'.
	 *
	 * @return array
	 */
	public static function get_paused_events() {
		$events = array();

		foreach ( self::get_paused_event_map() as $hook => $entries ) {
			foreach ( $entries as $entry ) {
				$events[] = array(
					'hook'      => $hook,
					'timestamp' => $entry['timestamp'],
					'sig'       => oli_cj_paused_entry_sig( $entry ),
					'args'      => $entry['args'],
					'schedule'  => $entry['schedule'],
					'interval'  => $entry['interval'],
					'paused'    => true,
				);
			}
		}

		return $events;
	}

	/**
	 * Scheduled and paused events, for the admin list, exports, and WP-CLI.
	 *
	 * @return array
	 */
	public static function get_listed_events() {
		return array_merge( self::get_all_events(), self::get_paused_events() );
	}

	/**
	 * Whether any paused event is stored for a hook.
	 *
	 * @param string $hook Hook name.
	 * @return bool
	 */
	public static function has_paused_events( $hook ) {
		$map = self::get_paused_event_map();
		return ! empty( $map[ $hook ] );
	}

	/**
	 * Keep a new event for a paused hook in the paused store instead of the cron array.
	 *
	 * @param string       $hook      Hook name.
	 * @param int          $timestamp Event timestamp.
	 * @param array        $args      Event arguments.
	 * @param string|false $schedule  Schedule name, false for a single event.
	 * @return bool
	 */
	private static function add_paused_event( $hook, $timestamp, $args, $schedule ) {
		$interval = 0;
		if ( $schedule ) {
			$schedules = wp_get_schedules();
			if ( ! isset( $schedules[ $schedule ]['interval'] ) ) {
				return false;
			}
			$interval = (int) $schedules[ $schedule ]['interval'];
		}

		return self::store_paused_entries(
			$hook,
			array(
				array(
					'timestamp' => $timestamp,
					'schedule'  => $schedule,
					'interval'  => $interval,
					'args'      => is_array( $args ) ? $args : array(),
				),
			)
		);
	}

	/**
	 * Append entries to the paused store of a hook.
	 *
	 * @param string $hook    Hook name.
	 * @param array  $entries Raw entries.
	 * @return bool
	 */
	private static function store_paused_entries( $hook, $entries ) {
		$map = self::get_paused_event_map();

		foreach ( $entries as $entry ) {
			$entry = oli_cj_normalize_paused_entry( $entry );
			if ( $entry ) {
				$map[ $hook ][] = $entry;
			}
		}

		self::update_plugin_option( 'oli_cj_paused_events', $map );
		return true;
	}

	/**
	 * Remove paused events of a hook, optionally only one timestamp and/or signature.
	 *
	 * @param string      $hook      Hook name.
	 * @param int|null    $timestamp Timestamp to match, null for any.
	 * @param string|null $sig       Arguments signature to match, null for any.
	 * @return int Number of removed events.
	 */
	private static function remove_paused_events( $hook, $timestamp = null, $sig = null ) {
		$map = self::get_paused_event_map();
		if ( empty( $map[ $hook ] ) ) {
			return 0;
		}

		$kept = array();
		foreach ( $map[ $hook ] as $entry ) {
			$matches = ( null === $timestamp || (int) $timestamp === $entry['timestamp'] )
				&& ( null === $sig || oli_cj_paused_entry_sig( $entry ) === $sig );
			if ( ! $matches ) {
				$kept[] = $entry;
			}
		}

		$removed = count( $map[ $hook ] ) - count( $kept );
		if ( 0 === $removed ) {
			return 0;
		}

		if ( empty( $kept ) ) {
			unset( $map[ $hook ] );
		} else {
			$map[ $hook ] = $kept;
		}

		self::update_plugin_option( 'oli_cj_paused_events', $map );
		return $removed;
	}

	/**
	 * Take the scheduled events of a hook out of the cron array and store them as paused.
	 *
	 * The store is written before unscheduling, so an interrupted request
	 * cannot lose events.
	 *
	 * @param string $hook Hook name.
	 * @return bool False when an event could not be unscheduled.
	 */
	private static function move_scheduled_events_to_paused( $hook ) {
		$events = array();
		foreach ( self::get_all_events() as $event ) {
			if ( $event['hook'] === $hook ) {
				$events[] = $event;
			}
		}

		if ( empty( $events ) ) {
			return true;
		}

		$map    = self::get_paused_event_map();
		$before = isset( $map[ $hook ] ) ? $map[ $hook ] : array();

		self::store_paused_entries( $hook, $events );

		$moved                      = array();
		self::$moving_paused_events = true;
		foreach ( $events as $event ) {
			if ( true === wp_unschedule_event( $event['timestamp'], $hook, $event['args'], true ) ) {
				$moved[] = $event;
			}
		}
		self::$moving_paused_events = false;

		if ( count( $moved ) === count( $events ) ) {
			return true;
		}

		$map[ $hook ] = $before;
		self::update_plugin_option( 'oli_cj_paused_events', $map );
		self::store_paused_entries( $hook, $moved );

		return false;
	}

	/**
	 * Put the paused events of a hook back in the cron array.
	 *
	 * @param string $hook Hook name.
	 * @return array Entries that could not be scheduled again; they stay stored.
	 */
	private static function reschedule_paused_events( $hook ) {
		$map = self::get_paused_event_map();
		if ( empty( $map[ $hook ] ) ) {
			return array();
		}

		$failed                     = array();
		self::$moving_paused_events = true;
		foreach ( $map[ $hook ] as $entry ) {
			if ( ! oli_cj_reschedule_paused_entry( $hook, $entry ) ) {
				$failed[] = $entry;
			}
		}
		self::$moving_paused_events = false;

		if ( empty( $failed ) ) {
			unset( $map[ $hook ] );
		} else {
			$map[ $hook ] = $failed;
		}

		self::update_plugin_option( 'oli_cj_paused_events', $map );
		return $failed;
	}

	/**
	 * Keep events scheduled for a paused hook in the paused store.
	 *
	 * Filters `pre_schedule_event`, which covers wp_schedule_event(),
	 * wp_schedule_single_event() and wp_reschedule_event(). Only events of
	 * hooks paused in this plugin are affected; identical events already
	 * stored are not stored twice, so code that schedules its event on every
	 * request does not grow the store.
	 *
	 * @param null|bool|WP_Error $pre   Value from earlier filters.
	 * @param stdClass           $event Event being scheduled.
	 * @return null|bool|WP_Error
	 */
	public static function divert_paused_schedule( $pre, $event ) {
		if ( null !== $pre || self::$moving_paused_events || ! is_object( $event ) || empty( $event->hook ) || ! is_string( $event->hook ) ) {
			return $pre;
		}

		$hook = $event->hook;
		if ( ! self::is_hook_paused( $hook ) ) {
			return $pre;
		}

		$entry = oli_cj_normalize_paused_entry(
			array(
				'timestamp' => isset( $event->timestamp ) ? $event->timestamp : time(),
				'schedule'  => isset( $event->schedule ) ? $event->schedule : false,
				'interval'  => isset( $event->interval ) ? $event->interval : 0,
				'args'      => isset( $event->args ) ? $event->args : array(),
			)
		);
		if ( ! $entry ) {
			return $pre;
		}

		$map    = self::get_paused_event_map();
		$stored = isset( $map[ $hook ] ) ? $map[ $hook ] : array();
		$sig    = oli_cj_paused_entry_sig( $entry );

		foreach ( $stored as $existing ) {
			if ( $existing['schedule'] === $entry['schedule'] && oli_cj_paused_entry_sig( $existing ) === $sig ) {
				return false;
			}
		}

		if ( count( $stored ) < self::MAX_DIVERTED_PER_HOOK ) {
			self::store_paused_entries( $hook, array( $entry ) );
		}

		return false;
	}

	/**
	 * Drop stored paused events when their owner clears the hook.
	 *
	 * Filters `pre_clear_scheduled_hook` without changing its result, so a
	 * hook that its plugin unschedules (for example on deactivation) is not
	 * scheduled again by a later resume.
	 *
	 * @param null|int|false|WP_Error $pre  Value from earlier filters.
	 * @param string                  $hook Hook name.
	 * @param array                   $args Event arguments.
	 * @return null|int|false|WP_Error
	 */
	public static function forget_cleared_paused_events( $pre, $hook, $args ) {
		if ( null === $pre && ! self::$moving_paused_events && is_string( $hook ) && self::has_paused_events( $hook ) ) {
			self::remove_paused_events( $hook, null, oli_cj_paused_entry_sig( array( 'args' => is_array( $args ) ? $args : array() ) ) );
		}

		return $pre;
	}

	/**
	 * Drop stored paused events when their owner unschedules every event of the hook.
	 *
	 * Filters `pre_unschedule_hook` without changing its result.
	 *
	 * @param null|int|false|WP_Error $pre  Value from earlier filters.
	 * @param string                  $hook Hook name.
	 * @return null|int|false|WP_Error
	 */
	public static function forget_unscheduled_paused_hook( $pre, $hook ) {
		if ( null === $pre && ! self::$moving_paused_events && is_string( $hook ) && self::has_paused_events( $hook ) ) {
			self::remove_paused_events( $hook );
		}

		return $pre;
	}

	/**
	 * Add a URL cron event
	 *
	 * @param string $hook Event hook.
	 * @param int    $timestamp Event timestamp.
	 * @param string $url URL to request.
	 * @param array  $args Event arguments.
	 * @param string $schedule Schedule name (false for single event).
	 * @return bool
	 */
	public static function add_url_event( $hook, $timestamp, $url, $args = array(), $schedule = false ) {
		$url_events          = self::get_plugin_option( 'oli_cj_url_events', array() );
		$url_events[ $hook ] = array(
			'url'  => esc_url_raw( $url ),
			'hash' => self::hash_url( $url ),
		);
		self::update_plugin_option( 'oli_cj_url_events', $url_events );
		self::register_url_event_handler( $hook );

		return self::add_event( $hook, $timestamp, $args, $schedule, true );
	}

	/**
	 * HMAC for a URL event destination.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function hash_url( $url ) {
		return hash_hmac( 'sha256', (string) $url, wp_salt( 'auth' ) );
	}

	/**
	 * Normalize a stored URL event entry.
	 *
	 * @param mixed $raw Stored value.
	 * @return array|false
	 */
	public static function normalize_url_entry( $raw ) {
		if ( is_string( $raw ) && '' !== $raw ) {
			return array(
				'url'  => $raw,
				'hash' => '',
			);
		}

		if ( is_array( $raw ) && ! empty( $raw['url'] ) ) {
			return array(
				'url'  => (string) $raw['url'],
				'hash' => isset( $raw['hash'] ) ? (string) $raw['hash'] : '',
			);
		}

		return false;
	}

	/**
	 * Get URL for a hook
	 *
	 * @param string $hook Hook name.
	 * @return string|false
	 */
	public static function get_url( $hook ) {
		$url_events = self::get_plugin_option( 'oli_cj_url_events', array() );
		if ( ! isset( $url_events[ $hook ] ) ) {
			return false;
		}

		$entry = self::normalize_url_entry( $url_events[ $hook ] );
		return $entry ? $entry['url'] : false;
	}

	/**
	 * Whether a URL event failed its integrity check.
	 *
	 * @param string $hook Hook name.
	 * @return bool
	 */
	public static function url_needs_checking( $hook ) {
		$url_events = self::get_plugin_option( 'oli_cj_url_events', array() );
		if ( ! isset( $url_events[ $hook ] ) ) {
			return false;
		}

		$entry = self::normalize_url_entry( $url_events[ $hook ] );
		if ( ! $entry || '' === $entry['hash'] ) {
			return false;
		}

		return ! hash_equals( $entry['hash'], self::hash_url( $entry['url'] ) );
	}

	/**
	 * Execute URL event
	 *
	 * @param string $hook Hook name.
	 */
	public static function execute_url_event( $hook ) {
		if ( self::is_hook_paused( $hook ) ) {
			return;
		}

		if ( self::url_needs_checking( $hook ) ) {
			Oli_CJ_Logger::log_event( $hook, array(), 'blocked', 0, 'URL event failed the integrity check' );
			return;
		}

		$url = self::get_url( $hook );
		if ( $url ) {
			$start_time = microtime( true );
			$error      = '';

			$response = wp_safe_remote_get( $url, array( 'timeout' => 30 ) );

			if ( is_wp_error( $response ) ) {
				$error = $response->get_error_message();
			}

			$duration = microtime( true ) - $start_time;
			Oli_CJ_Logger::log_event( $hook, array(), 'url', $duration, $error );
		}
	}

	/**
	 * Whether a callback is the internal URL event helper.
	 *
	 * @param mixed $callback Callback.
	 * @return bool
	 */
	private static function is_internal_callback( $callback ) {
		if ( ! is_array( $callback ) || ! isset( $callback[1] ) ) {
			return false;
		}

		return __CLASS__ === $callback[0] && 'execute_url_event_wrapper' === $callback[1];
	}

	/**
	 * Whether an event has any non-internal action callbacks.
	 *
	 * @param string $hook Hook name.
	 * @return bool
	 */
	public static function event_has_action( $hook ) {
		if ( false !== self::get_url( $hook ) ) {
			return true;
		}

		return ! empty( self::get_hook_callbacks( $hook ) );
	}

	/**
	 * Whether an event is late (due, but within the 10-minute window).
	 *
	 * @param int $timestamp Event timestamp.
	 * @return bool
	 */
	public static function is_event_late( $timestamp ) {
		$now = time();
		return $timestamp < $now && $timestamp >= ( $now - 600 );
	}

	/**
	 * Whether an event is missed (more than 10 minutes overdue).
	 *
	 * @param int $timestamp Event timestamp.
	 * @return bool
	 */
	public static function is_event_missed( $timestamp ) {
		return $timestamp < ( time() - 600 );
	}

	/**
	 * Status slug for an event.
	 *
	 * @param array $event Event data.
	 * @return string
	 */
	public static function get_event_status( $event ) {
		if ( self::url_needs_checking( $event['hook'] ) ) {
			return 'needs_checking';
		}

		if ( ! empty( $event['paused'] ) || self::is_hook_paused( $event['hook'] ) ) {
			return 'paused';
		}

		if ( self::is_event_missed( $event['timestamp'] ) ) {
			return 'missed';
		}

		if ( self::is_event_late( $event['timestamp'] ) ) {
			return 'late';
		}

		return 'scheduled';
	}

	/**
	 * Parse a datetime-local value in the site timezone.
	 *
	 * @param string $raw Datetime string.
	 * @return int|false
	 */
	public static function parse_site_datetime( $raw ) {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return false;
		}

		$datetime = date_create( $raw, wp_timezone() );
		return $datetime ? $datetime->getTimestamp() : false;
	}

	/**
	 * Format a timestamp for a datetime-local input in the site timezone.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	public static function format_site_datetime_input( $timestamp ) {
		$datetime = new DateTime( '@' . absint( $timestamp ) );
		$datetime->setTimezone( wp_timezone() );
		return $datetime->format( 'Y-m-d\TH:i' );
	}

	/**
	 * Format a timestamp in the site timezone.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	public static function format_site_datetime( $timestamp ) {
		return get_date_from_gmt(
			gmdate( 'Y-m-d H:i:s', absint( $timestamp ) ),
			get_option( 'date_format' ) . ' ' . get_option( 'time_format' )
		);
	}

	/**
	 * Format a timestamp in UTC.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	public static function format_utc_datetime( $timestamp ) {
		return gmdate( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), absint( $timestamp ) );
	}

	/**
	 * Remove stored URL data when a hook is no longer scheduled.
	 *
	 * @param string $hook Hook name.
	 */
	public static function maybe_cleanup_hook( $hook ) {
		if ( self::has_paused_events( $hook ) ) {
			return;
		}

		foreach ( self::get_all_events() as $event ) {
			if ( $event['hook'] === $hook ) {
				return;
			}
		}

		$url_events = self::get_plugin_option( 'oli_cj_url_events', array() );
		if ( isset( $url_events[ $hook ] ) ) {
			unset( $url_events[ $hook ] );
			self::update_plugin_option( 'oli_cj_url_events', $url_events );
		}

		self::unmark_managed( $hook );
	}

	/**
	 * Rows for a CSV export of cron events.
	 *
	 * @param array $events Event list.
	 * @return array
	 */
	public static function get_csv_rows( $events ) {
		$rows = array();

		foreach ( $events as $event ) {
			$callbacks = array();
			foreach ( self::get_hook_callbacks( $event['hook'] ) as $callback ) {
				$callbacks[] = $callback['function'];
			}

			$rows[] = array(
				'hook'          => self::escape_csv_cell( $event['hook'] ),
				'args'          => self::escape_csv_cell( wp_json_encode( $event['args'] ) ),
				'next_run_site' => self::escape_csv_cell( self::format_site_datetime( $event['timestamp'] ) ),
				'next_run_utc'  => self::escape_csv_cell( self::format_utc_datetime( $event['timestamp'] ) ),
				'recurrence'    => self::escape_csv_cell( $event['schedule'] ? Oli_CJ_Schedule_Manager::get_schedule_display( $event['schedule'] ) : __( 'Non-repeating', 'oli-cron-jobs' ) ),
				'callbacks'     => self::escape_csv_cell( implode( '; ', $callbacks ) ),
				'status'        => self::escape_csv_cell( self::get_event_status( $event ) ),
			);
		}

		return $rows;
	}

	/**
	 * Prefix formula-like CSV values so spreadsheet apps do not execute them.
	 *
	 * @param mixed $value Cell value.
	 * @return string
	 */
	public static function escape_csv_cell( $value ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return $value;
		}

		$first = substr( $value, 0, 1 );
		if ( in_array( $first, array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			return "'" . $value;
		}

		return $value;
	}
}
