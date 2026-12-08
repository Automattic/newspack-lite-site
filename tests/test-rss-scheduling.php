<?php
/**
 * Tests for when an RSS feed's next import is scheduled.
 *
 * @package newspack-lite-site
 */

use Newspack_Lite_Site\Initializer;
use Newspack_Lite_Site\RSS_Importer;

/**
 * Covers the next run time a feed gets when it is added, resumed, or given a
 * new interval. A next run in the past tells an editor the feed is overdue
 * when it is not, and leaves the interval they chose with nothing to show for
 * it, so every path here schedules ahead of the current moment.
 */
class Test_RSS_Scheduling extends Lite_Site_TestCase {

	/**
	 * A safe, routable feed URL.
	 */
	const PUBLIC_FEED = 'http://93.184.216.34/feed.xml';

	/**
	 * Clear the feed registry and any scheduled event between tests.
	 */
	public function tear_down() {
		remove_all_filters( 'pre_schedule_event' );
		wp_clear_scheduled_hook( RSS_Importer::CRON_HOOK, [ RSS_Importer::get_feed_id( self::PUBLIC_FEED ) ] );
		delete_option( RSS_Importer::FEEDS_OPTION_NAME );
		parent::tear_down();
	}

	/**
	 * Store a feed registry directly, bypassing the REST layer.
	 *
	 * @param array $feeds Feeds keyed by feed ID.
	 */
	private function seed_feeds( array $feeds ) {
		update_option( RSS_Importer::FEEDS_OPTION_NAME, [ 'feeds' => $feeds ] );
	}

	/**
	 * Build a feed registry entry.
	 *
	 * @param string $status   Feed status, 'active' or 'paused'.
	 * @param string $interval Import interval key.
	 * @return array The feed entry.
	 */
	private function make_feed( $status = 'active', $interval = 'daily' ) {
		return [
			'feed_url'    => self::PUBLIC_FEED,
			'interval'    => $interval,
			'author_id'   => 1,
			'status'      => $status,
			'last_run'    => null,
			'last_result' => null,
		];
	}

	/**
	 * Send a POST request to the add route as an administrator.
	 *
	 * @param array $params Request parameters.
	 * @return WP_REST_Response The REST response.
	 */
	private function add_feed( array $params = [] ) {
		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin_id );

		$request = new WP_REST_Request( 'POST', '/newspack-lite-site/v1/rss-feeds' );
		$request->set_body_params(
			array_merge(
				[
					'feed_url'  => self::PUBLIC_FEED,
					'interval'  => 'hourly',
					'author_id' => $admin_id,
				],
				$params
			)
		);

		return rest_do_request( $request );
	}

	/**
	 * Send a PATCH request to the update route as an administrator.
	 *
	 * @param string $feed_id Feed ID.
	 * @param array  $params  Request parameters.
	 * @return WP_REST_Response The REST response.
	 */
	private function update_feed( $feed_id, array $params ) {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$request = new WP_REST_Request( 'PATCH', '/newspack-lite-site/v1/rss-feeds/' . $feed_id );
		$request->set_body_params( $params );

		return rest_do_request( $request );
	}

	/**
	 * Send a feed action request as an administrator.
	 *
	 * @param string $feed_id     Feed ID.
	 * @param string $feed_action Action name.
	 * @return WP_REST_Response The REST response.
	 */
	private function feed_action( $feed_id, $feed_action ) {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$request = new WP_REST_Request( 'POST', '/newspack-lite-site/v1/rss-feeds/' . $feed_id . '/action' );
		$request->set_body_params( [ 'action' => $feed_action ] );

		return rest_do_request( $request );
	}

	/**
	 * The seconds in one interval, as the cron schedules report it.
	 *
	 * @param string $interval Interval key.
	 * @return int Seconds.
	 */
	private function interval_seconds( $interval ) {
		$schedules = wp_get_schedules();
		return (int) $schedules[ $interval ]['interval'];
	}

	/**
	 * A feed added as active gets its first run one interval from now.
	 */
	public function test_adding_a_feed_schedules_the_first_run_ahead() {
		$feed_id = RSS_Importer::get_feed_id( self::PUBLIC_FEED );

		$this->add_feed( [ 'interval' => 'hourly' ] );

		$event = wp_get_scheduled_event( RSS_Importer::CRON_HOOK, [ $feed_id ] );

		$this->assertNotFalse( $event, 'A cron event should be scheduled.' );
		$this->assertGreaterThan( time(), $event->timestamp, 'The first run should be ahead of now, not already due.' );
		$this->assertLessThanOrEqual( time() + $this->interval_seconds( 'hourly' ), $event->timestamp, 'The first run should be no more than one interval away.' );
	}

	/**
	 * Resuming a feed through the update route schedules ahead of now.
	 */
	public function test_resuming_through_the_update_route_schedules_ahead() {
		$feed_id = RSS_Importer::get_feed_id( self::PUBLIC_FEED );
		$this->seed_feeds( [ $feed_id => $this->make_feed( 'paused', 'hourly' ) ] );

		$this->update_feed( $feed_id, [ 'status' => 'active' ] );

		$event = wp_get_scheduled_event( RSS_Importer::CRON_HOOK, [ $feed_id ] );

		$this->assertNotFalse( $event, 'A cron event should be scheduled.' );
		$this->assertGreaterThan( time(), $event->timestamp, 'A resumed feed should run ahead of now, not at the moment it was resumed.' );
	}

	/**
	 * Resuming a feed through the action route schedules ahead of now.
	 */
	public function test_resuming_through_the_action_route_schedules_ahead() {
		$feed_id = RSS_Importer::get_feed_id( self::PUBLIC_FEED );
		$this->seed_feeds( [ $feed_id => $this->make_feed( 'paused', 'hourly' ) ] );

		$this->feed_action( $feed_id, 'resume' );

		$event = wp_get_scheduled_event( RSS_Importer::CRON_HOOK, [ $feed_id ] );

		$this->assertNotFalse( $event, 'A cron event should be scheduled.' );
		$this->assertGreaterThan( time(), $event->timestamp, 'A resumed feed should run ahead of now, not at the moment it was resumed.' );
	}

	/**
	 * A new interval moves a next run that has already gone by.
	 *
	 * An overdue event is what a feed scheduled before this fix is left with,
	 * and it is also what a site whose cron has stopped running accumulates.
	 * Choosing a new interval is the editor asking for a fresh start, so the
	 * next run follows the interval rather than staying in the past.
	 */
	public function test_new_interval_moves_a_next_run_that_has_passed() {
		$feed_id = RSS_Importer::get_feed_id( self::PUBLIC_FEED );
		$this->seed_feeds( [ $feed_id => $this->make_feed( 'active', 'daily' ) ] );
		wp_schedule_event( time() - HOUR_IN_SECONDS, 'daily', RSS_Importer::CRON_HOOK, [ $feed_id ] );

		$this->update_feed( $feed_id, [ 'interval' => 'hourly' ] );

		$event = wp_get_scheduled_event( RSS_Importer::CRON_HOOK, [ $feed_id ] );

		$this->assertNotFalse( $event, 'A cron event should be scheduled.' );
		$this->assertSame( 'hourly', $event->schedule, 'The event should use the new interval.' );
		$this->assertGreaterThan( time(), $event->timestamp, 'The next run should move out of the past.' );
		$this->assertLessThanOrEqual( time() + $this->interval_seconds( 'hourly' ), $event->timestamp, 'The next run should be no more than one new interval away.' );
	}

	/**
	 * A new interval leaves a next run that is already due sooner alone.
	 */
	public function test_new_interval_keeps_a_sooner_next_run() {
		$feed_id  = RSS_Importer::get_feed_id( self::PUBLIC_FEED );
		$next_run = time() + 10 * MINUTE_IN_SECONDS;
		$this->seed_feeds( [ $feed_id => $this->make_feed( 'active', 'daily' ) ] );
		wp_schedule_event( $next_run, 'daily', RSS_Importer::CRON_HOOK, [ $feed_id ] );

		$this->update_feed( $feed_id, [ 'interval' => 'hourly' ] );

		$event = wp_get_scheduled_event( RSS_Importer::CRON_HOOK, [ $feed_id ] );

		$this->assertSame( $next_run, $event->timestamp, 'A next run sooner than one new interval should not move.' );
	}

	/**
	 * A paused feed is left unscheduled whatever its interval.
	 */
	public function test_a_paused_feed_stays_unscheduled() {
		$feed_id = RSS_Importer::get_feed_id( self::PUBLIC_FEED );

		$this->add_feed( [ 'status' => 'paused' ] );

		$this->assertFalse( wp_get_scheduled_event( RSS_Importer::CRON_HOOK, [ $feed_id ] ), 'A paused feed should have no cron event.' );
	}

	/**
	 * An active feed whose event was dropped, as WP-Cron does when it runs
	 * while the plugin's own intervals aren't registered, is scheduled again,
	 * one interval from now.
	 */
	public function test_active_feed_that_lost_its_event_is_scheduled_again() {
		$feed_id = RSS_Importer::get_feed_id( self::PUBLIC_FEED );
		$this->seed_feeds( [ $feed_id => $this->make_feed( 'active', 'every_5_minutes' ) ] );
		$this->assertFalse( wp_next_scheduled( RSS_Importer::CRON_HOOK, [ $feed_id ] ), 'The feed starts with no event.' );

		$before = time();
		RSS_Importer::restore_missing_imports();

		$event = wp_get_scheduled_event( RSS_Importer::CRON_HOOK, [ $feed_id ] );
		$this->assertNotFalse( $event, 'The feed is scheduled again.' );
		$this->assertSame( 'every_5_minutes', $event->schedule, 'The event uses the feed\'s interval.' );
		$this->assertGreaterThanOrEqual( $before + $this->interval_seconds( 'every_5_minutes' ), $event->timestamp, 'The next run is one interval from now.' );
	}

	/**
	 * A feed that still has its event keeps it, so the next run doesn't move.
	 */
	public function test_scheduled_feed_keeps_its_next_run() {
		$feed_id  = RSS_Importer::get_feed_id( self::PUBLIC_FEED );
		$next_run = time() + 120;
		$this->seed_feeds( [ $feed_id => $this->make_feed( 'active', 'hourly' ) ] );
		wp_schedule_event( $next_run, 'hourly', RSS_Importer::CRON_HOOK, [ $feed_id ] );

		RSS_Importer::restore_missing_imports();

		$this->assertSame( $next_run, wp_next_scheduled( RSS_Importer::CRON_HOOK, [ $feed_id ] ), 'The next run is unchanged.' );
	}

	/**
	 * A paused feed is not scheduled again.
	 */
	public function test_paused_feed_is_not_scheduled_again() {
		$feed_id = RSS_Importer::get_feed_id( self::PUBLIC_FEED );
		$this->seed_feeds( [ $feed_id => $this->make_feed( 'paused', 'hourly' ) ] );

		RSS_Importer::restore_missing_imports();

		$this->assertFalse( wp_next_scheduled( RSS_Importer::CRON_HOOK, [ $feed_id ] ), 'A paused feed stays unscheduled.' );
	}

	/**
	 * Reactivating the plugin schedules a feed whose event was dropped while
	 * it was inactive.
	 */
	public function test_activation_schedules_a_feed_that_lost_its_event() {
		$feed_id = RSS_Importer::get_feed_id( self::PUBLIC_FEED );
		$this->seed_feeds( [ $feed_id => $this->make_feed( 'active', 'every_5_minutes' ) ] );

		Initializer::activation_hook();

		$this->assertNotFalse( wp_next_scheduled( RSS_Importer::CRON_HOOK, [ $feed_id ] ), 'The feed is scheduled again.' );
	}
}
