<?php
/**
 * Pausing keeps events out of the cron array and never touches hook callbacks.
 *
 * @package Oli_Cron_Jobs
 */

/**
 * Tests pause, resume, diversion of new schedules, deletion, upgrade, and deactivation.
 */
class Oli_CJ_Pause_Test extends PHPUnit\Framework\TestCase {

	/**
	 * Unique hook for this test case.
	 *
	 * @var string
	 */
	private $hook;

	/**
	 * Number of times the test callback ran.
	 *
	 * @var int
	 */
	private $calls = 0;

	/**
	 * Skip when WordPress is not bootstrapped.
	 */
	protected function setUp(): void {
		if ( ! defined( 'ABSPATH' ) || ! class_exists( 'Oli_CJ_Cron_Manager' ) ) {
			$this->markTestSkipped( 'WordPress is not loaded. Set WP_ROOT to a working install.' );
		}

		Oli_CJ_Logger::create_table();
		Oli_CJ_Cron_Manager::init();
		Oli_CJ_Cron_Manager::reset_option_cache();
		$this->hook  = 'oli_cj_test_pause_' . wp_generate_password( 8, false, false );
		$this->calls = 0;
	}

	/**
	 * Resume and remove the test hook.
	 */
	protected function tearDown(): void {
		if ( class_exists( 'Oli_CJ_Cron_Manager' ) && ! empty( $this->hook ) ) {
			Oli_CJ_Cron_Manager::resume_hook( $this->hook );
			$paused = array_values( array_diff( Oli_CJ_Cron_Manager::get_paused_hooks(), array( $this->hook ) ) );
			Oli_CJ_Cron_Manager::update_plugin_option( 'oli_cj_paused_hooks', $paused );
			Oli_CJ_Cron_Manager::delete_all_hook_events( $this->hook );
			remove_all_actions( $this->hook );
			Oli_CJ_Cron_Manager::reset_option_cache();
		}
	}

	/**
	 * Test callback.
	 */
	public function count_call() {
		++$this->calls;
	}

	/**
	 * Scheduled events of the hook in the cron array.
	 *
	 * @return array
	 */
	private function scheduled() {
		return array_values(
			array_filter(
				Oli_CJ_Cron_Manager::get_all_events(),
				function ( $event ) {
					return $event['hook'] === $this->hook;
				}
			)
		);
	}

	/**
	 * Paused events of the hook.
	 *
	 * @return array
	 */
	private function paused() {
		return array_values(
			array_filter(
				Oli_CJ_Cron_Manager::get_paused_events(),
				function ( $event ) {
					return $event['hook'] === $this->hook;
				}
			)
		);
	}

	/**
	 * Pausing moves events into the store and leaves callbacks attached and callable.
	 */
	public function test_pause_moves_events_and_keeps_callbacks() {
		add_action( $this->hook, array( $this, 'count_call' ) );
		Oli_CJ_Cron_Manager::add_event( $this->hook, time() + HOUR_IN_SECONDS, array( 'x' => 1 ), 'hourly' );
		Oli_CJ_Cron_Manager::add_event( $this->hook, time() + DAY_IN_SECONDS, array( 'y' ), false );

		global $wp_filter;
		$before = $wp_filter[ $this->hook ]->callbacks;

		$this->assertTrue( Oli_CJ_Cron_Manager::pause_hook( $this->hook ) );

		$this->assertSame( array(), $this->scheduled() );
		$this->assertCount( 2, $this->paused() );
		$this->assertFalse( wp_next_scheduled( $this->hook, array( 'x' => 1 ) ) );

		// No callback was added to or removed from the hook.
		$this->assertSame( $before, $wp_filter[ $this->hook ]->callbacks );

		// Unrelated code firing the action still runs its callbacks.
		do_action( $this->hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
		$this->assertSame( 1, $this->calls );

		foreach ( $this->paused() as $event ) {
			$this->assertSame( 'paused', Oli_CJ_Cron_Manager::get_event_status( $event ) );
		}

		$listed = wp_list_pluck( Oli_CJ_Cron_Manager::get_listed_events(), 'hook' );
		$this->assertContains( $this->hook, $listed );
	}

	/**
	 * Code that schedules the paused hook again is diverted to the store, once.
	 */
	public function test_new_schedule_of_paused_hook_is_diverted_once() {
		Oli_CJ_Cron_Manager::add_event( $this->hook, time() + HOUR_IN_SECONDS, array(), 'hourly' );
		Oli_CJ_Cron_Manager::pause_hook( $this->hook );

		// Typical "schedule if missing" code running on every request.
		for ( $i = 0; $i < 3; $i++ ) {
			if ( ! wp_next_scheduled( $this->hook ) ) {
				$this->assertFalse( wp_schedule_event( time(), 'hourly', $this->hook ) );
			}
		}

		$this->assertSame( array(), $this->scheduled() );
		$this->assertCount( 1, $this->paused() );

		// A different argument set is kept as a separate paused event.
		wp_schedule_single_event( time() + 300, $this->hook, array( 'other' ) );
		$this->assertSame( array(), $this->scheduled() );
		$this->assertCount( 2, $this->paused() );
	}

	/**
	 * Hooks that are not paused are scheduled normally.
	 */
	public function test_unpaused_hooks_are_not_affected() {
		$this->assertTrue( wp_schedule_single_event( time() + 300, $this->hook, array(), true ) );
		$this->assertCount( 1, $this->scheduled() );
		$this->assertSame( array(), $this->paused() );
	}

	/**
	 * Resuming puts events back with their arguments; overdue recurring events keep their cadence.
	 */
	public function test_resume_reschedules_events() {
		$past = time() - 90 * MINUTE_IN_SECONDS;
		wp_schedule_event( $past, 'hourly', $this->hook, array( 'k' => 'v' ) );
		Oli_CJ_Cron_Manager::pause_hook( $this->hook );
		$this->assertSame( array(), $this->scheduled() );

		$this->assertTrue( Oli_CJ_Cron_Manager::resume_hook( $this->hook ) );

		$this->assertFalse( Oli_CJ_Cron_Manager::is_hook_paused( $this->hook ) );
		$this->assertSame( array(), $this->paused() );

		$events = $this->scheduled();
		$this->assertCount( 1, $events );
		$this->assertSame( array( 'k' => 'v' ), $events[0]['args'] );
		$this->assertSame( 'hourly', $events[0]['schedule'] );
		$this->assertGreaterThanOrEqual( time(), $events[0]['timestamp'] );
		$this->assertSame( 0, ( $events[0]['timestamp'] - $past ) % HOUR_IN_SECONDS );
	}

	/**
	 * When a schedule no longer exists, the hook stays paused and keeps the event.
	 */
	public function test_resume_keeps_event_when_schedule_is_missing() {
		Oli_CJ_Cron_Manager::pause_hook( $this->hook );
		Oli_CJ_Cron_Manager::update_plugin_option(
			'oli_cj_paused_events',
			array_merge(
				Oli_CJ_Cron_Manager::get_paused_event_map(),
				array(
					$this->hook => array(
						array(
							'timestamp' => time() + 60,
							'schedule'  => 'oli_cj_no_such_schedule',
							'interval'  => 120,
							'args'      => array(),
						),
					),
				)
			)
		);

		$this->assertFalse( Oli_CJ_Cron_Manager::resume_hook( $this->hook ) );
		$this->assertTrue( Oli_CJ_Cron_Manager::is_hook_paused( $this->hook ) );
		$this->assertCount( 1, $this->paused() );
	}

	/**
	 * Paused rows can be deleted one by one or all together.
	 */
	public function test_delete_paused_events() {
		Oli_CJ_Cron_Manager::add_event( $this->hook, time() + HOUR_IN_SECONDS, array( 1 ), false );
		Oli_CJ_Cron_Manager::add_event( $this->hook, time() + HOUR_IN_SECONDS, array( 2 ), false );
		Oli_CJ_Cron_Manager::pause_hook( $this->hook );

		$paused = $this->paused();
		$this->assertTrue( Oli_CJ_Cron_Manager::delete_event( $this->hook, $paused[0]['timestamp'], $paused[0]['sig'] ) );
		$this->assertCount( 1, $this->paused() );

		$this->assertSame( 1, Oli_CJ_Cron_Manager::delete_all_hook_events( $this->hook ) );
		$this->assertSame( array(), $this->paused() );
	}

	/**
	 * An event added through the plugin for a paused hook is stored as paused.
	 */
	public function test_add_event_to_paused_hook() {
		Oli_CJ_Cron_Manager::pause_hook( $this->hook );

		$this->assertTrue( Oli_CJ_Cron_Manager::add_event( $this->hook, time() + HOUR_IN_SECONDS, array(), 'daily' ) );
		$this->assertSame( array(), $this->scheduled() );
		$this->assertCount( 1, $this->paused() );
		$this->assertTrue( Oli_CJ_Cron_Manager::is_plugin_created_hook( $this->hook ) );
	}

	/**
	 * When the owner clears its hook, the paused copies are dropped too.
	 */
	public function test_owner_clearing_hook_drops_paused_events() {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', $this->hook );
		Oli_CJ_Cron_Manager::pause_hook( $this->hook );
		$this->assertCount( 1, $this->paused() );

		wp_clear_scheduled_hook( $this->hook );
		$this->assertSame( array(), $this->paused() );

		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', $this->hook );
		$this->assertCount( 1, $this->paused() );
		wp_unschedule_hook( $this->hook );
		$this->assertSame( array(), $this->paused() );
	}

	/**
	 * Upgrade from 0.2.12: a paused hook whose events are still in the cron array.
	 */
	public function test_upgrade_moves_legacy_paused_events() {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', $this->hook, array( 'legacy' ) );
		Oli_CJ_Cron_Manager::update_plugin_option( 'oli_cj_paused_hooks', array_merge( Oli_CJ_Cron_Manager::get_paused_hooks(), array( $this->hook ) ) );
		$this->assertCount( 1, $this->scheduled() );

		update_option( 'oli_cj_version', '0.2.12' );
		Oli_CJ_Cron_Manager::reset_option_cache();
		Oli_CJ_Plugin::maybe_upgrade();
		Oli_CJ_Cron_Manager::reset_option_cache();

		$this->assertSame( OLI_CJ_VERSION, get_option( 'oli_cj_version' ) );
		$this->assertSame( array(), $this->scheduled() );
		$this->assertCount( 1, $this->paused() );
		$this->assertTrue( Oli_CJ_Cron_Manager::resume_hook( $this->hook ) );
		$this->assertCount( 1, $this->scheduled() );
	}

	/**
	 * Malformed stored data never causes a fatal error.
	 */
	public function test_malformed_paused_data_is_ignored() {
		$original = get_option( 'oli_cj_paused_events', array() );

		foreach ( array( 'garbage', array( $this->hook => 'x' ), array( $this->hook => array( 'x', array( 'nope' => 1 ) ) ) ) as $raw ) {
			update_option( 'oli_cj_paused_events', $raw );
			Oli_CJ_Cron_Manager::reset_option_cache();

			$this->assertSame( array(), $this->paused() );
			$this->assertTrue( Oli_CJ_Cron_Manager::resume_hook( $this->hook ) );
		}

		update_option( 'oli_cj_paused_events', $original );
	}

	/**
	 * Deactivation restores paused events; activation pauses them again.
	 */
	public function test_deactivate_restores_and_activate_pauses_again() {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', $this->hook );
		Oli_CJ_Cron_Manager::pause_hook( $this->hook );

		Oli_CJ_Plugin::deactivate();
		$this->assertCount( 1, $this->scheduled() );
		$this->assertSame( array(), $this->paused() );
		$this->assertTrue( Oli_CJ_Cron_Manager::is_hook_paused( $this->hook ) );

		Oli_CJ_Plugin::activate();
		$this->assertSame( array(), $this->scheduled() );
		$this->assertCount( 1, $this->paused() );
	}

	/**
	 * Run now is refused for a paused hook and logged.
	 */
	public function test_run_now_is_refused_while_paused() {
		add_action( $this->hook, array( $this, 'count_call' ) );
		Oli_CJ_Cron_Manager::pause_hook( $this->hook );

		$this->assertFalse( Oli_CJ_Cron_Manager::run_event_now( $this->hook ) );
		$this->assertSame( 0, $this->calls );
	}
}
