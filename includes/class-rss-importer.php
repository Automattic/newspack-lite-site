<?php
/**
 * RSS Feed Importer.
 *
 * @package newspack-lite-site
 */

namespace Newspack_Lite_Site;

defined( 'ABSPATH' ) || exit;

/**
 * RSS Importer class.
 *
 * Imports posts from multiple RSS feeds as standard WordPress posts on a
 * scheduled basis using WP-Cron.
 */
class RSS_Importer {

	/**
	 * The WP-Cron hook name. Each RSS feed passes its ID as an argument.
	 */
	const CRON_HOOK = 'newspack_lite_site_rss_import';

	/**
	 * The option name for storing all RSS feed configurations.
	 */
	const FEEDS_OPTION_NAME = 'newspack_lite_site_rss_importer';

	/**
	 * The option name for the record of entries deleted for good. Kept apart
	 * from the feed configurations so that saving a feed from the admin screens
	 * cannot drop it.
	 *
	 * One option per deletion, named with this prefix plus the md5 of the
	 * item's GUID, holding the ID of the feed that recorded it.
	 *
	 * A row each rather than one shared row, because the admin screen sends a
	 * bulk delete as concurrent requests and a shared row would keep only the
	 * last write. The record is read across every feed, because deduplication
	 * already treats a GUID as the identity of an item rather than of one
	 * feed's copy of it. The feed ID is kept so that adding a feed can drop
	 * what an earlier copy of the same URL recorded, which is the one way back
	 * for an item deleted by mistake. See get_existing_guids() and
	 * rest_add_feed().
	 */
	const DELETED_GUID_OPTION_PREFIX = 'newspack_lite_site_rss_deleted_';

	/**
	 * Transient key prefix for per-RSS-feed import locks.
	 */
	const LOCK_PREFIX = 'nls_rss_importing_';

	/**
	 * Lock time-to-live in seconds. If a process crashes mid-import, the lock
	 * auto-expires after this duration so the next cron tick can proceed.
	 */
	const LOCK_TTL = 300;

	/**
	 * Number of RSS feed items to check for duplicates in a single DB query.
	 */
	const GUID_BATCH_SIZE = 20;

	/**
	 * Maximum number of new posts to import in a single run.
	 */
	const MAX_ITEMS_PER_RUN = 50;

	/**
	 * How many deleted items to remember in total.
	 *
	 * A feed carries a few dozen items, so this holds many times the length of
	 * every feed a site is likely to run. Past the cap the oldest deletion is
	 * forgotten, and an item still carried by a feed at that point would be
	 * imported again. The deletions dropped first are the oldest, whose items
	 * a feed has most likely stopped listing, so a larger cap makes that both
	 * rarer and less likely to matter. The rows are not autoloaded and are
	 * read by exact name, so the only cost that grows with the cap is the row
	 * count taken while pruning.
	 */
	const MAX_DELETED_GUIDS = 10000;

	/**
	 * Initialize the importer functionality.
	 */
	public static function init() {
		add_action( self::CRON_HOOK, [ __CLASS__, 'run_scheduled_import' ] );
		add_filter( 'cron_schedules', [ __CLASS__, 'register_cron_intervals' ] ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval
		add_action( 'rest_api_init', [ __CLASS__, 'register_rest_routes' ] );
		add_action( 'before_delete_post', [ __CLASS__, 'remember_deleted_entry' ], 10, 2 );
	}

	/**
	 * Check whether the current user has permission to manage plugin options.
	 *
	 * @return bool True if the current user can manage options.
	 */
	public static function check_admin_permission(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Register REST API routes for the RSS Feeds admin UI.
	 */
	public static function register_rest_routes() {
		$namespace = 'newspack-lite-site/v1';

		register_rest_route(
			$namespace,
			'/rss-feeds',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ __CLASS__, 'rest_get_feeds' ],
					'permission_callback' => [ __CLASS__, 'check_admin_permission' ],
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ __CLASS__, 'rest_add_feed' ],
					'permission_callback' => [ __CLASS__, 'check_admin_permission' ],
					'args'                => [
						'feed_url'  => [
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'esc_url_raw',
						],
						'interval'  => [
							'type'              => 'string',
							'default'           => 'daily',
							'sanitize_callback' => 'sanitize_key',
						],
						'author_id' => [
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						],
						'status'    => [
							'type'    => 'string',
							'enum'    => [ 'active', 'paused' ],
							'default' => 'active',
						],
					],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/rss-feeds/(?P<id>[a-f0-9]{32})',
			[
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => [ __CLASS__, 'rest_update_feed' ],
				'permission_callback' => [ __CLASS__, 'check_admin_permission' ],
				'args'                => [
					'id'        => [
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
					],
					'interval'  => [
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_key',
					],
					'author_id' => [
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					],
					'status'    => [
						'type' => 'string',
						'enum' => [ 'active', 'paused' ],
					],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/rss-feeds/(?P<id>[a-f0-9]{32})/action',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'rest_feed_action' ],
				'permission_callback' => [ __CLASS__, 'check_admin_permission' ],
				'args'                => [
					'id'     => [
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
					],
					'action' => [
						'type'     => 'string',
						'required' => true,
						'enum'     => [ 'pause', 'resume', 'delete', 'import' ],
					],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/rss-feeds/delete',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'rest_delete_feeds' ],
				'permission_callback' => [ __CLASS__, 'check_admin_permission' ],
				'args'                => [
					'ids' => [
						'type'              => 'array',
						'required'          => true,
						'items'             => [
							'type'    => 'string',
							'pattern' => '^[a-f0-9]{32}$',
						],
						'minItems'          => 1,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => static function ( $ids ) {
							return array_values( array_unique( array_map( 'sanitize_key', wp_parse_list( $ids ) ) ) );
						},
					],
				],
			]
		);
	}

	/**
	 * Build the REST-ready representation of a single RSS feed.
	 *
	 * Adds server-computed fields (author_name, interval_label, next_run) so the
	 * admin UI never needs to call WP functions directly.
	 *
	 * @param string $feed_id The RSS feed ID (md5 hash).
	 * @param array  $feed    The raw RSS feed data from the option.
	 * @return array REST-ready RSS feed object.
	 */
	private static function build_rest_feed( $feed_id, $feed ) {
		$interval_labels = self::get_interval_labels();
		$next_run        = wp_next_scheduled( self::CRON_HOOK, [ $feed_id ] );
		$author          = get_userdata( (int) ( $feed['author_id'] ?? 0 ) );

		return [
			'id'                 => $feed_id,
			'feed_url'           => $feed['feed_url'],
			'interval'           => $feed['interval'],
			'interval_label'     => $interval_labels[ $feed['interval'] ] ?? $feed['interval'],
			'author_id'          => (int) ( $feed['author_id'] ?? 0 ),
			'author_name'        => $author ? $author->display_name : '',
			'author_avatar_urls' => $author ? Post_Type::get_user_avatar_urls( $author->ID ) : [],
			'status'             => $feed['status'],
			'last_run'           => $feed['last_run'],
			'last_result'        => $feed['last_result'],
			'next_run'           => $next_run ? $next_run : null,
		];
	}

	/**
	 * Build the REST response containing the full list of RSS feeds.
	 *
	 * @param array $feeds RSS feeds keyed by feed ID.
	 * @return \WP_REST_Response
	 */
	private static function rest_feeds_response( $feeds ) {
		$data = [];

		foreach ( $feeds as $feed_id => $feed ) {
			$data[] = self::build_rest_feed( $feed_id, $feed );
		}

		return rest_ensure_response( $data );
	}

	/**
	 * List all RSS feeds.
	 *
	 * Returns every configured feed enriched with computed fields (next run time,
	 * human-readable interval label, etc.) for consumption by the admin UI.
	 *
	 * @return \WP_REST_Response
	 */
	public static function rest_get_feeds() {
		return self::rest_feeds_response( self::get_feeds() );
	}

	/**
	 * Register and schedule a new RSS feed.
	 *
	 * Validates the RSS feed URL, author, import interval and optional status submitted by the admin UI,
	 * persists the RSS feed configuration, schedules the first WP-Cron import one interval from now unless the feed is
	 * added paused, and returns the full refreshed RSS feeds list. Use the feed's import action to pull it in straight
	 * away rather than waiting for that first run.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_add_feed( \WP_REST_Request $request ) {
		$params    = $request->get_params();
		$feed_url  = $params['feed_url'] ?? '';
		$interval  = $params['interval'] ?? 'daily';
		$author_id = $params['author_id'] ?? 0;
		$status    = $params['status'] ?? 'active';

		if ( empty( $feed_url ) || ! self::is_safe_url( $feed_url ) ) {
			return new \WP_Error(
				'invalid_url',
				__( 'Please enter a valid RSS feed URL.', 'newspack-lite-site' ),
				[ 'status' => 400 ]
			);
		}

		if ( ! $author_id || ! user_can( $author_id, 'publish_posts' ) ) {
			return new \WP_Error(
				'invalid_author',
				__( 'Please select a valid author.', 'newspack-lite-site' ),
				[ 'status' => 400 ]
			);
		}

		if ( ! array_key_exists( $interval, self::get_interval_labels() ) ) {
			return new \WP_Error(
				'invalid_interval',
				__( 'Choose how often to import this RSS feed.', 'newspack-lite-site' ),
				[ 'status' => 400 ]
			);
		}

		$feed_id = self::get_feed_id( $feed_url );
		$feeds   = self::get_feeds();

		if ( isset( $feeds[ $feed_id ] ) ) {
			return new \WP_Error(
				'duplicate_feed',
				__( 'This RSS feed is already in the list.', 'newspack-lite-site' ),
				[ 'status' => 409 ]
			);
		}

		$feeds[ $feed_id ] = [
			'feed_url'    => $feed_url,
			'interval'    => $interval,
			'author_id'   => $author_id,
			'status'      => 'paused' === $status ? 'paused' : 'active',
			'last_run'    => null,
			'last_result' => null,
		];

		if ( 'paused' === $feeds[ $feed_id ]['status'] ) {
			wp_clear_scheduled_hook( self::CRON_HOOK, [ $feed_id ] );
			$scheduled = true;
		} else {
			$scheduled = self::schedule_feed_import( $feed_id, $interval );
		}

		if ( ! $scheduled ) {
			return new \WP_Error(
				'schedule_failed',
				__( 'Failed to schedule the RSS feed.', 'newspack-lite-site' ),
				[ 'status' => 500 ]
			);
		}

		self::save_feeds( $feeds );

		// After the feed list is saved, and after the scheduling failure above
		// returns, so a request that does not add the feed leaves the record
		// alone. Those entries suppress items for every feed, so dropping them
		// on a failed add would let live feeds re-import retracted items.
		//
		// This is the only place the record is cleared. Removing a feed leaves
		// it, because a retracted item is retracted whoever carried it, and
		// other feeds may still be listing it.
		self::forget_deleted_guids( $feed_id );

		return self::rest_feeds_response( $feeds );
	}

	/**
	 * Update a feed's interval, author and status.
	 *
	 * Only the fields present in the request are validated and changed. The URL is
	 * the feed's identity and cannot be edited. Scheduling follows the change: pausing
	 * clears the cron event, resuming schedules the next import one interval from now, and
	 * changing the interval of an active feed keeps its next run time, capped at one new
	 * interval from now, so no import is triggered early and none is delayed past what the
	 * new interval allows. A next run that has already gone by is replaced by one interval
	 * from now, since the stale time tells a publisher nothing about the interval they just
	 * chose.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_update_feed( \WP_REST_Request $request ) {
		$params  = $request->get_params();
		$feed_id = $params['id'] ?? '';
		$feeds   = self::get_feeds();

		if ( empty( $feed_id ) || ! isset( $feeds[ $feed_id ] ) ) {
			return new \WP_Error(
				'feed_not_found',
				__( 'Feed not found.', 'newspack-lite-site' ),
				[ 'status' => 404 ]
			);
		}

		$feed         = $feeds[ $feed_id ];
		$was_active   = 'active' === $feed['status'];
		$old_interval = $feed['interval'];

		if ( isset( $params['author_id'] ) ) {
			$author_id = $params['author_id'];

			if ( ! $author_id || ! user_can( $author_id, 'publish_posts' ) ) {
				return new \WP_Error(
					'invalid_author',
					__( 'Please select a valid author.', 'newspack-lite-site' ),
					[ 'status' => 400 ]
				);
			}

			$feed['author_id'] = $author_id;
		}

		if ( isset( $params['interval'] ) ) {
			if ( ! array_key_exists( $params['interval'], self::get_interval_labels() ) ) {
				return new \WP_Error(
					'invalid_interval',
					__( 'Choose how often to import this RSS feed.', 'newspack-lite-site' ),
					[ 'status' => 400 ]
				);
			}

			$feed['interval'] = $params['interval'];
		}

		if ( isset( $params['status'] ) ) {
			$feed['status'] = $params['status'];
		}

		$is_active = 'active' === $feed['status'];

		if ( $was_active && ! $is_active ) {
			wp_clear_scheduled_hook( self::CRON_HOOK, [ $feed_id ] );
		} elseif ( ! $was_active && $is_active ) {
			if ( ! self::schedule_feed_import( $feed_id, $feed['interval'] ) ) {
				return new \WP_Error(
					'schedule_failed',
					__( 'Failed to resume the RSS feed.', 'newspack-lite-site' ),
					[ 'status' => 500 ]
				);
			}
		} elseif ( $is_active && $feed['interval'] !== $old_interval ) {
			$original = wp_next_scheduled( self::CRON_HOOK, [ $feed_id ] );
			$original = $original ? $original : time();
			$limit    = time() + max( MINUTE_IN_SECONDS, self::interval_seconds( $feed['interval'] ) );

			// A next run that has already gone by is not a time worth keeping,
			// so the new interval counts from now. A run still ahead is kept,
			// capped at one new interval, so no import comes early or late.
			$next_run = $original > time() ? min( $original, $limit ) : $limit;

			if ( ! self::schedule_feed_import( $feed_id, $feed['interval'], $next_run ) ) {
				if ( ! self::schedule_feed_import( $feed_id, $old_interval, $original ) ) {
					$feeds[ $feed_id ]['status'] = 'paused';
					self::save_feeds( $feeds );

					return new \WP_Error(
						'schedule_failed',
						__( 'Couldn\'t update the RSS feed, so it has been paused.', 'newspack-lite-site' ),
						[ 'status' => 500 ]
					);
				}

				return new \WP_Error(
					'schedule_failed',
					__( 'Failed to update the RSS feed.', 'newspack-lite-site' ),
					[ 'status' => 500 ]
				);
			}
		}

		$feeds[ $feed_id ] = $feed;
		self::save_feeds( $feeds );

		return self::rest_feeds_response( $feeds );
	}

	/**
	 * Pause, resume, import or delete a feed.
	 *
	 * Applies the action requested by the admin UI to the feed identified by its ID.
	 * Pausing unschedules the WP-Cron event; resuming reschedules it; importing runs the scheduled import now; deleting removes
	 * the feed entirely.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_feed_action( $request ) {
		$params      = $request->get_params();
		$feed_id     = $params['id'] ?? '';
		$feed_action = $params['action'] ?? '';
		$feeds       = self::get_feeds();

		if ( empty( $feed_id ) || ! isset( $feeds[ $feed_id ] ) ) {
			return new \WP_Error(
				'feed_not_found',
				__( 'Feed not found.', 'newspack-lite-site' ),
				[ 'status' => 404 ]
			);
		}

		if ( 'import' === $feed_action ) {
			if ( 'active' !== $feeds[ $feed_id ]['status'] ) {
				return new \WP_Error(
					'feed_paused',
					__( 'Resume the RSS feed to import it.', 'newspack-lite-site' ),
					[ 'status' => 400 ]
				);
			}

			if ( ! self::run_scheduled_import( $feed_id ) ) {
				wp_cache_delete( 'alloptions', 'options' );

				if ( ! isset( self::get_feeds()[ $feed_id ] ) ) {
					return new \WP_Error(
						'feed_not_found',
						__( 'Feed not found.', 'newspack-lite-site' ),
						[ 'status' => 404 ]
					);
				}

				return new \WP_Error(
					'feed_busy',
					__( 'This RSS feed is already importing. Try again in a few minutes.', 'newspack-lite-site' ),
					[ 'status' => 409 ]
				);
			}

			return self::rest_feeds_response( self::get_feeds() );
		}

		switch ( $feed_action ) {
			case 'pause':
				$feeds[ $feed_id ]['status'] = 'paused';
				wp_clear_scheduled_hook( self::CRON_HOOK, [ $feed_id ] );
				break;

			case 'resume':
				$feeds[ $feed_id ]['status'] = 'active';
				$scheduled                   = self::schedule_feed_import( $feed_id, $feeds[ $feed_id ]['interval'] );

				if ( ! $scheduled ) {
					$feeds[ $feed_id ]['status'] = 'paused';
					self::save_feeds( $feeds );
					return new \WP_Error(
						'schedule_failed',
						__( 'Failed to resume the RSS feed.', 'newspack-lite-site' ),
						[ 'status' => 500 ]
					);
				}
				break;

			case 'delete':
				wp_clear_scheduled_hook( self::CRON_HOOK, [ $feed_id ] );
				unset( $feeds[ $feed_id ] );
				break;
		}

		self::save_feeds( $feeds );

		return self::rest_feeds_response( $feeds );
	}

	/**
	 * Delete several RSS feeds at once.
	 *
	 * Unknown IDs are ignored, so repeating a request is safe. Returns the full refreshed list.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 * @return \WP_REST_Response
	 */
	public static function rest_delete_feeds( \WP_REST_Request $request ) {
		$feeds = self::get_feeds();

		foreach ( (array) $request->get_param( 'ids' ) as $feed_id ) {
			if ( isset( $feeds[ $feed_id ] ) ) {
				wp_clear_scheduled_hook( self::CRON_HOOK, [ $feed_id ] );
				unset( $feeds[ $feed_id ] );
			}
		}

		self::save_feeds( $feeds );

		return self::rest_feeds_response( $feeds );
	}

	/**
	 * Register additional WP-Cron intervals not included in WordPress core.
	 *
	 * @param array $schedules Existing cron schedules.
	 * @return array Modified schedules.
	 */
	public static function register_cron_intervals( $schedules ) {
		$custom_intervals = [
			'every_5_minutes'  => [
				'interval' => 5 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every 5 Minutes', 'newspack-lite-site' ),
			],
			'every_10_minutes' => [
				'interval' => 10 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every 10 Minutes', 'newspack-lite-site' ),
			],
			'every_30_minutes' => [
				'interval' => 30 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every 30 Minutes', 'newspack-lite-site' ),
			],
			'weekly'           => [
				'interval' => WEEK_IN_SECONDS,
				'display'  => __( 'Once Weekly', 'newspack-lite-site' ),
			],
		];

		foreach ( $custom_intervals as $key => $schedule ) {
			if ( ! isset( $schedules[ $key ] ) ) {
				$schedules[ $key ] = $schedule;
			}
		}

		return $schedules;
	}

	/**
	 * Get all configured RSS feeds.
	 *
	 * @return array Associative array of RSS feeds keyed by feed ID.
	 */
	public static function get_feeds() {
		$option = get_option( self::FEEDS_OPTION_NAME, [] );
		return isset( $option['feeds'] ) ? $option['feeds'] : [];
	}

	/**
	 * Persist the RSS feeds array to the database.
	 *
	 * @param array $feeds The RSS feeds array to save.
	 */
	private static function save_feeds( $feeds ) {
		update_option( self::FEEDS_OPTION_NAME, [ 'feeds' => $feeds ] );
	}

	/**
	 * Look up which of these GUIDs have been deleted for good.
	 *
	 * Only the rows for the GUIDs asked about are read, in one query, so the
	 * cost follows the size of the batch and not the size of the record. A row
	 * whose value is not a feed ID is skipped, so a hand-edited or half-written
	 * row costs that one suppression and raises nothing inside the deletion
	 * hook, where it would stop an editor deleting anything.
	 *
	 * Read from the table, and deliberately not through `get_option()`. An
	 * option read is answered from the shared `notoptions` cache key before
	 * the options cache or the table, and priming writes every name it does
	 * not find into that one key. Almost none of these names exist, so the
	 * import would fill that key with GUID hashes, and a write to it that
	 * lost another request's change would leave a hash marked absent while
	 * its row existed. That would hand a deleted item back as a published
	 * entry, which is the failure this record exists to prevent.
	 *
	 * @param string[] $hashes md5 hashes of the GUIDs to look up.
	 * @return array<string, string> Map of md5( GUID ) to the feed ID that recorded it.
	 */
	private static function get_deleted_guids( array $hashes ): array {
		if ( empty( $hashes ) ) {
			return [];
		}

		global $wpdb;

		$names = array_map(
			static function ( $hash ) {
				return self::DELETED_GUID_OPTION_PREFIX . $hash;
			},
			$hashes
		);

		$placeholders = implode( ', ', array_fill( 0, count( $names ), '%s' ) );
		$sql          = "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ( $placeholders )";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $names ) );

		$deleted = [];
		$offset  = strlen( self::DELETED_GUID_OPTION_PREFIX );

		foreach ( $rows as $row ) {
			if ( is_string( $row->option_value ) && 1 === preg_match( '/^[a-f0-9]{32}$/', $row->option_value ) ) {
				$deleted[ substr( $row->option_name, $offset ) ] = $row->option_value;
			}
		}

		return $deleted;
	}

	/**
	 * Record one deleted entry.
	 *
	 * Each deletion is its own option row, which is what makes a bulk delete
	 * safe: the admin screen sends those deletions as concurrent requests, and
	 * a single shared row would lose every write but the last. Separate rows
	 * do not contend, and adding a hash to the record is idempotent, so no
	 * lock is needed. Stored without autoload: only an import reads them.
	 *
	 * @param string $hash    md5 of the item's GUID.
	 * @param string $feed_id The feed that recorded it.
	 */
	private static function save_deleted_guid( string $hash, string $feed_id ): void {
		global $wpdb;

		$name = self::DELETED_GUID_OPTION_PREFIX . $hash;

		// Asked of the table for the reason given on the read above: a
		// `get_option()` miss writes this name into the shared `notoptions`
		// cache key, and nothing here needs that key populated.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->options} WHERE option_name = %s", $name ) );

		// Recording an item that is already in the record moves it to the end
		// of the order, so the cap forgets the older deletions first.
		// `option_id` is assigned when a row is inserted, so moving a row
		// means replacing it.
		if ( $exists ) {
			delete_option( $name );
		}

		add_option( $name, $feed_id, '', false );

		self::prune_deleted_guids();
	}

	/**
	 * Drop the oldest records once the cap is passed.
	 *
	 * `option_id` is an auto-increment, so it orders the records by when they
	 * were first written without anything else having to carry a timestamp.
	 */
	private static function prune_deleted_guids(): void {
		global $wpdb;

		$prefix = $wpdb->esc_like( self::DELETED_GUID_OPTION_PREFIX ) . '%';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $prefix )
		);

		if ( $count <= self::MAX_DELETED_GUIDS ) {
			return;
		}

		$stale = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT %d",
				$prefix,
				$count - self::MAX_DELETED_GUIDS
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		foreach ( $stale as $name ) {
			delete_option( $name );
		}
	}

	/**
	 * Drop what one feed recorded.
	 *
	 * Called only when a feed is added, so that adding a URL back imports it
	 * afresh however the previous copy left. Removing a feed deliberately does
	 * not call this: the feed recorded against a deletion is whichever feed's
	 * import created the entry, and every other feed carrying the item was
	 * deduplicated away and appears nowhere, so dropping a removed feed's
	 * deletions would hand the item back to feeds still listing it.
	 *
	 * Deletions recorded by other feeds are kept either way: a retracted item
	 * is retracted whoever carried it.
	 *
	 * @param string $feed_id The feed ID.
	 */
	private static function forget_deleted_guids( string $feed_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value = %s",
				$wpdb->esc_like( self::DELETED_GUID_OPTION_PREFIX ) . '%',
				$feed_id
			)
		);

		foreach ( $names as $name ) {
			delete_option( $name );
		}
	}

	/**
	 * Remember an imported entry's GUID as it is deleted for good.
	 *
	 * Deduplication reads the GUIDs off the entries that still exist, and
	 * permanent deletion takes the post meta with the post. Without this the
	 * feed item looks new on the next run and comes back published, which
	 * reads as the deletion not having worked. Trashing an entry needs no
	 * record, since a trashed post still carries its meta.
	 *
	 * Hooked to `before_delete_post`, the last point at which the GUID and the
	 * feed it came from can still be read.
	 *
	 * @param int           $post_id The post about to be deleted.
	 * @param \WP_Post|null $post    The post object, when WordPress passes it.
	 */
	public static function remember_deleted_entry( int $post_id, ?\WP_Post $post = null ): void {
		if ( ! $post instanceof \WP_Post ) {
			// A zero id would make get_post() fall back to the post currently
			// in the loop, which on a Lite Site entry page is an entry, and
			// that would record an item nobody deleted.
			if ( ! $post_id ) {
				return;
			}

			$post = get_post( $post_id );
		}

		if ( ! $post || Post_Type::POST_TYPE !== $post->post_type ) {
			return;
		}

		// Read from the post that was validated above, not from $post_id. The
		// two can disagree when the hook is fired with arguments of someone
		// else's choosing, and then the type check and the meta would be
		// speaking about different posts.
		$guid     = get_post_meta( $post->ID, '_rss_import_guid', true );
		$feed_url = get_post_meta( $post->ID, '_rss_import_feed_url', true );

		// An entry the importer did not create, or one whose meta is gone,
		// carries nothing to record. Compared exactly, so that a GUID of "0"
		// is still a GUID.
		if ( ! is_string( $guid ) || '' === $guid || ! is_string( $feed_url ) || '' === $feed_url ) {
			return;
		}

		self::save_deleted_guid( md5( $guid ), self::get_feed_id( $feed_url ) );
	}

	/**
	 * Generate a feed ID from a URL.
	 *
	 * @param string $feed_url The RSS feed URL.
	 * @return string MD5 hash of the URL.
	 */
	public static function get_feed_id( $feed_url ) {
		return md5( $feed_url );
	}

	/**
	 * Get the length of one import interval in seconds.
	 *
	 * @param string $interval Interval key, as `get_interval_labels()` lists them.
	 * @return int Seconds in the interval, or 0 when no schedule is registered for it.
	 */
	private static function interval_seconds( string $interval ): int {
		$schedules = wp_get_schedules();

		return (int) ( $schedules[ $interval ]['interval'] ?? 0 );
	}

	/**
	 * Schedule a feed's recurring import, replacing any event it already has.
	 *
	 * The first run is one interval from now unless a time is given. Scheduling
	 * it at the current moment instead leaves the next run already due the
	 * second the feed is saved, which reads as a feed that has fallen behind
	 * and gives the interval the publisher chose nothing to show for itself.
	 *
	 * @param string   $feed_id   The RSS feed ID.
	 * @param string   $interval  Interval key.
	 * @param int|null $timestamp When the first run happens, or null for one interval from now.
	 * @return bool Whether the event is scheduled.
	 */
	private static function schedule_feed_import( string $feed_id, string $interval, ?int $timestamp = null ): bool {
		wp_clear_scheduled_hook( self::CRON_HOOK, [ $feed_id ] );

		$first_run = null === $timestamp
			? time() + max( MINUTE_IN_SECONDS, self::interval_seconds( $interval ) )
			: $timestamp;

		return false !== wp_schedule_event( $first_run, $interval, self::CRON_HOOK, [ $feed_id ] );
	}

	/**
	 * Return all supported import intervals with their translated display labels.
	 *
	 * @return array Associative array of interval keys to translated labels.
	 */
	public static function get_interval_labels() {
		return [
			'every_5_minutes'  => __( 'Every 5 Minutes', 'newspack-lite-site' ),
			'every_10_minutes' => __( 'Every 10 Minutes', 'newspack-lite-site' ),
			'every_30_minutes' => __( 'Every 30 Minutes', 'newspack-lite-site' ),
			'hourly'           => __( 'Hourly', 'newspack-lite-site' ),
			'twicedaily'       => __( 'Twice Daily', 'newspack-lite-site' ),
			'daily'            => __( 'Daily', 'newspack-lite-site' ),
			'weekly'           => __( 'Weekly', 'newspack-lite-site' ),
		];
	}

	/**
	 * Run the scheduled import for a specific RSS feed.
	 *
	 * @param string $feed_id The RSS feed ID to import.
	 * @return bool True if the import ran, false if it was skipped (locked or paused feed) or the feed no longer exists.
	 */
	public static function run_scheduled_import( $feed_id = '' ) {
		if ( empty( $feed_id ) ) {
			return false;
		}

		$lock_key = self::LOCK_PREFIX . $feed_id;

		// Prevent concurrent runs for this RSS feed.
		if ( get_transient( $lock_key ) ) {
			return false;
		}

		set_transient( $lock_key, time(), self::LOCK_TTL );

		$feeds = self::get_feeds();

		if ( ! isset( $feeds[ $feed_id ] ) || 'active' !== $feeds[ $feed_id ]['status'] ) {
			delete_transient( $lock_key );
			return false;
		}

		$feed   = $feeds[ $feed_id ];
		$result = self::run_import( $feed['feed_url'], (int) $feed['author_id'] );

		wp_cache_delete( 'alloptions', 'options' );
		$feeds = self::get_feeds();

		// RSS feed deleted mid-run; skip write to avoid creating a ghost entry.
		if ( ! isset( $feeds[ $feed_id ] ) ) {
			delete_transient( $lock_key );
			return false;
		}

		$feeds[ $feed_id ]['last_run']    = time();
		$feeds[ $feed_id ]['last_result'] = is_wp_error( $result )
			? array_filter(
				[
					'error'  => $result->get_error_message(),
					'detail' => $result->get_error_data( 'feed_error' ),
				]
			)
			: $result;

		self::save_feeds( $feeds );

		delete_transient( $lock_key );

		return true;
	}

	/**
	 * Run the RSS import for a given RSS feed URL.
	 *
	 * Iterates feed items newest-first, importing each as a WordPress post. An
	 * item already imported, or deleted for good, is counted and skipped; the
	 * run continues rather than stopping at the first one. It does stop on the
	 * per-run item limit, and if approaching the PHP max_execution_time to
	 * avoid a fatal timeout.
	 *
	 * @param string $feed_url  The RSS feed URL to import from.
	 * @param int    $author_id WordPress user ID to assign as post author.
	 * @return array|\WP_Error Array with 'imported', 'failed', 'up_to_date' and
	 *                         'previously_deleted' keys (plus 'empty' for a feed
	 *                         with no items), or WP_Error on failure.
	 */
	public static function run_import( $feed_url, $author_id = 0 ) {
		if ( empty( $feed_url ) || ! self::is_safe_url( $feed_url ) ) {
			return new \WP_Error( 'invalid_url', __( 'A valid RSS feed URL is required.', 'newspack-lite-site' ) );
		}

		if ( ! $author_id || ! user_can( $author_id, 'publish_posts' ) ) {
			return new \WP_Error( 'invalid_author', __( 'The author set for this feed can no longer publish posts. Edit the feed to choose another author.', 'newspack-lite-site' ) );
		}

		add_filter( 'pre_http_request', [ __CLASS__, 'block_ssrf_request' ], 10, 3 );
		add_filter( 'http_request_args', [ __CLASS__, 'cap_import_request_args' ], 10, 2 ); // phpcs:ignore WordPressVIPMinimum.Hooks.RestrictedHooks.http_request_args -- not modifying timeout.

		try {
			include_once ABSPATH . WPINC . '/feed.php';

			$feed = fetch_feed( $feed_url );

			if ( is_wp_error( $feed ) ) {
				return new \WP_Error(
					'feed_error',
					__( "Couldn't reach this RSS feed.", 'newspack-lite-site' ),
					$feed->get_error_message()
				);
			}

			$items = $feed->get_items();

			if ( empty( $items ) ) {
				return [
					'imported'           => 0,
					'failed'             => 0,
					'up_to_date'         => true,
					'previously_deleted' => 0,
					'empty'              => true,
				];
			}

			$imported           = 0;
			$failed             = 0;
			$previously_deleted = 0;
			$up_to_date         = false;
			$start_time         = time();
			$time_limit = (int) ini_get( 'max_execution_time' );
			$batches    = array_chunk( $items, self::GUID_BATCH_SIZE );

			foreach ( $batches as $batch ) {
				if ( $imported >= self::MAX_ITEMS_PER_RUN ) {
					break;
				}

				$existing_guids = self::get_existing_guids( $batch );

				foreach ( $batch as $item ) {
					if ( $imported >= self::MAX_ITEMS_PER_RUN ) {
						break 2;
					}

					// Timeout protection: stop if within 15 seconds of the PHP time limit.
					if ( $time_limit > 0 && ( time() - $start_time ) > ( $time_limit - 15 ) ) {
						break 2;
					}

					$result = self::import_item( $item, $feed_url, $author_id, $existing_guids );

					if ( 'imported' === $result ) {
						$imported++;
					} elseif ( 'exists' === $result ) {
						$up_to_date = true;
					} elseif ( 'deleted' === $result ) {
						// Counted, and deliberately not treated as up to date:
						// a run that skipped everything because it had all been
						// deleted here is not the same as a run with nothing new.
						$previously_deleted++;
					} else {
						$failed++;
					}
				}
			}

			return [
				'imported'           => $imported,
				'failed'             => $failed,
				'up_to_date'         => $up_to_date,
				'previously_deleted' => $previously_deleted,
			];
		} finally {
			remove_filter( 'pre_http_request', [ __CLASS__, 'block_ssrf_request' ], 10 );
			remove_filter( 'http_request_args', [ __CLASS__, 'cap_import_request_args' ], 10 );
		}
	}

	/**
	 * Derive a stable GUID for a RSS feed item.
	 *
	 * Falls back from RSS GUID → permalink → title+date hash so items without an
	 * explicit <guid> element are still tracked across runs.
	 *
	 * @param \SimplePie_Item $item The RSS feed item.
	 * @return string Non-empty GUID.
	 */
	private static function get_item_guid( $item ): string {
		$guid = $item->get_id();
		if ( ! empty( $guid ) ) {
			return $guid;
		}

		$permalink = $item->get_permalink();
		if ( ! empty( $permalink ) ) {
			return 'nls_url:' . md5( $permalink );
		}

		$title = $item->get_title() ?? '';
		$date  = $item->get_date( 'c' ) ?? '';
		return 'nls_hash:' . md5( $title . $date );
	}

	/**
	 * Fetch the set of already-imported GUIDs for a batch of RSS feed items.
	 *
	 * Counts an entry that was deleted for good as existing, so the item is not
	 * imported again. See remember_deleted_entry().
	 *
	 * @param \SimplePie_Item[] $items Batch of RSS feed items to check.
	 * @return array<string, string> Map of GUID to why it is not new: `post`
	 *                               for an entry that is still here, `deleted`
	 *                               for one deleted for good.
	 */
	private static function get_existing_guids( array $items ): array {
		$guids = array_values(
			array_map( fn( $item ) => self::get_item_guid( $item ), $items )
		);

		if ( empty( $guids ) ) {
			return [];
		}

		$existing_posts = get_posts(
			[
				'post_type'              => Post_Type::POST_TYPE,
				'post_status'            => [ 'publish', 'draft', 'pending', 'future', 'private', 'trash' ],
				'posts_per_page'         => count( $guids ),
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_query'             => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'     => '_rss_import_guid',
						'value'   => $guids,
						'compare' => 'IN',
					],
				],
			]
		);

		$existing_guids = [];
		foreach ( $existing_posts as $post ) {
			$guid = get_post_meta( $post->ID, '_rss_import_guid', true );
			if ( $guid ) {
				$existing_guids[ $guid ] = 'post';
			}
		}

		// The query above can only find entries that still exist, and a
		// permanent deletion takes the GUID meta with the post. The record of
		// deleted entries covers that gap, and it is read across every feed to
		// match the query, which has no feed clause: the same item carried by
		// two feeds is one item, so deleting it speaks for both.
		//
		// Identity is whatever the feed gives. SimplePie's own get_id() falls
		// back to the permalink, the title, and finally a hash of the item's
		// data, so an item with nothing to identify it is matched on its
		// content. Two items collide only when they are byte-identical, which
		// is already how deduplication treats them today.
		$hashes  = array_map( 'md5', $guids );
		$deleted = self::get_deleted_guids( $hashes );

		if ( ! empty( $deleted ) ) {
			foreach ( $guids as $guid ) {
				// An entry that is still here keeps its own marker, so the run
				// reports itself up to date. One GUID can carry both markers:
				// the import lock is held per feed, so two feeds listing the
				// same item can import at once and each miss the other's
				// insert, and deleting one of the two entries records the GUID
				// while the other entry stays.
				if ( isset( $existing_guids[ $guid ] ) ) {
					continue;
				}

				if ( isset( $deleted[ md5( $guid ) ] ) ) {
					$existing_guids[ $guid ] = 'deleted';
				}
			}
		}

		return $existing_guids;
	}

	/**
	 * Import a single RSS feed item as a WordPress post.
	 *
	 * @param \SimplePie_Item       $item           The RSS feed item to import.
	 * @param string                $feed_url       The RSS feed URL this item came from.
	 * @param int                   $author_id      WordPress user ID to assign as post author.
	 * @param array<string, string> $existing_guids Pre-fetched map from get_existing_guids().
	 * @return string 'imported', 'exists', 'deleted', or 'failed'.
	 */
	private static function import_item( $item, $feed_url, $author_id = 0, array $existing_guids = [] ) {
		$guid = self::get_item_guid( $item );

		if ( isset( $existing_guids[ $guid ] ) ) {
			// Told apart so that a run which brought nothing in because every
			// item was deleted here does not report itself as up to date.
			return 'deleted' === $existing_guids[ $guid ] ? 'deleted' : 'exists';
		}

		$title   = wp_strip_all_tags( $item->get_title() ?? '' );
		$content = $item->get_content() ?? '';
		$date    = $item->get_date( 'Y-m-d H:i:s' );

		// Fall back to current time if the RSS feed item has no date.
		if ( empty( $date ) ) {
			$date = current_time( 'mysql' );
		}

		$post_id = wp_insert_post(
			[
				'post_title'   => $title,
				'post_content' => wp_kses_post( $content ),
				'post_date'    => $date,
				'post_status'  => 'publish',
				'post_type'    => Post_Type::POST_TYPE,
				'post_author'  => $author_id,
			],
			true
		);

		if ( is_wp_error( $post_id ) || ! $post_id ) {
			return 'failed';
		}

		update_post_meta( $post_id, '_rss_import_guid', $guid );

		$source_url = $item->get_permalink();
		if ( ! empty( $source_url ) ) {
			update_post_meta( $post_id, '_rss_import_source_url', esc_url_raw( $source_url ) );
		}

		update_post_meta( $post_id, '_rss_import_feed_url', esc_url_raw( $feed_url ) );

		// Detect and sideload the featured image.
		$image_url = self::get_featured_image_url( $item );
		if ( ! empty( $image_url ) && self::is_safe_url( $image_url ) ) {
			self::import_featured_image( $image_url, $post_id, $title );
		}

		return 'imported';
	}

	/**
	 * Detect the best featured image URL from a RSS feed item.
	 *
	 * Priority order:
	 * 1. <media:thumbnail> — most explicit declaration from publisher.
	 * 2. <enclosure> or <media:content> with an image MIME type.
	 * 3. First <img> tag found in the item body content.
	 *
	 * @param \SimplePie_Item $item The RSS feed item.
	 * @return string Image URL, or empty string if none found.
	 */
	private static function get_featured_image_url( $item ) {
		$enclosure = $item->get_enclosure();

		if ( $enclosure ) {
			// Priority 1: explicit media:thumbnail.
			$thumbnail = $enclosure->get_thumbnail();
			if ( ! empty( $thumbnail ) && self::is_safe_url( $thumbnail ) ) {
				return $thumbnail;
			}

			// Priority 2: enclosure or media:content with an image MIME type.
			$link      = $enclosure->get_link();
			$mime_type = $enclosure->get_type();
			if ( ! empty( $link ) && self::is_safe_url( $link ) && ! empty( $mime_type ) && str_starts_with( $mime_type, 'image/' ) ) {
				return $link;
			}
		}

		// Also check all enclosures — the first may not have an image but others might.
		$enclosures = $item->get_enclosures();
		if ( ! empty( $enclosures ) ) {
			foreach ( $enclosures as $enc ) {
				$thumbnail = $enc->get_thumbnail();
				if ( ! empty( $thumbnail ) && self::is_safe_url( $thumbnail ) ) {
					return $thumbnail;
				}

				$link      = $enc->get_link();
				$mime_type = $enc->get_type();
				if ( ! empty( $link ) && self::is_safe_url( $link ) && ! empty( $mime_type ) && str_starts_with( $mime_type, 'image/' ) ) {
					return $link;
				}
			}
		}

		// Priority 3: first <img> src found in the RSS feed item body.
		$content = $item->get_content() ?? '';
		if ( ! empty( $content ) ) {
			preg_match( '/<img[^>]+src=["\']([^"\']+)["\'][^>]*>/i', $content, $matches );
			if ( ! empty( $matches[1] ) ) {
				return $matches[1];
			}
		}

		return '';
	}

	/**
	 * Download a remote image and set it as the featured image for a post.
	 *
	 * @param string $image_url The remote image URL to sideload.
	 * @param int    $post_id   The post to attach the image to.
	 * @param string $title     Used as the image alt/title attribute.
	 */
	private static function import_featured_image( $image_url, $post_id, $title ) {
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$attachment_id = media_sideload_image( $image_url, $post_id, $title, 'id' );

		if ( ! is_wp_error( $attachment_id ) && $attachment_id ) {
			set_post_thumbnail( $post_id, $attachment_id );
		}
	}

	/**
	 * Check whether a URL resolves to a safe, publicly routable address.
	 *
	 * Validates the URL structure, resolves the hostname, and rejects private,
	 * reserved, and link-local ranges to prevent SSRF.
	 *
	 * @param string $url URL to validate.
	 * @return bool True if safe to fetch, false otherwise.
	 */
	private static function is_safe_url( string $url ): bool {
		if ( ! wp_http_validate_url( $url ) ) {
			return false;
		}

		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( empty( $host ) ) {
			return false;
		}

		$ip = gethostbyname( $host );

		$validated_ip = filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );

		return (bool) $validated_ip;
	}

	/**
	 * Cap redirect count and response size for all HTTP requests during an import run.
	 *
	 * @param array  $args Request arguments.
	 * @param string $url  Request URL.
	 * @return array
	 */
	public static function cap_import_request_args( $args, $url ) {
		$args['redirection']         = min( (int) $args['redirection'], 2 );
		$args['limit_response_size'] = 3 * 1024 * 1024; // 3MB.
		return $args;
	}

	/**
	 * Prevent requests to private or reserved addresses during import runs.
	 *
	 * Hooked to pre_http_request for the duration of each import so every outbound
	 * fetch — feed and images alike — is validated before the request is made.
	 *
	 * @param false|array|\WP_Error $preempt Return value to short-circuit the request.
	 * @param array                 $args    Request arguments.
	 * @param string                $url     Request URL.
	 * @return false|array|\WP_Error
	 */
	public static function block_ssrf_request( $preempt, $args, $url ) {
		if ( ! self::is_safe_url( $url ) ) {
			return new \WP_Error( 'ssrf_blocked', __( 'This address is on a private network, so it can\'t be imported.', 'newspack-lite-site' ) );
		}
		return $preempt;
	}
}
