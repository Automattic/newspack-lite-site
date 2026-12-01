<?php
/**
 * Tests for what the lite single page cache stores.
 *
 * @package newspack-lite-site
 */

use Newspack_Lite_Site\Lite_Site;

/**
 * Covers what cache_single_page() stores in the page cache.
 */
class Test_Lite_Site_Cached_Page extends Lite_Site_TestCase {

	/**
	 * Page cache key for the story's lite URL.
	 *
	 * @var string
	 */
	private $cache_key;

	/**
	 * The request globals from before the test, put back after it.
	 *
	 * @var array
	 */
	private $request_globals;

	/**
	 * A published story with blocks that render differently for signed-in
	 * readers, requested at its lite URL by a plain GET request. Its last
	 * group stays empty unless a test renders into it from the request.
	 */
	public function set_up() {
		parent::set_up();
		// Registered before the permalink flush, so `go_to()` routes a lite
		// address the way a request does instead of a hand-paired state.
		self::register_lite_rewrite_rules();
		$this->set_permalink_structure( '/%postname%/' );

		// phpcs:ignore WordPress.Security.NonceVerification, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE -- Saved to restore after the test.
		$this->request_globals = [ $_SERVER, $_GET, $_POST, $_REQUEST, $_COOKIE ];
		$this->make_request( 'GET', '/lite/a-story' );

		self::factory()->post->create(
			[
				'post_status'  => 'publish',
				'post_name'    => 'a-story',
				'post_content' => '<!-- wp:paragraph --><p>Story copy.</p><!-- /wp:paragraph -->'
					. '<!-- wp:group {"className":"members-only"} --><div class="wp-block-group members-only"><!-- wp:paragraph --><p>Members-only copy.</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
					. '<!-- wp:group {"className":"signed-out-only"} --><div class="wp-block-group signed-out-only"><!-- wp:paragraph --><p>Subscribe prompt.</p><!-- /wp:paragraph --></div><!-- /wp:group -->'
					. '<!-- wp:group {"className":"from-request"} --><div class="wp-block-group from-request"></div><!-- /wp:group -->',
			]
		);

		set_query_var( 'lite_path', 'a-story' );
		$this->cache_key = Lite_Site::get_page_cache_key( '/lite/a-story' );

		// The single template exits when its post doesn't resolve, which would
		// end the whole run with a passing status, so fail here instead.
		$this->assertNotNull( Lite_Site::resolve_post( 'a-story' ), 'The story resolves at its lite path.' );

		add_filter( 'render_block', [ __CLASS__, 'render_block_per_reader' ], 10, 2 );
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
	 * Set the request globals as PHP and WordPress fill them for a request.
	 *
	 * @param string $method  Request method.
	 * @param string $url     URL requested, with any query string. A path alone is requested at the site's address.
	 * @param array  $fields  Form fields in the request body.
	 * @param array  $cookies Cookies the request carries.
	 */
	private function make_request( $method, $url, array $fields = [], array $cookies = [] ) {
		$url   = wp_parse_url( $url );
		$query = $url['query'] ?? '';
		$host  = isset( $url['host'] ) ? $url : wp_parse_url( home_url() );

		$_SERVER['REQUEST_METHOD'] = $method;
		$_SERVER['HTTP_HOST']      = $host['host'] . ( isset( $host['port'] ) ? ':' . $host['port'] : '' );
		$_SERVER['REQUEST_URI']    = $url['path'] . ( '' !== $query ? '?' . $query : '' );
		$_SERVER['QUERY_STRING']   = $query;

		parse_str( $query, $params );
		$_GET     = $params;
		$_POST    = $fields;
		$_REQUEST = array_merge( $params, $fields ); // As wp_magic_quotes() rebuilds it.
		$_COOKIE  = $cookies; // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE
	}

	/**
	 * Render the story's from-request group with a callback, standing in for
	 * a block whose output depends on the request.
	 *
	 * @param callable $render Returns the group's markup for the current request.
	 */
	private function render_from_request( callable $render ) {
		add_filter(
			'render_block',
			function ( $block_content, $block ) use ( $render ) {
				return 'from-request' === ( $block['attrs']['className'] ?? '' ) ? $render() : $block_content;
			},
			10,
			2
		);
	}

	/**
	 * Stands in for Newspack's block visibility rules, which decide each
	 * block for the current user: one group shows only to signed-in readers,
	 * the other only to signed-out ones.
	 *
	 * @param string $block_content Rendered block.
	 * @param array  $block         Parsed block.
	 * @return string
	 */
	public static function render_block_per_reader( $block_content, $block ) {
		switch ( $block['attrs']['className'] ?? '' ) {
			case 'members-only':
				return is_user_logged_in() ? $block_content : '';
			case 'signed-out-only':
				return is_user_logged_in() ? '' : $block_content;
			default:
				return $block_content;
		}
	}

	/**
	 * A reader signed in without a session cookie, which the request check
	 * can't see, fills the cache with the page a signed-out visitor gets, so
	 * every later reader is served the same copy whoever came first.
	 */
	public function test_cached_page_is_the_same_whoever_fills_it() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		Lite_Site::cache_single_page( $this->cache_key );
		$filled_by_member = get_transient( $this->cache_key );

		wp_set_current_user( 0 );
		Lite_Site::cache_single_page( $this->cache_key );
		$filled_by_visitor = get_transient( $this->cache_key );

		$this->assertStringContainsString( 'Subscribe prompt.', $filled_by_visitor, 'A signed-out visitor gets the blocks shown to signed-out readers.' );
		$this->assertStringNotContainsString( 'Members-only copy.', $filled_by_visitor, 'A signed-out visitor does not get the blocks shown only to members.' );
		$this->assertSame( $filled_by_visitor, $filled_by_member, 'A member fills the cache with the page a signed-out visitor gets.' );
	}

	/**
	 * A signed-in reader whose visit doesn't fill the cache still gets the
	 * page a signed-out visitor sees, so signing in never changes a lite page.
	 */
	public function test_signed_in_reader_whose_visit_does_not_fill_still_gets_the_signed_out_page() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->make_request( 'GET', '/lite/a-story', [], [ 'wordpress_logged_in_0123456789abcdef' => '1' ] );

		$page = Lite_Site::cache_single_page( $this->cache_key );

		$this->assertFalse( get_transient( $this->cache_key ), 'The session cookie keeps this visit from filling the cache.' );
		$this->assertStringContainsString( 'Subscribe prompt.', $page, 'The member gets the blocks shown to signed-out readers.' );
		$this->assertStringNotContainsString( 'Members-only copy.', $page, 'The member does not get the blocks shown only to members.' );
	}

	/**
	 * The rest of the request runs for the reader who made it, not as the
	 * signed-out reader the page was rendered for.
	 */
	public function test_restores_the_signed_in_reader_after_rendering() {
		$member_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $member_id );

		Lite_Site::cache_single_page( $this->cache_key );

		$this->assertSame( $member_id, get_current_user_id(), 'The member is the current user again.' );
	}

	/**
	 * A caller that recovers from a failed render carries on as the reader
	 * who made the request.
	 */
	public function test_restores_the_signed_in_reader_when_rendering_fails() {
		$member_id    = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$render_error = new RuntimeException( 'The render failed.' );
		add_action(
			'newspack_lite_site_single_after_footer',
			function () use ( $render_error ) {
				throw $render_error;
			}
		);
		wp_set_current_user( $member_id );

		$caught_error = null;
		try {
			Lite_Site::cache_single_page( $this->cache_key );
		} catch ( RuntimeException $error ) {
			$caught_error = $error;
		}

		$this->assertSame( $render_error, $caught_error, 'The render error reaches the caller.' );
		$this->assertSame( $member_id, get_current_user_id(), 'The member is the current user again.' );
	}

	/**
	 * A request that sends text a block prints, in its query string, posted
	 * fields or host, is served that page but doesn't fill the cache: the
	 * cache key leaves all of them out, so readers who never sent the text
	 * would get it too.
	 *
	 * @dataProvider data_requests_sending_text
	 *
	 * @param string $method    Request method.
	 * @param string $url       URL requested.
	 * @param array  $fields    Form fields in the request body.
	 * @param string $sent_text What the request sent, as the visitor's page shows it.
	 */
	public function test_request_sending_text_a_block_prints_does_not_fill_the_cache( $method, $url, $fields, $sent_text ) {
		// Stands in for a block that prints a parameter and one that links
		// to the URL as requested.
		$this->render_from_request(
			function () {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$note = isset( $_REQUEST['note'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['note'] ) ) : '';
				$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
				$path = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
				return '<p>' . esc_html( $note ) . '</p><p><a href="' . esc_url( 'http://' . $host . $path ) . '">Back</a></p>';
			}
		);
		$this->make_request( $method, $url, $fields );

		$page = Lite_Site::cache_single_page( $this->cache_key );

		$this->assertStringContainsString( $sent_text, $page, 'The visitor is served the page their request asked for.' );
		$this->assertFalse( get_transient( $this->cache_key ), 'The page is not stored for later readers.' );
	}

	/**
	 * Requests sending text that blocks on the page can print.
	 *
	 * @return array[]
	 */
	public function data_requests_sending_text() {
		return [
			'query string'                    => [ 'GET', '/lite/a-story?note=A+note+from+the+visitor.', [], 'A note from the visitor.' ],
			'query string with no parameters' => [ 'GET', '/lite/a-story?=A+note+from+the+visitor.', [], '?=A+note+from+the+visitor.' ],
			'form post'                       => [ 'POST', '/lite/a-story', [ 'note' => 'A note from the visitor.' ], 'A note from the visitor.' ],
			'another host'                    => [ 'GET', 'http://another-host.example.test/lite/a-story', [], 'another-host.example.test' ],
		];
	}

	/**
	 * A request carrying a cookie that keeps full-page caches from storing
	 * its page is served the page rendered for it, but doesn't fill the
	 * cache: a block may have shown that visitor something other readers
	 * shouldn't get.
	 *
	 * @dataProvider data_cache_bypass_cookies
	 *
	 * @param string $cookie Cookie name.
	 */
	public function test_request_with_a_cache_bypass_cookie_does_not_fill_the_cache( $cookie ) {
		$this->render_from_request(
			function () use ( $cookie ) {
				return isset( $_COOKIE[ $cookie ] ) ? '<p>Shown to visitors with the cookie.</p>' : '';
			}
		);
		$this->make_request( 'GET', '/lite/a-story', [], [ $cookie => '1' ] );

		$page = Lite_Site::cache_single_page( $this->cache_key );

		$this->assertStringContainsString( 'Shown to visitors with the cookie.', $page, 'The visitor is served the page rendered for them.' );
		$this->assertFalse( get_transient( $this->cache_key ), 'The page is not stored for later readers.' );
	}

	/**
	 * One cookie for each name prefix Batcache treats as marking a visitor
	 * whose pages can differ, with `wp` followed by both of the separators
	 * WordPress's own cookies use.
	 *
	 * @return array[]
	 */
	public function data_cache_bypass_cookies() {
		return [
			'session'        => [ 'wordpress_logged_in_0123456789abcdef' ],
			'access bypass'  => [ 'wp_access_bypass' ],
			'user settings'  => [ 'wp-settings-1' ],
			'comment author' => [ 'comment_author_0123456789abcdef' ],
		];
	}

	/**
	 * A page with no cache key, as for a request WordPress routed no path
	 * for, is served but not stored: every such request would share the
	 * empty key.
	 */
	public function test_page_without_a_cache_key_is_served_but_not_stored() {
		$page = Lite_Site::cache_single_page( '' );

		$this->assertStringContainsString( 'Story copy.', $page, 'The visitor is served the page.' );
		$this->assertFalse( get_transient( '' ), 'Nothing is stored under the empty key.' );
	}

	/**
	 * A plain request still fills the cache when it's a HEAD or carries
	 * cookies that don't mark a visitor whose pages can differ, so ordinary
	 * visits keep the cache warm.
	 *
	 * @dataProvider data_plain_requests_that_still_fill_the_cache
	 *
	 * @param string $method  Request method.
	 * @param array  $cookies Cookies the request carries.
	 */
	public function test_head_or_an_unrelated_cookie_still_fills_the_cache( $method, $cookies ) {
		$this->make_request( $method, '/lite/a-story', [], $cookies );

		$page = Lite_Site::cache_single_page( $this->cache_key );

		$this->assertSame( $page, get_transient( $this->cache_key ), 'The page is stored for later readers.' );
	}

	/**
	 * Requests that only differ from a plain GET in ways that can't shape
	 * the page.
	 *
	 * @return array[]
	 */
	public function data_plain_requests_that_still_fill_the_cache() {
		return [
			'HEAD'              => [ 'HEAD', [] ],
			'login test cookie' => [ 'GET', [ 'wordpress_test_cookie' => 'WP Cookie check' ] ],
			'analytics cookie'  => [ 'GET', [ '_ga' => 'GA1.1.123.456' ] ],
		];
	}

	/**
	 * A query string the server's rewrite adds, with none in the URL the
	 * visitor requested, fills the cache: it carries nothing the path
	 * doesn't.
	 */
	public function test_query_string_a_server_rewrite_adds_fills_the_cache() {
		$this->make_request( 'GET', '/lite/a-story' );
		$rewrite_params          = [ 'q' => '/lite/a-story' ];
		$_SERVER['QUERY_STRING'] = 'q=/lite/a-story&';
		$_GET                    = $rewrite_params;
		$_REQUEST                = $rewrite_params;

		$page = Lite_Site::cache_single_page( $this->cache_key );

		$this->assertSame( $page, get_transient( $this->cache_key ), 'The page is stored for later readers.' );
	}

	/**
	 * A browser's request to the site's address fills the cache however the
	 * address is written: browsers send the host in lowercase, with the port
	 * only when it isn't the scheme's default.
	 *
	 * @dataProvider data_site_addresses_browsers_send_differently
	 *
	 * @param string $site_address The site address as stored.
	 * @param string $url          URL a browser requests for the story.
	 */
	public function test_request_to_the_site_address_fills_the_cache( $site_address, $url ) {
		add_filter(
			'pre_option_home',
			function () use ( $site_address ) {
				return $site_address;
			}
		);
		// The single template exits when its post doesn't resolve, which would
		// end the whole run with a passing status, so fail here instead.
		$this->assertNotNull( Lite_Site::resolve_post( 'a-story' ), 'The story resolves at the site address.' );
		$this->make_request( 'GET', $url );

		$page = Lite_Site::cache_single_page( $this->cache_key );

		$this->assertSame( $page, get_transient( $this->cache_key ), 'The page is stored for later readers.' );
	}

	/**
	 * Site addresses a browser's Host header doesn't spell the same way.
	 *
	 * @return array[]
	 */
	public function data_site_addresses_browsers_send_differently() {
		return [
			'capitals and a port'      => [ 'http://Lite-Site.example.test:8080', 'http://lite-site.example.test:8080/lite/a-story' ],
			'default port spelled out' => [ 'https://lite-site.example.test:443', 'https://lite-site.example.test/lite/a-story' ],
		];
	}

	/**
	 * A page stored before a restriction appeared is not served after it.
	 * Nothing clears that page when a restriction starts applying, so
	 * refusing it on the way out is what keeps it from being served.
	 */
	public function test_a_stored_page_is_refused_once_the_post_carries_a_restriction() {
		$this->go_to( '/lite/a-story' );
		set_transient( $this->cache_key, 'STORED BEFORE THE RESTRICTION', 15 * MINUTE_IN_SECONDS );

		$this->assertSame(
			'STORED BEFORE THE RESTRICTION',
			$this->invoke_private( '\Newspack_Lite_Site\Lite_Site', 'stored_page_to_serve', [ $this->cache_key ] ),
			'A stored page is served while nothing restricts the post.'
		);

		add_filter( 'newspack_post_has_restrictions', '__return_true' );

		$this->assertNull(
			$this->invoke_private( '\Newspack_Lite_Site\Lite_Site', 'stored_page_to_serve', [ $this->cache_key ] ),
			'The same stored page is refused once the post carries a restriction, which is told apart from there being none.'
		);
		$this->assertNotFalse( get_transient( $this->cache_key ), 'The refusal is on the way out: the stored page is still there.' );
	}

	/**
	 * A stored copy is not served for a restricted post, even when the request
	 * overrides `lite_path` from the query string. That var is public, so it
	 * can name a different post than the one the cache key is built from, and
	 * the decision has to follow the key.
	 */
	public function test_a_query_string_cannot_win_a_cached_page_for_a_restricted_post() {
		set_transient( $this->cache_key, 'STORED BEFORE THE RESTRICTION', 15 * MINUTE_IN_SECONDS );

		add_filter( 'newspack_post_has_restrictions', '__return_true' );

		// Routed for real, so WordPress fills the routed path and `lite_path`
		// from one input and the query string cannot be paired by hand.
		$this->go_to( '/lite/a-story?lite_path=no-such-story' );

		$this->assertFalse(
			$this->invoke_private( '\Newspack_Lite_Site\Lite_Site', 'cached_page_may_be_served' ),
			'A stored page is not served when the routed path belongs to a restricted post.'
		);
	}

	/**
	 * A routed path the post cannot be named from refuses a stored page.
	 *
	 * A rewrite rule matches the decoded path while `$wp->request` keeps the
	 * path as received, so a percent-encoded base routes a lite article whose
	 * routed path does not carry the base. The cache key is still built from
	 * that path, so reading "no post" as "nothing to restrict" would serve a
	 * page stored before the restriction appeared.
	 */
	public function test_a_routed_path_without_the_lite_base_refuses_a_stored_page() {
		add_filter( 'newspack_post_has_restrictions', '__return_true' );

		$this->go_to( '/%6Cite/a-story' );

		$this->assertSame( 'a-story', get_query_var( 'lite_path' ), 'The encoded address still routes the article.' );
		$this->assertFalse(
			$this->invoke_private( '\Newspack_Lite_Site\Lite_Site', 'cached_page_may_be_served' ),
			'A routed path that does not carry the base cannot name its post, so a stored page is refused.'
		);
		$this->assertFalse(
			$this->invoke_private( '\Newspack_Lite_Site\Lite_Site', 'can_fill_page_cache' ),
			'The same request does not fill the cache either.'
		);
	}

	/**
	 * An ordinary miss is told apart from a refusal.
	 *
	 * Answering null for a miss as well would leave the suite green while
	 * every freshly rendered article got no-store headers, which is the
	 * opposite of what a Lite Site under load wants.
	 */
	public function test_an_ordinary_miss_is_not_a_refusal() {
		$this->go_to( '/lite/a-story' );
		delete_transient( $this->cache_key );

		$this->assertFalse(
			$this->invoke_private( '\Newspack_Lite_Site\Lite_Site', 'stored_page_to_serve', [ $this->cache_key ] ),
			'No stored page is false, not a refusal.'
		);
	}

	/**
	 * The query vars route a lite article at the site root, where there is no
	 * routed path to name the post from, so a stored page is refused there
	 * too. `resolve_post()` is no guard here: it asks whether this reader is
	 * restricted, while what keeps a page out of the caches is whether the
	 * post carries a restriction for anyone.
	 */
	public function test_the_query_var_route_at_the_root_refuses_a_stored_page() {
		add_filter( 'newspack_post_has_restrictions', '__return_true' );

		$this->go_to( '/?is_lite=single&lite_path=a-story' );

		$this->assertSame( '', (string) $GLOBALS['wp']->request, 'The root address routes with no path.' );
		$this->assertSame( '', Lite_Site::get_request_page_cache_key(), 'It has no cache key either.' );
		$this->assertNull(
			$this->invoke_private( '\Newspack_Lite_Site\Lite_Site', 'stored_page_to_serve', [ '' ] ),
			'The request is refused rather than treated as a miss, so the caches are told not to keep it.'
		);
	}

	/**
	 * The base has to be where the routed path starts, not merely somewhere in
	 * it, or an address that carries it deeper would name a post it is not for.
	 * Reachable rather than theoretical: `is_lite` can come from the query
	 * string, so this address routes a lite article and `null` is what refuses
	 * it.
	 */
	public function test_the_lite_base_has_to_start_the_routed_path() {
		add_filter( 'newspack_post_has_restrictions', '__return_true' );

		$this->go_to( '/not-lite/lite/a-story' );

		$this->assertFalse(
			$this->invoke_private( '\Newspack_Lite_Site\Lite_Site', 'cached_page_may_be_served' ),
			'A path carrying the base deeper in does not name a post.'
		);
	}

	/**
	 * A post carrying a restriction for anyone is rendered fresh every time.
	 * The key is the address alone, so a stored copy would outlive the
	 * restriction being applied or lifted.
	 */
	public function test_a_post_carrying_restrictions_is_never_cached() {
		$this->go_to( '/lite/a-story' );

		$output = Lite_Site::cache_single_page( $this->cache_key );
		$this->assertNotFalse( get_transient( $this->cache_key ), 'A post with no restriction is stored.' );
		$this->assertStringContainsString( 'Story copy.', $output, 'The page renders.' );

		delete_transient( $this->cache_key );
		add_filter( 'newspack_post_has_restrictions', '__return_true' );

		$output = Lite_Site::cache_single_page( $this->cache_key );

		$this->assertStringContainsString( 'Story copy.', $output, 'The page still renders for the reader asking for it.' );
		$this->assertFalse( get_transient( $this->cache_key ), 'Nothing is stored for a post that carries a restriction.' );
	}
}
