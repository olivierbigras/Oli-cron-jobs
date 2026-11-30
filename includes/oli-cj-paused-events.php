<?php
/**
 * Helpers for cron events held back while their hook is paused.
 *
 * Paused events are removed from the cron array and kept in the
 * oli_cj_paused_events option until the hook is resumed. These helpers are
 * shared by the cron manager and uninstall.php, so they only rely on core
 * cron functions.
 *
 * @package Oli_Cron_Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalize one stored paused event.
 *
 * @param mixed $entry Stored value.
 * @return array{timestamp: int, schedule: string|false, interval: int, args: array}|false
 */
function oli_cj_normalize_paused_entry( $entry ) {
	if ( ! is_array( $entry ) || ! isset( $entry['timestamp'] ) ) {
		return false;
	}

	$schedule = ( isset( $entry['schedule'] ) && is_string( $entry['schedule'] ) && '' !== $entry['schedule'] ) ? $entry['schedule'] : false;

	return array(
		'timestamp' => absint( $entry['timestamp'] ),
		'schedule'  => $schedule,
		'interval'  => ( $schedule && isset( $entry['interval'] ) ) ? absint( $entry['interval'] ) : 0,
		'args'      => ( isset( $entry['args'] ) && is_array( $entry['args'] ) ) ? $entry['args'] : array(),
	);
}

/**
 * Normalize the stored map of paused events.
 *
 * @param mixed $raw Value of the oli_cj_paused_events option.
 * @return array<string, array[]> Hook name => list of normalized entries.
 */
function oli_cj_normalize_paused_events( $raw ) {
	$map = array();

	if ( ! is_array( $raw ) ) {
		return $map;
	}

	foreach ( $raw as $hook => $entries ) {
		if ( ! is_string( $hook ) || '' === $hook || ! is_array( $entries ) ) {
			continue;
		}

		foreach ( $entries as $entry ) {
			$entry = oli_cj_normalize_paused_entry( $entry );
			if ( $entry ) {
				$map[ $hook ][] = $entry;
			}
		}
	}

	return $map;
}

/**
 * Signature of a paused event, matching the key WordPress uses in the cron array.
 *
 * @param array $entry Normalized entry.
 * @return string
 */
function oli_cj_paused_entry_sig( $entry ) {
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Same signature format as the core cron array.
	return md5( serialize( $entry['args'] ) );
}

/**
 * Next run time for a paused event that is being put back in the cron array.
 *
 * Future times are kept. A recurring event that came due while paused moves to
 * its next slot on the original cadence; a single event runs on the next cron spawn.
 *
 * @param array $entry Normalized entry.
 * @param int   $now   Current Unix time.
 * @return int
 */
function oli_cj_paused_entry_next_run( $entry, $now ) {
	$timestamp = (int) $entry['timestamp'];
	if ( $timestamp >= $now ) {
		return $timestamp;
	}

	$interval = (int) $entry['interval'];
	if ( $entry['schedule'] && $interval <= 0 ) {
		$schedules = wp_get_schedules();
		if ( isset( $schedules[ $entry['schedule'] ]['interval'] ) ) {
			$interval = (int) $schedules[ $entry['schedule'] ]['interval'];
		}
	}

	if ( $entry['schedule'] && $interval > 0 ) {
		return $now + ( $interval - ( ( $now - $timestamp ) % $interval ) );
	}

	return $now;
}

/**
 * Put one paused event back in the cron array.
 *
 * @param string $hook  Hook name.
 * @param array  $entry Normalized entry.
 * @return bool True when the event is scheduled again (or an identical one already is).
 */
function oli_cj_reschedule_paused_entry( $hook, $entry ) {
	$existing = wp_get_scheduled_event( $hook, $entry['args'] );
	if ( $existing && $existing->schedule === $entry['schedule'] ) {
		return true;
	}

	$next = oli_cj_paused_entry_next_run( $entry, time() );

	if ( $entry['schedule'] ) {
		$schedules = wp_get_schedules();
		if ( ! isset( $schedules[ $entry['schedule'] ] ) ) {
			return false;
		}

		$result = wp_schedule_event( $next, $entry['schedule'], $hook, $entry['args'], true );
	} else {
		$result = wp_schedule_single_event( $next, $hook, $entry['args'], true );
	}

	return true === $result;
}
