<?php
/**
 * Tests for keeping a lite page's internal links on the Lite Site.
 *
 * @package newspack-lite-site
 */

use Newspack_Lite_Site\Lite_Site;

/**
 * A reader is on a lite page because the full site is more than their
 * connection can take, so a link that has a lite page points at it. These
 * cover that, and the links deliberately left alone, which matter more: a
 * lite address that answers "Page not found" is worse than the heavy page.
 */
class Test_Lite_Site_Internal_Links extends Lite_Site_TestCase {

	/**
	 * Give the site pretty permalinks, so a slug is a lite path.
	 */
	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
	}

	/**
	 * Clean the content of a link to a URL.
	 *
	 * @param string $url The href.
	 * @return string The cleaned content.
	 */
	private function link_to( $url ) {
		return Lite_Site::clean_content( '<p><a href="' . $url . '">Read this</a></p>' );
	}

	/**
	 * A link to a post that has a lite page points at it.
	 */
	public function test_a_link_to_a_post_points_at_its_lite_page() {
		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$content = $this->link_to( get_permalink( $post_id ) );

		$this->assertStringContainsString( esc_url( Lite_Site::get_lite_page_url( get_post( $post_id ) ) ), $content, 'The link should point at the lite page.' );
		$this->assertStringNotContainsString( 'href="' . esc_url( get_permalink( $post_id ) ) . '"', $content, 'The link should not point at the full site.' );
	}

	/**
	 * A site-relative link is moved too, since that is how an editor often
	 * writes one.
	 */
	public function test_a_relative_link_points_at_the_lite_page() {
		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$path    = wp_parse_url( get_permalink( $post_id ), PHP_URL_PATH );

		$content = $this->link_to( $path );

		$this->assertStringContainsString( esc_url( Lite_Site::get_lite_page_url( get_post( $post_id ) ) ), $content, 'A relative link should point at the lite page.' );
	}

	/**
	 * A query string rides along, since the lite page may read it.
	 */
	public function test_a_query_string_survives() {
		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$content = $this->link_to( get_permalink( $post_id ) . '?utm_source=lite' );

		$this->assertStringContainsString( 'utm_source=lite', $content, 'The query should survive.' );
		$this->assertStringContainsString( esc_url( Lite_Site::get_lite_page_url( get_post( $post_id ) ) ), $content, 'The link should still move.' );
	}

	/**
	 * A link into part of a page is left alone, because a lite page keeps no
	 * anchor targets: moving it would land the reader at the top instead of
	 * the place the link named.
	 */
	public function test_a_link_with_a_fragment_is_left_alone() {
		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$href    = get_permalink( $post_id ) . '#section-two';

		$content = $this->link_to( $href );

		$this->assertStringContainsString( 'href="' . esc_url( $href ) . '"', $content, 'A link to part of a page should not move.' );
	}

	/**
	 * Another port on the same host can serve something else, so a link
	 * naming one is left alone.
	 */
	public function test_a_link_on_another_port_is_left_alone() {
		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$href    = str_replace( '://', '://', preg_replace( '#^(https?://[^/]+)#', '$1:8443', get_permalink( $post_id ) ) );

		$content = $this->link_to( $href );

		$this->assertStringNotContainsString( '/lite/', $content, 'A link on another port should not move.' );
	}

	/**
	 * An address that is not the web is never a post.
	 */
	public function test_a_link_that_is_not_http_is_left_alone() {
		$content = Lite_Site::clean_content( '<p><a href="mailto:newsroom@example.org">Email us</a></p>' );

		$this->assertStringContainsString( 'href="mailto:newsroom@example.org"', $content, 'A mailto link should not move.' );
	}

	/**
	 * On an installation in a subdirectory, a path outside that directory
	 * belongs to something else on the host, and the boundary is a slash:
	 * `/newsletter` is not inside `/news`.
	 */
	public function test_a_path_outside_a_subdirectory_install_is_left_alone() {
		$home = static function () {
			return 'http://example.org/news';
		};
		add_filter( 'home_url', $home, 99 );

		$outside  = self::invoke_private( Lite_Site::class, 'strip_home_path', [ '/story/' ] );
		$lookalike = self::invoke_private( Lite_Site::class, 'strip_home_path', [ '/newsletter/signup/' ] );
		$inside   = self::invoke_private( Lite_Site::class, 'strip_home_path', [ '/news/story/' ] );

		remove_filter( 'home_url', $home, 99 );

		$this->assertNull( $outside, 'A path outside the install should be refused.' );
		$this->assertNull( $lookalike, 'A directory that merely starts the same should be refused.' );
		$this->assertSame( '/story/', $inside, 'A path inside the install should be made relative to it.' );
	}


	/**
	 * A link to another site is untouched.
	 */
	public function test_an_external_link_is_left_alone() {
		$content = $this->link_to( 'https://example.org/story/' );

		$this->assertStringContainsString( 'href="https://example.org/story/"', $content, 'An external link should not move.' );
	}

	/**
	 * A link to something with no lite page is left alone, rather than
	 * pointed at an address that would answer "Page not found".
	 */
	public function test_a_link_with_no_lite_page_is_left_alone() {
		$content = $this->link_to( home_url( '/no-such-thing/' ) );

		$this->assertStringContainsString( 'href="' . esc_url( home_url( '/no-such-thing/' ) ) . '"', $content, 'A link with no lite page should not move.' );
	}

	/**
	 * A page is served here too, so its link moves as a post's does.
	 */
	public function test_a_link_to_a_page_points_at_its_lite_page() {
		$page_id = self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
			]
		);

		$content = $this->link_to( get_permalink( $page_id ) );

		$this->assertStringContainsString( esc_url( Lite_Site::get_lite_page_url( get_post( $page_id ) ) ), $content, 'A page has a lite page, so its link should move.' );
	}

	/**
	 * A post type this plugin does not serve keeps its link, since there is
	 * no lite page at the other end.
	 */
	public function test_a_link_to_an_unsupported_post_type_is_left_alone() {
		register_post_type(
			'nls_unsupported',
			[
				'public'      => true,
				'rewrite'     => [ 'slug' => 'unsupported' ],
				'has_archive' => false,
			]
		);
		$this->set_permalink_structure( '/%postname%/' );

		$post_id = self::factory()->post->create(
			[
				'post_type'   => 'nls_unsupported',
				'post_status' => 'publish',
			]
		);

		$content = $this->link_to( get_permalink( $post_id ) );

		unregister_post_type( 'nls_unsupported' );

		$this->assertStringNotContainsString( '/lite/', $content, 'An unsupported post type should not gain a lite link.' );
	}

	/**
	 * A draft has no lite page, so its link stays put.
	 */
	public function test_a_link_to_a_draft_is_left_alone() {
		$post_id = self::factory()->post->create( [ 'post_status' => 'draft' ] );

		$content = $this->link_to( get_permalink( $post_id ) );

		$this->assertStringNotContainsString( '/lite/', $content, 'A draft should not gain a lite link.' );
	}

	/**
	 * A post the filters exclude has no lite page, so its link stays put.
	 */
	public function test_a_link_to_an_excluded_post_is_left_alone() {
		$category_id = self::factory()->category->create();
		$post_id     = self::factory()->post->create(
			[
				'post_status'   => 'publish',
				'post_category' => [ $category_id ],
			]
		);

		self::set_settings( [ 'excluded_categories' => [ $category_id ] ] );

		$content = $this->link_to( get_permalink( $post_id ) );

		$this->assertStringNotContainsString( '/lite/', $content, 'An excluded post should not gain a lite link.' );
	}

	/**
	 * A password-protected post keeps pointing at the full site, which is the
	 * only place its password can be entered.
	 */
	public function test_a_link_to_a_protected_post_stays_on_the_full_site() {
		$post_id = self::factory()->post->create(
			[
				'post_status'   => 'publish',
				'post_password' => 'hunter2',
			]
		);

		$content = $this->link_to( get_permalink( $post_id ) );

		$this->assertStringContainsString( 'href="' . esc_url( get_permalink( $post_id ) ) . '"', $content, 'A protected post should stay on the full site.' );
	}

	/**
	 * A moved link is an internal one, so it gains no external treatment.
	 */
	public function test_a_moved_link_is_not_marked_external() {
		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$content = $this->link_to( get_permalink( $post_id ) );

		$this->assertStringNotContainsString( 'lite-site-external', $content, 'A lite link is not an external link.' );
	}
}
