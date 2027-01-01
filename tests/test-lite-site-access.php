<?php
/**
 * Tests for lite site access control: which posts resolve for rendering.
 *
 * @package newspack-lite-site
 */

use Newspack_Lite_Site\Lite_Site;

/**
 * Covers resolve_post() access decisions.
 */
class Test_Lite_Site_Access extends Lite_Site_TestCase {

	/**
	 * Pretty permalinks so url_to_postid() can resolve slugs.
	 */
	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
	}

	/**
	 * A published post resolves.
	 */
	public function test_resolves_published_post() {
		$post = self::factory()->post->create_and_get(
			[
				'post_status' => 'publish',
				'post_name'   => 'public-story',
			]
		);

		$resolved = Lite_Site::resolve_post( 'public-story' );

		$this->assertInstanceOf( WP_Post::class, $resolved, 'A published post resolves.' );
		$this->assertSame( $post->ID, $resolved->ID, 'The resolved post is the requested one.' );
	}

	/**
	 * A password-protected post does not resolve.
	 */
	public function test_does_not_resolve_password_protected_post() {
		self::factory()->post->create(
			[
				'post_status'   => 'publish',
				'post_password' => 'secret',
				'post_name'     => 'locked-story',
			]
		);

		$this->assertNull( Lite_Site::resolve_post( 'locked-story' ), 'A password-protected post does not resolve.' );
	}

	/**
	 * A password-protected post does not resolve even for a reader who has
	 * entered its password, because the rendered lite page is cached for
	 * every reader.
	 */
	public function test_does_not_resolve_password_protected_post_with_valid_cookie() {
		$post = self::factory()->post->create_and_get(
			[
				'post_status'   => 'publish',
				'post_password' => 'secret',
				'post_name'     => 'locked-story',
			]
		);

		require_once ABSPATH . WPINC . '/class-phpass.php';
		$hasher = new PasswordHash( 8, true );

		$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = $hasher->HashPassword( 'secret' ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE -- Simulates a reader who has entered the post's password.

		$password_required = post_password_required( $post );
		$resolved          = Lite_Site::resolve_post( 'locked-story' );

		unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] ); // phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___COOKIE -- Clears the simulated password cookie.

		$this->assertFalse( $password_required, 'The cookie unlocks the post for this reader.' );
		$this->assertNull( $resolved, 'A password-protected post does not resolve for a reader holding its password.' );
	}

	/**
	 * A lite path that isn't a string, which a query string such as
	 * `lite_path[]=x` can supply, resolves to nothing rather than throwing.
	 */
	public function test_does_not_resolve_a_path_that_is_not_a_string() {
		self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_name'   => 'public-story',
			]
		);

		$this->assertNull( Lite_Site::resolve_post( [ 'public-story' ] ), 'An array path does not resolve.' );
	}

	/**
	 * The page cache key ignores the query string, so cache-busting query
	 * strings cannot mint unbounded transients.
	 */
	public function test_page_cache_key_ignores_query_string() {
		$bare = Lite_Site::get_page_cache_key( '/lite/2024/07/01/a-story' );

		$this->assertSame( $bare, Lite_Site::get_page_cache_key( '/lite/2024/07/01/a-story?utm_source=x' ), 'A query string does not change the key.' );
		$this->assertSame( $bare, Lite_Site::get_page_cache_key( '/lite/2024/07/01/a-story/?utm_source=x' ), 'A trailing slash does not change the key.' );
		$this->assertNotSame( $bare, Lite_Site::get_page_cache_key( '/lite/2024/07/01/another-story' ), 'Different paths get different keys.' );
	}

	/**
	 * Answer the reader-specific restriction contract for the given posts.
	 *
	 * @param int[] $post_ids Posts the current reader is kept from.
	 */
	private function restrict_for_reader( array $post_ids ) {
		add_filter(
			'newspack_is_post_restricted',
			static function ( $restricted, $post_id ) use ( $post_ids ) {
				return in_array( (int) $post_id, $post_ids, true ) ? true : $restricted;
			},
			10,
			2
		);
	}

	/**
	 * Answer the per-post restriction contract for the given posts.
	 *
	 * @param int[] $post_ids Posts that carry a restriction for someone.
	 */
	private function carries_restrictions( array $post_ids ) {
		add_filter(
			'newspack_post_has_restrictions',
			static function ( $has, $post_id ) use ( $post_ids ) {
				return in_array( (int) $post_id, $post_ids, true ) ? true : $has;
			},
			10,
			2
		);
	}

	/**
	 * A post the reader is kept from on the full site does not resolve, so
	 * its content is never rendered on a lite page.
	 */
	public function test_does_not_resolve_a_restricted_post() {
		$post = self::factory()->post->create_and_get(
			[
				'post_status' => 'publish',
				'post_name'   => 'members-only-story',
			]
		);

		$this->assertNotNull( Lite_Site::resolve_post( 'members-only-story' ), 'The post resolves while nothing restricts it.' );

		$this->restrict_for_reader( [ $post->ID ] );

		$this->assertNull( Lite_Site::resolve_post( 'members-only-story' ), 'A restricted post does not resolve.' );
	}

	/**
	 * Only the restricted post stops resolving, so answering the contract for
	 * one post does not take the rest of the Lite Site down with it.
	 */
	public function test_resolves_a_post_the_reader_is_not_restricted_from() {
		$restricted = self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_name'   => 'members-only-story',
			]
		);
		self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_name'   => 'open-story',
			]
		);

		$this->restrict_for_reader( [ $restricted ] );

		$this->assertNull( Lite_Site::resolve_post( 'members-only-story' ), 'The restricted post does not resolve.' );
		$this->assertInstanceOf( WP_Post::class, Lite_Site::resolve_post( 'open-story' ), 'An unrestricted post still resolves.' );
	}

	/**
	 * A restricted post is left out of the listing as well, so the lite
	 * archive does not advertise an article the reader cannot open.
	 */
	public function test_archive_leaves_out_a_restricted_post() {
		$restricted = self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_title'  => 'Members only story',
				'post_date'   => '2026-04-02 09:00:00',
			]
		);
		$open       = self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_title'  => 'Open story',
				'post_date'   => '2026-04-01 09:00:00',
			]
		);

		$this->restrict_for_reader( [ $restricted ] );

		$listed = wp_list_pluck( Lite_Site::get_archive_page( 1 )['posts'], 'ID' );

		$this->assertNotContains( $restricted, $listed, 'The restricted post is not listed.' );
		$this->assertContains( $open, $listed, 'The rest of the listing is untouched.' );
	}

	/**
	 * A post carrying a restriction for anyone is never stored in the page
	 * cache, which is keyed by address alone and shared by every reader.
	 */
	public function test_a_post_carrying_restrictions_is_not_page_cacheable() {
		$gated = self::factory()->post->create( [ 'post_status' => 'publish' ] );
		$open  = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$this->carries_restrictions( [ $gated ] );

		$this->assertFalse( Lite_Site::is_post_page_cacheable( $gated ), 'A post that carries a restriction is not cacheable.' );
		$this->assertTrue( Lite_Site::is_post_page_cacheable( $open ), 'A post with no restriction is cacheable.' );
	}
}
