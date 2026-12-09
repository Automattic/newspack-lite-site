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
	 * With Load from Google Fonts on, the Body Font's Google Fonts stylesheet prints, with no version added.
	 */
	public function test_prints_google_fonts_stylesheet() {
		self::set_settings(
			[
				'font_body'   => 'Open Sans',
				'font_google' => true,
			]
		);

		$output = get_echo( [ Lite_Site::class, 'print_font_stylesheet' ] );

		$this->assertStringContainsString( "id='newspack-lite-site-fonts-css'", $output );
		$this->assertStringContainsString( "href='https://fonts.googleapis.com/css2?family=Open+Sans&#038;display=swap'", $output );
		$this->assertStringNotContainsString( 'ver=', $output );
	}

	/**
	 * The stylesheet asks for the first family in a Body Font list.
	 */
	public function test_google_fonts_url_uses_the_first_family() {
		self::set_settings(
			[
				'font_body'   => '"Source Serif 4", Georgia, serif',
				'font_google' => true,
			]
		);

		$this->assertSame( 'https://fonts.googleapis.com/css2?family=Source+Serif+4&display=swap', Lite_Site::get_google_fonts_url() );
	}

	/**
	 * A name Google Fonts can't hold, or a generic family, loads nothing.
	 *
	 * @dataProvider data_names_that_load_nothing
	 *
	 * @param string $font_body Body Font setting.
	 */
	public function test_google_fonts_url_refuses_other_names( string $font_body ) {
		self::set_settings(
			[
				'font_body'   => $font_body,
				'font_google' => true,
			]
		);

		$this->assertSame( '', Lite_Site::get_google_fonts_url() );
		$this->assertSame( '', get_echo( [ Lite_Site::class, 'print_font_stylesheet' ] ) );
	}

	/**
	 * Body Font settings that must not reach Google Fonts.
	 *
	 * @return array[]
	 */
	public function data_names_that_load_nothing(): array {
		return [
			'empty'             => [ '' ],
			'generic family'    => [ 'serif' ],
			'query string'      => [ 'Inter&family=Roboto' ],
			'address'           => [ 'https://attacker.example/x.css' ],
			'encoded character' => [ 'Inter%26x' ],
		];
	}

	/**
	 * Nothing prints while Load from Google Fonts is off, even with a Body Font.
	 */
	public function test_prints_no_font_stylesheet_without_google_fonts() {
		self::set_settings( [ 'font_body' => 'Open Sans' ] );

		$this->assertSame( '', get_echo( [ Lite_Site::class, 'print_font_stylesheet' ] ) );
	}

	/**
	 * Nothing prints with no font settings.
	 */
	public function test_prints_no_font_stylesheet_when_unset() {
		$this->assertSame( '', get_echo( [ Lite_Site::class, 'print_font_stylesheet' ] ) );
	}

	/**
	 * A font stylesheet address saved before the field was removed is never loaded.
	 */
	public function test_ignores_a_saved_font_address() {
		self::set_settings( [ 'font_import_url' => 'https://attacker.example/x.css' ] );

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
				'font_body'          => 'Inter',
				'font_google'        => true,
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
				'font_body'          => 'Inter',
				'font_google'        => true,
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

		$this->assertMatchesRegularExpression( '/<script id="newspack-lite-site-single-js-after">.*newspackLiteSiteImageLoaderReady.*lite-table-scroll.*<\/script>/s', $output );
		$this->assertStringNotContainsString( ' src=', $output );
		$this->assertSame( 1, substr_count( get_echo( [ Lite_Site::class, 'print_single_script' ] ), 'newspackLiteSiteImageLoaderReady = true' ) );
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
