<?php
/**
 * Tests for the page a password-protected post gets on a Lite Site.
 *
 * @package newspack-lite-site
 */

use Newspack_Lite_Site\Lite_Site;

/**
 * A lite page is cached and served to every reader, so a protected post's
 * content is never rendered here. These cover the notice that stands in for
 * it, and the cases that still have nothing to say.
 */
class Test_Lite_Site_Protected extends Lite_Site_TestCase {

	/**
	 * Give the site pretty permalinks, so a slug is a lite path.
	 */
	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
	}

	/**
	 * Publish a password-protected post.
	 *
	 * @param array $args Extra post arguments.
	 * @return int The post ID.
	 */
	private function publish_protected( array $args = [] ) {
		return self::factory()->post->create(
			array_merge(
				[
					'post_title'    => 'The council votes tonight',
					'post_content'  => 'The secret content of the post.',
					'post_status'   => 'publish',
					'post_password' => 'hunter2',
				],
				$args
			)
		);
	}

	/**
	 * The lite path for a post.
	 *
	 * @param int $post_id The post ID.
	 * @return string The path resolve_post() receives.
	 */
	private function lite_path( $post_id ) {
		return get_post_field( 'post_name', $post_id );
	}

	/**
	 * A protected post is still refused as a post to render.
	 */
	public function test_a_protected_post_does_not_resolve_for_rendering() {
		$post_id = $this->publish_protected();

		$this->assertNull( Lite_Site::resolve_post( $this->lite_path( $post_id ) ), 'A protected post must not resolve.' );
	}

	/**
	 * The protected post is found for the notice.
	 */
	public function test_a_protected_post_is_found_for_the_notice() {
		$post_id = $this->publish_protected();

		$found = Lite_Site::get_protected_post( $this->lite_path( $post_id ) );

		$this->assertInstanceOf( 'WP_Post', $found, 'The protected post should be found.' );
		$this->assertSame( $post_id, $found->ID, 'The right post should be found.' );
	}

	/**
	 * A post with no password is not one of these.
	 */
	public function test_an_open_post_is_not_treated_as_protected() {
		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$this->assertNull( Lite_Site::get_protected_post( $this->lite_path( $post_id ) ), 'An open post is not protected.' );
	}

	/**
	 * A draft is not announced, protected or not.
	 */
	public function test_an_unpublished_protected_post_is_not_found() {
		$post_id = $this->publish_protected( [ 'post_status' => 'draft' ] );

		$this->assertNull( Lite_Site::get_protected_post( $this->lite_path( $post_id ) ), 'A draft should stay absent.' );
	}

	/**
	 * A protected post the filters exclude stays absent rather than being
	 * announced, so the filters are not a way to learn what exists.
	 */
	public function test_an_excluded_protected_post_is_not_found() {
		$category_id = self::factory()->category->create();
		$post_id     = $this->publish_protected( [ 'post_category' => [ $category_id ] ] );

		self::set_settings( [ 'excluded_categories' => [ $category_id ] ] );

		$this->assertNull( Lite_Site::get_protected_post( $this->lite_path( $post_id ) ), 'An excluded post should stay absent.' );
	}

	/**
	 * A protected post outside the included categories stays absent too.
	 */
	public function test_a_protected_post_outside_the_filters_is_not_found() {
		$included_id = self::factory()->category->create();
		$post_id     = $this->publish_protected();

		self::set_settings( [ 'categories' => [ $included_id ] ] );

		$this->assertNull( Lite_Site::get_protected_post( $this->lite_path( $post_id ) ), 'A post outside the filters should stay absent.' );
	}

	/**
	 * CSS added through the shared style action reaches this page too,
	 * since it styles the header and footer the notice shares with every
	 * other lite page.
	 */
	public function test_the_notice_carries_the_shared_styles() {
		add_action(
			'newspack_lite_site_styles',
			function () {
				echo '.back { letter-spacing: 0.05em; }';
			}
		);

		$post_id        = $this->publish_protected();
		$protected_post = get_post( $post_id );

		ob_start();
		require dirname( __DIR__ ) . '/templates/protected.php';
		$html = ob_get_clean();

		$this->assertStringContainsString( '.back { letter-spacing: 0.05em; }', $html, 'The shared styles should be printed.' );
	}

	/**
	 * The notice names the post and points at the full version, and carries
	 * none of the content it is standing in for.
	 */
	public function test_the_notice_says_why_and_where_to_read_it() {
		$post_id        = $this->publish_protected();
		$protected_post = get_post( $post_id );

		ob_start();
		require dirname( __DIR__ ) . '/templates/protected.php';
		$html = ob_get_clean();

		$this->assertStringContainsString( 'The council votes tonight', $html, 'The notice should name the post.' );
		$this->assertStringContainsString( 'This post is password protected.', $html, 'The notice should say why.' );
		$this->assertStringContainsString( esc_url( get_permalink( $post_id ) ), $html, 'The notice should link to the full version.' );
		$this->assertStringNotContainsString( 'The secret content of the post.', $html, 'The content must not appear.' );
	}
}
