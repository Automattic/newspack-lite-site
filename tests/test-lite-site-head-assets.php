<?php
/**
 * Tests for the styles, fonts, scripts and GA4 tag lite pages print.
 *
 * @package newspack-lite-site
 */

use Newspack_Lite_Site\Lite_Site;

/**
 * Covers print_styles(), print_font_stylesheet(), print_single_script() and print_analytics_tag().
 */
class Test_Lite_Site_Head_Assets extends Lite_Site_TestCase {

	/**
	 * Start each test with fresh script and style registries.
	 */
	public function set_up() {
		parent::set_up();
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset so each test registers from scratch.
		$GLOBALS['wp_styles']  = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset so each test registers from scratch.
	}

	/**
	 * Drop the registries the test filled.
	 */
	public function tear_down() {
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset so each test registers from scratch.
		$GLOBALS['wp_styles']  = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset so each test registers from scratch.
		parent::tear_down();
	}

	/**
	 * The font stylesheet prints with the provider URL as set, with no version added.
	 */
	public function test_prints_font_stylesheet() {
		self::set_settings( [ 'font_import_url' => 'https://fonts.googleapis.com/css2?family=Inter&display=swap' ] );

		$output = get_echo( [ Lite_Site::class, 'print_font_stylesheet' ] );

		$this->assertStringContainsString( "id='newspack-lite-site-fonts-css'", $output );
		$this->assertStringContainsString( "href='https://fonts.googleapis.com/css2?family=Inter&#038;display=swap'", $output );
		$this->assertStringNotContainsString( 'ver=', $output );
	}

	/**
	 * Nothing prints without a font import URL.
	 */
	public function test_prints_no_font_stylesheet_when_unset() {
		$this->assertSame( '', get_echo( [ Lite_Site::class, 'print_font_stylesheet' ] ) );
	}

	/**
	 * The GA4 loader prints async, after the config that queues the Measurement ID.
	 */
	public function test_prints_analytics_tag() {
		self::set_settings( [ 'ga4_measurement_id' => 'G-TEST123' ] );

		$output = get_echo( [ Lite_Site::class, 'print_analytics_tag' ] );

		$config = strpos( $output, 'gtag(\'config\', "G-TEST123");' );
		$loader = strpos( $output, 'src="https://www.googletagmanager.com/gtag/js?id=G-TEST123"' );

		$this->assertNotFalse( $config );
		$this->assertNotFalse( $loader );
		$this->assertLessThan( $loader, $config );
		$this->assertMatchesRegularExpression( '/<script async[^>]+id="newspack-lite-site-gtag-js"/', $output );
	}

	/**
	 * A Measurement ID with quotes can't break out of the script or its URL.
	 */
	public function test_encodes_measurement_id() {
		self::set_settings( [ 'ga4_measurement_id' => 'G-1\'"<x' ] );

		$output = get_echo( [ Lite_Site::class, 'print_analytics_tag' ] );

		$this->assertStringContainsString( 'gtag/js?id=G-1%27%22%3Cx', $output );
		$this->assertStringContainsString( 'gtag(\'config\', "G-1\'\\"<x");', $output );
	}

	/**
	 * Nothing prints without a Measurement ID.
	 */
	public function test_prints_no_analytics_tag_when_unset() {
		$this->assertSame( '', get_echo( [ Lite_Site::class, 'print_analytics_tag' ] ) );
	}

	/**
	 * Lite pages print only their own assets, never what the site enqueued.
	 */
	public function test_prints_only_lite_assets() {
		self::set_settings(
			[
				'font_import_url'    => 'https://fonts.googleapis.com/css2?family=Inter',
				'ga4_measurement_id' => 'G-TEST123',
			]
		);
		wp_enqueue_script( 'site-script', 'https://example.test/site.js', [], '1.0', false );
		wp_enqueue_style( 'site-style', 'https://example.test/site.css', [], '1.0' );

		$output = get_echo( [ Lite_Site::class, 'print_font_stylesheet' ] ) . get_echo( [ Lite_Site::class, 'print_analytics_tag' ] );

		$this->assertStringNotContainsString( 'example.test', $output );
	}

	/**
	 * Printing the lite assets runs none of the site's print callbacks, which could echo markup into the head.
	 */
	public function test_runs_no_site_print_callbacks() {
		self::set_settings(
			[
				'font_import_url'    => 'https://fonts.googleapis.com/css2?family=Inter',
				'ga4_measurement_id' => 'G-TEST123',
			]
		);
		$echo_sentinel = function () {
			echo '<script src="https://example.test/injected.js"></script>';
		};
		add_action( 'wp_print_scripts', $echo_sentinel );
		add_action( 'wp_print_styles', $echo_sentinel );

		$output = get_echo( [ Lite_Site::class, 'print_font_stylesheet' ] ) . get_echo( [ Lite_Site::class, 'print_analytics_tag' ] );

		$this->assertStringNotContainsString( 'injected.js', $output );
	}

	/**
	 * The shared CSS prints as one inline style. The liveblog CSS prints
	 * only on a liveblog, after it.
	 */
	public function test_prints_styles_inline() {
		$output = get_echo( [ Lite_Site::class, 'print_styles' ] );

		$this->assertSame( 1, substr_count( $output, '<style' ), 'One style element should print.' );
		$this->assertMatchesRegularExpression( "/<style id=[\"\']newspack-lite-site-page-inline-css[\"\']>.*ul\\.post-list/s", $output );
		$this->assertStringNotContainsString( '.liveblog-status', $output );

		$output = get_echo( [ Lite_Site::class, 'print_styles' ], [ true ] );

		$this->assertMatchesRegularExpression( "/ul\\.post-list.*<style id=[\"\']newspack-lite-site-liveblog-inline-css[\"\']>.*\\.liveblog-status/s", $output );
	}

	/**
	 * CSS that developers add through the style actions prints inside the
	 * style it belongs to.
	 */
	public function test_prints_developer_css_inside_the_styles() {
		add_action(
			'newspack_lite_site_styles',
			function () {
				echo '.from-the-shared-action { color: red; }';
			}
		);
		add_action(
			'newspack_lite_site_liveblog_styles',
			function () {
				echo '.from-the-liveblog-action { color: red; }';
			}
		);

		$output = get_echo( [ Lite_Site::class, 'print_styles' ], [ true ] );

		$this->assertMatchesRegularExpression( "/<style id=[\"\']newspack-lite-site-page-inline-css[\"\']>[^<]*\\.from-the-shared-action[^<]*<\\/style>/", $output );
		$this->assertMatchesRegularExpression( "/<style id=[\"\']newspack-lite-site-liveblog-inline-css[\"\']>[^<]*\\.from-the-liveblog-action[^<]*<\\/style>/", $output );
	}

	/**
	 * A lite page rendered inside another prints its own styles, built from
	 * the settings at the time, not the outer page's.
	 */
	public function test_prints_styles_again_for_a_nested_page() {
		self::set_settings( [ 'primary_color' => '#2255aa' ] );
		$outer = get_echo( [ Lite_Site::class, 'print_styles' ], [ true ] );

		self::set_settings( [ 'primary_color' => '#aa0000' ] );
		$inner = get_echo( [ Lite_Site::class, 'print_styles' ], [ true ] );

		$this->assertStringContainsString( '#2255aa', $outer );
		$this->assertStringContainsString( '#aa0000', $inner );
		$this->assertStringNotContainsString( '#2255aa', $inner );
	}

	/**
	 * The single page's script prints inline, once per call.
	 */
	public function test_prints_single_script_inline() {
		$output = get_echo( [ Lite_Site::class, 'print_single_script' ] );

		$this->assertMatchesRegularExpression( '/<script id="newspack-lite-site-single-js-after">.*liteImageLoaderReady.*lite-table-scroll.*<\/script>/s', $output );
		$this->assertStringNotContainsString( ' src=', $output );
		$this->assertSame( 1, substr_count( get_echo( [ Lite_Site::class, 'print_single_script' ] ), 'liteImageLoaderReady = true' ) );
	}

	/**
	 * Printing the styles and script runs none of the site's print callbacks
	 * and prints nothing the site enqueued.
	 */
	public function test_styles_and_script_print_only_their_own() {
		$echo_sentinel = function () {
			echo '<script src="https://example.test/injected.js"></script>';
		};
		add_action( 'wp_print_scripts', $echo_sentinel );
		add_action( 'wp_print_styles', $echo_sentinel );
		wp_enqueue_script( 'site-script', 'https://example.test/site.js', [], '1.0', false );
		wp_enqueue_style( 'site-style', 'https://example.test/site.css', [], '1.0' );

		$output = get_echo( [ Lite_Site::class, 'print_styles' ], [ true ] ) . get_echo( [ Lite_Site::class, 'print_single_script' ] );

		$this->assertStringNotContainsString( 'example.test', $output );
	}
}
