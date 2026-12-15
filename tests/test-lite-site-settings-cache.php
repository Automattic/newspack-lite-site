<?php
/**
 * Tests that saving settings drops the pages cached under the old ones.
 *
 * @package newspack-lite-site
 */

use Newspack_Lite_Site\Lite_Site;
use Newspack_Lite_Site\Lite_Site_Settings;

/**
 * Covers the page cache across a settings save.
 */
class Test_Lite_Site_Settings_Cache extends Lite_Site_TestCase {

	/**
	 * The request globals from before the test, put back after it.
	 *
	 * @var array
	 */
	private $request_globals;

	/**
	 * The story's post ID.
	 *
	 * @var int
	 */
	private $post_id;

	/**
	 * A published story requested at its lite URL by a plain GET request,
	 * with Lite Site on and a footer of its own, so a render shows which
	 * settings it was made under.
	 */
	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );

		// phpcs:ignore WordPress.Security.NonceVerification, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE -- Saved to restore after the test.
		$this->request_globals = [ $_SERVER, $_GET, $_POST, $_REQUEST, $_COOKIE ];

		$home                      = wp_parse_url( home_url() );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['HTTP_HOST']      = $home['host'];
		$_SERVER['REQUEST_URI']    = '/lite/a-story';
		$_SERVER['QUERY_STRING']   = '';
		$_GET                      = [];
		$_POST                     = [];
		$_REQUEST                  = [];
		$_COOKIE                   = []; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE

		$this->post_id = self::factory()->post->create(
			[
				'post_status'  => 'publish',
				'post_name'    => 'a-story',
				'post_content' => '<!-- wp:paragraph --><p>Story copy.</p><!-- /wp:paragraph -->',
			]
		);
		set_query_var( 'lite_path', 'a-story' );

		self::set_settings( $this->settings( 'Old footer.' ) );

		// The single template exits when its post doesn't resolve, which would
		// end the whole run with a passing status, so fail here instead.
		$this->assertNotNull( Lite_Site::resolve_post( 'a-story' ), 'The story resolves at its lite path.' );
	}

	/**
	 * Put back the request globals the test changed.
	 */
	public function tear_down() {
		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE -- Restores the globals saved in set_up().
		list( $_SERVER, $_GET, $_POST, $_REQUEST, $_COOKIE ) = $this->request_globals;
		parent::tear_down();
	}

	/**
	 * Settings with Lite Site on and a footer, as sanitize_settings() stores them.
	 *
	 * @param string $footer    The footer text.
	 * @param array  $overrides Settings to change before they are sanitized.
	 * @return array Settings to store.
	 */
	private function settings( string $footer, array $overrides = [] ): array {
		return Lite_Site_Settings::sanitize_settings(
			array_merge(
				[
					'enabled'     => true,
					'url_base'    => 'lite',
					'footer_html' => '<p>' . $footer . '</p>',
				],
				$overrides
			)
		);
	}

	/**
	 * The page cached at the story's lite path, or false when none is.
	 *
	 * @return string|false The cached page HTML.
	 */
	private function cached_page() {
		return get_transient( Lite_Site::get_page_cache_key( '/lite/a-story' ) );
	}

	/**
	 * Render the story's lite page and store it in the page cache.
	 *
	 * @return string The page HTML.
	 */
	private function fill_page_cache(): string {
		return Lite_Site::cache_single_page( Lite_Site::get_page_cache_key( '/lite/a-story' ) );
	}

	/**
	 * Saving settings leaves no cached page at a lite path, so the next
	 * reader there is served a page made under the new settings instead of
	 * one made under the old ones.
	 */
	public function test_saving_settings_drops_the_cached_page() {
		$this->fill_page_cache();
		$this->assertStringContainsString( 'Old footer.', (string) $this->cached_page(), 'The page cached before the save has the old footer.' );

		self::set_settings( $this->settings( 'New footer.' ) );

		$this->assertFalse( $this->cached_page(), 'No page is cached at the lite path after the save.' );
	}

	/**
	 * A save through the REST API, as the settings screens make it, drops the
	 * cached pages: the screens never call update_option() themselves.
	 */
	public function test_rest_settings_save_drops_the_cached_page() {
		$this->fill_page_cache();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$request = new WP_REST_Request( 'POST', '/wp/v2/settings' );
		$request->set_param(
			Lite_Site_Settings::OPTION_NAME,
			[
				'enabled'     => true,
				'url_base'    => 'lite',
				'footer_html' => '<p>New footer.</p>',
			]
		);
		$response = rest_do_request( $request );
		self::reset_settings_cache();

		$this->assertSame( 200, $response->get_status(), 'The settings save succeeds.' );
		$this->assertSame( '<p>New footer.</p>', get_option( Lite_Site_Settings::OPTION_NAME )['footer_html'], 'The save stored the new footer.' );
		$this->assertFalse( $this->cached_page(), 'No page is cached at the lite path after the save.' );
	}

	/**
	 * The page the next reader is served after a settings save is made under
	 * the new settings.
	 */
	public function test_page_rendered_after_saving_settings_has_the_new_settings() {
		$this->fill_page_cache();

		self::set_settings( $this->settings( 'New footer.' ) );
		$page = $this->fill_page_cache();

		$this->assertStringContainsString( 'New footer.', $page, 'The page has the new footer.' );
		$this->assertStringNotContainsString( 'Old footer.', $page, 'The page does not have the old footer.' );
		$this->assertStringContainsString( 'New footer.', (string) $this->cached_page(), 'The page cached after the save has the new footer.' );
	}

	/**
	 * Settings saved with nothing changed keep the cached pages, since a save
	 * that renders the same pages has no reason to drop them.
	 */
	public function test_saving_unchanged_settings_keeps_the_cached_page() {
		$this->fill_page_cache();

		self::set_settings( $this->settings( 'Old footer.' ) );

		$this->assertStringContainsString( 'Old footer.', (string) $this->cached_page(), 'The cached page is still served.' );
	}

	/**
	 * Settings put back to a value they held before do not bring back the
	 * pages cached under them.
	 *
	 * A page cached at a lite path is cleared at the key in use when the post
	 * is saved. Were an earlier value of the settings to bring back the keys
	 * used under it, the page cached there would be served again, and an
	 * article withdrawn in between would be public once more: turn Lite Site
	 * off, move the article to drafts, turn Lite Site back on.
	 */
	public function test_restoring_settings_does_not_republish_a_withdrawn_article() {
		$this->fill_page_cache();
		$this->assertStringContainsString( 'Story copy.', (string) $this->cached_page(), 'The published article is cached.' );

		self::set_settings( $this->settings( 'Old footer.', [ 'enabled' => false ] ) );
		wp_update_post(
			[
				'ID'          => $this->post_id,
				'post_status' => 'draft',
			]
		);
		self::set_settings( $this->settings( 'Old footer.' ) );

		$this->assertFalse( $this->cached_page(), 'The withdrawn article is not cached at its lite path.' );
	}

	/**
	 * Settings put back to a value they held before do not bring back the
	 * copy an article carried before it was corrected.
	 */
	public function test_restoring_settings_does_not_bring_back_corrected_copy() {
		$this->fill_page_cache();

		self::set_settings( $this->settings( 'Old footer.', [ 'enabled' => false ] ) );
		wp_update_post(
			[
				'ID'           => $this->post_id,
				'post_content' => '<!-- wp:paragraph --><p>Corrected copy.</p><!-- /wp:paragraph -->',
			]
		);
		self::set_settings( $this->settings( 'Old footer.' ) );

		$this->assertFalse( $this->cached_page(), 'The page cached before the correction is not served.' );
	}

	/**
	 * A save that changes a single setting is enough to drop the cached
	 * pages, whichever setting it is.
	 *
	 * @dataProvider data_changed_settings
	 *
	 * @param string $key   The setting to change.
	 * @param mixed  $value Its new value.
	 */
	public function test_changing_one_setting_drops_the_cached_page( $key, $value ) {
		$this->fill_page_cache();

		$settings         = $this->settings( 'Old footer.' );
		$settings[ $key ] = $value;
		self::set_settings( $settings );

		$this->assertFalse( $this->cached_page(), 'No page is cached at the lite path after the save.' );
	}

	/**
	 * One changed setting per case, across the kinds of value the settings hold.
	 *
	 * @return array[]
	 */
	public function data_changed_settings() {
		return [
			'a switch'   => [ 'external_links_new_tab', false ],
			'a number'   => [ 'posts_per_page', 25 ],
			'a color'    => [ 'primary_color', '#aa0000' ],
			'a list'     => [ 'excluded_categories', [ 7 ] ],
			'stylesheet' => [ 'custom_css', 'body { color: #111; }' ],
			'the suffix' => [ 'url_base', 'text' ],
			'the switch' => [ 'enabled', false ],
		];
	}
}
