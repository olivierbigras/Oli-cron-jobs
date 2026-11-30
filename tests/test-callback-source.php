<?php
/**
 * Callback source detection with normalized paths.
 *
 * @package Oli_Cron_Jobs
 */

/**
 * Tests Oli_CJ_Cron_Manager::determine_file_source().
 */
class Oli_CJ_Callback_Source_Test extends PHPUnit\Framework\TestCase {

	/**
	 * Skip when WordPress is not bootstrapped.
	 */
	protected function setUp(): void {
		if ( ! defined( 'ABSPATH' ) || ! class_exists( 'Oli_CJ_Cron_Manager' ) ) {
			$this->markTestSkipped( 'WordPress is not loaded. Set WP_ROOT to a working install.' );
		}
	}

	/**
	 * Call the private source detector.
	 *
	 * @param string $file File path.
	 * @return array
	 */
	private function source( $file ) {
		$method = new ReflectionMethod( 'Oli_CJ_Cron_Manager', 'determine_file_source' );
		$method->setAccessible( true );
		return $method->invoke( null, $file );
	}

	/**
	 * Core files are detected, including with Windows-style separators.
	 */
	public function test_core_files() {
		$cron = ABSPATH . WPINC . '/cron.php';

		$this->assertSame( 'core', $this->source( $cron )['type'] );
		$this->assertSame( 'core', $this->source( str_replace( '/', '\\', $cron ) )['type'] );
		$this->assertSame( 'core', $this->source( ABSPATH . 'wp-admin/includes/plugin.php' )['type'] );
	}

	/**
	 * A sibling directory sharing the core prefix is not core.
	 */
	public function test_core_prefix_sibling_is_not_core() {
		$this->assertNotSame( 'core', $this->source( ABSPATH . WPINC . '-foo/file.php' )['type'] );
		$this->assertNotSame( 'core', $this->source( ABSPATH . 'wp-admin-backup/file.php' )['type'] );
	}

	/**
	 * Plugin files are named from their plugin header, even when the plugin is symlinked.
	 */
	public function test_plugin_file() {
		$source = $this->source( OLI_CJ_PLUGIN_DIR . 'includes/class-oli-cj-cron-manager.php' );

		$this->assertSame( 'plugin', $source['type'] );
		$this->assertStringContainsString( 'Oli Cron Jobs', $source['label'] );
	}

	/**
	 * Must-use plugin files.
	 */
	public function test_mu_plugin_file() {
		$source = $this->source( WPMU_PLUGIN_DIR . '/example-mu.php' );

		$this->assertSame( 'mu-plugin', $source['type'] );
		$this->assertStringContainsString( 'example-mu.php', $source['label'] );
	}

	/**
	 * Theme files.
	 */
	public function test_theme_file() {
		$this->assertSame( 'theme', $this->source( get_theme_root() . '/' . get_stylesheet() . '/functions.php' )['type'] );
	}

	/**
	 * Anything else is unknown.
	 */
	public function test_unknown_file() {
		$this->assertSame( 'unknown', $this->source( '/srv/elsewhere/file.php' )['type'] );
	}
}
