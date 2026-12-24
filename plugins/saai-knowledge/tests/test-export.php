<?php
/**
 * Tests for the Export service and its RAG export REST endpoint.
 *
 * @package SAAI\Knowledge
 */

use SAAI\Knowledge\Export;
use SAAI\Knowledge\Export_Log;

/**
 * Class Test_Export.
 */
class Test_Export extends WP_UnitTestCase {

	/**
	 * Service under test.
	 *
	 * @var Export|null
	 */
	private $export;

	/**
	 * REST server used by the REST-level tests.
	 *
	 * @var WP_REST_Server|null
	 */
	private $server;

	/**
	 * The global `$wp_rest_server` value before set_up() replaced it, so
	 * tear_down() can restore it — same reasoning as Test_Search's own copy
	 * of this pattern.
	 *
	 * @var WP_REST_Server|null
	 */
	private $original_wp_rest_server;

	/**
	 * Sets up the service and REST server under test.
	 */
	public function set_up() {
		parent::set_up();

		global $wpdb, $wp_rest_server;

		// The log's table outlives the test database, which is rebuilt on
		// every run: a row left by an interrupted run would make
		// `modified_after` match another post with the same ID. Not
		// TRUNCATE, which commits the test's transaction.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Export_Log::table_name() ) );

		$this->export = new Export();

		$this->original_wp_rest_server = $wp_rest_server;

		$wp_rest_server = new WP_REST_Server();
		$this->server   = $wp_rest_server;

		do_action( 'rest_api_init', $this->server );
	}

	/**
	 * Restores the global REST server replaced in set_up(), and lets go of
	 * this test's own: PHPUnit keeps every test case object until the run
	 * ends, and a server with all its routes is about a megabyte (the suite
	 * ran into the tests site's 256M limit when Issue #52 added tests).
	 */
	public function tear_down() {
		global $wp_rest_server;

		$wp_rest_server = $this->original_wp_rest_server;

		$this->server                  = null;
		$this->export                  = null;
		$this->original_wp_rest_server = null;

		parent::tear_down();
	}

	/**
	 * Creates a published post of the given type.
	 *
	 * @param string $post_type Post type slug.
	 * @param string $title     Post title.
	 * @param array  $args      Extra factory args.
	 * @return int Post ID.
	 */
	private function create_post( string $post_type, string $title, array $args = array() ): int {
		return self::factory()->post->create(
			array_merge(
				array(
					'post_type'    => $post_type,
					'post_status'  => 'publish',
					'post_title'   => $title,
					'post_content' => '<!-- wp:paragraph --><p>' . $title . ' body.</p><!-- /wp:paragraph -->',
				),
				$args
			)
		);
	}

	/**
	 * Backdates a post's last-modified timestamp for modified_after tests.
	 *
	 * Wp_update_post() always forces post_modified(_gmt) to the current time
	 * on an update (see wp_insert_post()'s `$update` branch) — there is no
	 * `$postarr` value that overrides this — so backdating requires writing
	 * the posts table directly and clearing the post cache afterward.
	 *
	 * The post's row in the export log moves with it: the factory published
	 * the post just now, and `modified_after` also matches a post published
	 * since then (Issue #52), which a post standing for an old one is not.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $when    A strtotime()-parseable relative time, e.g. '-1 day'.
	 */
	private function set_modified( int $post_id, string $when ): void {
		global $wpdb;

		$mysql_datetime = gmdate( 'Y-m-d H:i:s', strtotime( $when ) );

		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => $mysql_datetime,
				'post_modified_gmt' => $mysql_datetime,
			),
			array( 'ID' => $post_id )
		);

		$wpdb->update( Export_Log::table_name(), array( 'changed_gmt' => $mysql_datetime ), array( 'post_id' => $post_id ) );

		clean_post_cache( $post_id );
	}

	/**
	 * The REST route should be registered, public, GET-only, and schema-discoverable.
	 */
	public function test_rest_route_is_registered_and_public() {
		$routes = $this->server->get_routes();

		$this->assertArrayHasKey( '/saai-knowledge/v1/export', $routes );

		$route = $routes['/saai-knowledge/v1/export'][0];

		$this->assertSame( array( 'GET' => true ), $route['methods'] );
		$this->assertSame( '__return_true', $route['permission_callback'] );
		$this->assertIsCallable( $route['callback'] );
	}

	/**
	 * A bare request with no params should export every registered type,
	 * page 1, and report pagination totals via both the JSON envelope and
	 * the X-WP-Total/X-WP-TotalPages headers (same convention WP core's own
	 * collection endpoints use).
	 */
	public function test_rest_request_defaults_to_all_types_with_pagination_envelope() {
		$this->create_post( 'saai_faq', 'Refund policy' );
		$this->create_post( 'saai_kb', 'Setup guide' );
		$this->create_post( 'saai_glossary', 'Widget' );

		$request  = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $data['page'] );
		$this->assertSame( 3, $data['total_items'] );
		$this->assertSame( 1, $data['total_pages'] );
		$this->assertCount( 3, $data['records'] );
		$this->assertSame( '3', $response->get_headers()['X-WP-Total'] );
		$this->assertSame( '1', $response->get_headers()['X-WP-TotalPages'] );
	}

	/**
	 * The `types` param should restrict the export to the requested types,
	 * same semantics as Search::requested_type_keys().
	 */
	public function test_rest_request_filters_by_types_param() {
		$this->create_post( 'saai_faq', 'Refund policy' );
		$this->create_post( 'saai_kb', 'Setup guide' );

		$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$request->set_param( 'types', 'faq' );

		$response = $this->server->dispatch( $request );
		$records  = $response->get_data()['records'];

		$this->assertCount( 1, $records );
		$this->assertSame( 'faq', $records[0]['type'] );
	}

	/**
	 * Draft and password-protected posts must never be exported — same
	 * public-only rule as Search and Llms_Index.
	 */
	public function test_rest_request_excludes_non_public_posts() {
		$this->create_post( 'saai_faq', 'Draft FAQ', array( 'post_status' => 'draft' ) );
		$this->create_post( 'saai_faq', 'Locked FAQ', array( 'post_password' => 'secret' ) );
		$published_id = $this->create_post( 'saai_faq', 'Public FAQ' );

		$request  = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$response = $this->server->dispatch( $request );
		$records  = $response->get_data()['records'];

		$this->assertCount( 1, $records );
		$this->assertSame( $published_id, $records[0]['id'] );
	}

	/**
	 * `modified_after` should scope the export to content modified after
	 * that instant, for incremental sync.
	 */
	public function test_rest_request_modified_after_filters_by_date() {
		$old_id = $this->create_post( 'saai_faq', 'Old FAQ' );
		$this->set_modified( $old_id, '-3 days' );

		$new_id = $this->create_post( 'saai_faq', 'New FAQ' );
		$this->set_modified( $new_id, '-1 hour' );

		$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$request->set_param( 'modified_after', gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '-1 day' ) ) );

		$response = $this->server->dispatch( $request );
		$records  = $response->get_data()['records'];

		$this->assertCount( 1, $records );
		$this->assertSame( $new_id, $records[0]['id'] );
	}

	/**
	 * `modified_after` must be inclusive (>=), not strict (>): the common
	 * incremental-sync pattern of passing back the last received updated_at
	 * as the next request's modified_after would otherwise permanently miss
	 * any other post saved within that exact same second — post_modified_gmt
	 * is only second-precision, and a bulk update easily produces this.
	 */
	public function test_rest_request_modified_after_is_inclusive_for_same_second_updates() {
		$timestamp = time() - HOUR_IN_SECONDS;

		$post_id = $this->create_post( 'saai_faq', 'Same second update' );
		// An explicit UTC ISO 8601 string (matching modified_after's own
		// format below), not a bare "Y-m-d H:i:s" — set_modified()'s
		// strtotime() call would otherwise depend on PHP's default
		// timezone (always UTC under WordPress's own bootstrap today, but
		// an explicit marker keeps this test's intent unambiguous
		// regardless of that) (Copilot review).
		$this->set_modified( $post_id, gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ) );

		$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$request->set_param( 'modified_after', gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ) );

		$response = $this->server->dispatch( $request );
		$records  = $response->get_data()['records'];

		$this->assertCount( 1, $records );
		$this->assertSame( $post_id, $records[0]['id'] );
	}

	/**
	 * `modified_after` must compare against true UTC regardless of the
	 * site's configured timezone. WP_Date_Query::build_mysql_datetime()
	 * re-localizes a *string* 'after' value (even one with an explicit
	 * offset/'Z') into the site's timezone before formatting it back to a
	 * bare "Y-m-d H:i:s" string with no timezone marker — comparing that
	 * against a true-UTC post_modified_gmt column would silently shift the
	 * cutoff by the site's UTC offset. A post modified only 3 hours after
	 * the UTC cutoff must be included even on a site 9 hours ahead of UTC
	 * (where a wrong +9h shift would incorrectly exclude it).
	 */
	public function test_rest_request_modified_after_compares_against_true_utc_regardless_of_site_timezone() {
		$previous_timezone = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'Asia/Tokyo' );

		try {
			$post_id = $this->create_post( 'saai_faq', 'Modified 3h after UTC cutoff' );
			$this->set_modified( $post_id, '2026-06-01T03:00:00Z' );

			$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
			$request->set_param( 'modified_after', '2026-06-01T00:00:00Z' );

			$response = $this->server->dispatch( $request );
			$records  = $response->get_data()['records'];
		} finally {
			update_option( 'timezone_string', $previous_timezone );
		}

		$this->assertCount( 1, $records );
		$this->assertSame( $post_id, $records[0]['id'] );
	}

	/**
	 * An explicit but empty `modified_after` must not be rejected by the
	 * date-time format validation — see register_routes()'s validate_callback.
	 */
	public function test_rest_request_allows_empty_modified_after() {
		$this->create_post( 'saai_faq', 'Refund policy' );

		$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$request->set_param( 'modified_after', '' );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * An invalid `modified_after` value should fail validation.
	 */
	public function test_rest_request_rejects_invalid_modified_after() {
		$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$request->set_param( 'modified_after', 'not-a-date' );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		// The validate_callback must hand back rest_validate_request_arg()'s
		// own WP_Error (not collapse it to a plain `false`), or
		// WP_REST_Request::has_valid_params() falls back to a generic
		// "Invalid parameter." with no indication of which constraint
		// failed (Copilot review).
		$this->assertArrayHasKey( 'modified_after', $data['data']['params'] );
		$this->assertNotSame( 'Invalid parameter.', $data['data']['params']['modified_after'] );
	}

	/**
	 * `per_page` above the documented maximum should be rejected, same as Search.
	 */
	public function test_rest_request_rejects_per_page_above_maximum() {
		$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$request->set_param( 'per_page', 1000 );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 400, $response->get_status() );
	}

	/**
	 * An unsupported `format` value should be rejected by the `enum` schema constraint.
	 */
	public function test_rest_request_rejects_unsupported_format() {
		$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$request->set_param( 'format', 'xml' );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 400, $response->get_status() );
	}

	/**
	 * `per_page`/`page` should paginate a combined multi-type result set.
	 */
	public function test_rest_request_paginates_with_per_page() {
		$this->create_post( 'saai_faq', 'FAQ one' );
		$this->create_post( 'saai_faq', 'FAQ two' );
		$this->create_post( 'saai_faq', 'FAQ three' );

		$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$request->set_param( 'per_page', 2 );
		$request->set_param( 'page', 2 );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertCount( 1, $data['records'] );
		$this->assertSame( 3, $data['total_items'] );
		$this->assertSame( 2, $data['total_pages'] );
	}

	/**
	 * Dispatches an export request.
	 *
	 * @param array<string, mixed> $params Request params.
	 * @return WP_REST_Response
	 */
	private function export( array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return $this->server->dispatch( $request );
	}

	/**
	 * Walks the export as a sync that begins after everything done so far —
	 * see let_a_second_pass().
	 *
	 * @param array<string, mixed> $params     Request params, sent with every page.
	 * @param callable|null        $after_page Called after each page with its 1-based number.
	 * @return int[] The exported IDs, in order.
	 */
	private function walk( array $params = array(), ?callable $after_page = null ): array {
		$this->let_a_second_pass();

		return $this->follow( $params, $after_page );
	}

	/**
	 * Follows next_cursor from the first page to the last.
	 *
	 * @param array<string, mixed> $params     Request params, sent with every page.
	 * @param callable|null        $after_page Called after each page with its 1-based number.
	 * @return int[] The exported IDs, in order.
	 */
	private function follow( array $params = array(), ?callable $after_page = null ): array {
		$ids   = array();
		$pages = 0;

		do {
			$data = $this->export( $params )->get_data();
			$ids  = array_merge( $ids, wp_list_pluck( $data['records'], 'id' ) );

			++$pages;
			$this->assertLessThan( 20, $pages, 'The walk does not end.' );

			if ( $after_page ) {
				$after_page( $pages );
			}

			$params['cursor'] = $data['next_cursor'];
		} while ( null !== $data['next_cursor'] );

		return $ids;
	}

	/**
	 * Moves what the export log has recorded so far one second into the past.
	 *
	 * A test runs within one second, and a sync returns again, at its end,
	 * whatever entered the export in the second it began in: it can't tell
	 * those posts from the ones published while it ran
	 * (test_a_post_published_in_the_second_the_sync_began_comes_again()).
	 */
	private function let_a_second_pass(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET changed_gmt = changed_gmt - INTERVAL 1 SECOND', Export_Log::table_name() ) );
	}

	/**
	 * Creates a scheduled post whose last-modified date is in the past: core
	 * publishes it by changing post_status alone, so it enters the export
	 * with that date.
	 *
	 * @param string $post_type Post type slug.
	 * @param string $title     Post title.
	 * @param string $modified  A strtotime()-parseable time for post_modified_gmt.
	 * @param array  $args      Extra factory args.
	 * @return int Post ID.
	 */
	private function schedule_post( string $post_type, string $title, string $modified = '-10 days', array $args = array() ): int {
		$id = $this->create_post(
			$post_type,
			$title,
			array_merge(
				array(
					'post_status' => 'future',
					'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
				),
				$args
			)
		);

		$this->set_modified( $id, $modified );

		return $id;
	}

	/**
	 * Two published posts, modified three and two hours ago: at one per page,
	 * a sync that still has a page to read after its first.
	 *
	 * @return int[]
	 */
	private function create_two_old_posts(): array {
		$first  = $this->create_post( 'saai_faq', 'First' );
		$second = $this->create_post( 'saai_faq', 'Second' );

		$this->set_modified( $first, '-3 hours' );
		$this->set_modified( $second, '-2 hours' );

		return array( $first, $second );
	}

	/**
	 * A post updated after its page was served moves to the end. Paging by
	 * number then skips an unread post; following the cursor must not
	 * (Issue #53).
	 */
	public function test_cursor_does_not_skip_a_post_when_an_exported_one_is_updated() {
		$ids = array();

		foreach ( array( '-5 days', '-4 days', '-3 days', '-2 days' ) as $when ) {
			$id = $this->create_post( 'saai_faq', $when );
			$this->set_modified( $id, $when );
			$ids[] = $id;
		}

		$update_first = function ( int $page ) use ( $ids ) {
			if ( 1 === $page ) {
				$this->set_modified( $ids[0], '-1 day' );
			}
		};

		$walked = $this->walk( array( 'per_page' => 2 ), $update_first );

		// The updated post comes again at the end, with its new content.
		$this->assertSame( array( $ids[0], $ids[1], $ids[2], $ids[3], $ids[0] ), $walked );

		// The same situation by page number: the third post is lost.
		$page_two = $this->export(
			array(
				'per_page' => 2,
				'page'     => 2,
			)
		)->get_data();
		$this->assertSame( array( $ids[3], $ids[0] ), wp_list_pluck( $page_two['records'], 'id' ) );
	}

	/**
	 * Posts sharing one modified second are told apart by ID, so each is
	 * exported exactly once even at one per page — on a site whose timezone
	 * isn't UTC, too.
	 */
	public function test_cursor_walks_posts_modified_in_the_same_second() {
		update_option( 'timezone_string', 'Asia/Tokyo' );

		$ids = array();

		foreach ( array( 'One', 'Two', 'Three' ) as $title ) {
			$id = $this->create_post( 'saai_kb', $title );
			$this->set_modified( $id, '2026-01-01T00:00:00Z' );
			$ids[] = $id;
		}

		$this->assertSame( $ids, $this->walk( array( 'per_page' => 1 ) ) );
	}

	/**
	 * A post whose post_modified_gmt is the zero date must not stop the walk.
	 */
	public function test_cursor_walks_past_a_zero_modified_date() {
		global $wpdb;

		$zero  = $this->create_post( 'saai_faq', 'Zero' );
		$later = $this->create_post( 'saai_faq', 'Later' );

		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '0000-00-00 00:00:00' ), array( 'ID' => $zero ) );
		clean_post_cache( $zero );

		$this->assertSame( array( $zero, $later ), $this->walk( array( 'per_page' => 1 ) ) );
	}

	/**
	 * The cursor narrows the other filters instead of replacing them.
	 */
	public function test_cursor_combines_with_types_and_modified_after() {
		$old  = $this->create_post( 'saai_faq', 'Old' );
		$one  = $this->create_post( 'saai_faq', 'One' );
		$kb   = $this->create_post( 'saai_kb', 'KB' );
		$two  = $this->create_post( 'saai_faq', 'Two' );
		$days = array(
			$old => '-9 days',
			$one => '-4 days',
			$kb  => '-3 days',
			$two => '-2 days',
		);

		foreach ( $days as $id => $when ) {
			$this->set_modified( $id, $when );
		}

		$walked = $this->walk(
			array(
				'types'          => 'faq',
				'per_page'       => 1,
				'modified_after' => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '-5 days' ) ),
			)
		);

		$this->assertSame( array( $one, $two ), $walked );
	}

	/**
	 * Core publishes a scheduled post by changing post_status alone:
	 * post_modified_gmt stays at the time the post was scheduled, before the
	 * client's previous sync. `modified_after` has to match it all the same
	 * (Issue #52, backlog Plan-X1).
	 */
	public function test_modified_after_includes_a_scheduled_post_published_since() {
		$scheduled = $this->create_post(
			'saai_faq',
			'Scheduled',
			array(
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$unchanged = $this->create_post( 'saai_faq', 'Unchanged' );

		$this->set_modified( $scheduled, '-10 days' );
		$this->set_modified( $unchanged, '-10 days' );

		$modified_gmt = get_post( $scheduled )->post_modified_gmt;

		wp_publish_post( $scheduled );

		$this->assertSame( 'publish', get_post_status( $scheduled ) );
		$this->assertSame( $modified_gmt, get_post( $scheduled )->post_modified_gmt );

		$records = $this->export( array( 'modified_after' => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '-1 day' ) ) ) )->get_data()['records'];

		$this->assertSame( array( $scheduled ), wp_list_pluck( $records, 'id' ) );
		// Its own date, not the time it was published.
		$this->assertSame( str_replace( ' ', 'T', $modified_gmt ) . 'Z', $records[0]['updated_at'] );

		$later = $this->export( array( 'modified_after' => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '+1 hour' ) ) ) )->get_data();

		$this->assertSame( array(), $later['records'] );
		$this->assertSame( 0, $later['total_items'] );
	}

	/**
	 * A post created as published with an earlier date (an import, a REST
	 * client setting `date`) gets that date as post_modified_gmt too.
	 */
	public function test_modified_after_includes_a_new_post_with_an_earlier_date() {
		$imported = $this->create_post(
			'saai_kb',
			'Imported',
			array(
				'post_date'     => '2020-01-01 00:00:00',
				'post_date_gmt' => '2020-01-01 00:00:00',
			)
		);

		$this->assertSame( '2020-01-01 00:00:00', get_post( $imported )->post_modified_gmt );

		$data = $this->export( array( 'modified_after' => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '-1 day' ) ) ) )->get_data();

		$this->assertSame( array( $imported ), wp_list_pluck( $data['records'], 'id' ) );
		$this->assertSame( 1, $data['total_items'] );
		$this->assertSame( '2020-01-01T00:00:00Z', $data['records'][0]['updated_at'] );
	}

	/**
	 * The posts matched by "published since" sort by their own, older dates:
	 * the cursor must walk them and the modified ones once each.
	 */
	public function test_cursor_walks_posts_published_since_without_gaps_or_duplicates() {
		$modified_late  = $this->create_post( 'saai_faq', 'Modified late' );
		$imported_late  = $this->create_post( 'saai_faq', 'Imported late', array( 'post_date' => '2020-01-02 00:00:00' ) );
		$modified_early = $this->create_post( 'saai_faq', 'Modified early' );
		$imported_early = $this->create_post( 'saai_faq', 'Imported early', array( 'post_date' => '2020-01-01 00:00:00' ) );
		$imported_twin  = $this->create_post( 'saai_faq', 'Imported twin', array( 'post_date' => '2020-01-01 00:00:00' ) );
		$unchanged      = $this->create_post( 'saai_faq', 'Unchanged' );
		$other_type     = $this->create_post( 'saai_kb', 'Imported KB', array( 'post_date' => '2020-01-03 00:00:00' ) );

		$this->set_modified( $modified_late, '-2 hours' );
		$this->set_modified( $modified_early, '-3 hours' );
		$this->set_modified( $unchanged, '-10 days' );

		$expected = array( $imported_early, $imported_twin, $imported_late, $modified_early, $modified_late );

		foreach ( array( 1, 2, 3, 50 ) as $per_page ) {
			$walked = $this->walk(
				array(
					'types'          => 'faq',
					'per_page'       => $per_page,
					'modified_after' => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '-1 day' ) ),
				)
			);

			$this->assertSame( $expected, $walked, "per_page {$per_page}" );
		}

		$this->assertContains( $other_type, $this->walk( array( 'modified_after' => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '-1 day' ) ) ) ) );
	}

	/**
	 * A scheduled post published while a client walks the export sorts by its
	 * own, older date, and the cursor may already be past it. The sync returns
	 * it all the same: what entered the export since the sync began comes
	 * after the last page of that order (Issue #52, PR #129 G1-1). A full sync
	 * passes such a post in the same way as one with `modified_after`.
	 *
	 * The client still asks from before its previous sync began the next
	 * time: that covers what enters after a sync's last page.
	 *
	 * @dataProvider data_sync_params
	 *
	 * @param array<string, string> $params Request params of the sync.
	 */
	public function test_a_post_published_behind_the_cursor_arrives_in_the_same_sync( array $params ) {
		list( $first, $second ) = $this->create_two_old_posts();

		$scheduled = $this->schedule_post( 'saai_faq', 'Scheduled' );
		$started   = time();

		$walked = $this->walk(
			array_merge(
				array(
					'types'    => 'faq',
					'per_page' => 1,
				),
				$params
			),
			static function ( int $page ) use ( $scheduled ): void {
				if ( 1 === $page ) {
					wp_publish_post( $scheduled );
				}
			}
		);

		$this->assertSame( array( $first, $second, $scheduled ), $walked );

		$next = $this->walk(
			array(
				'types'          => 'faq',
				'per_page'       => 1,
				'modified_after' => gmdate( 'Y-m-d\TH:i:s\Z', $started - 5 * MINUTE_IN_SECONDS ),
			)
		);

		$this->assertSame( array( $scheduled ), $next );
	}

	/**
	 * Data provider: an incremental sync and a full one.
	 *
	 * @return array<string, array{array<string, string>}>
	 */
	public function data_sync_params(): array {
		return array(
			'incremental' => array( array( 'modified_after' => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '-1 day' ) ) ) ),
			'full'        => array( array() ),
		);
	}

	/**
	 * What entered during the sync is walked by a cursor of its own: the posts
	 * here enter within one second, and the last one while the client is
	 * already reading them.
	 */
	public function test_cursor_walks_what_entered_during_the_sync_one_per_page() {
		list( $first, $second ) = $this->create_two_old_posts();

		$late = array(
			$this->schedule_post( 'saai_faq', 'A' ),
			$this->schedule_post( 'saai_faq', 'B' ),
			$this->schedule_post( 'saai_faq', 'C' ),
		);

		$publish = static function ( int $page ) use ( $late ): void {
			if ( 1 === $page ) {
				wp_publish_post( $late[0] );
				wp_publish_post( $late[1] );
			}

			// The third page is the first of the posts that entered.
			if ( 3 === $page ) {
				wp_publish_post( $late[2] );
			}
		};

		$this->assertSame( array( $first, $second, $late[0], $late[1], $late[2] ), $this->walk( array( 'per_page' => 1 ), $publish ) );
	}

	/**
	 * They come in the order they entered, and by ID within a second — not
	 * by ID alone, which the cursor would not follow.
	 */
	public function test_what_entered_during_the_sync_comes_in_the_order_it_entered() {
		global $wpdb;

		list( $first, $second ) = $this->create_two_old_posts();

		$lower_id  = $this->schedule_post( 'saai_faq', 'Entered later' );
		$higher_id = $this->schedule_post( 'saai_faq', 'Entered first' );

		$publish = static function ( int $page ) use ( $wpdb, $lower_id, $higher_id ): void {
			if ( 1 === $page ) {
				wp_publish_post( $higher_id );
				wp_publish_post( $lower_id );

				$wpdb->update( Export_Log::table_name(), array( 'changed_gmt' => gmdate( 'Y-m-d H:i:s', time() + 10 ) ), array( 'post_id' => $lower_id ) );
			}
		};

		$this->assertSame( array( $first, $second, $higher_id, $lower_id ), $this->walk( array( 'per_page' => 1 ), $publish ) );
	}

	/**
	 * Only what is in the export, and of the types asked for: not a post that
	 * left again, one with a password, or one of another type.
	 *
	 * Nor a post the log still has as entered while it is not public any
	 * more — a change that went past the hooks, here written straight to the
	 * table. The end of a sync is read from the posts, by the conditions of
	 * the export itself, and not from the log's rows alone.
	 */
	public function test_the_end_of_a_sync_has_only_what_is_in_the_export() {
		global $wpdb;

		list( $first, $second ) = $this->create_two_old_posts();

		$trashed   = $this->schedule_post( 'saai_faq', 'Trashed' );
		$protected = $this->schedule_post( 'saai_faq', 'Protected', '-10 days', array( 'post_password' => 'secret' ) );
		$other     = $this->schedule_post( 'saai_kb', 'Other type' );
		$kept      = $this->schedule_post( 'saai_faq', 'Kept' );
		$unhooked  = array(
			'post_password' => $this->schedule_post( 'saai_faq', 'Password by SQL' ),
			'post_status'   => $this->schedule_post( 'saai_faq', 'Draft by SQL' ),
		);

		$publish = static function ( int $page ) use ( $wpdb, $trashed, $protected, $other, $kept, $unhooked ): void {
			if ( 1 === $page ) {
				foreach ( array_merge( array( $trashed, $protected, $other, $kept ), array_values( $unhooked ) ) as $id ) {
					wp_publish_post( $id );
				}

				wp_trash_post( $trashed );

				foreach ( $unhooked as $column => $id ) {
					$wpdb->update( $wpdb->posts, array( $column => 'post_password' === $column ? 'secret' : 'draft' ), array( 'ID' => $id ) );
					clean_post_cache( $id );
				}
			}
		};

		$walked = $this->walk(
			array(
				'types'    => 'faq',
				'per_page' => 1,
			),
			$publish
		);

		$entered = $wpdb->get_col( $wpdb->prepare( 'SELECT post_id FROM %i WHERE event = %s ORDER BY post_id', Export_Log::table_name(), Export_Log::EVENT_PUBLISHED ) );

		$this->assertSame( 'publish', get_post_status( $protected ) );
		$this->assertSame( array(), array_diff( array_map( 'strval', $unhooked ), $entered ) );
		$this->assertSame( array( $first, $second, $kept ), $walked );
	}

	/**
	 * Nothing of the types asked for entered: the sync ends with its last
	 * page, not with an empty one after it.
	 */
	public function test_a_sync_ends_with_its_last_page_when_nothing_of_its_types_entered() {
		list( $first, $second ) = $this->create_two_old_posts();

		$other = $this->schedule_post( 'saai_kb', 'Other type' );
		$pages = 0;

		$walked = $this->walk(
			array(
				'types'    => 'faq',
				'per_page' => 1,
			),
			static function ( int $page ) use ( $other, &$pages ): void {
				$pages = $page;

				if ( 1 === $page ) {
					wp_publish_post( $other );
				}
			}
		);

		$this->assertSame( array( $first, $second ), $walked );
		$this->assertSame( 2, $pages );
	}

	/**
	 * A post published during the sync with a date ahead of the cursor is
	 * returned by that order and again at the end: the export can't tell
	 * whether the cursor had passed it. The client keeps one record per id.
	 * Leaving out the posts modified since the sync began would be wrong: a
	 * draft saved during the sync and then published by its schedule keeps
	 * that date, and can still be behind the cursor.
	 */
	public function test_a_post_published_ahead_of_the_cursor_comes_twice() {
		list( $first, $second ) = $this->create_two_old_posts();

		$new = 0;

		$walked = $this->walk(
			array( 'per_page' => 1 ),
			function ( int $page ) use ( &$new ): void {
				if ( 1 === $page ) {
					$new = $this->create_post( 'saai_faq', 'New' );
				}
			}
		);

		$this->assertSame( array( $first, $second, $new, $new ), $walked );
	}

	/**
	 * "Since the sync began" includes the second it began in: a post published
	 * in that second, after the first page was read, must not be left to the
	 * next sync. One published just before the first page is then returned
	 * again.
	 */
	public function test_a_post_published_in_the_second_the_sync_began_comes_again() {
		global $wpdb;

		list( $first, $second ) = $this->create_two_old_posts();

		$just_now = $this->create_post( 'saai_faq', 'Just now' );

		// Until the post's second and the first request's are the same one.
		do {
			$now = time();

			$wpdb->update( Export_Log::table_name(), array( 'changed_gmt' => gmdate( 'Y-m-d H:i:s', $now ) ), array( 'post_id' => $just_now ) );

			$data = $this->export( array( 'per_page' => 1 ) )->get_data();
		} while ( time() !== $now );

		$walked = wp_list_pluck( $data['records'], 'id' );

		while ( null !== $data['next_cursor'] ) {
			$data = $this->export(
				array(
					'per_page' => 1,
					'cursor'   => $data['next_cursor'],
				)
			)->get_data();

			$walked = array_merge( $walked, wp_list_pluck( $data['records'], 'id' ) );

			$this->assertLessThan( 20, count( $walked ), 'The walk does not end.' );
		}

		$this->assertSame( array( $first, $second, $just_now, $just_now ), $walked );
	}

	/**
	 * The time a sync began stays the one of its first response, from page to
	 * page: a post that entered half an hour into a sync that takes an hour
	 * is not earlier than the sync because the last page is read now.
	 */
	public function test_the_start_of_a_sync_stays_with_it_from_page_to_page() {
		global $wpdb;

		list( , $second ) = $this->create_two_old_posts();

		$third = $this->create_post( 'saai_faq', 'Third' );
		$this->set_modified( $third, '-90 minutes' );

		$scheduled = $this->schedule_post( 'saai_faq', 'Scheduled' );
		$cursor    = $this->export( array( 'per_page' => 1 ) )->get_data()['next_cursor'];

		wp_publish_post( $scheduled );

		// The sync began an hour ago, and the post entered half an hour ago.
		$cursor = preg_replace( '/\d{14}$/D', gmdate( 'YmdHis', time() - HOUR_IN_SECONDS ), $cursor );
		$wpdb->update( Export_Log::table_name(), array( 'changed_gmt' => gmdate( 'Y-m-d H:i:s', time() - 30 * MINUTE_IN_SECONDS ) ), array( 'post_id' => $scheduled ) );

		$walked = $this->follow(
			array(
				'per_page' => 1,
				'cursor'   => $cursor,
			)
		);

		$this->assertSame( array( $second, $third, $scheduled ), $walked );
	}

	/**
	 * While the log is not running, a sync ends with its last page, as it did
	 * before the log, without reading it. So does a cursor for what entered,
	 * handed out before the log stopped: the client learns from the removed
	 * list's complete_since that it has to sync in full.
	 */
	public function test_a_sync_ends_with_its_last_page_while_the_log_is_not_running() {
		list( , $second ) = $this->create_two_old_posts();

		$scheduled = $this->schedule_post( 'saai_faq', 'Scheduled' );
		$cursor    = $this->export( array( 'per_page' => 1 ) )->get_data()['next_cursor'];

		wp_publish_post( $scheduled );

		$entered = $this->export(
			array(
				'per_page' => 1,
				'cursor'   => $cursor,
			)
		)->get_data()['next_cursor'];

		$this->assertIsString( $entered );

		update_option( Export_Log::SCHEMA_OPTION, 'retry:' . ( time() + HOUR_IN_SECONDS ) );

		$reads = 0;
		$count = static function ( $sql ) use ( &$reads ) {
			// The table, not the options named after it.
			$reads += (int) str_contains( (string) $sql, '`' . Export_Log::table_name() . '`' );

			return $sql;
		};

		add_filter( 'query', $count );
		$last = $this->export(
			array(
				'per_page' => 1,
				'cursor'   => $cursor,
			)
		);
		$end  = $this->export(
			array(
				'per_page' => 1,
				'cursor'   => $entered,
			)
		);
		remove_filter( 'query', $count );

		$this->assertSame( array( $second ), wp_list_pluck( $last->get_data()['records'], 'id' ) );
		$this->assertNull( $last->get_data()['next_cursor'] );
		$this->assertSame( 200, $end->get_status() );
		$this->assertSame( array(), $end->get_data()['records'] );
		$this->assertNull( $end->get_data()['next_cursor'] );
		$this->assertSame( 0, $reads );
	}

	/**
	 * Not knowing whether anything entered must be an error: ending the sync
	 * there would leave it out without a word. The same for the read of what
	 * entered. Both have the log's table looked at, as any failed read of the
	 * log does: here it is there, so the log stays as it is. A single page —
	 * one read, with nothing to look for after it — does not ask the log at
	 * all.
	 */
	public function test_failing_to_read_what_entered_is_an_error_not_the_end_of_the_sync() {
		global $wpdb;

		list( , $second ) = $this->create_two_old_posts();

		$scheduled = $this->schedule_post( 'saai_faq', 'Scheduled' );
		$cursor    = $this->export( array( 'per_page' => 1 ) )->get_data()['next_cursor'];

		wp_publish_post( $scheduled );

		$last_page = array(
			'per_page' => 1,
			'cursor'   => $cursor,
		);

		$break_lookup = static function ( string $sql ): string {
			return 0 === strpos( ltrim( $sql ), 'SELECT post_id FROM' ) ? 'SELECT broken FROM' : $sql;
		};
		$break_read   = static function ( string $sql ): string {
			return str_contains( $sql, 'changed_gmt ASC' ) ? 'SELECT broken FROM' : $sql;
		};
		$checks       = 0;
		$count_checks = static function ( string $sql ) use ( &$checks ): string {
			$checks += (int) ( 0 === stripos( $sql, 'DESCRIBE' ) );

			return $sql;
		};

		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $count_checks );

		add_filter( 'query', $break_lookup );
		$single = $this->export();
		$failed = $this->export( $last_page );
		remove_filter( 'query', $break_lookup );

		$checks_after_lookup = $checks;

		$retried = $this->export( $last_page )->get_data();
		$entered = array(
			'per_page' => 1,
			'cursor'   => $retried['next_cursor'],
		);

		$checks_after_retry = $checks;

		add_filter( 'query', $break_read );
		$failed_read = $this->export( $entered );
		remove_filter( 'query', $break_read );

		remove_filter( 'query', $count_checks );
		$wpdb->suppress_errors( $suppressed );

		$this->assertSame( 200, $single->get_status() );
		$this->assertNull( $single->get_data()['next_cursor'] );
		$this->assertSame( array( 1, 1, 2 ), array( $checks_after_lookup, $checks_after_retry, $checks ) );

		foreach ( array( $failed, $failed_read ) as $response ) {
			$this->assertSame( 500, $response->get_status() );
			$this->assertSame( 'saai_export_query_failed', $response->get_data()['code'] );
		}

		// The same request again goes on from where the sync was.
		$this->assertSame( array( $second ), wp_list_pluck( $retried['records'], 'id' ) );
		$this->assertSame( array( $scheduled ), wp_list_pluck( $this->export( $entered )->get_data()['records'], 'id' ) );
		$this->assertSame( '1', get_option( Export_Log::SCHEMA_OPTION ) );
	}

	/**
	 * A page of what entered whose rows came without the time they entered —
	 * another plugin rewrote the finished SQL — has no position to go on
	 * from. That is an error too, not the end of the sync.
	 */
	public function test_what_entered_without_its_position_is_an_error() {
		global $wpdb;

		$this->create_two_old_posts();

		$late   = array(
			$this->schedule_post( 'saai_faq', 'A' ),
			$this->schedule_post( 'saai_faq', 'B' ),
		);
		$cursor = $this->export( array( 'per_page' => 1 ) )->get_data()['next_cursor'];

		array_map( 'wp_publish_post', $late );

		$entered = array(
			'per_page' => 1,
			'cursor'   => $this->export(
				array(
					'per_page' => 1,
					'cursor'   => $cursor,
				)
			)->get_data()['next_cursor'],
		);

		$rewritten = 0;
		$rewrite   = static function ( string $sql ) use ( &$rewritten ): string {
			return str_replace( ', saai_export_entered.changed_gmt AS saai_export_entered_gmt', '', $sql, $rewritten );
		};

		add_filter( 'query', $rewrite );
		$response = $this->export( $entered );
		remove_filter( 'query', $rewrite );

		$this->assertSame( 1, $rewritten );
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'saai_export_query_failed', $response->get_data()['code'] );
		$this->assertSame( array( $late[0] ), wp_list_pluck( $this->export( $entered )->get_data()['records'], 'id' ) );
	}

	/**
	 * The time a post entered is read with the post, for the cursor. It must
	 * not stay on the post: not for another plugin's posts_results or
	 * the_posts callback, and not for a saai_export_record callback.
	 *
	 * Nor may it reach the object cache. The export itself caches nothing
	 * here, so the callback below stands in for a plugin that caches the
	 * posts it is given: without one, the cache has no way to get the field
	 * and the assertion on it could not fail.
	 */
	public function test_the_end_of_a_sync_leaves_the_posts_as_they_are() {
		$this->create_two_old_posts();

		$scheduled = $this->schedule_post( 'saai_faq', 'Scheduled' );
		$seen      = array();
		$filter    = static function ( $record, $post ) use ( &$seen ) {
			$seen['saai_export_record'][ $post->ID ] = array_keys( get_object_vars( $post ) );

			return $record;
		};
		$watch     = static function ( $posts ) use ( &$seen ) {
			foreach ( (array) $posts as $post ) {
				$seen[ current_filter() ][ $post->ID ] = array_keys( get_object_vars( $post ) );
			}

			$cached = (array) $posts;

			update_post_cache( $cached );

			return $posts;
		};

		add_filter( 'saai_export_record', $filter, 10, 2 );
		add_filter( 'posts_results', $watch );
		add_filter( 'the_posts', $watch );
		$this->walk(
			array( 'per_page' => 1 ),
			static function ( int $page ) use ( $scheduled, &$seen ): void {
				if ( 1 === $page ) {
					wp_publish_post( $scheduled );
				}

				// Only the last read of the post counts: the one at the end.
				// Out of the cache first, where publishing it left a copy
				// that the export's own would not replace.
				if ( 2 === $page ) {
					$seen = array();

					clean_post_cache( $scheduled );
				}
			}
		);
		remove_filter( 'saai_export_record', $filter, 10 );
		remove_filter( 'posts_results', $watch );
		remove_filter( 'the_posts', $watch );

		$expected = array_keys( get_object_vars( new WP_Post( (object) array( 'filter' => 'raw' ) ) ) );
		$cached   = wp_cache_get( $scheduled, 'posts' );
		$hooks    = array_keys( $seen );

		sort( $hooks );

		$this->assertIsObject( $cached );
		$this->assertSame( array(), array_diff( array_keys( get_object_vars( $cached ) ), $expected ) );
		$this->assertSame( array( 'posts_results', 'saai_export_record', 'the_posts' ), $hooks );

		foreach ( $seen as $hook => $posts ) {
			$this->assertSame( array( $scheduled ), array_keys( $posts ), $hook );
			$this->assertSame( array(), array_diff( $posts[ $scheduled ], $expected ), $hook );
		}
	}

	/**
	 * Other plugins changing the query must not make the end of a sync lose
	 * or repeat posts either.
	 *
	 * @dataProvider data_query_changes
	 *
	 * @param string   $hook     Hook the other plugin uses.
	 * @param callable $callback Its callback.
	 * @param int      $priority Its priority.
	 * @param int      $per_page Page size of the sync.
	 */
	public function test_the_end_of_a_sync_survives_other_plugins_changing_the_query( string $hook, callable $callback, int $priority, int $per_page ) {
		global $wpdb;

		$old  = array();
		$late = array();

		foreach ( array( '-5 days', '-4 days', '-3 days' ) as $when ) {
			$id = $this->create_post( 'saai_faq', $when );
			$this->set_modified( $id, $when );
			$old[] = $id;
		}

		// Their dates and menu_order both run against their IDs.
		foreach ( array( '-11 days', '-12 days', '-13 days', '-14 days' ) as $i => $when ) {
			$id = $this->schedule_post( 'saai_faq', $when, $when );
			$wpdb->update( $wpdb->posts, array( 'menu_order' => 9 - $i ), array( 'ID' => $id ) );
			clean_post_cache( $id );
			$late[] = $id;
		}

		$publish = static function ( int $page ) use ( $late, $hook, $callback, $priority ): void {
			if ( 1 === $page ) {
				// The other plugin's change is for the export's query.
				remove_filter( $hook, $callback, $priority );
				array_map( 'wp_publish_post', $late );
				add_filter( $hook, $callback, $priority );
			}
		};

		add_filter( $hook, $callback, $priority );
		$walked = $this->walk( array( 'per_page' => $per_page ), $publish );
		remove_filter( $hook, $callback, $priority );

		$this->assertSame( array_merge( $old, $late ), $walked );
	}

	/**
	 * A post that left the export and came back with an unchanged
	 * post_modified_gmt is matched too: the client deleted it when it was
	 * listed as removed.
	 */
	public function test_modified_after_includes_a_post_that_returned_to_the_export() {
		$id = $this->create_post( 'saai_glossary', 'Term' );

		wp_trash_post( $id );
		wp_untrash_post( $id );
		$this->set_modified( $id, '-10 days' );
		wp_publish_post( $id );

		$this->assertSame( array( $id ), wp_list_pluck( $this->export( array( 'modified_after' => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '-1 day' ) ) ) )->get_data()['records'], 'id' ) );
	}

	/**
	 * On a site where the log's table could not be created, the export works
	 * as it did before the log: by post_modified_gmt alone, without an error.
	 * A single page without `modified_after` never reads the log.
	 */
	public function test_modified_after_works_without_the_export_log() {
		$imported = $this->create_post( 'saai_kb', 'Imported', array( 'post_date' => '2020-01-01 00:00:00' ) );
		$modified = $this->create_post( 'saai_kb', 'Modified' );

		$this->set_modified( $modified, '-1 hour' );

		$params = array( 'modified_after' => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( '-1 day' ) ) );
		$reads  = 0;
		$count  = static function ( $sql ) use ( &$reads ) {
			// The table, not the options named after it.
			$reads += (int) str_contains( (string) $sql, '`' . Export_Log::table_name() . '`' );

			return $sql;
		};

		add_filter( 'query', $count );

		$with_log      = $this->export( $params );
		$with_log_read = $reads;
		$full          = $this->export();
		$full_read     = $reads - $with_log_read;

		update_option( Export_Log::SCHEMA_OPTION, 'retry:' . ( time() + HOUR_IN_SECONDS ) );

		$without_log      = $this->export( $params );
		$without_log_read = $reads - $with_log_read - $full_read;

		remove_filter( 'query', $count );

		$this->assertSame( array( $imported, $modified ), wp_list_pluck( $with_log->get_data()['records'], 'id' ) );
		$this->assertSame( 1, $with_log_read );
		$this->assertSame( array( $imported, $modified ), wp_list_pluck( $full->get_data()['records'], 'id' ) );
		$this->assertSame( 0, $full_read );
		$this->assertSame( 200, $without_log->get_status() );
		$this->assertSame( array( $modified ), wp_list_pluck( $without_log->get_data()['records'], 'id' ) );
		$this->assertSame( 0, $without_log_read );
	}

	/**
	 * A failing lookup in the log is an error like any other failed query,
	 * and has the log's table looked at: on a site moved without it, the
	 * options still say the log is running. Here the table is there, so the
	 * log stays as it is.
	 */
	public function test_failed_log_lookup_is_an_error_and_has_the_table_checked() {
		global $wpdb;

		$this->create_post( 'saai_faq', 'One' );

		update_option( Export_Log::SINCE_OPTION, '2026-01-01 00:00:00' );

		$checks = 0;
		$break  = static function ( string $sql ) use ( &$checks ): string {
			$checks += (int) ( 0 === stripos( $sql, 'DESCRIBE' ) );

			return str_contains( $sql, 'post_modified_gmt ASC' ) ? 'SELECT broken FROM' : $sql;
		};

		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );

		// Nothing to do with the log: its table is not looked at.
		$full      = $this->export();
		$unchecked = $checks;
		$since     = $this->export( array( 'modified_after' => '2020-01-01T00:00:00Z' ) );

		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );

		$this->assertSame( 500, $full->get_status() );
		$this->assertSame( 0, $unchecked );
		$this->assertSame( 500, $since->get_status() );
		$this->assertSame( 'saai_export_query_failed', $since->get_data()['code'] );
		$this->assertSame( 1, $checks );
		$this->assertSame( '1', get_option( Export_Log::SCHEMA_OPTION ) );
		$this->assertSame( '2026-01-01 00:00:00', get_option( Export_Log::SINCE_OPTION ) );
	}

	/**
	 * The lookup fails because the log's table is gone: the log is stopped,
	 * so that the next request creates the table and starts the log from
	 * there. A single page without `modified_after` never reads the log, and
	 * goes on working.
	 */
	public function test_a_lookup_in_a_missing_log_table_stops_the_log() {
		global $wpdb;

		$id = $this->create_post( 'saai_faq', 'One' );

		update_option( Export_Log::SINCE_OPTION, '2026-01-01 00:00:00' );

		// Another prefix, which only Export_Log::table_name() reads: core's
		// own table names were worked out when the prefix was set.
		$prefix       = $wpdb->prefix;
		$wpdb->prefix = $prefix . 'absent_';
		$suppressed   = $wpdb->suppress_errors( true );

		try {
			$full    = $this->export();
			$started = get_option( Export_Log::SINCE_OPTION );
			$since   = $this->export( array( 'modified_after' => '2020-01-01T00:00:00Z' ) );
			$stopped = get_option( Export_Log::SINCE_OPTION );
			$after   = $this->export( array( 'modified_after' => '2020-01-01T00:00:00Z' ) );
		} finally {
			$wpdb->suppress_errors( $suppressed );

			$wpdb->prefix = $prefix;
		}

		$this->assertSame( array( $id ), wp_list_pluck( $full->get_data()['records'], 'id' ) );
		$this->assertSame( '2026-01-01 00:00:00', $started );
		$this->assertSame( 500, $since->get_status() );
		$this->assertSame( 'saai_export_query_failed', $since->get_data()['code'] );
		$this->assertFalse( $stopped );
		// Stopped, the log is not asked: by the modified date alone, as on a
		// site that never had the table.
		$this->assertSame( array( $id ), wp_list_pluck( $after->get_data()['records'], 'id' ) );
	}

	/**
	 * The same at the end of a sync by cursor, which asks the log whether
	 * anything entered, with `modified_after` or without: one error, the log
	 * is stopped, and the same request then ends the sync as on a site that
	 * never had the table.
	 */
	public function test_the_end_of_a_sync_in_a_missing_log_table_stops_the_log() {
		global $wpdb;

		list( , $second ) = $this->create_two_old_posts();

		update_option( Export_Log::SINCE_OPTION, '2026-01-01 00:00:00' );

		$prefix       = $wpdb->prefix;
		$wpdb->prefix = $prefix . 'absent_';
		$suppressed   = $wpdb->suppress_errors( true );

		try {
			$last_page = array(
				'per_page' => 1,
				'cursor'   => $this->export( array( 'per_page' => 1 ) )->get_data()['next_cursor'],
			);
			$started   = get_option( Export_Log::SINCE_OPTION );
			$failed    = $this->export( $last_page );
			$stopped   = get_option( Export_Log::SINCE_OPTION );
			$after     = $this->export( $last_page );
		} finally {
			$wpdb->suppress_errors( $suppressed );

			$wpdb->prefix = $prefix;
		}

		$this->assertSame( '2026-01-01 00:00:00', $started );
		$this->assertSame( 500, $failed->get_status() );
		$this->assertSame( 'saai_export_query_failed', $failed->get_data()['code'] );
		$this->assertFalse( $stopped );
		$this->assertSame( array( $second ), wp_list_pluck( $after->get_data()['records'], 'id' ) );
		$this->assertNull( $after->get_data()['next_cursor'] );
	}

	/**
	 * The first response keeps its totals; a cursor response has none,
	 * because they would mean "remaining", and ignores `page`.
	 */
	public function test_cursor_response_omits_page_and_totals() {
		$one    = $this->create_post( 'saai_faq', 'One' );
		$second = $this->create_post( 'saai_faq', 'Two' );

		// Both from before the sync: one published in the second it begins
		// in would come again at the end, with a cursor for that.
		$this->set_modified( $one, '-2 minutes' );
		$this->set_modified( $second, '-1 minute' );

		$first = $this->export( array( 'per_page' => 1 ) );
		$data  = $first->get_data();

		$this->assertSame( 2, $data['total_items'] );
		$this->assertSame( 2, $data['total_pages'] );
		$this->assertSame( $data['next_cursor'], $first->get_headers()['X-SAAI-Next-Cursor'] );

		$last = $this->export(
			array(
				'per_page' => 1,
				'page'     => 2,
				'cursor'   => $data['next_cursor'],
			)
		);

		$this->assertSame( array( 'per_page', 'next_cursor', 'records' ), array_keys( $last->get_data() ) );
		$this->assertSame( array( $second ), wp_list_pluck( $last->get_data()['records'], 'id' ) );
		$this->assertNull( $last->get_data()['next_cursor'] );

		foreach ( array( 'X-WP-Total', 'X-WP-TotalPages', 'X-SAAI-Next-Cursor' ) as $header ) {
			$this->assertArrayNotHasKey( $header, $last->get_headers() );
		}
	}

	/**
	 * An explicit but empty `cursor` starts from the first page.
	 */
	public function test_empty_cursor_is_the_first_page() {
		$id = $this->create_post( 'saai_faq', 'One' );

		$data = $this->export( array( 'cursor' => '' ) )->get_data();

		$this->assertSame( array( $id ), wp_list_pluck( $data['records'], 'id' ) );
		$this->assertSame( 1, $data['total_items'] );
	}

	/**
	 * A malformed cursor must be a 400, never a silent restart or an empty
	 * (so apparently finished) page.
	 *
	 * @dataProvider data_invalid_cursors
	 *
	 * @param mixed $cursor Invalid cursor.
	 */
	public function test_invalid_cursor_is_rejected( $cursor ) {
		$response = $this->export( array( 'cursor' => $cursor ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'cursor', $response->get_data()['data']['params'] );
	}

	/**
	 * Data provider for test_invalid_cursor_is_rejected().
	 *
	 * @return array<string, array{mixed}>
	 */
	public function data_invalid_cursors(): array {
		return array(
			'not a cursor'              => array( 'abc' ),
			'no id'                     => array( '20260101000000--20260101000000' ),
			'zero id'                   => array( '20260101000000-0-20260101000000' ),
			'overflowing id'            => array( '20260101000000-9999999999999999999-20260101000000' ),
			'impossible day'            => array( '20260230000000-1-20260101000000' ),
			'impossible hour'           => array( '20260101240000-1-20260101000000' ),
			'zero month only'           => array( '20260001000000-1-20260101000000' ),
			// The removed list's cursor, which says nothing of when the sync began.
			'no start'                  => array( '20260101000000-1' ),
			'impossible start'          => array( '20260101000000-1-20260230000000' ),
			'zero start'                => array( '20260101000000-1-00000000000000' ),
			'entered: no id'            => array( 'p20260101000000-' ),
			'entered: impossible day'   => array( 'p20260230000000-1' ),
			'entered: zero date'        => array( 'p00000000000000-1' ),
			'entered: overflowing id'   => array( 'p20260101000000-9999999999999999999' ),
			'entered: with a start'     => array( 'p20260101000000-1-20260101000000' ),
			'trailing newline'          => array( "20260101000000-1-20260101000000\n" ),
			'entered: trailing newline' => array( "p20260101000000-1\n" ),
			'sql after a match'         => array( '20260101000000-1-20260101000000 OR 1=1' ),
			'array'                     => array( array( '20260101000000-1-20260101000000' ) ),
		);
	}

	/**
	 * The forms the export hands out are accepted — with the zero date a
	 * post_modified_gmt can hold, and the ID 0 that what entered starts from.
	 *
	 * @dataProvider data_well_formed_cursors
	 *
	 * @param string $cursor Cursor.
	 */
	public function test_well_formed_cursor_is_accepted( string $cursor ) {
		$this->assertSame( 200, $this->export( array( 'cursor' => $cursor ) )->get_status() );
	}

	/**
	 * Data provider for test_well_formed_cursor_is_accepted().
	 *
	 * @return array<string, array{string}>
	 */
	public function data_well_formed_cursors(): array {
		return array(
			'a position'             => array( '20260101000000-1-20260101000000' ),
			'the zero modified date' => array( '00000000000000-1-20260101000000' ),
			'entered: the start'     => array( 'p20260101000000-0' ),
			'entered: a position'    => array( 'p20260101000000-1' ),
		);
	}

	/**
	 * The cursor is the post's real position, whatever saai_export_record
	 * makes of the record.
	 */
	public function test_cursor_ignores_what_the_record_filter_changes() {
		$one = $this->create_post( 'saai_faq', 'One' );
		$two = $this->create_post( 'saai_faq', 'Two' );
		$this->set_modified( $one, '-2 days' );
		$this->set_modified( $two, '-1 day' );

		$seen   = array();
		$filter = static function ( array $record ) use ( &$seen ): array {
			$seen[] = $record['id'];

			return array( 'id' => 'doc' );
		};

		add_filter( 'saai_export_record', $filter );
		$this->walk( array( 'per_page' => 1 ) );
		remove_filter( 'saai_export_record', $filter );

		$this->assertSame( array( $one, $two ), $seen );
	}

	/**
	 * A plugin dropping posts from the results leaves out those posts, not
	 * the rest of the sync.
	 */
	public function test_cursor_continues_when_a_plugin_drops_posts() {
		$ids = array();

		foreach ( array( '-5 days', '-4 days', '-3 days', '-2 days' ) as $when ) {
			$id = $this->create_post( 'saai_faq', $when );
			$this->set_modified( $id, $when );
			$ids[] = $id;
		}

		$drop = static function ( array $posts ) use ( $ids ): array {
			return array_values(
				array_filter(
					$posts,
					static function ( $post ) use ( $ids ): bool {
						return $ids[1] !== $post->ID;
					}
				)
			);
		};

		add_filter( 'the_posts', $drop );
		$walked = $this->walk( array( 'per_page' => 1 ) );
		remove_filter( 'the_posts', $drop );

		$this->assertSame( array( $ids[0], $ids[2], $ids[3] ), $walked );
	}

	/**
	 * Other plugins changing the query must not make a cursor sync lose or
	 * repeat posts.
	 *
	 * @dataProvider data_query_changes
	 *
	 * @param string   $hook     Hook the other plugin uses.
	 * @param callable $callback Its callback.
	 * @param int      $priority Its priority.
	 * @param int      $per_page Page size of the sync.
	 */
	public function test_cursor_survives_other_plugins_changing_the_query( string $hook, callable $callback, int $priority, int $per_page ) {
		global $wpdb;

		$ids = array();

		foreach ( array( '-5 days', '-4 days', '-3 days', '-2 days' ) as $i => $when ) {
			$id = $this->create_post( 'saai_faq', $when );
			$wpdb->update( $wpdb->posts, array( 'menu_order' => 9 - $i ), array( 'ID' => $id ) );
			$this->set_modified( $id, $when );
			$ids[] = $id;
		}

		add_filter( $hook, $callback, $priority );
		$walked = $this->walk( array( 'per_page' => $per_page ) );
		remove_filter( $hook, $callback, $priority );

		$this->assertSame( $ids, $walked );
	}

	/**
	 * Query changes seen in other plugins.
	 *
	 * @return array<string, array{0: string, 1: callable, 2: int, 3: int}>
	 */
	public function data_query_changes(): array {
		return array(
			'late posts_orderby'  => array(
				'posts_orderby',
				static function ( $orderby ) {
					return "{$GLOBALS['wpdb']->posts}.menu_order, " . $orderby;
				},
				99,
				1,
			),
			'posts_clauses order' => array(
				'posts_clauses',
				static function ( $clauses ) {
					$clauses['orderby'] = "{$GLOBALS['wpdb']->posts}.menu_order ASC";

					return $clauses;
				},
				10,
				1,
			),
			'last clauses hook'   => array(
				'posts_clauses_request',
				static function ( $clauses ) {
					$clauses['orderby'] = "{$GLOBALS['wpdb']->posts}.menu_order ASC";
					$clauses['limits']  = 'LIMIT 1';

					return $clauses;
				},
				10,
				2,
			),
			'supplied rows'       => array(
				'posts_pre_query',
				static function () {
					return array();
				},
				99,
				1,
			),
			'larger page size'    => array(
				'pre_get_posts',
				static function ( $query ) {
					$query->set( 'posts_per_page', 50 );
				},
				10,
				1,
			),
			'suppressed filters'  => array(
				'pre_get_posts',
				static function ( $query ) {
					$query->set( 'suppress_filters', true );
				},
				99,
				1,
			),
			'smaller page size'   => array(
				'pre_get_posts',
				static function ( $query ) {
					$query->set( 'posts_per_page', 1 );
				},
				10,
				2,
			),
			'repeated rows'       => array(
				'posts_join',
				static function ( $join ) {
					return $join . ' CROSS JOIN ( SELECT 1 AS n UNION ALL SELECT 2 ) AS saai_twice';
				},
				10,
				1,
			),
		);
	}

	/**
	 * A failed query must be an error: an empty page without a next_cursor
	 * would tell the client that the sync is complete.
	 */
	public function test_failed_query_is_an_error_not_the_end_of_the_sync() {
		global $wpdb;

		$this->create_post( 'saai_faq', 'One' );
		$this->create_post( 'saai_faq', 'Two' );

		$cursor = $this->export( array( 'per_page' => 1 ) )->get_data()['next_cursor'];
		$break  = static function ( string $sql ): string {
			return str_contains( $sql, 'post_modified_gmt ASC' ) ? 'SELECT broken FROM' : $sql;
		};

		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		$responses = array(
			$this->export( array( 'per_page' => 1 ) ),
			$this->export(
				array(
					'per_page' => 1,
					'cursor'   => $cursor,
				)
			),
		);
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );

		foreach ( $responses as $response ) {
			$this->assertSame( 500, $response->get_status() );
			$this->assertSame( 'saai_export_query_failed', $response->get_data()['code'] );
		}
	}

	/**
	 * The count query failing alone must be an error too: a total of 0 would
	 * end the sync after its first page.
	 */
	public function test_failed_count_query_is_an_error() {
		global $wpdb;

		$this->create_post( 'saai_faq', 'One' );
		$this->create_post( 'saai_faq', 'Two' );

		$break = static function ( string $sql ): string {
			return str_contains( $sql, 'FOUND_ROWS()' ) ? 'SELECT broken FROM' : $sql;
		};

		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		$response = $this->export( array( 'per_page' => 1 ) );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );

		$this->assertSame( 500, $response->get_status() );
	}

	/**
	 * A plugin dropping every post of a page must not end the sync there.
	 */
	public function test_cursor_continues_when_a_plugin_empties_the_first_page() {
		$first = $this->create_post( 'saai_faq', 'One' );
		$this->set_modified( $first, '-2 days' );
		$second = $this->create_post( 'saai_faq', 'Two' );
		$this->set_modified( $second, '-1 day' );

		$drop = static function ( array $posts ) use ( $first ): array {
			return $posts && $first === (int) $posts[0]->ID ? array() : $posts;
		};

		add_filter( 'posts_results', $drop );
		$walked = $this->walk( array( 'per_page' => 1 ) );
		remove_filter( 'posts_results', $drop );

		$this->assertSame( array( $second ), $walked );
	}

	/**
	 * The cursor must come from the row the query sorted, not from a cached
	 * copy of the post: a date later than the sorted one would jump over
	 * unread posts.
	 */
	public function test_cursor_does_not_come_from_the_object_cache() {
		$ids = array();

		foreach ( array( '-4 days', '-3 days', '-2 days' ) as $when ) {
			$id = $this->create_post( 'saai_faq', $when );
			$this->set_modified( $id, $when );
			$ids[] = $id;
		}

		// Same requests as below, so core's query cache would answer those.
		$this->walk( array( 'per_page' => 1 ) );

		$cached = get_post( $ids[0] )->to_array();
		unset( $cached['ancestors'], $cached['page_template'], $cached['post_category'], $cached['tags_input'] );
		$cached['post_modified_gmt'] = gmdate( 'Y-m-d H:i:s' );
		wp_cache_set( $ids[0], (object) $cached, 'posts' );

		// Another plugin asking for core's IDs-first read must not bring it back.
		add_filter( 'split_the_query', '__return_true', 99 );
		$walked = $this->walk( array( 'per_page' => 1 ) );
		remove_filter( 'split_the_query', '__return_true', 99 );

		$this->assertSame( $ids, $walked );
	}

	/**
	 * Reading whole rows turns off core's own cache priming; the export must
	 * still not query terms or meta once per post.
	 */
	public function test_query_count_does_not_grow_with_the_page_size() {
		global $wpdb;

		$count = function ( int $per_page ) use ( $wpdb ): int {
			wp_cache_flush();
			$before = $wpdb->num_queries;
			$this->export( array( 'per_page' => $per_page ) );

			return $wpdb->num_queries - $before;
		};

		for ( $i = 0; $i < 6; $i++ ) {
			$id = $this->create_post( 'saai_faq', "FAQ {$i}" );
			wp_set_object_terms( $id, array( "Tag {$i}" ), 'saai_tag' );
		}

		// The first run also builds the auto-link dictionary.
		$count( 1 );

		$this->assertSame( $count( 2 ), $count( 6 ) );
	}

	/**
	 * JSONL has no envelope, so its cursor is in the header, readable by
	 * cross-origin clients on this route only.
	 */
	public function test_jsonl_sends_the_cursor_in_a_header() {
		$this->create_post( 'saai_faq', 'One' );
		$this->create_post( 'saai_faq', 'Two' );

		$response = $this->export(
			array(
				'format'   => 'jsonl',
				'per_page' => 1,
			)
		);

		$this->assertMatchesRegularExpression( '/^\d{14}-\d+-\d{14}$/', $response->get_headers()['X-SAAI-Next-Cursor'] );

		$route = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$other = new WP_REST_Request( 'GET', '/wp/v2/posts' );

		remove_all_filters( 'rest_exposed_cors_headers' );
		( new Export() )->register();

		$this->assertSame( array( 'Link', 'X-SAAI-Next-Cursor' ), apply_filters( 'rest_exposed_cors_headers', array( 'Link' ), $route ) );
		$this->assertSame( array( 'Link' ), apply_filters( 'rest_exposed_cors_headers', array( 'Link' ), $other ) );
	}

	/**
	 * Results must be ordered by post_modified_gmt, not the site-local
	 * post_modified — modified_after/updated_at both compare against the
	 * GMT column, so sorting by anything else risks disagreeing with them.
	 * On a site observing DST, two posts can carry the exact same local
	 * post_modified wall-clock value despite being modified an hour apart
	 * in true UTC terms; this test reproduces that divergence directly by
	 * setting the two columns to disagree on which post is "later" (Copilot
	 * review).
	 */
	public function test_rest_request_orders_by_modified_gmt_not_local_modified() {
		global $wpdb;

		$post_a = $this->create_post( 'saai_faq', 'Post A' );
		$post_b = $this->create_post( 'saai_faq', 'Post B' );

		// Post A: later by local wall-clock time, but earlier in true UTC.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => '2026-01-01 10:00:00',
				'post_modified_gmt' => '2026-01-01 05:00:00',
			),
			array( 'ID' => $post_a )
		);
		// Post B: earlier by local wall-clock time, but later in true UTC.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => '2026-01-01 09:00:00',
				'post_modified_gmt' => '2026-01-01 06:00:00',
			),
			array( 'ID' => $post_b )
		);

		clean_post_cache( $post_a );
		clean_post_cache( $post_b );

		$request  = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$response = $this->server->dispatch( $request );
		$records  = $response->get_data()['records'];

		// Ascending by true UTC (post_modified_gmt) puts A (05:00) before B
		// (06:00) — the opposite of what ascending by local post_modified
		// (B's 09:00 before A's 10:00) would produce.
		$this->assertSame( array( $post_a, $post_b ), wp_list_pluck( $records, 'id' ) );
	}

	/**
	 * A record's shape must match docs/DESIGN.md section 7.4, with
	 * content_markdown reusing Markdown_Output's own rendering (recognizable
	 * by its leading "# Title" heading) and content_plain free of Markdown syntax.
	 */
	public function test_record_shape_and_content_fields() {
		$post_id = $this->create_post( 'saai_faq', 'Refund policy' );

		$request  = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$response = $this->server->dispatch( $request );
		$record   = $response->get_data()['records'][0];

		$this->assertSame(
			array( 'id', 'type', 'title', 'content_markdown', 'content_plain', 'categories', 'tags', 'url', 'updated_at' ),
			array_keys( $record )
		);
		$this->assertSame( $post_id, $record['id'] );
		$this->assertSame( 'faq', $record['type'] );
		$this->assertSame( 'Refund policy', $record['title'] );
		$this->assertStringStartsWith( '# Refund policy', $record['content_markdown'] );
		$this->assertStringContainsString( 'Refund policy body.', $record['content_plain'] );
		$this->assertStringNotContainsString( '#', $record['content_plain'] );
		$this->assertSame( get_permalink( $post_id ), $record['url'] );
		$this->assertSame( str_replace( ' ', 'T', get_post( $post_id )->post_modified_gmt ) . 'Z', $record['updated_at'] );
	}

	/**
	 * `updated_at` is UTC and says so: ISO 8601 with the "Z", as the dates
	 * of the removed list are. Without it, many parsers (JavaScript's Date
	 * among them) read the value as local time.
	 */
	public function test_updated_at_is_utc_with_a_z() {
		$post_id = $this->create_post( 'saai_faq', 'Refund policy' );

		$this->set_modified( $post_id, '2026-06-01T03:04:05Z' );

		$this->assertSame( '2026-06-01T03:04:05Z', $this->export()->get_data()['records'][0]['updated_at'] );
	}

	/**
	 * It is the stored UTC value, whatever the site's timezone. Core's
	 * mysql_to_rfc3339() reads its argument in the site's timezone, where
	 * the hour that daylight saving time skips doesn't exist: PHP moves such
	 * a time an hour on (1.0 to 1.0.5 did, backlog R2-X1 of issue-52).
	 */
	public function test_updated_at_is_the_stored_utc_time_whatever_the_site_timezone() {
		update_option( 'timezone_string', 'America/New_York' );

		// 02:30 on the day New York's clocks go from 02:00 straight to 03:00:
		// the second Sunday of March.
		$day = gmdate( 'Y-m-d', strtotime( 'second sunday of march 2026 UTC' ) );

		$this->assertSame( '03:30', ( new DateTimeImmutable( "{$day} 02:30:00", new DateTimeZone( 'America/New_York' ) ) )->format( 'H:i' ), 'New York should skip this time.' );

		$post_id = $this->create_post( 'saai_faq', 'Refund policy' );

		$this->set_modified( $post_id, "{$day}T02:30:00Z" );

		$this->assertSame( "{$day}T02:30:00Z", $this->export()->get_data()['records'][0]['updated_at'] );

		// The same on a site ahead of UTC, where the value was never moved
		// but would be if it were read as local time and converted.
		update_option( 'timezone_string', 'Asia/Tokyo' );

		$this->assertSame( "{$day}T02:30:00Z", $this->export()->get_data()['records'][0]['updated_at'] );
	}

	/**
	 * The value a client received can be passed back as `modified_after`
	 * and means the same instant: the post itself is included (the bound is
	 * inclusive), and one second later it is not.
	 */
	public function test_updated_at_passed_back_as_modified_after_is_the_same_instant() {
		update_option( 'timezone_string', 'Asia/Tokyo' );

		$post_id = $this->create_post( 'saai_faq', 'Refund policy' );

		$this->set_modified( $post_id, '2026-06-01T03:04:05Z' );

		$updated_at = $this->export()->get_data()['records'][0]['updated_at'];

		$this->assertSame( array( $post_id ), wp_list_pluck( $this->export( array( 'modified_after' => $updated_at ) )->get_data()['records'], 'id' ) );
		$this->assertSame( array(), $this->export( array( 'modified_after' => '2026-06-01T03:04:06Z' ) )->get_data()['records'] );
	}

	/**
	 * The admin download writes the same records, so its `updated_at` column
	 * is the same value: the CSV cell is not rewritten on the way.
	 */
	public function test_the_csv_download_has_the_same_updated_at() {
		$post_id = $this->create_post( 'saai_faq', 'Refund policy' );

		$this->set_modified( $post_id, '2026-06-01T03:04:05Z' );

		$rows = $this->parse_csv( $this->download( 'csv' ) );

		$this->assertCount( 1, $rows );
		$this->assertSame( '2026-06-01T03:04:05Z', $rows[0]['updated_at'] );
	}

	/**
	 * Content_plain carries no HTML character references: the body goes
	 * through `the_content` (whose wptexturize turns "'" into `&#8217;`) and
	 * an escaped "&" must come out as the character itself (Issue #49).
	 */
	public function test_content_plain_decodes_html_character_references() {
		$this->create_post(
			'saai_faq',
			'Carrier plans',
			array( 'post_content' => '<!-- wp:paragraph --><p>AT&amp;T\'s plan</p><!-- /wp:paragraph -->' )
		);

		$request  = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$response = $this->server->dispatch( $request );
		$record   = $response->get_data()['records'][0];

		$this->assertSame( "AT&T\u{2019}s plan", $record['content_plain'] );
	}

	/**
	 * Markup or a character reference shown as text in the body and in an
	 * h2 comes out escaped in content_markdown and in each section's
	 * content_markdown, including its own "## " heading line, while the
	 * plain `heading` field keeps the text as it is (Issue #79).
	 */
	public function test_content_markdown_escapes_angle_brackets_and_character_references() {
		$content  = '<!-- wp:heading --><h2>&lt;div&gt; tips</h2><!-- /wp:heading -->';
		$content .= '<!-- wp:paragraph --><p>Use &lt;script&gt; and &amp;copy; for R&amp;D</p><!-- /wp:paragraph -->';

		$this->create_post( 'saai_kb', 'Markup guide', array( 'post_content' => $content ) );

		$request  = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$response = $this->server->dispatch( $request );
		$record   = $response->get_data()['records'][0];

		$this->assertStringContainsString( "## &lt;div&gt; tips\n\nUse &lt;script&gt; and &amp;copy; for R&D", $record['content_markdown'] );
		$this->assertSame( '<div> tips', $record['sections'][0]['heading'] );
		$this->assertSame( "## &lt;div&gt; tips\n\nUse &lt;script&gt; and &amp;copy; for R&D", $record['sections'][0]['content_markdown'] );

		// The DOMDocument-less sections fallback escapes its heading the same way.
		$method = new ReflectionMethod( $this->export, 'build_sections_via_blocks' );
		$method->setAccessible( true );

		$sections = $method->invoke( $this->export, get_post( $record['id'] ) );

		$this->assertStringStartsWith( "## &lt;div&gt; tips\n\n", $sections[0]['content_markdown'] );
	}

	/**
	 * A line ending in an h2 becomes a space in its section's "## " line: the
	 * heading ended at the newline and the `~~~` line after it opened a
	 * fence that the code sample's own `~~~` closed, so the rest of the
	 * sample's `<script>` rendered as raw HTML (Issue #84). The plain
	 * `heading` field keeps the text as it is, and the anchor still matches
	 * Heading_Anchors' id for it: the heading has an explicit anchor, which
	 * a section only gets when matching_anchor() agrees with that text —
	 * otherwise it falls back to sanitize_title(), "setup" (review R1-3).
	 */
	public function test_section_heading_line_endings_become_spaces() {
		$content  = "<!-- wp:heading {\"anchor\":\"fence-setup\"} --><h2 class=\"wp-block-heading\" id=\"fence-setup\">Setup\n~~~</h2><!-- /wp:heading -->";
		$content .= "<!-- wp:code --><pre class=\"wp-block-code\"><code>~~~\n&lt;script&gt;alert(1)&lt;/script&gt;</code></pre><!-- /wp:code -->";

		$this->create_post( 'saai_kb', 'Fence guide', array( 'post_content' => $content ) );

		$request  = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$response = $this->server->dispatch( $request );
		$record   = $response->get_data()['records'][0];

		$this->assertStringStartsWith( "## Setup ~~~\n\n```\n~~~\n<script>", $record['sections'][0]['content_markdown'] );
		$this->assertSame( "Setup\n~~~", $record['sections'][0]['heading'] );
		$this->assertSame( 'fence-setup', $record['sections'][0]['anchor'] );

		// The DOMDocument-less sections fallback writes its heading line the same way.
		$method = new ReflectionMethod( $this->export, 'build_sections_via_blocks' );
		$method->setAccessible( true );

		$sections = $method->invoke( $this->export, get_post( $record['id'] ) );

		$this->assertStringStartsWith( "## Setup ~~~\n\n", $sections[0]['content_markdown'] );
		$this->assertSame( "Setup\n~~~", $sections[0]['heading'] );
		$this->assertSame( 'fence-setup', $sections[0]['anchor'] );
	}

	/**
	 * A shortcode inside the exported post's own content that calls the
	 * argument-less get_post() must see *that* post, not whatever post
	 * happened to already be the global $post (a stale value from another
	 * post on a persistent worker, say) — setup_postdata() alone never
	 * assigns $GLOBALS['post'] itself (only WP_Query::the_post(), which
	 * nothing in this REST context ever runs, does that).
	 */
	public function test_build_record_sets_global_post_for_the_content() {
		add_shortcode(
			'saai_test_current_post_id',
			static function () {
				$post = get_post();

				return $post instanceof \WP_Post ? (string) $post->ID : 'none';
			}
		);

		$post_id  = $this->create_post( 'saai_faq', 'Refund policy', array( 'post_content' => '[saai_test_current_post_id]' ) );
		$other_id = $this->create_post( 'saai_faq', 'Unrelated post' );

		// Simulates the exact failure condition: some other post is already
		// "current" when this record starts rendering.
		$GLOBALS['post'] = get_post( $other_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- deliberately seeding the bug scenario under test.

		try {
			$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
			$request->set_param( 'types', 'faq' );
			$response = $this->server->dispatch( $request );
		} finally {
			remove_shortcode( 'saai_test_current_post_id' );
		}

		$by_id = array();
		foreach ( $response->get_data()['records'] as $record ) {
			$by_id[ $record['id'] ] = $record;
		}

		$this->assertStringContainsString( (string) $post_id, $by_id[ $post_id ]['content_plain'] );
		$this->assertStringNotContainsString( (string) $other_id, $by_id[ $post_id ]['content_plain'] );
	}

	/**
	 * The content_markdown field must not be produced via Markdown_Output::render_cached():
	 * that method shares one site-wide transient with the public
	 * `?format=markdown` endpoint, but Autolinker::process_content() always
	 * skips while REST_REQUEST is defined — so writing this REST context's
	 * (never-autolinked) rendering into that cache would silently serve it
	 * to a real ?format=markdown visitor (who should get autolinked content)
	 * for up to a day, purely because the export happened to run first.
	 */
	public function test_build_record_does_not_populate_the_shared_markdown_cache() {
		$post_id = $this->create_post( 'saai_faq', 'Refund policy' );

		$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$this->server->dispatch( $request );

		$generation = (int) get_option( 'saai_dict_generation', 1 );

		$this->assertFalse( get_transient( 'saai_markdown_' . $post_id . '_' . $generation ) );
	}

	/**
	 * `the_content` must be applied exactly once per record. build_record()
	 * needs its own pass for content_plain/sections, and content_markdown
	 * is built from Markdown_Output::render() — without passing the
	 * already-rendered HTML through, render() would apply `the_content` a
	 * second time, running do_shortcode()/do_blocks() twice per record. A
	 * stateful shortcode's second run would both double whatever side
	 * effect it has and make content_markdown disagree with
	 * content_plain/sections for the very same record.
	 */
	public function test_build_record_applies_the_content_only_once_per_record() {
		$calls = 0;

		add_shortcode(
			'saai_test_count_calls',
			static function () use ( &$calls ) {
				++$calls;

				return (string) $calls;
			}
		);

		$post_id = $this->create_post( 'saai_faq', 'Counting', array( 'post_content' => '[saai_test_count_calls]' ) );

		try {
			$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
			$request->set_param( 'types', 'faq' );
			$response = $this->server->dispatch( $request );
		} finally {
			remove_shortcode( 'saai_test_count_calls' );
		}

		$record = $response->get_data()['records'][0];

		$this->assertSame( $post_id, $record['id'] );
		$this->assertSame( 1, $calls );
		$this->assertStringContainsString( '1', $record['content_markdown'] );
		$this->assertStringContainsString( '1', $record['content_plain'] );
	}

	/**
	 * Category/tag names should be included for FAQ/KB but always
	 * empty for glossary, which neither taxonomy applies to.
	 */
	public function test_categories_and_tags_present_for_faq_and_kb_but_not_glossary() {
		$faq_id = $this->create_post( 'saai_faq', 'Refund policy' );
		wp_set_object_terms( $faq_id, array( 'Billing' ), 'saai_category' );
		wp_set_object_terms( $faq_id, array( 'refunds' ), 'saai_tag' );

		$this->create_post( 'saai_glossary', 'Widget' );

		$request  = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$response = $this->server->dispatch( $request );

		$by_type = array();
		foreach ( $response->get_data()['records'] as $record ) {
			$by_type[ $record['type'] ] = $record;
		}

		$this->assertSame( array( 'Billing' ), $by_type['faq']['categories'] );
		$this->assertSame( array( 'refunds' ), $by_type['faq']['tags'] );
		$this->assertSame( array(), $by_type['glossary']['categories'] );
		$this->assertSame( array(), $by_type['glossary']['tags'] );
	}

	/**
	 * `sections` should only appear on KB records, one entry per h2, each
	 * carrying the heading text, the matching Heading_Anchors anchor id, and
	 * a self-contained Markdown chunk.
	 */
	public function test_sections_present_only_for_kb_and_split_by_h2() {
		$content  = '<!-- wp:heading --><h2>Getting started</h2><!-- /wp:heading -->';
		$content .= '<!-- wp:paragraph --><p>Install the plugin first.</p><!-- /wp:paragraph -->';
		$content .= '<!-- wp:heading --><h2>Troubleshooting</h2><!-- /wp:heading -->';
		$content .= '<!-- wp:paragraph --><p>Check the logs.</p><!-- /wp:paragraph -->';

		$kb_id  = $this->create_post( 'saai_kb', 'Setup guide', array( 'post_content' => $content ) );
		$faq_id = $this->create_post( 'saai_faq', 'Refund policy' );

		$request  = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$response = $this->server->dispatch( $request );

		$by_id = array();
		foreach ( $response->get_data()['records'] as $record ) {
			$by_id[ $record['id'] ] = $record;
		}

		$this->assertArrayNotHasKey( 'sections', $by_id[ $faq_id ] );

		$sections = $by_id[ $kb_id ]['sections'];
		$this->assertCount( 2, $sections );

		$this->assertSame( 'Getting started', $sections[0]['heading'] );
		$this->assertSame( 'getting-started', $sections[0]['anchor'] );
		$this->assertStringContainsString( '## Getting started', $sections[0]['content_markdown'] );
		$this->assertStringContainsString( 'Install the plugin first.', $sections[0]['content_markdown'] );

		$this->assertSame( 'Troubleshooting', $sections[1]['heading'] );
		$this->assertSame( 'troubleshooting', $sections[1]['anchor'] );
		$this->assertStringContainsString( 'Check the logs.', $sections[1]['content_markdown'] );
		$this->assertStringNotContainsString( 'Install the plugin first.', $sections[1]['content_markdown'] );
	}

	/**
	 * A KB article with no h2 headings at all should simply have no sections,
	 * rather than erroring.
	 */
	public function test_sections_is_empty_array_when_no_h2_headings() {
		$kb_id = $this->create_post( 'saai_kb', 'Setup guide' );

		$request  = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$response = $this->server->dispatch( $request );

		$record = $response->get_data()['records'][0];

		$this->assertSame( $kb_id, $record['id'] );
		$this->assertSame( array(), $record['sections'] );
	}

	/**
	 * The build_sections_via_blocks() fallback — used when DOMDocument is
	 * unavailable (not a guaranteed PHP extension) or fails to parse the
	 * rendered HTML — must still produce real, non-empty sections from the
	 * post's own source blocks, rather than the h2-chunked `sections` field
	 * silently disappearing on such an environment (Codex review).
	 */
	public function test_build_sections_via_blocks_produces_sections_without_dom() {
		$content  = '<!-- wp:heading --><h2>Getting started</h2><!-- /wp:heading -->';
		$content .= '<!-- wp:paragraph --><p>Install the plugin first.</p><!-- /wp:paragraph -->';
		$content .= '<!-- wp:heading --><h2>Troubleshooting</h2><!-- /wp:heading -->';
		$content .= '<!-- wp:paragraph --><p>Check the logs.</p><!-- /wp:paragraph -->';

		$post_id = $this->create_post( 'saai_kb', 'Setup guide', array( 'post_content' => $content ) );
		$post    = get_post( $post_id );

		$method = new ReflectionMethod( $this->export, 'build_sections_via_blocks' );
		$method->setAccessible( true );

		$sections = $method->invoke( $this->export, $post );

		$this->assertCount( 2, $sections );

		$this->assertSame( 'Getting started', $sections[0]['heading'] );
		$this->assertSame( 'getting-started', $sections[0]['anchor'] );
		$this->assertStringContainsString( 'Install the plugin first.', $sections[0]['content_markdown'] );

		$this->assertSame( 'Troubleshooting', $sections[1]['heading'] );
		$this->assertSame( 'troubleshooting', $sections[1]['anchor'] );
		$this->assertStringContainsString( 'Check the logs.', $sections[1]['content_markdown'] );
	}

	/**
	 * A top-level h2 must never be attributed the anchor of a *different*
	 * heading. Heading_Anchors::extract() also counts an h2 nested inside a
	 * wrapper block (Group), which build_sections()'s own top-level-only
	 * walk does not see as a section boundary — without matching_anchor()'s
	 * text-agreement check, this shifts every later top-level section's
	 * position-matched anchor by one, silently pointing it at the wrong
	 * heading's id instead of its own.
	 */
	public function test_sections_anchor_does_not_misattribute_when_a_nested_h2_shifts_position() {
		$content  = '<!-- wp:group --><div class="wp-block-group">';
		$content .= '<!-- wp:heading --><h2>Nested heading</h2><!-- /wp:heading -->';
		$content .= '<!-- wp:paragraph --><p>Nested paragraph.</p><!-- /wp:paragraph -->';
		$content .= '</div><!-- /wp:group -->';
		$content .= '<!-- wp:heading --><h2>Real section one</h2><!-- /wp:heading -->';
		$content .= '<!-- wp:paragraph --><p>Section one body.</p><!-- /wp:paragraph -->';
		$content .= '<!-- wp:heading --><h2>Real section two</h2><!-- /wp:heading -->';
		$content .= '<!-- wp:paragraph --><p>Section two body.</p><!-- /wp:paragraph -->';

		$this->create_post( 'saai_kb', 'Setup guide', array( 'post_content' => $content ) );

		$request  = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$response = $this->server->dispatch( $request );
		$sections = $response->get_data()['records'][0]['sections'];

		$this->assertCount( 2, $sections );
		$this->assertSame( 'Real section one', $sections[0]['heading'] );
		$this->assertSame( 'Real section two', $sections[1]['heading'] );

		// Neither anchor may be "nested-heading" (the misattributed id a
		// naive positional match would produce) or each other's slug.
		$this->assertSame( 'real-section-one', $sections[0]['anchor'] );
		$this->assertSame( 'real-section-two', $sections[1]['anchor'] );
	}

	/**
	 * A text-agreement check alone cannot catch a nested heading and its
	 * immediately following top-level heading sharing the exact same
	 * wording (e.g. both "Overview") — build_sections() must exclude the
	 * nested candidate from consideration entirely (via
	 * Heading_Anchors::extract()'s `top_level` flag), not just compare text,
	 * or it would still accept the nested heading's id.
	 */
	public function test_sections_anchor_correct_when_nested_and_top_level_headings_share_text() {
		$content  = '<!-- wp:group --><div class="wp-block-group">';
		$content .= '<!-- wp:heading --><h2>Overview</h2><!-- /wp:heading -->';
		$content .= '<!-- wp:paragraph --><p>Nested overview text.</p><!-- /wp:paragraph -->';
		$content .= '</div><!-- /wp:group -->';
		$content .= '<!-- wp:heading --><h2>Overview</h2><!-- /wp:heading -->';
		$content .= '<!-- wp:paragraph --><p>Real overview text.</p><!-- /wp:paragraph -->';

		$this->create_post( 'saai_kb', 'Setup guide', array( 'post_content' => $content ) );

		$request  = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$response = $this->server->dispatch( $request );
		$sections = $response->get_data()['records'][0]['sections'];

		$this->assertCount( 1, $sections );
		$this->assertSame( 'Overview', $sections[0]['heading'] );
		// Heading_Anchors::extract() assigns 'overview' to the nested
		// occurrence and 'overview-2' to the top-level one (document order,
		// deduped) — the top-level-only section must resolve to its own id.
		$this->assertSame( 'overview-2', $sections[0]['anchor'] );
		$this->assertStringContainsString( 'Real overview text.', $sections[0]['content_markdown'] );
	}

	/**
	 * The saai_export_record filter should be able to annotate a record
	 * (the paid add-on's product ID/SKU use case) and should receive the
	 * requested format.
	 */
	public function test_saai_export_record_filter_can_annotate_records() {
		$this->create_post( 'saai_faq', 'Refund policy' );

		$seen_formats = array();
		$annotate     = function ( array $record, \WP_Post $post, string $format ) use ( &$seen_formats ): array {
			$record['product_id'] = 123;
			$seen_formats[]       = $format;

			return $record;
		};

		add_filter( 'saai_export_record', $annotate, 10, 3 );

		$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$request->set_param( 'format', 'jsonl' );

		$response = $this->server->dispatch( $request );

		remove_filter( 'saai_export_record', $annotate, 10 );

		$this->assertSame( 123, $response->get_data()['records'][0]['product_id'] );
		$this->assertSame( array( 'jsonl' ), $seen_formats );
	}

	/**
	 * A saai_export_record callback returning a non-array must not corrupt
	 * the record — same defensive fallback as every other public filter in
	 * this plugin (e.g. Search::results()).
	 */
	public function test_saai_export_record_filter_ignores_non_array_return() {
		$this->create_post( 'saai_faq', 'Refund policy' );

		$break = static function () {
			return 'not-an-array';
		};

		add_filter( 'saai_export_record', $break );

		$request  = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$response = $this->server->dispatch( $request );

		remove_filter( 'saai_export_record', $break );

		$this->assertSame( 'Refund policy', $response->get_data()['records'][0]['title'] );
	}

	/**
	 * The maybe_serve_jsonl() filter should emit one JSON object per line (no wrapping
	 * array/envelope) for the export route when format=jsonl, and report the
	 * request as served.
	 */
	public function test_maybe_serve_jsonl_outputs_newline_delimited_records() {
		$this->create_post( 'saai_faq', 'Refund policy' );
		$this->create_post( 'saai_kb', 'Setup guide' );

		$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$request->set_param( 'format', 'jsonl' );

		// Dispatched (rather than calling handle_request() directly) so the
		// route's registered arg defaults — per_page in particular — are
		// actually applied to $request; a bare handle_request() call would
		// see a null per_page and fall back to querying just 1 post.
		$response = $this->server->dispatch( $request );

		ob_start();
		$served = $this->export->maybe_serve_jsonl( false, $response, $request, $this->server );
		$body   = ob_get_clean();

		$this->assertTrue( $served );

		$lines = array_values( array_filter( explode( "\n", $body ) ) );
		$this->assertCount( 2, $lines );

		foreach ( $lines as $line ) {
			$decoded = json_decode( $line, true );
			$this->assertIsArray( $decoded );
			$this->assertArrayHasKey( 'id', $decoded );
		}
	}

	/**
	 * The JSONL body must be sent after core's CORS headers, which use the
	 * same hook: once the body has started, they can't be sent any more.
	 */
	public function test_jsonl_body_is_served_after_the_cors_headers() {
		$export = new Export();
		$export->register();

		$cors = has_filter( 'rest_pre_serve_request', 'rest_send_cors_headers' );

		$this->assertIsInt( $cors );
		$this->assertGreaterThan( $cors, has_filter( 'rest_pre_serve_request', array( $export, 'maybe_serve_jsonl' ) ) );
	}

	/**
	 * The maybe_serve_jsonl() filter must be a no-op for any other route or for
	 * format=json on this same route — it only ever intercepts its own
	 * route's jsonl responses.
	 */
	public function test_maybe_serve_jsonl_ignores_other_routes_and_formats() {
		$export_request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$other_request  = new WP_REST_Request( 'GET', '/saai-knowledge/v1/search' );
		$response       = new WP_REST_Response( array( 'records' => array() ) );

		$this->assertFalse( $this->export->maybe_serve_jsonl( false, $response, $other_request, $this->server ) );
		$this->assertFalse( $this->export->maybe_serve_jsonl( false, $response, $export_request, $this->server ) );
		$this->assertTrue( $this->export->maybe_serve_jsonl( true, $response, $export_request, $this->server ) );
	}

	/**
	 * A request rejected by arg validation (e.g. an out-of-range per_page)
	 * never reaches handle_request() — WP_REST_Server converts the resulting
	 * WP_Error into a `{ code, message, data }`-shaped WP_REST_Response
	 * instead, which has no `records` key. maybe_serve_jsonl() must leave
	 * that alone (returning $served unchanged) so core's normal JSON
	 * serving still delivers the real error, rather than swallowing it into
	 * an empty NDJSON body.
	 */
	public function test_maybe_serve_jsonl_does_not_intercept_error_responses() {
		$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$request->set_param( 'format', 'jsonl' );
		$request->set_param( 'per_page', 1000 );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 400, $response->get_status() );

		ob_start();
		$served = $this->export->maybe_serve_jsonl( false, $response, $request, $this->server );
		$body   = ob_get_clean();

		$this->assertFalse( $served );
		$this->assertSame( '', $body );
	}

	/**
	 * A HEAD request must never carry a body. Core's own HEAD-body
	 * suppression in WP_REST_Server::serve_request() only runs inside the
	 * `if ( ! $served )` branch, which this callback's own `return true`
	 * always skips — so it must suppress the body itself instead of relying
	 * on that.
	 */
	public function test_maybe_serve_jsonl_omits_body_for_head_requests() {
		$this->create_post( 'saai_faq', 'Refund policy' );

		$request = new WP_REST_Request( 'HEAD', '/saai-knowledge/v1/export' );
		$request->set_param( 'format', 'jsonl' );

		$response = $this->server->dispatch( $request );

		ob_start();
		$served = $this->export->maybe_serve_jsonl( false, $response, $request, $this->server );
		$body   = ob_get_clean();

		$this->assertTrue( $served );
		$this->assertSame( '', $body );
	}

	/**
	 * The jsonl_line() method must return '' (not a literal "false\n"-ish
	 * coercion) when wp_json_encode() fails. A record deeply nested past
	 * json_encode()'s depth limit is a reliable way to trigger that (unlike
	 * invalid UTF-8, which wp_json_encode()'s own sanitize-and-retry logic
	 * often recovers from transparently) — reachable via the public
	 * saai_export_record filter even if this plugin's own fields never
	 * produce it. Skipping the record entirely keeps every emitted NDJSON
	 * line valid JSON, rather than emitting a blank line a line-oriented
	 * consumer can't distinguish from a dropped record.
	 */
	public function test_jsonl_line_returns_empty_string_when_encoding_fails() {
		$method = new ReflectionMethod( \SAAI\Knowledge\Export::class, 'jsonl_line' );
		$method->setAccessible( true );

		$deeply_nested = array();
		$cursor        = &$deeply_nested;

		for ( $i = 0; $i < 600; $i++ ) {
			$cursor['nested'] = array();
			$cursor           = &$cursor['nested'];
		}

		$this->assertSame( '', $method->invoke( null, array( 'data' => $deeply_nested ) ) );
	}

	/**
	 * The normal, successful case: one JSON object per line, newline-terminated.
	 */
	public function test_jsonl_line_encodes_a_valid_record() {
		$method = new ReflectionMethod( \SAAI\Knowledge\Export::class, 'jsonl_line' );
		$method->setAccessible( true );

		$this->assertSame( "{\"id\":1}\n", $method->invoke( null, array( 'id' => 1 ) ) );
	}

	/**
	 * CSV categories/tags must not trigger a PHP "Array to string
	 * conversion" warning when a saai_export_record callback replaces them
	 * with something other than a flat array of strings — under
	 * WP_DEBUG + display_errors, such a warning is echoed straight into
	 * this same response body, corrupting the downloaded file.
	 */
	public function test_stream_csv_handles_non_scalar_categories_and_tags_safely() {
		$records = array(
			array(
				'id'               => 1,
				'type'             => 'faq',
				'title'            => 'Safe title',
				'content_markdown' => 'Body',
				'content_plain'    => 'Body',
				'categories'       => array( 'Billing', array( 'nested', 'array' ) ),
				'tags'             => 'not-an-array',
				'url'              => 'http://example.test/faq/x/',
				'updated_at'       => '2026-01-01T00:00:00Z',
			),
		);

		$csv = $this->csv_of( $records );

		$this->assertStringNotContainsString( 'Array to string conversion', $csv );
		$this->assertStringContainsString( 'Safe title', $csv );
		$this->assertStringContainsString( 'not-an-array', $csv );
	}

	/**
	 * The admin screen should be nested under Settings::PAGE_SLUG, matching
	 * every other admin screen this plugin registers.
	 */
	public function test_register_menu_adds_export_submenu() {
		global $submenu;

		$previous_user = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$slug         = \SAAI\Knowledge\Settings::PAGE_SLUG;
		$previous_sub = $submenu[ $slug ] ?? null;

		try {
			$this->export->register_menu();

			$slugs = wp_list_pluck( $submenu[ $slug ], 2 );
			// Mirrors Export::PAGE_SLUG (private) — the submenu's own page slug.
			$this->assertContains( 'saai-knowledge-export', $slugs );
		} finally {
			if ( null === $previous_sub ) {
				unset( $submenu[ $slug ] );
			} else {
				$submenu[ $slug ] = $previous_sub;
			}

			wp_set_current_user( $previous_user );
		}
	}

	/**
	 * The render_page() method must not output anything for a user lacking manage_options.
	 */
	public function test_render_page_requires_manage_options_capability() {
		$previous_user = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		ob_start();
		$this->export->render_page();
		$output = ob_get_clean();

		wp_set_current_user( $previous_user );

		$this->assertSame( '', $output );
	}

	/**
	 * The render_page() method should render nonced download links for an administrator.
	 */
	public function test_render_page_renders_download_links_for_administrator() {
		$previous_user = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		ob_start();
		$this->export->render_page();
		$output = ob_get_clean();

		wp_set_current_user( $previous_user );

		$this->assertStringContainsString( 'action=saai_export_download', $output );
		$this->assertStringContainsString( 'format=jsonl', $output );
		$this->assertStringContainsString( 'format=csv', $output );
		$this->assertStringContainsString( '_wpnonce=', $output );
		$this->assertStringContainsString( '<code>cursor</code>', $output );
	}

	/**
	 * A record field beginning with a formula-trigger character (`=`, `+`,
	 * `-`, `@`, tab, or CR) must be prefixed with a literal single quote in
	 * the CSV output — otherwise Excel/Sheets reads it as a formula once an
	 * administrator opens the downloaded file (CWE-1236: CSV/DDE formula
	 * injection). title/content_markdown/content_plain/categories/tags are
	 * all arbitrary editor-supplied strings, so this cannot be assumed away.
	 */
	public function test_stream_csv_escapes_formula_injection_characters() {
		$records = array(
			array(
				'id'               => 1,
				'type'             => 'faq',
				'title'            => '=cmd|\'/c calc\'!A1',
				'content_markdown' => '+SUM(A1:A9)',
				'content_plain'    => '-2+3',
				'categories'       => array( '@mention' ),
				'tags'             => array( 'safe-tag' ),
				'url'              => 'http://example.test/faq/x/',
				'updated_at'       => '2026-01-01T00:00:00Z',
			),
		);

		$csv = $this->csv_of( $records );

		// Strip the leading UTF-8 BOM before parsing so str_getcsv() sees a
		// clean first field. $escape is passed explicitly (matching
		// stream_csv()'s own fputcsv() calls) to silence PHP 8.4's
		// deprecation for omitting it and to parse using the same
		// RFC 4180-only quoting rules the writer side now uses.
		$rows = array_map(
			static function ( string $line ): array {
				return str_getcsv( $line, ',', '"', '' );
			},
			explode( "\n", trim( substr( $csv, 3 ) ) )
		);
		$row  = $rows[1];

		$this->assertSame( "'=cmd|'/c calc'!A1", $row[2] );
		$this->assertSame( "'+SUM(A1:A9)", $row[3] );
		$this->assertSame( "'-2+3", $row[4] );
		$this->assertSame( "'@mention", $row[5] );
		// A value that doesn't start with a trigger character is untouched.
		$this->assertSame( 'safe-tag', $row[6] );
	}

	/**
	 * A leading LF must be escaped exactly like the other trigger
	 * characters: nothing in core strips a newline from a title/content
	 * field saved via the REST API, and a spreadsheet app can still read a
	 * formula starting right after a leading LF as a trigger. Tested
	 * directly against escape_csv_formula() (rather than round-tripped
	 * through stream_csv()+CSV parsing) since a raw embedded LF inside a
	 * field is exactly the multi-line-field parsing complexity the other
	 * tests here already avoid via fgetcsv()-based parsing.
	 */
	public function test_escape_csv_formula_escapes_leading_lf() {
		$method = new ReflectionMethod( \SAAI\Knowledge\Export::class, 'escape_csv_formula' );
		$method->setAccessible( true );

		$this->assertSame( "'\n=HYPERLINK(\"http://evil.test\")", $method->invoke( null, "\n=HYPERLINK(\"http://evil.test\")" ) );
	}

	/**
	 * A saai_export_record callback can replace any field with a non-scalar
	 * value (an array, say); stream_csv() must not fatal on that (a strict
	 * `string`-typed escaping helper would throw a TypeError here and break
	 * the entire download over one bad row) — same defensive posture this
	 * plugin already takes toward every other public filter's output.
	 */
	public function test_stream_csv_does_not_fatal_on_non_scalar_record_fields() {
		$records = array(
			array(
				'id'               => 1,
				'type'             => 'faq',
				'title'            => array( 'unexpected' => 'array' ),
				'content_markdown' => null,
				'content_plain'    => 'fine',
				'categories'       => array(),
				'tags'             => array(),
				'url'              => 'http://example.test/faq/x/',
				'updated_at'       => '2026-01-01T00:00:00Z',
			),
		);

		$csv = $this->csv_of( $records );

		$this->assertStringContainsString( 'fine', $csv );
	}

	/**
	 * An object that converts to a string, a URL object say, is that string
	 * in the CSV.
	 */
	public function test_stream_csv_writes_a_stringable_value() {
		$url = new class() {
			/**
			 * The URL.
			 */
			public function __toString(): string {
				return 'http://example.test/faq/x/';
			}
		};

		$rows = $this->parse_csv( $this->csv_of( array( array( 'url' => $url ) ) ) );

		$this->assertSame( 'http://example.test/faq/x/', $rows[0]['url'] );
	}

	/**
	 * A field a saai_export_record callback adds beyond the base columns
	 * (the paid add-on's product ID/category metadata, per
	 * docs/DESIGN-HOOKS-API.md section 3.4) must appear as its own CSV
	 * column — the admin CSV download is documented as carrying the same
	 * content as JSON/JSONL, which wouldn't hold if this metadata were
	 * silently dropped. A record the filter never touched gets an empty
	 * cell for that column, not a missing/misaligned row.
	 */
	public function test_stream_csv_includes_extra_filter_added_columns() {
		$annotate = static function ( array $record ): array {
			if ( 'faq' === $record['type'] ) {
				$record['product_id']         = 42;
				$record['product_categories'] = array( 'Widgets', 'Gadgets' );
			}

			return $record;
		};

		add_filter( 'saai_export_record', $annotate );

		$this->create_post( 'saai_faq', 'Refund policy' );
		$this->create_post( 'saai_kb', 'Setup guide' );

		$rows = array_column( $this->parse_csv( $this->download( 'csv' ) ), null, 'type' );

		remove_filter( 'saai_export_record', $annotate );

		$this->assertSame( '42', $rows['faq']['product_id'] );
		$this->assertSame( 'Widgets; Gadgets', $rows['faq']['product_categories'] );
		// The KB record was never annotated by the filter — its extra
		// columns must still exist, just empty.
		$this->assertSame( '', $rows['kb']['product_id'] );
		$this->assertSame( '', $rows['kb']['product_categories'] );
	}

	/**
	 * Calls one of the service's private methods.
	 *
	 * @param string $method  Method name.
	 * @param mixed  ...$args Its arguments.
	 * @return mixed
	 */
	private function call( string $method, ...$args ) {
		$reflection = new ReflectionMethod( $this->export, $method );
		$reflection->setAccessible( true );

		return $reflection->invokeArgs( $this->export, $args );
	}

	/**
	 * The body of the admin download, the way handle_download() (which ends
	 * the process) puts it together.
	 *
	 * @param string   $format   'jsonl' or 'csv'.
	 * @param int      $per_page Records per page.
	 * @param int      $limit    The most records to write.
	 * @param int|null $total    Set to the total the download reports.
	 * @return string
	 */
	private function download( string $format, int $per_page = 200, int $limit = 5000, ?int &$total = null ): string {
		$handle = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the same temporary stream as handle_download().
		$result = $this->call( 'spool_download', $handle, $format, $limit, $per_page );

		$this->assertIsArray( $result );

		$total = $result['total_items'];

		rewind( $handle );

		ob_start();

		if ( 'csv' === $format ) {
			$this->call( 'stream_csv', $this->call( 'spooled_rows', $handle ), $result['extra_columns'] );
		} else {
			$this->call( 'stream_jsonl', $handle );
		}

		return (string) ob_get_clean();
	}

	/**
	 * The CSV of records given as they are, without extra columns.
	 *
	 * @param array<int, array<string, mixed>> $records Records.
	 * @return string
	 */
	private function csv_of( array $records ): string {
		$rows = array();

		foreach ( $records as $record ) {
			$rows[] = $this->call( 'csv_row', $record );
		}

		ob_start();
		$this->call( 'stream_csv', $rows, array() );

		return (string) ob_get_clean();
	}

	/**
	 * Parses a downloaded CSV into rows by column name. With fgetcsv(), not
	 * line by line: a cell of a real record has line breaks in it.
	 *
	 * @param string $csv The CSV, with its BOM.
	 * @return array<int, array<string, string>>
	 */
	private function parse_csv( string $csv ): array {
		$this->assertStringStartsWith( "\xEF\xBB\xBF", $csv );

		$stream = fopen( 'php://memory', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- an in-memory stream, not the filesystem.

		fwrite( $stream, substr( $csv, 3 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- writing to the in-memory stream above.
		rewind( $stream );

		$header = fgetcsv( $stream, 0, ',', '"', '' );
		$rows   = array();

		while ( false !== ( $row = fgetcsv( $stream, 0, ',', '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- the standard fgetcsv() read-until-EOF idiom.
			$rows[] = array_combine( $header, $row );
		}

		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing the in-memory stream opened above.

		return $rows;
	}

	/**
	 * The post IDs in a downloaded JSONL file, in its order.
	 *
	 * @param string $jsonl The file.
	 * @return int[]
	 */
	private function jsonl_ids( string $jsonl ): array {
		$ids = array();

		foreach ( explode( "\n", trim( $jsonl ) ) as $line ) {
			$ids[] = json_decode( $line, true )['id'];
		}

		return $ids;
	}

	/**
	 * Creates posts of every type, each modified later than the one before.
	 *
	 * @param int $count How many.
	 * @return int[] Post IDs, in the export's order.
	 */
	private function create_posts( int $count ): array {
		$types = array( 'saai_faq', 'saai_kb', 'saai_glossary' );
		$ids   = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$id = $this->create_post(
				$types[ $i % 3 ],
				"Entry {$i}",
				array( 'post_content' => "<!-- wp:heading --><h2>Part</h2><!-- /wp:heading --><!-- wp:paragraph --><p>\u{65E5}\u{672C}\u{8A9E}, \"{$i}\"</p><!-- /wp:paragraph -->" )
			);
			$this->set_modified( $id, '-' . ( $count - $i ) . ' days' );
			$ids[] = $id;
		}

		return $ids;
	}

	/**
	 * The page size must not show in the file: read a page at a time, it is
	 * the one a single query over everything gives (Issue #50).
	 *
	 * @dataProvider data_download_formats
	 *
	 * @param string $format 'jsonl' or 'csv'.
	 */
	public function test_download_is_the_same_whatever_the_page_size( string $format ) {
		$ids   = $this->create_posts( 7 );
		$whole = $this->download( $format );

		// Fewer than everything, one short of it, exactly it, and a page
		// that ends with the last post.
		foreach ( array( 1, 2, 6, 7 ) as $per_page ) {
			$this->assertSame( $whole, $this->download( $format, $per_page, 5000, $total ), "per_page {$per_page}" );
			$this->assertSame( 7, $total );
		}

		$this->assertSame( $ids, 'csv' === $format ? array_map( 'intval', array_column( $this->parse_csv( $whole ), 'id' ) ) : $this->jsonl_ids( $whole ) );
	}

	/**
	 * Data provider: the download's formats.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function data_download_formats(): array {
		return array(
			'jsonl' => array( 'jsonl' ),
			'csv'   => array( 'csv' ),
		);
	}

	/**
	 * The records themselves are the REST endpoint's.
	 */
	public function test_jsonl_download_has_the_records_of_the_rest_endpoint() {
		$this->create_posts( 3 );

		$lines = explode( "\n", trim( $this->download( 'jsonl', 2 ) ) );

		$this->assertSame(
			$this->export()->get_data()['records'],
			array_map(
				static function ( string $line ): array {
					return json_decode( $line, true );
				},
				$lines
			)
		);
	}

	/**
	 * A site without content gets an empty JSONL file, and a CSV file with
	 * its header.
	 */
	public function test_download_without_content() {
		$this->assertSame( '', $this->download( 'jsonl' ) );
		$this->assertSame( "\xEF\xBB\xBFid,type,title,content_markdown,content_plain,categories,tags,url,updated_at\n", $this->download( 'csv' ) );
	}

	/**
	 * A column can first turn up on any page (the paid add-on adds its keys
	 * to linked content only), after rows of earlier pages were written. The
	 * extra columns are sorted, not in the order they turned up in.
	 */
	public function test_csv_download_has_the_columns_that_first_appear_on_a_later_page() {
		$ids      = $this->create_posts( 5 );
		$annotate = static function ( array $record ) use ( $ids ): array {
			if ( $ids[2] === $record['id'] ) {
				$record['zeta'] = "line 1\nline 2";
			}

			if ( $ids[4] === $record['id'] ) {
				$record['alpha'] = array( '=x', 'y' );
			}

			return $record;
		};

		add_filter( 'saai_export_record', $annotate );
		$rows = $this->parse_csv( $this->download( 'csv', 2 ) );
		remove_filter( 'saai_export_record', $annotate );

		$this->assertSame( array( 'updated_at', 'alpha', 'zeta' ), array_slice( array_keys( $rows[0] ), -3 ) );
		// With the formula guard every other cell has.
		$this->assertSame( array( '', '', '', '', "'=x; y" ), array_column( $rows, 'alpha' ) );
		$this->assertSame( array( '', '', "line 1\nline 2", '', '' ), array_column( $rows, 'zeta' ) );
	}

	/**
	 * A post updated while the file is being built moves to the end of the
	 * order: it must not push an unread post out of the file, nor be in it
	 * twice.
	 *
	 * @dataProvider data_download_formats
	 *
	 * @param string $format 'jsonl' or 'csv'.
	 */
	public function test_download_has_each_post_once_when_one_is_updated_meanwhile( string $format ) {
		$ids    = $this->create_posts( 6 );
		$update = static function ( array $record ) use ( $ids ): array {
			// While the second page is built: one post already written, and
			// one not read yet.
			if ( $ids[2] === $record['id'] ) {
				wp_update_post(
					array(
						'ID'         => $ids[0],
						'post_title' => 'New title',
					)
				);
				wp_update_post(
					array(
						'ID'         => $ids[4],
						'post_title' => 'New title',
					)
				);
			}

			return $record;
		};

		add_filter( 'saai_export_record', $update );
		$file = $this->download( $format, 2 );
		remove_filter( 'saai_export_record', $update );

		$this->assertSame(
			array( $ids[0], $ids[1], $ids[2], $ids[3], $ids[5], $ids[4] ),
			'csv' === $format ? array_map( 'intval', array_column( $this->parse_csv( $file ), 'id' ) ) : $this->jsonl_ids( $file )
		);
	}

	/**
	 * A callback that updates the post it is given, a view counter say,
	 * moves every post to the end of the order as it is read. A post already
	 * written must not be built again: it would move again, and the download
	 * would not end.
	 */
	public function test_download_builds_each_post_once_when_building_updates_it() {
		$ids    = $this->create_posts( 5 );
		$built  = array();
		$update = function ( array $record, WP_Post $post ) use ( &$built ): array {
			$built[] = $post->ID;

			// Ends the test when the download doesn't end.
			if ( count( $built ) > 20 ) {
				throw new RuntimeException( 'The download does not end.' );
			}

			$this->set_modified( $post->ID, '+' . count( $built ) . ' minutes' );

			return $record;
		};

		add_filter( 'saai_export_record', $update, 10, 2 );

		try {
			$file = $this->download( 'jsonl', 2 );
		} finally {
			remove_filter( 'saai_export_record', $update, 10 );
		}

		$this->assertSame( $ids, $this->jsonl_ids( $file ) );
		$this->assertSame( $ids, $built );
	}

	/**
	 * Other plugins turn off or change the number of posts found. That must
	 * not decide whether there is another page: the file, or a client's
	 * sync, would end early and look whole.
	 *
	 * @dataProvider data_unusable_totals
	 *
	 * @param string   $hook     Hook the other plugin uses.
	 * @param callable $callback Its callback.
	 * @param int      $expected The total then reported.
	 */
	public function test_pages_do_not_depend_on_the_number_of_posts_found( string $hook, callable $callback, int $expected ) {
		$ids = $this->create_posts( 5 );

		add_filter( $hook, $callback );
		$file    = $this->download( 'jsonl', 2, 5000, $total );
		$request = new WP_REST_Request( 'GET', '/saai-knowledge/v1/export' );
		$request->set_param( 'per_page', 2 );
		$first = rest_do_request( $request )->get_data();
		remove_filter( $hook, $callback );

		$this->assertSame( $ids, $this->jsonl_ids( $file ) );
		$this->assertSame( $expected, $total );
		$this->assertSame( array_slice( $ids, 0, 2 ), array_column( $first['records'], 'id' ) );
		$this->assertIsString( $first['next_cursor'] );
	}

	/**
	 * Data provider: what other plugins do to the number of posts found.
	 *
	 * @return array<string, array{string, callable, int}>
	 */
	public function data_unusable_totals(): array {
		return array(
			'not counted' => array(
				'pre_get_posts',
				static function ( WP_Query $query ): void {
					$query->set( 'no_found_rows', true );
				},
				5,
			),
			'too low'     => array(
				'found_posts',
				static function (): int {
					return 1;
				},
				1,
			),
		);
	}

	/**
	 * The handler answers a failure on a later page with an error page. (Its
	 * success ends the process, so that part isn't tested here.)
	 */
	public function test_handle_download_answers_a_failed_page_with_a_500() {
		global $wpdb;

		$this->create_posts( 1 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'saai_export_download_nonce' );
		$_GET['format']       = 'csv';

		$response = null;
		$handler  = static function () use ( &$response ): callable {
			return static function ( $message, $title, $args ) use ( &$response ): void {
				$response = $args['response'] ?? null;

				throw new WPDieException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- read by the assertions below, not output.
			};
		};
		$break    = static function ( string $sql ): string {
			return str_contains( $sql, 'post_modified_gmt ASC' ) ? 'SELECT broken FROM' : $sql;
		};

		$message    = '';
		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'wp_die_handler', $handler, PHP_INT_MAX );
		add_filter( 'query', $break );

		try {
			$this->export->handle_download();
		} catch ( WPDieException $e ) {
			$message = $e->getMessage();
		} finally {
			remove_filter( 'query', $break );
			remove_filter( 'wp_die_handler', $handler, PHP_INT_MAX );
			$wpdb->suppress_errors( $suppressed );
			unset( $_REQUEST['_wpnonce'], $_GET['format'] );
		}

		$this->assertStringContainsString( 'could not be read from the database', $message );
		$this->assertSame( 500, $response );
	}

	/**
	 * Posts modified in the same second (a bulk import) can be on different
	 * pages.
	 */
	public function test_download_has_every_post_modified_in_the_same_second() {
		$ids = $this->create_posts( 5 );

		foreach ( $ids as $id ) {
			$this->set_modified( $id, '2026-06-01T03:04:05Z' );
		}

		$this->assertSame( $ids, $this->jsonl_ids( $this->download( 'jsonl', 2 ) ) );
	}

	/**
	 * What counts as the same post is the post, not the record's `id`: a
	 * saai_export_record callback may have replaced that.
	 */
	public function test_download_keeps_posts_whose_record_has_the_same_id() {
		$this->create_posts( 3 );

		$replace = static function ( array $record ): array {
			$record['id'] = 'same';

			return $record;
		};

		add_filter( 'saai_export_record', $replace );
		$file    = $this->download( 'jsonl', 2 );
		$limited = $this->download( 'jsonl', 2, 2 );
		remove_filter( 'saai_export_record', $replace );

		$this->assertSame( array( 'same', 'same', 'same' ), $this->jsonl_ids( $file ) );
		// Nor does the limit count them as one.
		$this->assertSame( array( 'same', 'same' ), $this->jsonl_ids( $limited ) );
	}

	/**
	 * The limit holds inside a page and at the end of one, and the total is
	 * of everything there is: handle_download() tells from it that the file
	 * is not complete.
	 */
	public function test_download_stops_at_its_limit() {
		$ids = $this->create_posts( 6 );

		foreach ( array( 3, 4 ) as $limit ) {
			$this->assertSame( array_slice( $ids, 0, $limit ), $this->jsonl_ids( $this->download( 'jsonl', 2, $limit, $total ) ) );
			$this->assertSame( 6, $total );
		}
	}

	/**
	 * A page past the limit isn't read.
	 */
	public function test_download_reads_no_page_past_its_limit() {
		$this->create_posts( 6 );

		$queries = $this->count_export_queries(
			function (): void {
				$this->download( 'jsonl', 2, 4 );
			}
		);

		$this->assertSame( 2, $queries );
	}

	/**
	 * Counts the export queries a callback runs, and fails if it reads the
	 * export log.
	 *
	 * @param callable $callback What to run.
	 * @return int
	 */
	private function count_export_queries( callable $callback ): int {
		$queries = 0;
		$log     = 0;
		$count   = static function ( string $sql ) use ( &$queries, &$log ): string {
			$queries += (int) str_contains( $sql, 'post_modified_gmt ASC' );
			$log     += (int) str_contains( $sql, Export_Log::table_name() );

			return $sql;
		};

		add_filter( 'query', $count );

		try {
			$callback();
		} finally {
			remove_filter( 'query', $count );
		}

		$this->assertSame( 0, $log, 'The download must not read the export log.' );

		return $queries;
	}

	/**
	 * The download is every post once, so what entered the export meanwhile
	 * is not looked up: the log not being readable must not cost the file,
	 * after all of its pages were built.
	 */
	public function test_download_does_not_read_the_export_log() {
		$this->create_posts( 5 );

		$queries = $this->count_export_queries(
			function (): void {
				$this->download( 'jsonl', 2 );
			}
		);

		$this->assertSame( 3, $queries );
	}

	/**
	 * A failure on a later page is an error, not a file that ends early.
	 */
	public function test_download_fails_when_a_later_page_fails() {
		global $wpdb;

		$this->create_posts( 5 );

		$pages = 0;
		$break = static function ( string $sql ) use ( &$pages ): string {
			if ( ! str_contains( $sql, 'post_modified_gmt ASC' ) ) {
				return $sql;
			}

			++$pages;

			return 3 === $pages ? 'SELECT broken FROM' : $sql;
		};

		$handle     = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a temporary stream, not the filesystem.
		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		$result = $this->call( 'spool_download', $handle, 'jsonl', 5000, 2 );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );

		$this->assertWPError( $result );
		$this->assertSame( 'saai_export_query_failed', $result->get_error_code() );
		$this->assertSame( 3, $pages );
	}

	/**
	 * Another plugin rewriting the finished SQL can take the position out of
	 * it, so that every page is the first one. That must end, as an error.
	 */
	public function test_download_ends_when_the_query_does_not_advance() {
		$this->create_posts( 5 );

		$pages = 0;
		$strip = static function ( string $sql ) use ( &$pages ): string {
			if ( ! str_contains( $sql, 'post_modified_gmt ASC' ) ) {
				return $sql;
			}

			// Ends the test when the download doesn't end.
			if ( ++$pages > 10 ) {
				throw new RuntimeException( 'The download does not end.' );
			}

			return (string) preg_replace( '/ AND \( \S+post_modified_gmt > .*?\) \)/s', '', $sql );
		};

		$handle = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a temporary stream, not the filesystem.
		add_filter( 'query', $strip );

		try {
			$result = $this->call( 'spool_download', $handle, 'jsonl', 5000, 2 );
		} finally {
			remove_filter( 'query', $strip );
		}

		$this->assertWPError( $result );
		$this->assertSame( 'saai_export_query_failed', $result->get_error_code() );
	}

	/**
	 * A record that could not be written (a full disk) is an error, not a
	 * record missing from the file.
	 *
	 * @dataProvider data_download_formats
	 *
	 * @param string $format 'jsonl' or 'csv'.
	 */
	public function test_download_fails_when_it_cannot_be_written( string $format ) {
		$this->create_posts( 1 );

		$handle = fopen( 'php://memory', 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a stream that takes no writes.
		$result = $this->call( 'spool_download', $handle, $format );

		$this->assertWPError( $result );
		$this->assertSame( 'saai_export_spool_failed', $result->get_error_code() );
	}

	/**
	 * A server's or plugin's output buffer must not get the whole file at
	 * once: it would be in memory after all.
	 */
	public function test_jsonl_download_is_sent_in_small_parts() {
		$line   = str_repeat( 'x', 999 ) . "\n";
		$handle = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- the same temporary stream as handle_download().

		// Past the 2 MB that php://temp keeps in memory.
		for ( $i = 0; $i < 3000; $i++ ) {
			fwrite( $handle, $line ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the stream above.
		}

		rewind( $handle );

		$largest = 0;
		$total   = 0;

		ob_start(
			static function ( string $part ) use ( &$largest, &$total ): string {
				$largest = max( $largest, strlen( $part ) );
				$total  += strlen( $part );

				return '';
			},
			4096
		);
		$this->call( 'stream_jsonl', $handle );
		ob_end_clean();

		$this->assertSame( 3000000, $total );
		$this->assertLessThanOrEqual( 65536, $largest );
	}

	/**
	 * Paging alone would not bound the memory: every post read, with its
	 * meta and terms, would stay in the object cache.
	 */
	public function test_download_lets_go_of_the_posts_of_each_page() {
		$ids    = $this->create_posts( 6 );
		$cached = array();
		$watch  = static function ( array $record ) use ( $ids, &$cached ): array {
			$cached[ $record['id'] ] = count(
				array_filter(
					$ids,
					static function ( int $id ): bool {
						return false !== wp_cache_get( $id, 'posts' );
					}
				)
			);

			return $record;
		};

		wp_cache_flush();
		// As in admin-post.php. Elsewhere the auto-linker reads the terms.
		set_current_screen( 'dashboard' );
		add_filter( 'saai_export_record', $watch );
		$this->download( 'jsonl', 2 );
		remove_filter( 'saai_export_record', $watch );

		// The page's own two, and the row after it that tells there is more.
		$this->assertSame( array_combine( $ids, array( 3, 3, 3, 3, 2, 2 ) ), $cached );
		$this->assertFalse( wp_cache_get( $ids[5], 'posts' ) );

		$memo = new ReflectionProperty( \SAAI\Knowledge\Heading_Anchors::class, 'memo' );
		$memo->setAccessible( true );
		$this->assertSame( array(), $memo->getValue() );
	}
}
