<?php
/**
 * Tests for the order and paging of the lite site listing.
 *
 * @package newspack-lite-site
 */

use Newspack_Lite_Site\Lite_Site;

/**
 * Covers where a sticky post lands in the listing, and the rule that every
 * post the filters allow appears exactly once across the pages.
 */
class Test_Lite_Site_Archive extends Lite_Site_TestCase {

	/**
	 * Turn Lite Site on for every test in this file.
	 */
	public function set_up() {
		parent::set_up();
		self::set_settings( [ 'enabled' => true ] );
	}

	/**
	 * Publish posts a day apart, oldest first, and return their IDs.
	 *
	 * Fixed dates keep the date order of the listing predictable.
	 *
	 * @param int $count How many posts to publish.
	 * @return int[] Post IDs, oldest first.
	 */
	private function publish_posts( int $count ): array {
		$ids = [];

		for ( $i = 0; $i < $count; $i++ ) {
			$ids[] = self::factory()->post->create(
				[
					'post_status' => 'publish',
					'post_title'  => 'Post ' . $i,
					'post_date'   => gmdate( 'Y-m-d H:i:s', strtotime( '-' . ( $count - $i ) . ' days' ) ),
				]
			);
		}

		return $ids;
	}

	/**
	 * Collect the post IDs of one page of the listing.
	 *
	 * @param int $page Page number.
	 * @return int[] Post IDs in the order the page shows them.
	 */
	private function page_ids( int $page ): array {
		return wp_list_pluck( Lite_Site::get_archive_page( $page )['posts'], 'ID' );
	}

	/**
	 * Walk every page and collect the post IDs in listing order.
	 *
	 * @return int[] Post IDs across all pages, in order.
	 */
	private function all_ids(): array {
		$total = Lite_Site::get_archive_page( 1 )['total_pages'];
		$ids   = [];

		for ( $page = 1; $page <= $total; $page++ ) {
			$ids = array_merge( $ids, $this->page_ids( $page ) );
		}

		return $ids;
	}

	/**
	 * A sticky post opens the listing.
	 */
	public function test_sticky_post_leads_the_listing() {
		$ids = $this->publish_posts( 4 );
		update_option( 'sticky_posts', [ $ids[0] ] );

		$this->assertSame( $ids[0], $this->page_ids( 1 )[0] );
	}

	/**
	 * A sticky post is not repeated later on the same page.
	 *
	 * This is the reported symptom: the sticky post held the top slot and the
	 * last slot of the first page at once.
	 */
	public function test_sticky_post_is_not_repeated_on_its_page() {
		$ids = $this->publish_posts( 6 );
		update_option( 'sticky_posts', [ $ids[0] ] );
		self::set_settings( [ 'posts_per_page' => 5 ] );

		$page_one = $this->page_ids( 1 );

		$this->assertCount( 5, $page_one );
		$this->assertSame( 1, count( array_keys( $page_one, $ids[0], true ) ) );
		$this->assertCount( 5, array_unique( $page_one ) );
	}

	/**
	 * A page holds exactly as many posts as the publisher asked for.
	 */
	public function test_every_full_page_holds_the_set_number_of_posts() {
		$ids = $this->publish_posts( 11 );
		update_option( 'sticky_posts', [ $ids[0] ] );
		self::set_settings( [ 'posts_per_page' => 5 ] );

		$this->assertCount( 5, $this->page_ids( 1 ) );
		$this->assertCount( 5, $this->page_ids( 2 ) );
		$this->assertCount( 1, $this->page_ids( 3 ) );
		$this->assertSame( 3, Lite_Site::get_archive_page( 1 )['total_pages'] );
	}

	/**
	 * No post is repeated or skipped between pages.
	 */
	public function test_no_post_is_repeated_or_skipped_across_pages() {
		$ids = $this->publish_posts( 7 );
		update_option( 'sticky_posts', [ $ids[2] ] );
		self::set_settings( [ 'posts_per_page' => 3 ] );

		$seen = $this->all_ids();

		$this->assertCount( 7, $seen );
		$this->assertCount( 7, array_unique( $seen ) );
		$this->assertEqualSets( $ids, $seen );
	}

	/**
	 * Two sticky posts both lead the listing, newest first.
	 */
	public function test_two_sticky_posts_lead_the_listing_newest_first() {
		$ids = $this->publish_posts( 5 );
		update_option( 'sticky_posts', [ $ids[0], $ids[1] ] );
		self::set_settings( [ 'posts_per_page' => 4 ] );

		$page_one = $this->page_ids( 1 );

		$this->assertSame( [ $ids[1], $ids[0] ], array_slice( $page_one, 0, 2 ) );
		$this->assertCount( 4, array_unique( $page_one ) );
	}

	/**
	 * A sticky post in an excluded category is absent from the listing.
	 *
	 * Exclusion wins over sticky, which is what a publisher pulling a post out
	 * of an emergency listing is asking for.
	 */
	public function test_sticky_post_in_an_excluded_category_is_absent() {
		$ids      = $this->publish_posts( 4 );
		$category = self::factory()->category->create();

		wp_set_post_categories( $ids[0], [ $category ] );
		update_option( 'sticky_posts', [ $ids[0] ] );
		self::set_settings( [ 'excluded_categories' => [ $category ] ] );

		$seen = $this->all_ids();

		$this->assertNotContains( $ids[0], $seen );
		$this->assertCount( 3, $seen );
	}

	/**
	 * A sticky post outside an include filter is absent from the listing.
	 */
	public function test_sticky_post_outside_the_included_categories_is_absent() {
		$ids      = $this->publish_posts( 4 );
		$included = self::factory()->category->create();

		wp_set_post_categories( $ids[1], [ $included ] );
		update_option( 'sticky_posts', [ $ids[0] ] );
		self::set_settings( [ 'categories' => [ $included ] ] );

		$seen = $this->all_ids();

		$this->assertSame( [ $ids[1] ], $seen );
	}

	/**
	 * A sticky post is counted once when working out how many pages there are.
	 */
	public function test_sticky_post_does_not_add_a_page() {
		$ids = $this->publish_posts( 6 );
		update_option( 'sticky_posts', [ $ids[0] ] );
		self::set_settings( [ 'posts_per_page' => 3 ] );

		$this->assertSame( 2, Lite_Site::get_archive_page( 1 )['total_pages'] );
	}

	/**
	 * A password-protected post stays out of the listing, sticky or not.
	 */
	public function test_protected_sticky_post_is_absent() {
		$ids = $this->publish_posts( 3 );

		wp_update_post(
			[
				'ID'            => $ids[0],
				'post_password' => 'letmein',
			]
		);
		update_option( 'sticky_posts', [ $ids[0] ] );

		$this->assertNotContains( $ids[0], $this->all_ids() );
	}

	/**
	 * A page past the end of the listing answers an empty page.
	 */
	public function test_page_past_the_end_is_empty() {
		$this->publish_posts( 3 );
		self::set_settings( [ 'posts_per_page' => 3 ] );

		$this->assertSame( [], $this->page_ids( 99 ) );
	}

	/**
	 * A page number long enough to push the offset past a whole number answers
	 * an empty page. The rewrite rule puts no ceiling on the digits, so this
	 * arrives from an ordinary anonymous request.
	 */
	public function test_a_page_number_past_the_offset_limit_is_empty() {
		$ids = $this->publish_posts( 3 );
		update_option( 'sticky_posts', [ $ids[0] ] );
		self::set_settings( [ 'posts_per_page' => 10 ] );

		$page = Lite_Site::get_archive_page( 1000000000000000000 );

		$this->assertSame( [], $page['posts'] );
		$this->assertSame( 1, $page['total_pages'] );
	}

	/**
	 * The reading setting the listing falls back to can hold -1. A page still
	 * holds posts and the page count still divides.
	 */
	public function test_an_unbounded_reading_setting_still_pages() {
		$this->publish_posts( 3 );
		self::set_settings( [ 'enabled' => true ] );
		update_option( 'posts_per_page', -1 );

		$page = Lite_Site::get_archive_page( 1 );

		$this->assertCount( 1, $page['posts'] );
		$this->assertSame( 3, $page['total_pages'] );
	}
}
