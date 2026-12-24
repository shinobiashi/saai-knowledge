<?php
/**
 * Tests for the export log and the route listing what left the RAG export
 * (Issue #52).
 *
 * @package SAAI\Knowledge
 */

use SAAI\Knowledge\Export;
use SAAI\Knowledge\Export_Log;

/**
 * Class Test_Export_Log.
 *
 * The rows are written by the plugin's own Export_Log, which Plugin::boot()
 * registered for the whole process: the tests change posts the way core does
 * and read the table. $this->log is a second, unregistered instance for the
 * methods called directly (see .claude/rules/testing.md on registering a
 * service twice).
 *
 * The table itself was created for real when `init` fired, before the first
 * test: WP_UnitTestCase turns a CREATE TABLE or DROP TABLE issued inside a
 * test into its TEMPORARY form, so a test can't remove that table. The ones
 * about a missing table point the log at another name instead, see
 * without_the_table().
 */
class Test_Export_Log extends WP_UnitTestCase {

	/**
	 * An unregistered log.
	 *
	 * @var Export_Log|null
	 */
	private $log;

	/**
	 * The service whose maybe_serve_jsonl() the JSONL tests call.
	 *
	 * @var Export|null
	 */
	private $export;

	/**
	 * REST server instance under test.
	 *
	 * @var WP_REST_Server|null
	 */
	private $server;

	/**
	 * The global `$wp_rest_server` value before set_up() replaced it.
	 *
	 * @var WP_REST_Server|null
	 */
	private $original_wp_rest_server;

	/**
	 * Empties the log and sets up the REST server under test.
	 */
	public function set_up() {
		parent::set_up();

		global $wpdb, $wp_rest_server;

		// Rows are rolled back with each test, but the table outlives the
		// test database, which is rebuilt on every run: a row left by an
		// interrupted run would belong to another post with the same ID.
		// Not TRUNCATE, which commits the test's transaction.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Export_Log::table_name() ) );

		$this->log    = new Export_Log();
		$this->export = new Export();

		$this->original_wp_rest_server = $wp_rest_server;

		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;

		do_action( 'rest_api_init', $this->server );
	}

	/**
	 * Restores the global REST server replaced in set_up(), and lets go of
	 * this test's own: PHPUnit keeps every test case object until the run
	 * ends, and a server with all its routes is about a megabyte.
	 */
	public function tear_down() {
		global $wp_rest_server;

		$wp_rest_server = $this->original_wp_rest_server;

		$this->server                  = null;
		$this->export                  = null;
		$this->log                     = null;
		$this->original_wp_rest_server = null;

		parent::tear_down();
	}

	/**
	 * Creates a post, published unless $args says otherwise.
	 *
	 * @param string $post_type Post type slug.
	 * @param array  $args      Extra factory args.
	 * @return int Post ID.
	 */
	private function create_post( string $post_type = 'saai_faq', array $args = array() ): int {
		return self::factory()->post->create(
			array_merge(
				array(
					'post_type'   => $post_type,
					'post_status' => 'publish',
				),
				$args
			)
		);
	}

	/**
	 * A UTC date-time a number of seconds from now.
	 *
	 * @param int $offset Seconds to add to the current time.
	 * @return string "Y-m-d H:i:s".
	 */
	private static function gmt( int $offset = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() + $offset );
	}

	/**
	 * A UTC date a number of days ago: the rows of the list tests have to be
	 * younger than the retention on whatever day the tests run.
	 *
	 * @param int $days_ago Days before today.
	 * @return string "Y-m-d".
	 */
	private static function day( int $days_ago ): string {
		return gmdate( 'Y-m-d', time() - $days_ago * DAY_IN_SECONDS );
	}

	/**
	 * Reads a post's row.
	 *
	 * @param int $post_id Post ID.
	 * @return array{post_type: string, event: string, changed_gmt: string}|null
	 */
	private function row( int $post_id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT post_type, event, changed_gmt FROM %i WHERE post_id = %d', Export_Log::table_name(), $post_id ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Reads a post's event.
	 *
	 * @param int $post_id Post ID.
	 * @return string|null Null when the post has no row.
	 */
	private function event( int $post_id ): ?string {
		return $this->row( $post_id )['event'] ?? null;
	}

	/**
	 * Writes a row directly, for a post that doesn't have to exist.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $changed_gmt UTC "Y-m-d H:i:s".
	 * @param string $event       The event.
	 * @param string $post_type   The post type.
	 */
	private function insert_row( int $post_id, string $changed_gmt, string $event = Export_Log::EVENT_REMOVED, string $post_type = 'saai_faq' ): void {
		global $wpdb;

		$wpdb->replace(
			Export_Log::table_name(),
			array(
				'post_id'     => $post_id,
				'post_type'   => $post_type,
				'event'       => $event,
				'changed_gmt' => $changed_gmt,
			)
		);
	}

	/**
	 * Requests the deleted route.
	 *
	 * @param array<string, mixed> $params Request params.
	 * @param string               $method HTTP method.
	 * @return WP_REST_Response
	 */
	private function deleted( array $params = array(), string $method = 'GET' ): WP_REST_Response {
		return $this->server->dispatch( $this->deleted_request( $params, $method ) );
	}

	/**
	 * Builds a request for the deleted route.
	 *
	 * @param array<string, mixed> $params Request params.
	 * @param string               $method HTTP method.
	 * @return WP_REST_Request
	 */
	private function deleted_request( array $params = array(), string $method = 'GET' ): WP_REST_Request {
		$request = new WP_REST_Request( $method, '/saai-knowledge/v1/export/deleted' );

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return $request;
	}

	/**
	 * The IDs the deleted route lists.
	 *
	 * @param array<string, mixed> $params Request params.
	 * @return int[]
	 */
	private function deleted_ids( array $params = array() ): array {
		$response = $this->deleted( $params );

		$this->assertSame( 200, $response->get_status() );

		return wp_list_pluck( $response->get_data()['deleted'], 'id' );
	}

	/**
	 * The IDs the export returns.
	 *
	 * @param array<string, mixed> $params Request params.
	 * @return int[]
	 */
	private function exported_ids( array $params = array() ): array {
		$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );

		foreach ( array_merge( array( 'per_page' => 200 ), $params ) as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );

		return wp_list_pluck( $response->get_data()['records'], 'id' );
	}

	/**
	 * Runs a callback and returns the SQL it issued that names the log's
	 * table (not the two options named after it: a change that isn't
	 * recorded looks the log's start up in the options table).
	 *
	 * @param callable $callback The code to watch.
	 * @return string[]
	 */
	private function log_queries_during( callable $callback ): array {
		global $wpdb;

		$queries = array();
		$options = $wpdb->options;
		$capture = static function ( $sql ) use ( &$queries, $options ) {
			if ( str_contains( (string) $sql, Export_Log::TABLE ) && ! str_contains( (string) $sql, $options ) ) {
				$queries[] = (string) $sql;
			}

			return $sql;
		};

		add_filter( 'query', $capture, PHP_INT_MAX );

		try {
			$callback();
		} finally {
			remove_filter( 'query', $capture, PHP_INT_MAX );
		}

		return $queries;
	}

	/**
	 * Runs a callback on a site whose log table doesn't exist: under another
	 * prefix, which only Export_Log::table_name() reads (core's own table
	 * names were worked out when the prefix was set). A table the callback
	 * creates is a temporary one, dropped again here: it would otherwise
	 * live as long as the connection, into the tests that follow.
	 *
	 * @param callable $callback The code to run.
	 */
	private function without_the_table( callable $callback ): void {
		global $wpdb;

		$prefix       = $wpdb->prefix;
		$wpdb->prefix = $prefix . 'absent_';
		$suppressed   = $wpdb->suppress_errors( true );

		try {
			$callback();
		} finally {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Export_Log::table_name() ) );
			$wpdb->suppress_errors( $suppressed );

			$wpdb->prefix = $prefix;
		}
	}

	/**
	 * Whether the log's table (under the current prefix) exists.
	 *
	 * @return bool
	 */
	private function table_exists(): bool {
		global $wpdb;

		$suppressed = $wpdb->suppress_errors( true );
		$columns    = $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', Export_Log::table_name() ) );
		$wpdb->suppress_errors( $suppressed );

		return (bool) $columns;
	}

	/**
	 * A post created as published enters the export without `post_updated`.
	 */
	public function test_a_new_published_post_is_recorded_as_published() {
		$before = self::gmt();
		$id     = $this->create_post( 'saai_kb' );
		$row    = $this->row( $id );

		$this->assertSame( 'saai_kb', $row['post_type'] );
		$this->assertSame( Export_Log::EVENT_PUBLISHED, $row['event'] );
		$this->assertGreaterThanOrEqual( $before, $row['changed_gmt'] );
		$this->assertLessThanOrEqual( self::gmt(), $row['changed_gmt'] );
	}

	/**
	 * Every way out of the export: trash, a non-public status, a password,
	 * deletion, another post type.
	 *
	 * @dataProvider data_removals
	 *
	 * @param callable $remove Takes the post out of the export.
	 */
	public function test_a_post_leaving_the_export_is_recorded_as_removed( callable $remove ) {
		$id = $this->create_post( 'saai_glossary' );

		$this->set_changed( $id, self::gmt( -DAY_IN_SECONDS ) );

		$before = self::gmt();
		$remove( $id );
		$row = $this->row( $id );

		$this->assertSame( Export_Log::EVENT_REMOVED, $row['event'] );
		// The type the client knew the post under.
		$this->assertSame( 'saai_glossary', $row['post_type'] );
		$this->assertGreaterThanOrEqual( $before, $row['changed_gmt'] );
		$this->assertSame( array( $id ), $this->deleted_ids() );
	}

	/**
	 * Data provider: the ways a published post leaves the export.
	 *
	 * @return array<string, array{callable}>
	 */
	public function data_removals(): array {
		return array(
			'trashed'                    => array(
				static function ( int $id ) {
					wp_trash_post( $id );
				},
			),
			'back to draft'              => array(
				static function ( int $id ) {
					wp_update_post(
						array(
							'ID'          => $id,
							'post_status' => 'draft',
						)
					);
				},
			),
			'pending review'             => array(
				static function ( int $id ) {
					wp_update_post(
						array(
							'ID'          => $id,
							'post_status' => 'pending',
						)
					);
				},
			),
			'made private'               => array(
				static function ( int $id ) {
					wp_update_post(
						array(
							'ID'          => $id,
							'post_status' => 'private',
						)
					);
				},
			),
			'scheduled again'            => array(
				static function ( int $id ) {
					wp_update_post(
						array(
							'ID'            => $id,
							'post_status'   => 'future',
							'post_date'     => self::gmt( DAY_IN_SECONDS ),
							'post_date_gmt' => self::gmt( DAY_IN_SECONDS ),
						)
					);
				},
			),
			'password-protected'         => array(
				static function ( int $id ) {
					wp_update_post(
						array(
							'ID'            => $id,
							'post_password' => 'secret',
						)
					);
				},
			),
			// REST `force=true` and `wp post delete --force` never trash first.
			'deleted'                    => array(
				static function ( int $id ) {
					wp_delete_post( $id, true );
				},
			),
			'moved to another post type' => array(
				static function ( int $id ) {
					wp_update_post(
						array(
							'ID'        => $id,
							'post_type' => 'post',
						)
					);
				},
			),
		);
	}

	/**
	 * Moves a post's row to another time.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $changed_gmt UTC "Y-m-d H:i:s".
	 */
	private function set_changed( int $post_id, string $changed_gmt ): void {
		global $wpdb;

		$wpdb->update( Export_Log::table_name(), array( 'changed_gmt' => $changed_gmt ), array( 'post_id' => $post_id ) );
	}

	/**
	 * The client was told when the post was trashed. Emptying the trash must
	 * not tell it again, with a later time.
	 */
	public function test_deleting_a_trashed_post_keeps_the_time_it_was_trashed() {
		$id = $this->create_post();

		wp_trash_post( $id );
		$this->set_changed( $id, '2026-01-02 03:04:05' );
		wp_delete_post( $id, true );

		$this->assertNull( get_post( $id ) );
		$this->assertSame(
			array(
				'post_type'   => 'saai_faq',
				'event'       => Export_Log::EVENT_REMOVED,
				'changed_gmt' => '2026-01-02 03:04:05',
			),
			$this->row( $id )
		);
	}

	/**
	 * The route is public: it must not list a post nobody could ever read,
	 * nor one of another post type.
	 */
	public function test_a_post_that_was_never_in_the_export_is_not_recorded() {
		$draft     = $this->create_post( 'saai_faq', array( 'post_status' => 'draft' ) );
		$deleted   = $this->create_post( 'saai_faq', array( 'post_status' => 'draft' ) );
		$protected = $this->create_post( 'saai_kb', array( 'post_password' => 'secret' ) );
		$private   = $this->create_post( 'saai_kb', array( 'post_status' => 'private' ) );
		$scheduled = $this->create_post(
			'saai_glossary',
			array(
				'post_status' => 'future',
				'post_date'   => self::gmt( DAY_IN_SECONDS ),
			)
		);
		$post      = $this->create_post( 'post' );
		$page      = $this->create_post( 'page' );

		wp_trash_post( $draft );
		wp_delete_post( $deleted, true );
		wp_trash_post( $protected );
		wp_trash_post( $private );
		wp_trash_post( $scheduled );
		wp_trash_post( $post );
		wp_delete_post( $page, true );

		foreach ( array( $draft, $deleted, $protected, $private, $scheduled, $post, $page ) as $id ) {
			$this->assertNull( $this->row( $id ), "Post {$id} has a row." );
		}

		$this->assertSame( array(), $this->deleted_ids() );
	}

	/**
	 * A post that comes back takes its own row out of the removed ones: a
	 * client that upserts the export and then applies this list must not
	 * delete what is public again.
	 *
	 * @dataProvider data_returns
	 *
	 * @param callable $remove  Takes the post out of the export.
	 * @param callable $restore Brings it back.
	 */
	public function test_a_post_entering_the_export_again_is_recorded_as_published( callable $remove, callable $restore ) {
		$id = $this->create_post();

		$remove( $id );
		$this->assertSame( Export_Log::EVENT_REMOVED, $this->event( $id ) );

		$this->set_changed( $id, self::gmt( -DAY_IN_SECONDS ) );

		$before = self::gmt();
		$restore( $id );
		$row = $this->row( $id );

		$this->assertSame( Export_Log::EVENT_PUBLISHED, $row['event'] );
		$this->assertGreaterThanOrEqual( $before, $row['changed_gmt'] );
		$this->assertSame( array(), $this->deleted_ids() );
		$this->assertSame( array( $id ), $this->exported_ids() );
	}

	/**
	 * Data provider: a way out of the export and the way back.
	 *
	 * @return array<string, array{callable, callable}>
	 */
	public function data_returns(): array {
		$set_status = static function ( string $status ): callable {
			return static function ( int $id ) use ( $status ) {
				wp_update_post(
					array(
						'ID'          => $id,
						'post_status' => $status,
					)
				);
			};
		};

		return array(
			'drafted, then published'           => array( $set_status( 'draft' ), $set_status( 'publish' ) ),
			'trashed, restored, then published' => array(
				static function ( int $id ) {
					wp_trash_post( $id );
				},
				static function ( int $id ) use ( $set_status ) {
					wp_untrash_post( $id );
					$set_status( 'publish' )( $id );
				},
			),
			'password set, then removed'        => array(
				static function ( int $id ) {
					wp_update_post(
						array(
							'ID'            => $id,
							'post_password' => 'secret',
						)
					);
				},
				static function ( int $id ) {
					wp_update_post(
						array(
							'ID'            => $id,
							'post_password' => '',
						)
					);
				},
			),
			// The path core's cron job takes: no wp_update_post(), no `post_updated`.
			'scheduled, then published by core' => array(
				static function ( int $id ) {
					wp_update_post(
						array(
							'ID'            => $id,
							'post_status'   => 'future',
							'post_date'     => self::gmt( DAY_IN_SECONDS ),
							'post_date_gmt' => self::gmt( DAY_IN_SECONDS ),
						)
					);
				},
				static function ( int $id ) {
					wp_publish_post( $id );
				},
			),
		);
	}

	/**
	 * A post coming in from another post type enters the export as well.
	 */
	public function test_a_post_moved_into_an_exported_type_is_recorded_as_published() {
		$id = $this->create_post( 'post' );

		$this->assertNull( $this->row( $id ) );

		wp_update_post(
			array(
				'ID'        => $id,
				'post_type' => 'saai_kb',
			)
		);

		$this->assertSame( Export_Log::EVENT_PUBLISHED, $this->event( $id ) );
		$this->assertSame( 'saai_kb', $this->row( $id )['post_type'] );
	}

	/**
	 * What the log calls "in the export" has to be what the export returns:
	 * if the two drifted apart, a post would be listed as removed while
	 * still exported, or the other way round.
	 */
	public function test_is_exportable_agrees_with_the_export() {
		$expected = array();

		foreach ( array( 'publish', 'draft', 'pending', 'private', 'future', 'trash' ) as $status ) {
			foreach ( array( '', 'secret' ) as $password ) {
				$id = $this->create_post(
					'saai_kb',
					array(
						'post_status'   => $status,
						'post_password' => $password,
						'post_date'     => self::gmt( 'future' === $status ? DAY_IN_SECONDS : -HOUR_IN_SECONDS ),
					)
				);

				$this->assertSame( $status, get_post_status( $id ) );

				$expected[ $id ] = Export_Log::is_exportable( get_post( $id ) );
			}
		}

		$other_type              = $this->create_post( 'post' );
		$expected[ $other_type ] = Export_Log::is_exportable( get_post( $other_type ) );

		$exported = $this->exported_ids();

		foreach ( $expected as $id => $exportable ) {
			$this->assertSame( $exportable, in_array( $id, $exported, true ), "Post {$id} (" . get_post_status( $id ) . ')' );
		}

		$this->assertCount( 1, array_filter( $expected ) );

		// The same three post types on both sides.
		$post_types = new ReflectionMethod( Export::class, 'post_types' );

		$this->assertSame( Export_Log::POST_TYPES, array_values( $post_types->invoke( $this->export ) ) );

		foreach ( Export_Log::POST_TYPES as $post_type ) {
			$id = $this->create_post( $post_type );

			$this->assertTrue( Export_Log::is_exportable( get_post( $id ) ) );
			$this->assertContains( $id, $this->exported_ids() );
		}
	}

	/**
	 * The deleted route should be registered, public, GET-only, and take the
	 * export's params except `page`.
	 */
	public function test_deleted_route_is_registered_and_public() {
		$routes = $this->server->get_routes();

		$this->assertArrayHasKey( '/saai-knowledge/v1/export/deleted', $routes );

		$route = $routes['/saai-knowledge/v1/export/deleted'][0];

		$this->assertSame( array( 'GET' => true ), $route['methods'] );
		$this->assertSame( '__return_true', $route['permission_callback'] );
		$this->assertSame( array( 'types', 'format', 'modified_after', 'cursor', 'per_page' ), array_keys( $route['args'] ) );

		// The export's own params are not changed by the ones derived from them.
		$export = $routes['/saai-knowledge/v1/export'][0];

		$this->assertArrayHasKey( 'page', $export['args'] );
		$this->assertNotSame( $export['args']['types']['description'], $route['args']['types']['description'] );

		$schema = $this->server->dispatch( new WP_REST_Request( 'OPTIONS', '/saai-knowledge/v1/export/deleted' ) )->get_data()['schema'];

		$this->assertSame( 'saai-knowledge-export-deleted', $schema['title'] );
	}

	/**
	 * The envelope: what was removed, and nothing about why or what it was.
	 */
	public function test_deleted_lists_removed_posts_only() {
		$trashed     = $this->create_post( 'saai_faq' );
		$republished = $this->create_post( 'saai_kb' );
		$this->create_post( 'saai_glossary' );

		$day = self::day( 5 );

		wp_trash_post( $trashed );
		$this->set_changed( $trashed, "{$day} 05:06:07" );

		wp_trash_post( $republished );
		wp_untrash_post( $republished );
		wp_publish_post( $republished );

		$response = $this->deleted();
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'per_page', 'next_cursor', 'complete_since', 'deleted' ), array_keys( $data ) );
		$this->assertSame( 50, $data['per_page'] );
		$this->assertNull( $data['next_cursor'] );
		$this->assertSame(
			array(
				array(
					'id'         => $trashed,
					'type'       => 'faq',
					'deleted_at' => "{$day}T05:06:07Z",
				),
			),
			$data['deleted']
		);
		$this->assertArrayNotHasKey( 'X-SAAI-Next-Cursor', $response->get_headers() );
	}

	/**
	 * `types` narrows the list the way it narrows the export.
	 */
	public function test_deleted_filters_by_types() {
		$this->insert_row( 11, self::day( 5 ) . ' 00:00:00', Export_Log::EVENT_REMOVED, 'saai_faq' );
		$this->insert_row( 12, self::day( 4 ) . ' 00:00:00', Export_Log::EVENT_REMOVED, 'saai_kb' );
		$this->insert_row( 13, self::day( 3 ) . ' 00:00:00', Export_Log::EVENT_REMOVED, 'saai_glossary' );

		$this->assertSame( array( 11, 12, 13 ), $this->deleted_ids() );
		$this->assertSame( array( 12 ), $this->deleted_ids( array( 'types' => 'kb' ) ) );
		$this->assertSame( array( 11, 13 ), $this->deleted_ids( array( 'types' => 'glossary,faq' ) ) );
		$this->assertSame( array(), $this->deleted_ids( array( 'types' => 'product' ) ) );

		$types = wp_list_pluck( $this->deleted()->get_data()['deleted'], 'type' );

		$this->assertSame( array( 'faq', 'kb', 'glossary' ), $types );
	}

	/**
	 * `modified_after` is inclusive and compared in UTC whatever the site's
	 * timezone is, like the export's.
	 */
	public function test_deleted_modified_after_is_inclusive_and_in_utc() {
		$day = self::day( 5 );

		$this->insert_row( 21, "{$day} 02:59:59" );
		$this->insert_row( 22, "{$day} 03:00:00" );
		$this->insert_row( 23, "{$day} 03:00:01" );

		$previous_timezone = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'Asia/Tokyo' );

		try {
			$from_utc    = $this->deleted_ids( array( 'modified_after' => "{$day}T03:00:00Z" ) );
			$from_offset = $this->deleted_ids( array( 'modified_after' => "{$day}T12:00:00+09:00" ) );
			$later       = $this->deleted_ids( array( 'modified_after' => "{$day}T03:00:01Z" ) );
		} finally {
			update_option( 'timezone_string', $previous_timezone );
		}

		$this->assertSame( array( 22, 23 ), $from_utc );
		$this->assertSame( array( 22, 23 ), $from_offset );
		$this->assertSame( array( 23 ), $later );
		$this->assertSame( array( 21, 22, 23 ), $this->deleted_ids( array( 'modified_after' => '' ) ) );
		$this->assertSame( 400, $this->deleted( array( 'modified_after' => 'not-a-date' ) )->get_status() );
	}

	/**
	 * Emptying the trash removes many posts within one second: the cursor has
	 * to tell them apart by ID, and the walk must end.
	 */
	public function test_deleted_cursor_walks_rows_of_the_same_second() {
		$first  = self::day( 5 );
		$second = self::day( 4 );

		$this->insert_row( 35, "{$first} 00:00:00" );
		$this->insert_row( 31, "{$second} 00:00:00" );
		$this->insert_row( 34, "{$second} 00:00:00" );
		$this->insert_row( 32, "{$second} 00:00:00" );
		$this->insert_row( 33, self::day( 3 ) . ' 00:00:00' );
		// A published row in between is not part of the list.
		$this->insert_row( 36, "{$second} 00:00:00", Export_Log::EVENT_PUBLISHED );

		$params = array( 'per_page' => 2 );
		$ids    = array();
		$pages  = 0;

		do {
			$response = $this->deleted( $params );
			$data     = $response->get_data();
			$ids      = array_merge( $ids, wp_list_pluck( $data['deleted'], 'id' ) );

			$this->assertLessThanOrEqual( 2, count( $data['deleted'] ) );
			$this->assertSame( $data['next_cursor'], $response->get_headers()['X-SAAI-Next-Cursor'] ?? null );
			$this->assertLessThan( 10, ++$pages, 'The walk does not end.' );

			$params['cursor'] = $data['next_cursor'];
		} while ( null !== $data['next_cursor'] );

		$this->assertSame( array( 35, 31, 32, 34, 33 ), $ids );
		$this->assertSame( 3, $pages );
		$this->assertSame( array( 35, 31, 32, 34, 33 ), $this->deleted_ids() );

		// The cursor narrows the other filters instead of replacing them.
		$this->assertSame(
			array( 34, 33 ),
			$this->deleted_ids(
				array(
					'cursor'         => str_replace( '-', '', $second ) . '000000-32',
					'modified_after' => "{$second}T00:00:00Z",
				)
			)
		);
	}

	/**
	 * WordPress matches a route whatever the case of its path, and the
	 * request has the path as it was sent. Each route still takes its own
	 * cursors, and only those.
	 */
	public function test_each_route_takes_its_own_cursors_whatever_the_case_of_the_path() {
		$cursors  = array( '20260101000000-1', '20260101000000-1-20260101000000', 'p20260101000000-1' );
		$statuses = array();

		foreach ( array( '/saai-knowledge/v1/EXPORT/DELETED', '/saai-knowledge/v1/EXPORT' ) as $route ) {
			foreach ( $cursors as $cursor ) {
				$request = new WP_REST_Request( 'GET', $route );
				$request->set_param( 'cursor', $cursor );

				$statuses[ $route ][] = $this->server->dispatch( $request )->get_status();
			}
		}

		$this->assertSame(
			array(
				'/saai-knowledge/v1/EXPORT/DELETED' => array( 200, 400, 400 ),
				'/saai-knowledge/v1/EXPORT'         => array( 400, 200, 200 ),
			),
			$statuses
		);
	}

	/**
	 * An unusable cursor or page size is an error: ignoring it would restart
	 * the sync, or end it early.
	 */
	public function test_deleted_rejects_invalid_params() {
		foreach (
			array(
				array( 'cursor' => 'nonsense' ),
				array( 'cursor' => '20261341000000-1' ),
				// The export's cursors.
				array( 'cursor' => '20260101000000-1-20260101000000' ),
				array( 'cursor' => 'p20260101000000-1' ),
				array( 'per_page' => 0 ),
				array( 'per_page' => 201 ),
				array( 'format' => 'csv' ),
			) as $params
		) {
			$response = $this->deleted( $params );

			$this->assertSame( 400, $response->get_status(), wp_json_encode( $params ) );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		}

		$this->assertSame( 200, $this->deleted( array( 'per_page' => 200 ) )->get_status() );
	}

	/**
	 * JSONL has no envelope: one row per line, and the cursor and
	 * complete_since in headers a cross-origin client may read.
	 */
	public function test_deleted_jsonl_is_one_row_per_line_with_headers() {
		$first  = self::day( 5 );
		$second = self::day( 4 );

		$this->insert_row( 41, "{$first} 00:00:00", Export_Log::EVENT_REMOVED, 'saai_kb' );
		$this->insert_row( 42, "{$second} 00:00:00" );
		$this->insert_row( 43, self::day( 3 ) . ' 00:00:00' );

		$request  = $this->deleted_request(
			array(
				'format'   => 'jsonl',
				'per_page' => 2,
			)
		);
		$response = $this->server->dispatch( $request );

		ob_start();
		$served = $this->export->maybe_serve_jsonl( false, $response, $request, $this->server );
		$body   = ob_get_clean();

		$this->assertTrue( $served );
		$this->assertSame(
			'{"id":41,"type":"kb","deleted_at":"' . $first . 'T00:00:00Z"}' . "\n" . '{"id":42,"type":"faq","deleted_at":"' . $second . 'T00:00:00Z"}' . "\n",
			$body
		);

		$headers = $response->get_headers();

		$this->assertSame( str_replace( '-', '', $second ) . '000000-42', $headers['X-SAAI-Next-Cursor'] );
		$this->assertSame( $response->get_data()['complete_since'], $headers['X-SAAI-Complete-Since'] );
		// UTC, and marked as such: a client compares it with a time of its own.
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $headers['X-SAAI-Complete-Since'] );

		// The JSON response of the same route is left to core.
		$json = $this->deleted_request();

		$this->assertFalse( $this->export->maybe_serve_jsonl( false, $this->server->dispatch( $json ), $json, $this->server ) );
		$this->assertArrayHasKey( 'X-SAAI-Complete-Since', $this->server->dispatch( $json )->get_headers() );

		$other = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );

		remove_all_filters( 'rest_exposed_cors_headers' );
		( new Export() )->register();

		$this->assertSame( array( 'Link', 'X-SAAI-Next-Cursor', 'X-SAAI-Complete-Since' ), apply_filters( 'rest_exposed_cors_headers', array( 'Link' ), $request ) );
		$this->assertSame( array( 'Link', 'X-SAAI-Next-Cursor' ), apply_filters( 'rest_exposed_cors_headers', array( 'Link' ), $other ) );
	}

	/**
	 * A HEAD request gets the headers and no body, and an error is left for
	 * core to serve as JSON.
	 */
	public function test_deleted_jsonl_serves_no_body_for_head_or_errors() {
		$this->insert_row( 51, self::day( 5 ) . ' 00:00:00' );

		$head     = $this->deleted_request( array( 'format' => 'jsonl' ), 'HEAD' );
		$response = $this->server->dispatch( $head );

		ob_start();
		$served = $this->export->maybe_serve_jsonl( false, $response, $head, $this->server );
		$body   = ob_get_clean();

		$this->assertTrue( $served );
		$this->assertSame( '', $body );
		$this->assertArrayHasKey( 'X-SAAI-Complete-Since', $response->get_headers() );

		$invalid = $this->deleted_request(
			array(
				'format' => 'jsonl',
				'cursor' => 'nonsense',
			)
		);
		$error   = $this->server->dispatch( $invalid );

		ob_start();
		$served = $this->export->maybe_serve_jsonl( false, $error, $invalid, $this->server );
		$body   = ob_get_clean();

		$this->assertSame( 400, $error->get_status() );
		$this->assertFalse( $served );
		$this->assertSame( '', $body );
	}

	/**
	 * `complete_since` is the later of "the log started" and "rows expire":
	 * before it, an empty list doesn't mean that nothing was removed.
	 */
	public function test_complete_since_is_the_later_of_the_start_and_the_retention() {
		$recent = self::gmt( -10 * DAY_IN_SECONDS );

		update_option( Export_Log::SINCE_OPTION, $recent );

		$this->assertSame( $recent, $this->log->complete_since() );
		$this->assertSame( mysql_to_rfc3339( $recent ) . 'Z', $this->deleted()->get_data()['complete_since'] );

		update_option( Export_Log::SINCE_OPTION, self::gmt( -200 * DAY_IN_SECONDS ) );

		$this->assertEqualsWithDelta( time() - Export_Log::RETENTION_DAYS * DAY_IN_SECONDS, strtotime( $this->log->complete_since() . ' UTC' ), 5 );

		// Unknown means "from now": every client does a full sync.
		foreach ( array( false, '', 'yesterday', array( '2026-01-01 00:00:00' ) ) as $unusable ) {
			if ( false === $unusable ) {
				delete_option( Export_Log::SINCE_OPTION );
			} else {
				update_option( Export_Log::SINCE_OPTION, $unusable );
			}

			$this->assertEqualsWithDelta( time(), strtotime( $this->log->complete_since() . ' UTC' ), 5 );
		}
	}

	/**
	 * The times are UTC as they are stored, whatever the site's timezone.
	 * Core's mysql_to_rfc3339() reads its argument in the site's timezone,
	 * where the hour that daylight saving time skips doesn't exist: PHP
	 * moves such a time an hour on, and the "Z" would then be wrong.
	 */
	public function test_times_are_utc_whatever_the_site_timezone() {
		update_option( 'timezone_string', 'America/New_York' );

		// 02:30 on the day New York's clocks go from 02:00 straight to 03:00:
		// the second Sunday of March. Next year's, so that the row is never
		// older than the retention.
		$day = gmdate( 'Y-m-d', strtotime( 'second sunday of march ' . ( (int) gmdate( 'Y' ) + 1 ) . ' UTC' ) );

		$this->assertSame( '03:30', ( new DateTimeImmutable( "{$day} 02:30:00", new DateTimeZone( 'America/New_York' ) ) )->format( 'H:i' ), 'New York should skip this time.' );

		$this->insert_row( 81, "{$day} 02:30:00" );
		update_option( Export_Log::SINCE_OPTION, "{$day} 02:30:00" );

		$response = $this->deleted();
		$data     = $response->get_data();

		$this->assertSame( "{$day}T02:30:00Z", $data['deleted'][0]['deleted_at'] );
		$this->assertSame( "{$day}T02:30:00Z", $data['complete_since'] );
		$this->assertSame( "{$day}T02:30:00Z", $response->get_headers()['X-SAAI-Complete-Since'] );
	}

	/**
	 * Expired rows are deleted when a row is written, and a site where no
	 * post is published or withdrawn for months writes none. The list must
	 * not go back further than the retention all the same: the route is
	 * public, and 90 days is what it says it keeps.
	 */
	public function test_expired_rows_are_not_listed_while_they_wait_to_be_deleted() {
		$expired = self::gmt( -( Export_Log::RETENTION_DAYS + 1 ) * DAY_IN_SECONDS );

		$this->insert_row( 71, $expired );
		$this->insert_row( 72, $expired, Export_Log::EVENT_REMOVED, 'saai_kb' );
		$this->insert_row( 73, self::gmt( -( Export_Log::RETENTION_DAYS - 1 ) * DAY_IN_SECONDS ) );
		$this->insert_row( 74, self::gmt( -DAY_IN_SECONDS ) );

		$this->assertSame( array( 73, 74 ), $this->deleted_ids() );
		$this->assertSame( array( 73, 74 ), $this->deleted_ids( array( 'modified_after' => '2000-01-01T00:00:00Z' ) ) );
		$this->assertSame( array(), $this->deleted_ids( array( 'types' => 'kb' ) ) );
		$this->assertSame( array( 74 ), $this->deleted_ids( array( 'modified_after' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 2 * DAY_IN_SECONDS ) ) ) );

		// Page by page as well.
		$first = $this->deleted( array( 'per_page' => 1 ) )->get_data();

		$this->assertSame( array( 73 ), wp_list_pluck( $first['deleted'], 'id' ) );
		$this->assertSame(
			array( 74 ),
			$this->deleted_ids(
				array(
					'per_page' => 1,
					'cursor'   => $first['next_cursor'],
				)
			)
		);

		// Still there: reading is not what deletes them.
		$this->assertNotNull( $this->row( 71 ) );
	}

	/**
	 * Expired rows go when a row is written, once per instance (once an
	 * hour in a long-running process): moving many posts to the trash in
	 * one request must not run one DELETE per post.
	 */
	public function test_expired_rows_are_deleted_while_writing() {
		$post = get_post( $this->create_post() );

		$this->insert_row( 61, self::gmt( -( Export_Log::RETENTION_DAYS + 1 ) * DAY_IN_SECONDS ) );
		$this->insert_row( 62, self::gmt( -( Export_Log::RETENTION_DAYS - 1 ) * DAY_IN_SECONDS ) );
		$this->insert_row( 63, self::gmt( -( Export_Log::RETENTION_DAYS + 1 ) * DAY_IN_SECONDS ), Export_Log::EVENT_PUBLISHED );

		// Reading never deletes.
		$this->assertSame( array( 62 ), $this->deleted_ids() );
		$this->assertNotNull( $this->row( 61 ) );
		$this->assertNotNull( $this->row( 63 ) );

		$this->log->handle_status_transition( 'publish', 'draft', $post );

		$this->assertNull( $this->row( 61 ) );
		$this->assertNotNull( $this->row( 62 ) );
		$this->assertNull( $this->row( 63 ) );

		$this->insert_row( 64, self::gmt( -( Export_Log::RETENTION_DAYS + 1 ) * DAY_IN_SECONDS ) );

		$queries = $this->log_queries_during(
			function () use ( $post ) {
				$this->log->handle_status_transition( 'publish', 'draft', $post );
			}
		);

		$this->assertCount( 1, $queries );
		$this->assertNotNull( $this->row( 64 ) );
	}

	/**
	 * Until the table is installed nothing is written, and the list is an
	 * error: an empty one would say that nothing was removed.
	 */
	public function test_nothing_is_recorded_or_listed_before_the_table_is_installed() {
		$id = $this->create_post();

		update_option( Export_Log::SCHEMA_OPTION, 'retry:' . ( time() + HOUR_IN_SECONDS ) );

		$queries = $this->log_queries_during(
			function () use ( $id ) {
				wp_trash_post( $id );
				$this->create_post( 'saai_kb' );
				$this->log->maybe_install();
			}
		);

		$this->assertSame( array(), $queries );
		$this->assertSame( Export_Log::EVENT_PUBLISHED, $this->event( $id ) );

		$response = $this->deleted();

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'saai_export_log_unavailable', $response->get_data()['code'] );
	}

	/**
	 * A change made while the log waits to try a failed install again is
	 * not recorded. The log has to lose its start there and then: the
	 * install that succeeds an hour later would otherwise carry on a log
	 * that says it is complete, with that change missing from it.
	 */
	public function test_a_change_missed_while_an_install_waits_starts_the_log_over() {
		$id = $this->create_post();

		$this->insert_row( 71, self::gmt( -5 * DAY_IN_SECONDS ) );

		update_option( Export_Log::SINCE_OPTION, self::gmt( -10 * DAY_IN_SECONDS ) );
		update_option( Export_Log::SCHEMA_OPTION, 'retry:' . ( time() + HOUR_IN_SECONDS ) );

		wp_trash_post( $id );

		$this->assertFalse( get_option( Export_Log::SINCE_OPTION ) );

		update_option( Export_Log::SCHEMA_OPTION, 'retry:' . ( time() - 1 ) );
		$this->log->maybe_install();

		$this->assertTrue( $this->log->is_ready() );
		$this->assertEqualsWithDelta( time(), strtotime( get_option( Export_Log::SINCE_OPTION ) . ' UTC' ), 5 );
		// Empty: the trashed post never got a row, and the rows from before
		// went with the old start.
		$this->assertSame( array(), $this->deleted_ids() );
		$this->assertNull( $this->row( 71 ) );
	}

	/**
	 * A failed install doesn't stop the log by itself: when nothing the
	 * export returns changed until one succeeds, nothing is missing, and no
	 * client has to sync in full.
	 */
	public function test_an_install_that_waited_with_nothing_missed_keeps_the_log() {
		$since = self::gmt( -10 * DAY_IN_SECONDS );

		$this->insert_row( 71, self::gmt( -5 * DAY_IN_SECONDS ) );

		update_option( Export_Log::SINCE_OPTION, $since );
		update_option( Export_Log::SCHEMA_OPTION, 'retry:' . ( time() + HOUR_IN_SECONDS ) );

		// Neither was ever in the export: a draft, and a post of another type.
		wp_trash_post( $this->create_post( 'saai_faq', array( 'post_status' => 'draft' ) ) );
		wp_trash_post( self::factory()->post->create() );

		update_option( Export_Log::SCHEMA_OPTION, 'retry:' . ( time() - 1 ) );
		$this->log->maybe_install();

		$this->assertTrue( $this->log->is_ready() );
		$this->assertSame( $since, get_option( Export_Log::SINCE_OPTION ) );
		$this->assertSame( array( 71 ), $this->deleted_ids() );
	}

	/**
	 * A process that began while the log was stopped goes on seeing it
	 * stopped after another request has started it again, and records
	 * nothing. Its changes are missing from the new log, so it has to stop
	 * that one too — in the database, where the new start is, and not in
	 * its own view of the options.
	 */
	public function test_a_change_missed_by_a_process_with_an_old_view_stops_the_new_log() {
		global $wpdb;

		$id      = $this->create_post();
		$started = static function () use ( $wpdb ) {
			return $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, Export_Log::SINCE_OPTION ) );
		};

		// This process's view: no start. The database: started again.
		$alloptions = wp_load_alloptions();
		unset( $alloptions[ Export_Log::SINCE_OPTION ] );
		wp_cache_set( 'alloptions', $alloptions, 'options' );
		wp_cache_delete( Export_Log::SINCE_OPTION, 'options' );
		wp_cache_set( 'notoptions', array( Export_Log::SINCE_OPTION => true ) + (array) wp_cache_get( 'notoptions', 'options' ), 'options' );

		$this->assertFalse( $this->log->is_ready() );
		$this->assertNotNull( $started() );

		wp_trash_post( $id );

		$this->assertSame( Export_Log::EVENT_PUBLISHED, $this->event( $id ) );
		$this->assertNull( $started() );
	}

	/**
	 * A failed read is an error too. With the table still there it was a
	 * passing failure, and a read loses nothing: the log stays as it is.
	 */
	public function test_a_failed_read_is_an_error_and_leaves_the_log_as_it_is() {
		global $wpdb;

		$since = self::gmt( -10 * DAY_IN_SECONDS );

		update_option( Export_Log::SINCE_OPTION, $since );
		$this->insert_row( 71, self::day( 5 ) . ' 00:00:00' );

		$break = static function ( string $sql ): string {
			return str_contains( $sql, 'SELECT post_id, post_type, changed_gmt' ) ? 'SELECT broken FROM' : $sql;
		};

		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		$response = $this->deleted();
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'saai_export_log_unavailable', $response->get_data()['code'] );
		$this->assertTrue( $this->log->is_ready() );
		$this->assertSame( $since, get_option( Export_Log::SINCE_OPTION ) );
		$this->assertSame( array( 71 ), $this->deleted_ids() );
	}

	/**
	 * A read that fails because the table is gone (a site moved without its
	 * custom tables: both options still say the log is running) stops the
	 * log. The next request then creates the table, and the log starts from
	 * there.
	 */
	public function test_a_read_from_a_missing_table_stops_the_log() {
		update_option( Export_Log::SINCE_OPTION, '2026-01-01 00:00:00' );

		$this->without_the_table(
			function () {
				$this->assertTrue( $this->log->is_ready() );

				$this->assertSame( 500, $this->deleted()->get_status() );
				$this->assertFalse( get_option( Export_Log::SINCE_OPTION ) );
				$this->assertFalse( $this->log->is_ready() );

				$this->log->maybe_install();

				$this->assertTrue( $this->log->is_ready() );
				$this->assertTrue( $this->table_exists() );
				$this->assertEqualsWithDelta( time(), strtotime( get_option( Export_Log::SINCE_OPTION ) . ' UTC' ), 5 );
				$this->assertSame( array(), $this->deleted_ids() );
			}
		);
	}

	/**
	 * A row that could not be written is a removal no client will be told
	 * about. The log has to start over, so that complete_since sends every
	 * client to a full sync, even though the table itself is fine.
	 */
	public function test_a_failed_write_starts_the_log_over() {
		$id = $this->create_post();

		update_option( Export_Log::SINCE_OPTION, self::gmt( -10 * DAY_IN_SECONDS ) );

		$this->fail_writes_during(
			static function () use ( $id ) {
				wp_trash_post( $id );
			}
		);

		$this->assertSame( Export_Log::EVENT_PUBLISHED, $this->event( $id ) );
		$this->assertFalse( $this->log->is_ready() );
		$this->assertEqualsWithDelta( time(), strtotime( $this->log->complete_since() . ' UTC' ), 5 );

		$this->log->maybe_install();

		$this->assertTrue( $this->log->is_ready() );
		$this->assertEqualsWithDelta( time(), strtotime( get_option( Export_Log::SINCE_OPTION ) . ' UTC' ), 5 );
		$this->assertSame( mysql_to_rfc3339( get_option( Export_Log::SINCE_OPTION ) ) . 'Z', $this->deleted()->get_data()['complete_since'] );
	}

	/**
	 * The other direction: the row that could not be written is the one that
	 * takes a post out of the removed ones. Its old row would go on telling
	 * clients to delete a post that is public, so the new log starts empty.
	 */
	public function test_a_failed_write_of_a_return_does_not_leave_the_post_listed() {
		$id = $this->create_post();

		wp_trash_post( $id );

		$this->assertSame( array( $id ), $this->deleted_ids() );

		$this->fail_writes_during(
			static function () use ( $id ) {
				wp_untrash_post( $id );
				wp_publish_post( $id );
			}
		);

		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( Export_Log::EVENT_REMOVED, $this->event( $id ) );
		$this->assertSame( 500, $this->deleted()->get_status() );

		$this->log->maybe_install();

		$this->assertSame( array(), $this->deleted_ids() );
		$this->assertNull( $this->row( $id ) );
		$this->assertContains( $id, $this->exported_ids() );
	}

	/**
	 * Stores a status as another request would: in the table, while this
	 * process keeps its own, older copy of the post in the object cache.
	 *
	 * @param int                   $post_id Post ID.
	 * @param array<string, string> $fields  Columns of the posts table.
	 */
	private function store_elsewhere( int $post_id, array $fields ): void {
		global $wpdb;

		$wpdb->update( $wpdb->posts, $fields, array( 'ID' => $post_id ) );
	}

	/**
	 * Two requests change one post, and the one that changed it first runs
	 * its hooks last: the event it brings is older than the row it is about
	 * to replace. The row has to follow the post as it is stored, not the
	 * request that happened to write last.
	 *
	 * Request A took the post out of the export, request B put it back
	 * after that, and only then does A's hook run. A's process still holds
	 * its own copy of the post in the object cache, so the stored post is
	 * read from the table.
	 */
	public function test_a_late_removal_does_not_replace_a_newer_return() {
		$id        = $this->create_post();
		$published = get_post( $id );

		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'draft',
			)
		);

		$draft = get_post( $id );

		// Request B, in another process.
		$this->store_elsewhere( $id, array( 'post_status' => 'publish' ) );
		$this->insert_row( $id, self::gmt(), Export_Log::EVENT_PUBLISHED );

		$this->assertSame( 'draft', get_post_status( $id ), 'This process should still see its own copy.' );

		// Request A's hook, at last.
		$this->log->handle_post_updated( $id, $draft, $published );

		$this->assertSame( Export_Log::EVENT_PUBLISHED, $this->event( $id ) );
		$this->assertSame( array(), $this->deleted_ids() );
	}

	/**
	 * The other way round, and the one that keeps a withdrawn answer in a
	 * client: request A published the post, request B took it out after
	 * that, and A's hook runs last.
	 */
	public function test_a_late_return_does_not_replace_a_newer_removal() {
		$id = $this->create_post( 'saai_kb', array( 'post_status' => 'draft' ) );

		wp_publish_post( $id );

		$published = get_post( $id );

		$this->assertSame( Export_Log::EVENT_PUBLISHED, $this->event( $id ) );

		// Request B, in another process.
		$this->store_elsewhere( $id, array( 'post_status' => 'draft' ) );
		$this->insert_row( $id, self::gmt(), Export_Log::EVENT_REMOVED, 'saai_kb' );

		$this->assertSame( 'publish', get_post_status( $id ), 'This process should still see its own copy.' );

		// Request A's hook, at last.
		$this->log->handle_status_transition( 'publish', 'draft', $published );

		$this->assertSame( Export_Log::EVENT_REMOVED, $this->event( $id ) );
		$this->assertSame( array( $id ), $this->deleted_ids() );
	}

	/**
	 * A post deleted by another request before the hook of the one that
	 * published it runs: no stored post is a post that is out.
	 */
	public function test_a_late_return_of_a_post_deleted_since_is_a_removal() {
		global $wpdb;

		$id        = $this->create_post();
		$published = get_post( $id );

		// Request B, in another process.
		$wpdb->delete( $wpdb->posts, array( 'ID' => $id ) );
		$this->insert_row( $id, self::gmt(), Export_Log::EVENT_REMOVED );

		$this->assertInstanceOf( WP_Post::class, get_post( $id ), 'This process should still see its own copy.' );

		$this->log->handle_status_transition( 'publish', 'draft', $published );

		$this->assertSame( Export_Log::EVENT_REMOVED, $this->event( $id ) );
		$this->assertSame( array( $id ), $this->deleted_ids() );
	}

	/**
	 * A post that is back in the export is listed under the type it has
	 * now, whatever type the late hook knew it under.
	 */
	public function test_a_post_found_in_the_export_gets_its_stored_type() {
		$id     = $this->create_post();
		$before = get_post( $id );

		set_post_type( $id, 'page' );

		$after = get_post( $id );

		// Request B, in another process.
		$this->store_elsewhere( $id, array( 'post_type' => 'saai_glossary' ) );

		$this->log->handle_post_updated( $id, $after, $before );

		$row = $this->row( $id );

		$this->assertSame( Export_Log::EVENT_PUBLISHED, $row['event'] );
		$this->assertSame( 'saai_glossary', $row['post_type'] );
	}

	/**
	 * The stored post cannot be read: the hook's own event is all there is,
	 * and it is recorded. Nothing went unrecorded, so the log carries on.
	 */
	public function test_a_post_that_cannot_be_read_is_recorded_as_its_hook_says() {
		global $wpdb;

		$id        = $this->create_post();
		$published = get_post( $id );

		$this->insert_row( $id, self::gmt( -DAY_IN_SECONDS ), Export_Log::EVENT_REMOVED );

		$failed = 0;
		$break  = static function ( string $sql ) use ( &$failed, $wpdb ): string {
			if ( str_contains( $sql, 'post_password' ) && str_contains( $sql, "FROM {$wpdb->posts}" ) ) {
				++$failed;

				return 'BROKEN';
			}

			return $sql;
		};

		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );

		try {
			$this->log->handle_status_transition( 'publish', 'draft', $published );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppressed );
		}

		$this->assertSame( 1, $failed );
		$this->assertSame( Export_Log::EVENT_PUBLISHED, $this->event( $id ) );
		$this->assertTrue( $this->log->is_ready() );
	}

	/**
	 * Runs a callback while every write of a row fails.
	 *
	 * @param callable $callback What to run.
	 */
	private function fail_writes_during( callable $callback ): void {
		global $wpdb;

		$break = static function ( string $sql ): string {
			return 0 === stripos( $sql, 'REPLACE' ) ? 'REPLACE INTO' : $sql;
		};

		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );

		try {
			$callback();
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * A site moved without its custom tables still has the option saying the
	 * table is installed. The first failure has to lead to a new table, and
	 * the log starts from there.
	 */
	public function test_a_missing_table_is_created_again_after_the_first_failure() {
		update_option( Export_Log::SINCE_OPTION, '2026-01-01 00:00:00' );

		$this->without_the_table(
			function () {
				$this->assertTrue( $this->log->is_ready() );
				$this->assertFalse( $this->table_exists() );

				// Writing fails first: a post is published.
				$id = $this->create_post();

				$this->assertFalse( $this->log->is_ready() );
				$this->assertSame( 500, $this->deleted()->get_status() );

				$this->log->maybe_install();

				$this->assertTrue( $this->log->is_ready() );
				$this->assertTrue( $this->table_exists() );
				$this->assertEqualsWithDelta( time(), strtotime( get_option( Export_Log::SINCE_OPTION ) . ' UTC' ), 5 );

				wp_trash_post( $id );

				$this->assertSame( array( $id ), $this->deleted_ids() );
			}
		);
	}

	/**
	 * The update path: no activation hook runs, `init` installs the table.
	 */
	public function test_maybe_install_creates_the_table_once() {
		$this->without_the_table(
			function () {
				delete_option( Export_Log::SCHEMA_OPTION );
				delete_option( Export_Log::SINCE_OPTION );

				$this->assertFalse( $this->log->is_ready() );

				$this->log->maybe_install();

				$this->assertTrue( $this->log->is_ready() );
				$this->assertTrue( $this->table_exists() );
				$this->assertEqualsWithDelta( time(), strtotime( get_option( Export_Log::SINCE_OPTION ) . ' UTC' ), 5 );

				global $wpdb;

				$columns = $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', Export_Log::table_name() ) );

				$this->assertSame( array( 'post_id', 'post_type', 'event', 'changed_gmt' ), $columns );

				update_option( Export_Log::SINCE_OPTION, '2026-01-01 00:00:00' );

				$queries = $this->log_queries_during( array( $this->log, 'maybe_install' ) );

				$this->assertSame( array(), $queries );
				$this->assertSame( '2026-01-01 00:00:00', get_option( Export_Log::SINCE_OPTION ) );
			}
		);
	}

	/**
	 * The log keeps its start when the table was already there (the option
	 * alone was lost), and starts over when the plugin is activated: what
	 * happened while it was inactive was not recorded.
	 */
	public function test_install_restarts_the_log_only_when_changes_may_have_been_missed() {
		update_option( Export_Log::SINCE_OPTION, '2026-01-01 00:00:00' );
		delete_option( Export_Log::SCHEMA_OPTION );

		$this->assertTrue( $this->log->install() );
		$this->assertTrue( $this->log->is_ready() );
		$this->assertSame( '2026-01-01 00:00:00', get_option( Export_Log::SINCE_OPTION ) );

		$this->assertTrue( $this->log->install( true ) );
		$this->assertEqualsWithDelta( time(), strtotime( get_option( Export_Log::SINCE_OPTION ) . ' UTC' ), 5 );

		update_option( Export_Log::SINCE_OPTION, 'garbage' );

		$this->assertTrue( $this->log->install() );
		$this->assertEqualsWithDelta( time(), strtotime( get_option( Export_Log::SINCE_OPTION ) . ' UTC' ), 5 );
	}

	/**
	 * Rows from before a restart can be wrong: a post trashed, then published
	 * again while the plugin was inactive, still has its `removed` row. No
	 * client needs them — one whose `modified_after` reaches that far back
	 * does a full sync — so a log that starts over starts empty.
	 */
	public function test_a_log_that_starts_over_starts_empty() {
		$republished = $this->create_post();
		$trashed     = $this->create_post();

		wp_trash_post( $trashed );

		// What an activation finds: $republished was trashed before the
		// plugin was deactivated, and published again while it was inactive.
		$this->insert_row( $republished, self::gmt( -DAY_IN_SECONDS ) );

		$this->assertEqualsCanonicalizing( array( $republished, $trashed ), $this->deleted_ids() );

		// Not a restart: the option alone was lost, the rows are still right.
		delete_option( Export_Log::SCHEMA_OPTION );

		$this->assertTrue( $this->log->install() );
		$this->assertCount( 2, $this->deleted_ids() );

		$this->assertTrue( $this->log->install( true ) );

		$this->assertSame( array(), $this->deleted_ids() );
		$this->assertNull( $this->row( $trashed ) );
		$this->assertContains( $republished, $this->exported_ids() );
	}

	/**
	 * The activation's restart fails before it gets anywhere: the database
	 * doesn't answer for the table at that moment. What was missed while
	 * the plugin was inactive is still missed, so the start has to be gone
	 * before the first step that can fail, and the next request finishes
	 * the restart.
	 */
	public function test_a_restart_that_fails_at_once_is_finished_by_the_next_request() {
		global $wpdb;

		// Trashed before the plugin was deactivated, published again while
		// it was inactive.
		$republished = $this->create_post();

		$this->insert_row( $republished, self::gmt( -5 * DAY_IN_SECONDS ) );
		update_option( Export_Log::SINCE_OPTION, self::gmt( -10 * DAY_IN_SECONDS ) );

		// Every statement on the table fails. CREATE too: dbDelta() would
		// take the failed DESCRIBE for a missing table, and the test suite
		// would turn its CREATE into a temporary table that hides the real
		// one, row and all.
		$table = Export_Log::table_name();
		$break = static function ( string $sql ) use ( $table ): string {
			return str_contains( $sql, $table ) ? 'BROKEN' : $sql;
		};

		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break, PHP_INT_MAX );

		try {
			$this->assertFalse( $this->log->install( true ) );
		} finally {
			remove_filter( 'query', $break, PHP_INT_MAX );
			$wpdb->suppress_errors( $suppressed );
		}

		$this->assertNotNull( $this->row( $republished ) );
		$this->assertFalse( $this->log->is_ready() );
		$this->assertSame( 500, $this->deleted()->get_status() );

		$this->log->maybe_install();

		$this->assertTrue( $this->log->is_ready() );
		$this->assertSame( array(), $this->deleted_ids() );
		$this->assertEqualsWithDelta( time(), strtotime( get_option( Export_Log::SINCE_OPTION ) . ' UTC' ), 5 );
	}

	/**
	 * The start cannot be removed either: the query that looks the option
	 * up fails, and core's delete_option() takes that for "no such option"
	 * and reports nothing. An activation still starts the log over, by
	 * writing the new start over the old one.
	 */
	public function test_a_restart_goes_through_when_the_start_cannot_be_removed() {
		global $wpdb;

		// Trashed before the plugin was deactivated, published again while
		// it was inactive.
		$republished = $this->create_post();

		$this->insert_row( $republished, self::gmt( -5 * DAY_IN_SECONDS ) );
		update_option( Export_Log::SINCE_OPTION, self::gmt( -10 * DAY_IN_SECONDS ) );

		$failed = 0;
		$break  = static function ( string $sql ) use ( &$failed ): string {
			if ( str_contains( $sql, 'SELECT autoload' ) && str_contains( $sql, Export_Log::SINCE_OPTION ) ) {
				++$failed;

				return 'BROKEN';
			}

			return $sql;
		};

		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );

		try {
			$installed = $this->log->install( true );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppressed );
		}

		$this->assertGreaterThan( 0, $failed );
		$this->assertTrue( $installed );
		$this->assertTrue( $this->log->is_ready() );
		$this->assertEqualsWithDelta( time(), strtotime( get_option( Export_Log::SINCE_OPTION ) . ' UTC' ), 5 );
		$this->assertSame( array(), $this->deleted_ids() );
	}

	/**
	 * The start could not be removed at first (as above), and then the rows
	 * cannot be deleted either: the install ends there. The start is asked
	 * for once more before the rows are touched, so that the next install
	 * doesn't find a table and a start that look fine.
	 */
	public function test_a_start_that_stayed_at_first_is_removed_before_the_rows() {
		global $wpdb;

		$id = $this->create_post();

		$this->insert_row( $id, self::gmt( -5 * DAY_IN_SECONDS ) );
		update_option( Export_Log::SINCE_OPTION, self::gmt( -10 * DAY_IN_SECONDS ) );

		$failed = 0;
		$break  = static function ( string $sql ) use ( &$failed ): string {
			if ( 0 === $failed && str_contains( $sql, 'SELECT autoload' ) && str_contains( $sql, Export_Log::SINCE_OPTION ) ) {
				++$failed;

				return 'BROKEN';
			}

			return 0 === stripos( $sql, 'DELETE FROM `' . Export_Log::table_name() . '`' ) ? 'DELETE FROM' : $sql;
		};

		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );

		try {
			$installed = $this->log->install( true );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppressed );
		}

		$this->assertSame( 1, $failed );
		$this->assertFalse( $installed );
		$this->assertNotNull( $this->row( $id ) );
		$this->assertFalse( get_option( Export_Log::SINCE_OPTION ) );
		$this->assertFalse( $this->log->is_ready() );
	}

	/**
	 * A table that had to be created has no history, whatever start the
	 * options still hold (a site moved without its custom tables, with the
	 * schema option lost on the way). The old start goes before anything
	 * else: if the install stops halfway, the next one must not find a
	 * table that exists and a start that looks fine.
	 */
	public function test_a_new_table_never_carries_an_old_start() {
		update_option( Export_Log::SINCE_OPTION, '2026-01-01 00:00:00' );

		$this->without_the_table(
			function () {
				delete_option( Export_Log::SCHEMA_OPTION );

				$break = static function ( string $sql ): string {
					return 0 === stripos( $sql, 'DELETE FROM `' . Export_Log::table_name() . '`' ) ? 'DELETE FROM' : $sql;
				};

				add_filter( 'query', $break );

				try {
					$this->assertFalse( $this->log->install() );
				} finally {
					remove_filter( 'query', $break );
				}

				$this->assertTrue( $this->table_exists() );
				$this->assertFalse( get_option( Export_Log::SINCE_OPTION ) );
				$this->assertFalse( $this->log->is_ready() );
			}
		);
	}

	/**
	 * The rows could not be deleted: the log has no start until they are,
	 * and the next install tries again.
	 */
	public function test_a_restart_that_cannot_empty_the_log_is_finished_later() {
		global $wpdb;

		$id = $this->create_post();

		$this->insert_row( $id, self::gmt( -DAY_IN_SECONDS ) );

		$break = static function ( string $sql ): string {
			return 0 === stripos( $sql, 'DELETE FROM `' . Export_Log::table_name() . '`' ) ? 'DELETE FROM' : $sql;
		};

		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );

		try {
			$this->assertFalse( $this->log->install( true ) );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppressed );
		}

		$this->assertFalse( $this->log->is_ready() );
		$this->assertFalse( get_option( Export_Log::SINCE_OPTION ) );
		$this->assertSame( 500, $this->deleted()->get_status() );

		$this->log->maybe_install();

		$this->assertTrue( $this->log->is_ready() );
		$this->assertSame( array(), $this->deleted_ids() );
		$this->assertEqualsWithDelta( time(), strtotime( get_option( Export_Log::SINCE_OPTION ) . ' UTC' ), 5 );
	}

	/**
	 * A database user that may not create tables: tried again an hour later,
	 * not on every request.
	 */
	public function test_a_failed_install_is_retried_after_an_hour() {
		$this->without_the_table(
			function () {
				delete_option( Export_Log::SCHEMA_OPTION );

				$break = static function ( string $sql ): string {
					return str_contains( $sql, 'CREATE' ) && str_contains( $sql, Export_Log::TABLE ) ? 'CREATE TABLE' : $sql;
				};

				add_filter( 'query', $break, PHP_INT_MAX );
				$this->log->maybe_install();

				$state = get_option( Export_Log::SCHEMA_OPTION );

				$this->assertFalse( $this->log->is_ready() );
				$this->assertFalse( $this->table_exists() );
				$this->assertStringStartsWith( 'retry:', $state );
				$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, (int) substr( $state, 6 ), 5 );

				$queries = $this->log_queries_during( array( $this->log, 'maybe_install' ) );
				remove_filter( 'query', $break, PHP_INT_MAX );

				$this->assertSame( array(), $queries );

				// Still within the hour, with the database fixed.
				$this->log->maybe_install();
				$this->assertFalse( $this->log->is_ready() );

				update_option( Export_Log::SCHEMA_OPTION, 'retry:' . ( time() - 1 ) );
				$this->log->maybe_install();

				$this->assertTrue( $this->log->is_ready() );
				$this->assertTrue( $this->table_exists() );
			}
		);
	}

	/**
	 * The install that succeeds after one that could not create the table
	 * starts the log over, whatever start the options still hold: the table
	 * is new, and nothing was recorded while there was none.
	 */
	public function test_an_install_that_succeeds_after_a_failed_one_starts_the_log_over() {
		update_option( Export_Log::SINCE_OPTION, '2026-01-01 00:00:00' );

		$this->without_the_table(
			function () {
				delete_option( Export_Log::SCHEMA_OPTION );

				$break = static function ( string $sql ): string {
					return str_contains( $sql, 'CREATE' ) && str_contains( $sql, Export_Log::TABLE ) ? 'CREATE TABLE' : $sql;
				};

				add_filter( 'query', $break, PHP_INT_MAX );

				try {
					$this->log->maybe_install();
				} finally {
					remove_filter( 'query', $break, PHP_INT_MAX );
				}

				$this->assertFalse( $this->table_exists() );
				$this->assertStringStartsWith( 'retry:', get_option( Export_Log::SCHEMA_OPTION ) );

				update_option( Export_Log::SCHEMA_OPTION, 'retry:' . ( time() - 1 ) );
				$this->log->maybe_install();

				$this->assertTrue( $this->log->is_ready() );
				$this->assertTrue( $this->table_exists() );
				$this->assertEqualsWithDelta( time(), strtotime( get_option( Export_Log::SINCE_OPTION ) . ' UTC' ), 5 );
			}
		);
	}

	/**
	 * The table is created, but the install ends right after (here: the
	 * check that follows fails once, as on a connection lost after CREATE;
	 * a request cut short there leaves the same). The next install finds a
	 * table that exists: the old start must be gone by then, or the log
	 * goes on as complete from before the table was there.
	 */
	public function test_a_table_created_by_an_install_that_then_ended_starts_the_log_over() {
		update_option( Export_Log::SINCE_OPTION, '2026-01-01 00:00:00' );

		$this->without_the_table(
			function () {
				delete_option( Export_Log::SCHEMA_OPTION );

				$created = false;
				$broken  = false;
				$break   = static function ( string $sql ) use ( &$created, &$broken ): string {
					if ( str_contains( $sql, 'CREATE' ) && str_contains( $sql, Export_Log::TABLE ) ) {
						$created = true;
						return $sql;
					}

					if ( $created && ! $broken && 0 === stripos( $sql, 'DESCRIBE' ) && str_contains( $sql, Export_Log::TABLE ) ) {
						$broken = true;
						return 'DESCRIBE';
					}

					return $sql;
				};

				add_filter( 'query', $break, PHP_INT_MAX );

				try {
					$this->log->maybe_install();
				} finally {
					remove_filter( 'query', $break, PHP_INT_MAX );
				}

				$this->assertTrue( $broken );
				$this->assertTrue( $this->table_exists() );
				$this->assertStringStartsWith( 'retry:', get_option( Export_Log::SCHEMA_OPTION ) );
				$this->assertFalse( get_option( Export_Log::SINCE_OPTION ) );

				update_option( Export_Log::SCHEMA_OPTION, 'retry:' . ( time() - 1 ) );
				$this->log->maybe_install();

				$this->assertTrue( $this->log->is_ready() );
				$this->assertEqualsWithDelta( time(), strtotime( get_option( Export_Log::SINCE_OPTION ) . ' UTC' ), 5 );
			}
		);
	}

	/**
	 * A hook fired with fewer or other arguments than core passes (another
	 * plugin calling do_action() itself) must not be fatal.
	 */
	public function test_handlers_ignore_arguments_that_are_not_posts() {
		$id = $this->create_post();

		$this->set_changed( $id, '2026-01-01 00:00:00' );

		$this->log->handle_post_updated( $id );
		$this->log->handle_post_updated( $id, get_post( $id ), null );
		$this->log->handle_post_updated( $id, 'post', array() );
		$this->log->handle_status_transition( 'publish' );
		$this->log->handle_status_transition( 'publish', 'draft', (object) array( 'ID' => $id ) );
		$this->log->handle_post_deleted( $id );
		$this->log->handle_post_deleted( $id, $id );

		$this->assertSame( '2026-01-01 00:00:00', $this->row( $id )['changed_gmt'] );
	}
}
