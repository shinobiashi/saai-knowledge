<?php
/**
 * RAG export: a REST endpoint plus an admin download screen for feeding
 * FAQ/KB/glossary content into a customer-support AI pipeline.
 *
 * @package SAAI\Knowledge
 */

namespace SAAI\Knowledge;

defined( 'ABSPATH' ) || exit;

/**
 * Registers GET /saai-knowledge/v1/export and the "RAG Export" admin screen
 * (JSONL/CSV download). See docs/DESIGN.md section 7.4 and
 * docs/DESIGN-HOOKS-API.md section 3.4.
 */
final class Export {

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	private const NAMESPACE_ROUTE = 'saai-knowledge/v1';

	/**
	 * REST route.
	 *
	 * @var string
	 */
	private const ROUTE = '/export';

	/**
	 * REST route listing the posts that left the export (Issue #52).
	 *
	 * @var string
	 */
	private const DELETED_ROUTE = '/export/deleted';

	/**
	 * Default `per_page` when the request omits it.
	 *
	 * @var int
	 */
	private const DEFAULT_PER_PAGE = 50;

	/**
	 * Upper bound on `per_page` for the paginated REST endpoint.
	 *
	 * @var int
	 */
	private const MAX_PER_PAGE = 200;

	/**
	 * Upper bound on how many records the one-shot admin download writes. A
	 * site with more published items than this should use the paginated REST
	 * endpoint (cursor/per_page) instead — same "cap instead of
	 * posts_per_page => -1" reasoning as Llms_Index::MAX_ITEMS_PER_TYPE.
	 *
	 * @var int
	 */
	private const MAX_DOWNLOAD_ITEMS = 5000;

	/**
	 * The response header carrying the next page's cursor. A `format=jsonl`
	 * body is records only, so this is the only place it can go; json sends
	 * it too, next to the envelope's own `next_cursor`.
	 *
	 * @var string
	 */
	private const NEXT_CURSOR_HEADER = 'X-SAAI-Next-Cursor';

	/**
	 * The response header of the deleted route carrying `complete_since`,
	 * for the same reason: a `format=jsonl` body has no envelope.
	 *
	 * @var string
	 */
	private const COMPLETE_SINCE_HEADER = 'X-SAAI-Complete-Since';

	/**
	 * The column the export query reads the time a post entered the export
	 * into, when it returns what entered during a sync: the next cursor is
	 * built from it. Not a field of the post — take_entered_times() removes
	 * it from the rows again.
	 *
	 * @var string
	 */
	private const ENTERED_FIELD = 'saai_export_entered_gmt';

	/**
	 * The key holding the rows in each route's envelope — what
	 * maybe_serve_jsonl() writes out, one per line.
	 *
	 * @var array<string, string>
	 */
	private const ROWS_KEYS = array(
		'/' . self::NAMESPACE_ROUTE . self::ROUTE         => 'records',
		'/' . self::NAMESPACE_ROUTE . self::DELETED_ROUTE => 'deleted',
	);

	/**
	 * The admin_post_{action} hook name for the download screen's links.
	 *
	 * @var string
	 */
	private const DOWNLOAD_ACTION = 'saai_export_download';

	/**
	 * The nonce action name the download links are signed with, checked in
	 * handle_download() via check_admin_referer().
	 *
	 * @var string
	 */
	private const DOWNLOAD_NONCE = 'saai_export_download_nonce';

	/**
	 * The admin submenu page slug, nested under Settings::PAGE_SLUG.
	 *
	 * @var string
	 */
	private const PAGE_SLUG = 'saai-knowledge-export';

	/**
	 * The globals WP_Query::setup_postdata() mutates besides $post — same
	 * list, same reasoning, as Markdown_Output::POSTDATA_GLOBALS. This class
	 * needs its own copy of the snapshot/restore dance (rather than only
	 * relying on Markdown_Output::render()'s internal one) because
	 * build_record() also runs its own separate `the_content` pass for
	 * content_plain/sections, which the_content's shortcode/embed handlers
	 * can just as easily depend on the postdata globals for.
	 *
	 * @var string[]
	 */
	private const POSTDATA_GLOBALS = array(
		'id',
		'authordata',
		'currentday',
		'currentmonth',
		'page',
		'pages',
		'multipage',
		'more',
		'numpages',
	);

	/**
	 * Reused for the content_markdown field — see build_record().
	 *
	 * @var Markdown_Output
	 */
	private $markdown_output;

	/**
	 * Which posts left or entered the export, and when: read for the
	 * deleted route and for `modified_after`. Plugin registers its own
	 * instance for the writing side.
	 *
	 * @var Export_Log
	 */
	private $log;

	/**
	 * Constructs the service.
	 *
	 * @param Export_Log|null $log The export log, or null for a new one.
	 */
	public function __construct( ?Export_Log $log = null ) {
		$this->markdown_output = new Markdown_Output();
		$this->log             = $log ?? new Export_Log();
	}

	/**
	 * Hooks the REST route, the JSONL raw-body short-circuit, and (admin-side
	 * only) the download screen into WordPress.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		// After core's rest_send_cors_headers() on this same hook (priority 10,
		// but added later): the JSONL body must not go out before its headers.
		add_filter( 'rest_pre_serve_request', array( $this, 'maybe_serve_jsonl' ), 20, 4 );
		add_filter( 'rest_exposed_cors_headers', array( $this, 'expose_next_cursor_header' ), 10, 2 );

		if ( is_admin() ) {
			add_action( 'admin_menu', array( $this, 'register_menu' ) );
			add_action( 'admin_post_' . self::DOWNLOAD_ACTION, array( $this, 'handle_download' ) );
		}
	}

	/**
	 * Registers the export route and the route listing what left the export.
	 */
	public function register_routes(): void {
		$args = $this->request_args();

		register_rest_route(
			self::NAMESPACE_ROUTE,
			self::ROUTE,
			array(
				// See Search::register_routes()'s docblock for why 'schema'
				// is a sibling of this numeric-keyed handler entry rather
				// than nested inside it.
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'handle_request' ),
					'permission_callback' => '__return_true',
					'args'                => $args,
				),
				'schema' => array( $this, 'item_schema' ),
			)
		);

		// The deleted route pages by cursor only, and its rows are not content.
		unset( $args['page'] );

		$args['types']['description']          = __( 'Comma-separated content types to list (faq,kb,glossary). Defaults to all.', 'saai-knowledge' );
		$args['modified_after']['description'] = __( 'Only list content removed at or after this ISO 8601 date-time. Inclusive: pass the same value as to the export. When it is earlier than the complete_since of the response, the list may be incomplete: do a full sync instead.', 'saai-knowledge' );
		$args['cursor']['description']         = __( 'Continue after the previous page: pass the next_cursor (or X-SAAI-Next-Cursor header) of the response you just received, with the other parameters unchanged, until there is none. Treat it as opaque, and use it within one sync only.', 'saai-knowledge' );
		$args['cursor']['validate_callback']   = array( $this, 'validate_deleted_cursor' );

		register_rest_route(
			self::NAMESPACE_ROUTE,
			self::DELETED_ROUTE,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'handle_deleted_request' ),
					'permission_callback' => '__return_true',
					'args'                => $args,
				),
				'schema' => array( $this, 'deleted_schema' ),
			)
		);
	}

	/**
	 * The export route's request params. The deleted route takes the same
	 * ones, except `page`.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function request_args(): array {
		return array(
			'types'          => array(
				'description'       => __( 'Comma-separated content types to export (faq,kb,glossary). Defaults to all.', 'saai-knowledge' ),
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'format'         => array(
				'description'       => __( 'Response format: json (a paginated envelope) or jsonl (raw newline-delimited records, one JSON object per line).', 'saai-knowledge' ),
				'type'              => 'string',
				'enum'              => array( 'json', 'jsonl' ),
				'default'           => 'json',
				'sanitize_callback' => 'sanitize_key',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'modified_after' => array(
				'description'       => __( 'Only include content modified or published at or after this ISO 8601 date-time, for incremental sync. Inclusive: pass the time your previous sync started, minus a few minutes to allow for clock differences, and de-duplicate by id.', 'saai-knowledge' ),
				'type'              => 'string',
				'format'            => 'date-time',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
				// format=>'date-time' would otherwise also apply
				// to the '' default itself once this param is
				// actually present-but-empty in a request (e.g.
				// `?modified_after=`) — rest_validate_request_arg()
				// rejects '' against that format, so an explicit
				// empty value must be allowed through here first.
				// The non-empty case returns rest_validate_request_arg()'s
				// result as-is (a WP_Error on failure) rather than
				// collapsing it to a plain bool: WP_REST_Request::has_valid_params()
				// only surfaces a validate_callback's specific
				// WP_Error message/details to the client when it
				// gets the WP_Error itself — a bare `false` return
				// (which `true === $wp_error` would produce here)
				// falls back to a generic "Invalid parameter."
				// (Copilot review).
				'validate_callback' => static function ( $value, $request, $param ) {
					if ( '' === $value ) {
						return true;
					}

					return rest_validate_request_arg( $value, $request, $param );
				},
			),
			'page'           => array(
				'description'       => __( 'Page number. Content updated while you are paging can shift between pages and be missed: to sync more than one page, use cursor instead.', 'saai-knowledge' ),
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
			'cursor'         => array(
				'description'       => __( 'Continue after the previous page: pass the next_cursor (or X-SAAI-Next-Cursor header) of the response you just received, with the other parameters unchanged, until there is none. Treat it as opaque, and use it within one sync only. When set, page is ignored and the response has no page, total_items, or total_pages.', 'saai-knowledge' ),
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => array( $this, 'validate_cursor' ),
			),
			'per_page'       => array(
				'description'       => __( 'Records per page.', 'saai-knowledge' ),
				'type'              => 'integer',
				'default'           => self::DEFAULT_PER_PAGE,
				'minimum'           => 1,
				'maximum'           => self::MAX_PER_PAGE,
				'sanitize_callback' => 'absint',
				'validate_callback' => 'rest_validate_request_arg',
			),
		);
	}

	/**
	 * REST callback: resolves the request's params, queries matching
	 * records, and returns a paginated envelope.
	 *
	 * A request without a cursor gets the page-numbered envelope plus the
	 * `next_cursor` to continue from. A request with one gets no page number
	 * or totals: the query only sees what is left after the cursor, so the
	 * same keys would silently mean "remaining" instead of "all".
	 *
	 * A sync by cursor has two parts — see query_records(). The cursor says
	 * which one a request is in, and carries the time the sync began from
	 * its first response on.
	 *
	 * For `format=jsonl`, this same envelope is what maybe_serve_jsonl()
	 * reads its records back out of; the envelope itself is only actually
	 * sent to the client for `format=json`.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_request( \WP_REST_Request $request ) {
		$type_keys      = $this->resolve_type_keys( (string) $request->get_param( 'types' ) );
		$modified_after = (string) $request->get_param( 'modified_after' );
		$format         = (string) $request->get_param( 'format' );
		$page           = max( 1, (int) $request->get_param( 'page' ) );
		$per_page       = (int) $request->get_param( 'per_page' );

		$cursor = $this->parse_export_cursor( (string) $request->get_param( 'cursor' ) );

		// When this sync began: now, for a first page, taken before its query
		// runs — a post published right after that read must not count as
		// earlier than the sync. By the clock Export_Log stamps its rows with.
		$started = $cursor['started'] ?? gmdate( 'Y-m-d H:i:s' );

		$result = $this->query_records( $type_keys, $modified_after, $page, $per_page, $format, $cursor, $started );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$envelope = array(
			'per_page'    => $per_page,
			'next_cursor' => $result['next_cursor'],
			'records'     => $result['records'],
		);

		if ( null === $cursor ) {
			$envelope = array(
				'page'        => $page,
				'per_page'    => $per_page,
				'total_items' => $result['total_items'],
				'total_pages' => $result['total_pages'],
				'next_cursor' => $result['next_cursor'],
				'records'     => $result['records'],
			);
		}

		$response = rest_ensure_response( $envelope );

		if ( null === $cursor ) {
			$response->header( 'X-WP-Total', (string) $result['total_items'] );
			$response->header( 'X-WP-TotalPages', (string) $result['total_pages'] );
		}

		if ( null !== $result['next_cursor'] ) {
			$response->header( self::NEXT_CURSOR_HEADER, $result['next_cursor'] );
		}

		return $response;
	}

	/**
	 * REST callback of the deleted route: the posts that left the export —
	 * trashed, deleted, unpublished, or password-protected — at or after
	 * `modified_after`, oldest first (Issue #52). An incremental sync
	 * removes them from its copy; without this list they would just stop
	 * appearing in the export, which reads the same as "not changed".
	 *
	 * A row says no more than that the post is gone: not why, and nothing
	 * of its content. A post that is published again is no longer listed.
	 *
	 * `complete_since` is how far back the list can be trusted: a client
	 * asking from before it (or one that last synced with a version without
	 * this route) can't tell "nothing was removed" from "not recorded", and
	 * has to do a full sync.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_deleted_request( \WP_REST_Request $request ) {
		$type_map = array_intersect_key( $this->post_types(), array_flip( $this->resolve_type_keys( (string) $request->get_param( 'types' ) ) ) );
		$per_page = max( 1, (int) $request->get_param( 'per_page' ) );
		$cursor   = $this->parse_deleted_cursor( (string) $request->get_param( 'cursor' ) );

		// One extra row tells whether anything is left.
		$rows = $this->log->removed( array_values( $type_map ), $this->modified_after_gmt( (string) $request->get_param( 'modified_after' ) ), $cursor, $per_page + 1 );

		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$has_more    = count( $rows ) > $per_page;
		$rows        = array_slice( $rows, 0, $per_page );
		$last_row    = $has_more ? end( $rows ) : false;
		$next_cursor = $last_row ? preg_replace( '/\D/', '', $last_row['changed_gmt'] ) . '-' . $last_row['id'] : null;
		$type_keys   = array_flip( $type_map );
		$deleted     = array();

		foreach ( $rows as $row ) {
			$deleted[] = array(
				'id'         => $row['id'],
				'type'       => $type_keys[ $row['post_type'] ] ?? '',
				'deleted_at' => self::utc_datetime( $row['changed_gmt'] ),
			);
		}

		$complete_since = self::utc_datetime( $this->log->complete_since() );

		$response = rest_ensure_response(
			array(
				'per_page'       => $per_page,
				'next_cursor'    => $next_cursor,
				'complete_since' => $complete_since,
				'deleted'        => $deleted,
			)
		);

		$response->header( self::COMPLETE_SINCE_HEADER, $complete_since );

		if ( null !== $next_cursor ) {
			$response->header( self::NEXT_CURSOR_HEADER, $next_cursor );
		}

		return $response;
	}

	/**
	 * A UTC "Y-m-d H:i:s" as both routes write it: ISO 8601 with the "Z". A
	 * client compares `complete_since` with a time of its own, and a
	 * date-time without an offset reads as local time to many parsers
	 * (JavaScript's Date among them). The export's `updated_at` had no "Z"
	 * until 1.1.0, as core's own REST dates have none.
	 *
	 * Not mysql_to_rfc3339(): that reads the value in the site's timezone,
	 * and a time in the hour daylight saving time skips there comes back an
	 * hour later (`updated_at` did, until 1.1.0).
	 *
	 * @param string $mysql_gmt UTC "Y-m-d H:i:s".
	 * @return string
	 */
	private static function utc_datetime( string $mysql_gmt ): string {
		return str_replace( ' ', 'T', $mysql_gmt ) . 'Z';
	}

	/**
	 * Lets a cross-origin browser client read the headers that, for
	 * `format=jsonl`, are the only way to get the cursor and
	 * `complete_since`. Core already does the same for X-WP-Total and
	 * X-WP-TotalPages.
	 *
	 * @param string[]         $headers Response headers exposed to CORS requests.
	 * @param \WP_REST_Request $request Request object.
	 * @return string[]
	 */
	public function expose_next_cursor_header( array $headers, \WP_REST_Request $request ): array {
		if ( isset( self::ROWS_KEYS[ $request->get_route() ] ) ) {
			$headers[] = self::NEXT_CURSOR_HEADER;
		}

		if ( '/' . self::NAMESPACE_ROUTE . self::DELETED_ROUTE === $request->get_route() ) {
			$headers[] = self::COMPLETE_SINCE_HEADER;
		}

		return $headers;
	}

	/**
	 * The export's `cursor` param's validate_callback. An unusable cursor has
	 * to be an error: ignoring it would restart the sync from the first page.
	 *
	 * Each route takes its own cursors only — see validate_deleted_cursor()
	 * for the other one. The removed list's cursor says nothing of when the
	 * sync began, so the export could not go on to what entered during it:
	 * it would end the sync early, without a word.
	 *
	 * @param mixed            $value   Raw param value.
	 * @param \WP_REST_Request $request Request object.
	 * @param string           $param   Param name.
	 * @return true|\WP_Error
	 */
	public function validate_cursor( $value, \WP_REST_Request $request, string $param ) {
		$valid = rest_validate_request_arg( $value, $request, $param );

		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		return '' === $value || null !== $this->parse_export_cursor( (string) $value ) ? true : $this->invalid_cursor();
	}

	/**
	 * The removed list's `cursor` param's validate_callback.
	 *
	 * A callback of its own, set where the route is registered, and not one
	 * that asks the request which route it is: WordPress matches a route
	 * whatever the case of the path, and the request has the path as sent.
	 *
	 * @param mixed            $value   Raw param value.
	 * @param \WP_REST_Request $request Request object.
	 * @param string           $param   Param name.
	 * @return true|\WP_Error
	 */
	public function validate_deleted_cursor( $value, \WP_REST_Request $request, string $param ) {
		$valid = rest_validate_request_arg( $value, $request, $param );

		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		return '' === $value || null !== $this->parse_deleted_cursor( (string) $value ) ? true : $this->invalid_cursor();
	}

	/**
	 * The error for a cursor that is not one of the route's own.
	 *
	 * @return \WP_Error
	 */
	private function invalid_cursor(): \WP_Error {
		return new \WP_Error( 'rest_invalid_param', __( 'cursor must be a next_cursor value returned by this endpoint.', 'saai-knowledge' ) );
	}

	/**
	 * Builds the export's cursor pointing just after a post: its
	 * post_modified_gmt digits and its ID, the two columns the export query
	 * sorts by, and the time the sync began.
	 *
	 * @param \WP_Post $post    The last post of a page.
	 * @param string   $started UTC "Y-m-d H:i:s" the sync began at.
	 * @return string
	 */
	private function build_cursor( \WP_Post $post, string $started ): string {
		return preg_replace( '/\D/', '', $post->post_modified_gmt ) . '-' . $post->ID . '-' . preg_replace( '/\D/', '', $started );
	}

	/**
	 * Builds the export's cursor for what entered during the sync: the
	 * digits of the time a post entered, and its ID — the two columns that
	 * part of the sync is sorted by. The "p" tells it from build_cursor()'s.
	 * ID 0 points before every post of that second: the start.
	 *
	 * @param string $entered_gmt UTC "Y-m-d H:i:s".
	 * @param int    $post_id     Post ID, or 0.
	 * @return string
	 */
	private function build_entered_cursor( string $entered_gmt, int $post_id ): string {
		return 'p' . preg_replace( '/\D/', '', $entered_gmt ) . '-' . $post_id;
	}

	/**
	 * Parses a cursor of the export: build_cursor()'s or
	 * build_entered_cursor()'s.
	 *
	 * @param string $cursor Raw cursor.
	 * @return array|null Null when empty or malformed.
	 * @phpstan-return array{modified_gmt: string, id: int, started: string}|array{entered_gmt: string, id: int}|null
	 */
	private function parse_export_cursor( string $cursor ): ?array {
		if ( preg_match( '/^(\d{14})-([1-9]\d{0,17})-(\d{14})$/D', $cursor, $m ) ) {
			$modified_gmt = self::cursor_datetime( $m[1], true );
			$started      = self::cursor_datetime( $m[3] );

			if ( null === $modified_gmt || null === $started ) {
				return null;
			}

			return array(
				'modified_gmt' => $modified_gmt,
				'id'           => (int) $m[2],
				'started'      => $started,
			);
		}

		if ( preg_match( '/^p(\d{14})-(0|[1-9]\d{0,17})$/D', $cursor, $m ) ) {
			$entered_gmt = self::cursor_datetime( $m[1] );

			if ( null === $entered_gmt ) {
				return null;
			}

			return array(
				'entered_gmt' => $entered_gmt,
				'id'          => (int) $m[2],
			);
		}

		return null;
	}

	/**
	 * Parses a cursor of the removed list: the digits of the time a post
	 * left the export, and its ID.
	 *
	 * @param string $cursor Raw cursor.
	 * @return array{modified_gmt: string, id: int}|null Null when empty or malformed.
	 */
	private function parse_deleted_cursor( string $cursor ): ?array {
		if ( ! preg_match( '/^(\d{14})-([1-9]\d{0,17})$/D', $cursor, $m ) ) {
			return null;
		}

		$changed_gmt = self::cursor_datetime( $m[1], true );

		if ( null === $changed_gmt ) {
			return null;
		}

		return array(
			'modified_gmt' => $changed_gmt,
			'id'           => (int) $m[2],
		);
	}

	/**
	 * A cursor's 14 date-time digits as the UTC "Y-m-d H:i:s" the queries
	 * compare with.
	 *
	 * The date is checked, not only its shape: MySQL can reject a comparison
	 * with an impossible date-time, which would turn a bad request into a
	 * server error. The all-zero date is a value post_modified_gmt can
	 * really hold, so a position may have it. In the regular expressions
	 * around this, 18 digits keep the ID within a 64-bit integer.
	 *
	 * @param string $digits       YYYYMMDDhhmmss.
	 * @param bool   $zero_is_real Whether the all-zero date is valid.
	 * @return string|null Null when the digits are no date-time.
	 */
	private static function cursor_datetime( string $digits, bool $zero_is_real = false ): ?string {
		if ( ! preg_match( '/^(\d{4})(\d\d)(\d\d)(\d\d)(\d\d)(\d\d)$/D', $digits, $m ) ) {
			return null;
		}

		$is_zero_date = $zero_is_real && '00000000000000' === $digits;
		$is_real_date = checkdate( (int) $m[2], (int) $m[3], (int) $m[1] )
			&& (int) $m[4] < 24 && (int) $m[5] < 60 && (int) $m[6] < 60;

		if ( ! $is_zero_date && ! $is_real_date ) {
			return null;
		}

		return "{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:{$m[6]}";
	}

	/**
	 * Short-circuits the REST response body for `format=jsonl`: emits the
	 * rows the route already computed (via handle_request() or
	 * handle_deleted_request(), reached through $result's response data,
	 * under the key ROWS_KEYS names) as raw newline-delimited JSON —
	 * "1 line = 1 record", the standard input format for an embedding
	 * pipeline — instead of core's own JSON-encoded envelope.
	 *
	 * By the time `rest_pre_serve_request` fires, WP_REST_Server::serve_request()
	 * has already sent a `Content-Type: application/json` header and this
	 * response's status code, but has not echoed a body yet — so overriding
	 * the Content-Type here (PHP's header() replaces a same-name header by
	 * default) and echoing our own body, then returning true to mark the
	 * request "already served", is the documented extension point for a
	 * non-JSON REST response body.
	 *
	 * @param bool                                $served  Whether the request has already been served.
	 * @param \WP_HTTP_Response|\WP_REST_Response $result  The response about to be served.
	 * @param \WP_REST_Request                    $request Request object.
	 * @param \WP_REST_Server                     $server  Server instance.
	 * @return bool
	 */
	public function maybe_serve_jsonl( $served, $result, \WP_REST_Request $request, \WP_REST_Server $server ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $server kept to match the rest_pre_serve_request filter signature.
		if ( $served ) {
			return $served;
		}

		$rows_key = self::ROWS_KEYS[ $request->get_route() ] ?? '';

		if ( '' === $rows_key ) {
			return $served;
		}

		if ( 'jsonl' !== (string) $request->get_param( 'format' ) ) {
			return $served;
		}

		if ( ! $result instanceof \WP_REST_Response ) {
			return $served;
		}

		$data = $result->get_data();

		// A request rejected by arg validation (e.g. an out-of-range
		// per_page, or a bad modified_after) never reaches handle_request():
		// WP_REST_Server::serve_request() converts the resulting WP_Error into
		// a WP_REST_Response of its own — still an instanceof check above
		// passes — shaped like `{ code, message, data }`, with no rows
		// key at all. Only intercept a response that actually looks like our
		// own success envelope; anything else (including that error shape)
		// falls through to core's normal JSON serving, which is the only
		// place that error's real code/message ever gets sent (Codex review:
		// this used to unconditionally echo an empty NDJSON body over a 400
		// response, discarding the actual error).
		if ( ! is_array( $data ) || ! isset( $data[ $rows_key ] ) || ! is_array( $data[ $rows_key ] ) ) {
			return $served;
		}

		// headers_sent() is false for every real request at this point in
		// WP_REST_Server::serve_request() (no body has been echoed yet); the
		// guard only matters for a PHP CLI/test context where some earlier,
		// unrelated output already started the response body.
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/x-ndjson; charset=utf-8' );
		}

		// HEAD must never carry a body (core's own equivalent suppression —
		// `'HEAD' === $request->get_method() ? return null` — lives inside
		// serve_request()'s `if ( ! $served )` branch, which this callback's
		// own `return true` below always skips; a HEAD request to this route
		// would otherwise get the full NDJSON body core would have withheld
		// for `format=json`, Codex review).
		if ( 'HEAD' !== $request->get_method() ) {
			foreach ( $data[ $rows_key ] as $record ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- newline-delimited JSON body, not HTML.
				echo self::jsonl_line( $record );
			}
		}

		return true;
	}

	/**
	 * Encodes one record as an NDJSON line ("<json>\n"), or '' if
	 * wp_json_encode() fails (e.g. a field containing invalid UTF-8 —
	 * possible via the public saai_export_record filter, not just this
	 * class's own fields). A bare `wp_json_encode( $record ) . "\n"` would
	 * coerce a `false` return into an empty string, silently emitting a
	 * blank line instead of the record and giving a line-oriented NDJSON
	 * consumer no way to tell a record was dropped versus intentionally
	 * absent; skipping it outright at least keeps every emitted line valid
	 * JSON. Same is_string() guard this plugin already uses for JSON-LD
	 * output (Faq_List::structured_data_signature(), Glossary_Term) (Copilot review).
	 *
	 * @param array<string, mixed> $record One export record.
	 * @return string
	 */
	private static function jsonl_line( array $record ): string {
		$encoded = wp_json_encode( $record );

		return is_string( $encoded ) ? $encoded . "\n" : '';
	}

	/**
	 * Resolves the `types` request param into known type keys, same
	 * "empty/unrecognized means everything registered, an explicit
	 * unrecognized list means nothing" semantics as
	 * Search::requested_type_keys() — but against this class's own fixed
	 * three types rather than a filterable set (docs/DESIGN.md section 7.4
	 * scopes RAG export to FAQ/KB/glossary, same as Llms_Index).
	 *
	 * @param string $raw Raw comma-separated `types` request param.
	 * @return string[]
	 */
	private function resolve_type_keys( string $raw ): array {
		$known = array_keys( $this->post_types() );
		$raw   = trim( $raw );

		if ( '' === $raw ) {
			return $known;
		}

		$requested = array_filter( array_map( 'sanitize_key', explode( ',', $raw ) ) );

		return array_values( array_intersect( $known, $requested ) );
	}

	/**
	 * The three content types this endpoint covers, keyed by the value the
	 * `types` request param accepts.
	 *
	 * @return array<string, string> Type key => post type.
	 */
	private function post_types(): array {
		return array(
			'faq'      => 'saai_faq',
			'kb'       => 'saai_kb',
			'glossary' => 'saai_glossary',
		);
	}

	/**
	 * Runs the export query and builds one record per matching post.
	 *
	 * A sync by cursor has two parts. The first is every matching post by
	 * post_modified_gmt, then ID. A post that enters the export while a
	 * client reads that — a scheduled post core publishes without touching
	 * its date, a post created with an earlier date — takes its place in
	 * that order, which the cursor may already be past. So the second part
	 * is what entered the export since the sync began (Export_Log), in the
	 * order it entered: the last page of the first part hands out a cursor
	 * for it when there is any. A post published ahead of the cursor comes
	 * in both parts, and the client keeps one record per id (PR #129 G1-1).
	 *
	 * Still left to the next sync, whose `modified_after` is earlier than
	 * this sync's start: what enters after the last page was read; a post
	 * entering in the very second the last post of a page of the second part
	 * entered in, with a lower ID than that post, after the page was read;
	 * and a post updated after the last page of the first part was read —
	 * the second part has what entered, not what changed.
	 *
	 * @param string[] $type_keys      Type keys to include, see post_types(). Empty means no results.
	 * @param string   $modified_after ISO 8601 date-time, or '' for no lower bound.
	 * @param int      $page           1-based page number. Ignored when $cursor is set.
	 * @param int      $per_page       Records per page.
	 * @param string   $format         'json'/'jsonl' (REST) or 'csv' (admin download) — passed through to the saai_export_record filter.
	 * @param array    $cursor         Position to continue after, see parse_export_cursor(), or null to page by number.
	 * @param string   $started        UTC "Y-m-d H:i:s" a sync beginning with this page began at, for its next_cursor, or '' when the caller follows no cursor (the admin download): next_cursor is then null.
	 * @param array    $skip           Posts to build no record for, as keys (the admin download: those already written).
	 * @phpstan-param array{modified_gmt: string, id: int, started?: string}|array{entered_gmt: string, id: int}|null $cursor
	 * @phpstan-param array<int, true> $skip
	 * @return array{records: array<int, array<string, mixed>>, post_ids: int[], total_items: int, total_pages: int, next_cursor: string|null, next_position: array{modified_gmt: string, id: int}|null}|\WP_Error The totals are 0 when $cursor is set. `post_ids` has the post of each record, in the same order: the record's own `id` is up to the saai_export_record filter. `next_position` is where the first part goes on, or null at its end; passed back as $cursor, it walks the first part alone, without the export log (the admin download).
	 */
	private function query_records( array $type_keys, string $modified_after, int $page, int $per_page, string $format, ?array $cursor = null, string $started = '', array $skip = array() ) {
		$type_map      = $this->post_types();
		$post_type_map = array();

		foreach ( $type_keys as $type_key ) {
			if ( isset( $type_map[ $type_key ] ) ) {
				$post_type_map[ $type_map[ $type_key ] ] = $type_key;
			}
		}

		$log_ready = $this->log->is_ready();
		$entered   = null !== $cursor && isset( $cursor['entered_gmt'] );

		// What entered is read from the log. Not running, the log has lost
		// changes: the sync ends here, as it did before the log existed. The
		// removed list is an error meanwhile, and its complete_since moves on
		// when the log starts over, which tells the client to sync in full.
		if ( ! $post_type_map || ( $entered && ! $log_ready ) ) {
			return array(
				'records'       => array(),
				'post_ids'      => array(),
				'total_items'   => 0,
				'total_pages'   => 0,
				'next_cursor'   => null,
				'next_position' => null,
			);
		}

		$per_page   = max( 1, $per_page );
		$query_args = array(
			'post_type'           => array_keys( $post_type_map ),
			'post_status'         => 'publish',
			'has_password'        => false,
			// One extra row tells whether anything is left. Not the total: other
			// plugins turn it off (no_found_rows) or change it (found_posts),
			// and a total too low would end the sync, or the download, early.
			'posts_per_page'      => $per_page + 1,
			'paged'               => null === $cursor ? max( 1, $page ) : 1,
			// Markers read by the filters added below — not real WP_Query
			// args — so those filters only ever touch this specific query,
			// not some unrelated WP_Query that happens to run while they're
			// registered.
			'saai_export_query'   => true,
			'saai_export_cursor'  => $cursor,
			'saai_export_after'   => $this->modified_after_gmt( $modified_after ),
			// Whether this query may read the export log, for `modified_after`
			// and for what entered during a sync. While the log isn't running
			// (no table, or stopped until the next request starts it over)
			// the export works as it did before the log existed.
			'saai_export_log'     => $log_ready,
			'saai_export_limit'   => array( null === $cursor ? absint( ( max( 1, $page ) - 1 ) * $per_page ) : 0, $per_page + 1 ),
			'no_found_rows'       => null !== $cursor,
			'ignore_sticky_posts' => true,
			// next_cursor must come from the same read that ordered the rows.
			// By default core reads the IDs first (or takes them from its
			// query cache) and each post afterwards, from the object cache if
			// it can: a post updated in between would then carry its new,
			// later date into the cursor, and the next page would skip
			// everything up to it. This and do_not_split_the_query() read
			// whole rows in one query instead.
			'cache_results'       => false,
		);

		// WP_Query's own 'orderby' has no built-in option for the
		// post_modified_gmt column (parse_orderby()'s $allowed_keys only
		// recognizes 'modified', i.e. the site-local post_modified) — but
		// modified_after/updated_at both compare against post_modified_gmt,
		// so sorting by anything else risks disagreeing with them. On a
		// site observing DST (e.g. Europe/*), post_modified's UTC offset
		// changes across a transition, so two posts can carry the exact
		// same local post_modified wall-clock value despite being modified
		// an hour apart in true UTC terms — sorting by post_modified alone
		// can't tell them apart in the correct order, which risks page
		// results not being monotonically increasing by updated_at
		// (Copilot review). posts_clauses_request is core's last hook for the
		// clauses: other plugins sort through the earlier ones, some at a
		// late priority, and with a cursor any other order loses posts.
		add_action( 'pre_get_posts', array( $this, 'keep_query_filters' ), PHP_INT_MAX );
		add_filter( 'posts_clauses_request', array( $this, 'export_clauses' ), PHP_INT_MAX, 2 );
		add_filter( 'split_the_query', array( $this, 'do_not_split_the_query' ), PHP_INT_MAX, 2 );
		add_filter( 'posts_pre_query', array( $this, 'read_from_the_database' ), PHP_INT_MAX, 2 );

		// The rows as the database returned them, before any other plugin's
		// posts_results/the_posts callback can drop some: judging by what is
		// left after those would end the sync early.
		// The error is read here too, before a later query clears it.
		$rows       = array();
		$db_error   = '';
		$entered_at = array();
		$capture    = static function ( $posts, $query ) use ( &$rows, &$db_error, &$entered_at ) {
			if ( $query->get( 'saai_export_query' ) ) {
				global $wpdb;

				$rows     = array_values( (array) $posts );
				$db_error = (string) $wpdb->last_error;

				// Off the posts before another plugin's posts_results or
				// the_posts callback sees them: see ENTERED_FIELD.
				$entered_at = self::take_entered_times( $rows );
			}

			return $posts;
		};

		add_filter( 'posts_results', $capture, PHP_INT_MIN, 2 );

		try {
			$wp_query = new \WP_Query( $query_args );
		} finally {
			remove_action( 'pre_get_posts', array( $this, 'keep_query_filters' ), PHP_INT_MAX );
			remove_filter( 'posts_clauses_request', array( $this, 'export_clauses' ), PHP_INT_MAX );
			remove_filter( 'split_the_query', array( $this, 'do_not_split_the_query' ), PHP_INT_MAX );
			remove_filter( 'posts_pre_query', array( $this, 'read_from_the_database' ), PHP_INT_MAX );
			remove_filter( 'posts_results', $capture, PHP_INT_MIN );
		}

		$failed = self::query_failed();

		// Without this, a failed query would look like the end of the sync.
		if ( '' !== $db_error ) {
			// The log's table may be the reason: if it is gone, the next
			// request creates it.
			if ( $log_ready && ( $entered || '' !== $query_args['saai_export_after'] ) ) {
				$this->log->check_table();
			}

			return $failed;
		}

		// Not max_num_pages: core divides by posts_per_page, which another
		// plugin may have changed.
		$total_items = (int) $wp_query->found_posts;
		$total_pages = (int) ceil( $total_items / $per_page );

		$has_more = count( $rows ) > $per_page;
		$last_row = $has_more ? ( $rows[ min( $per_page, count( $rows ) ) - 1 ] ?? null ) : null;
		$extra_id = $has_more ? (int) $rows[ $per_page ]->ID : 0;

		// Another plugin's JOIN can repeat a row: then this post is not extra.
		if ( $last_row instanceof \WP_Post && $extra_id === $last_row->ID ) {
			$extra_id = 0;
		}

		$next_cursor   = null;
		$next_position = null;

		if ( $last_row instanceof \WP_Post && ! $entered ) {
			$next_position = array(
				'modified_gmt' => $last_row->post_modified_gmt,
				'id'           => $last_row->ID,
			);
		}

		if ( $last_row instanceof \WP_Post && $entered ) {
			$entered_gmt = $entered_at[ $last_row->ID ] ?? '';

			// No position to go on from: ending the sync here would leave
			// out the rest without a word.
			if ( ! preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $entered_gmt ) ) {
				return $failed;
			}

			$next_cursor = $this->build_entered_cursor( $entered_gmt, $last_row->ID );
		} elseif ( $last_row instanceof \WP_Post && '' !== $started ) {
			$next_cursor = $this->build_cursor( $last_row, $started );
		} elseif ( ! $has_more && null !== $cursor && isset( $cursor['started'] ) && $log_ready ) {
			// The last page of the first part. A first page that is also the
			// last was one read, which nothing can have slipped past.
			$has_entered = $this->log->entered_since( array_keys( $post_type_map ), $cursor['started'] );

			// Not knowing is not "nothing entered".
			if ( null === $has_entered ) {
				return $failed;
			}

			if ( $has_entered ) {
				$next_cursor = $this->build_entered_cursor( $cursor['started'], 0 );
			}
		}

		// 'cache_results' => false also turns off core's own term/meta cache
		// priming, which build_record() needs to avoid querying per post.
		$posts = $wp_query->posts;
		update_post_caches( $posts, 'any' );

		$records = array();

		foreach ( $posts as $post ) {
			if ( ! $post instanceof \WP_Post || $extra_id === $post->ID || isset( $skip[ $post->ID ] ) ) {
				continue;
			}

			$type_key = $post_type_map[ $post->post_type ] ?? '';

			if ( '' === $type_key ) {
				continue;
			}

			$records[ $post->ID ] = $this->build_record( $post, $type_key, $format );
		}

		return array(
			'records'       => array_values( $records ),
			'post_ids'      => array_keys( $records ),
			'total_items'   => $total_items,
			'total_pages'   => $total_pages,
			'next_cursor'   => $next_cursor,
			'next_position' => $next_position,
		);
	}

	/**
	 * Takes the time each post entered the export off the rows of the export
	 * query (ENTERED_FIELD) and returns it by post ID. Left on the posts, it
	 * would reach other plugins' posts_results and the_posts callbacks,
	 * saai_export_record callbacks and the object cache as if it were a
	 * field of the post.
	 *
	 * Read with get_object_vars(): WP_Post answers a property it doesn't have
	 * from the post's meta.
	 *
	 * @param array<int, mixed> $posts Rows of the export query.
	 * @return array<int, string> UTC "Y-m-d H:i:s" by post ID. Empty for the first part of a sync.
	 */
	private static function take_entered_times( array $posts ): array {
		$entered_at = array();

		foreach ( $posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}

			$entered_gmt = get_object_vars( $post )[ self::ENTERED_FIELD ] ?? null;

			if ( null !== $entered_gmt ) {
				$entered_at[ $post->ID ] = (string) $entered_gmt;

				unset( $post->{self::ENTERED_FIELD} );
			}
		}

		return $entered_at;
	}

	/**
	 * The `modified_after` request param as the UTC "Y-m-d H:i:s" string the
	 * queries compare with post_modified_gmt and the log's changed_gmt, or
	 * '' for no lower bound.
	 *
	 * Compared as written, in the SQL this class builds itself: a
	 * `date_query` given the string would re-localize it into the site's
	 * timezone (WP_Date_Query::build_mysql_datetime() does that even to a
	 * value with an explicit 'Z' or offset) and compare the result with a
	 * true-UTC column, shifting the cutoff by the site's UTC offset — nine
	 * hours for Asia/Tokyo, permanently missing every post modified in that
	 * gap (Codex review).
	 *
	 * @param string $modified_after ISO 8601 date-time, or ''.
	 * @return string
	 */
	private function modified_after_gmt( string $modified_after ): string {
		$timestamp = '' === $modified_after ? false : strtotime( $modified_after );

		return false === $timestamp ? '' : gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * Undoes another plugin's suppress_filters on the export query: core
	 * would then skip export_clauses() and the other filters around it. And
	 * its no_found_rows, which would leave the totals at 0.
	 *
	 * @param \WP_Query $query The query about to run.
	 */
	public function keep_query_filters( \WP_Query $query ): void {
		if ( $query->get( 'saai_export_query' ) ) {
			$query->set( 'suppress_filters', false );
			$query->set( 'no_found_rows', is_array( $query->get( 'saai_export_cursor' ) ) );
		}
	}

	/**
	 * Sets the export query's order, size, `modified_after` condition and,
	 * for a cursor request, its position. query_records() registers this
	 * around its own WP_Query only.
	 *
	 * For what entered during a sync (query_records()), the order and the
	 * position are by the log's row of each post instead: the time it
	 * entered, then its ID. That time is selected with the post, so that the
	 * next cursor comes from the same read that sorted the rows — looked up
	 * afterwards, a post that left and entered again in between would carry
	 * its new, later time into the cursor, and the next page would skip
	 * everything up to it. The cursor's own time is the lower bound: a start
	 * cursor has the time the sync began and ID 0, which every post of that
	 * second sorts after.
	 *
	 * `modified_after` matches a post modified at or after it, or one that
	 * entered the export at or after it (Export_Log). The second half is for
	 * the posts whose post_modified_gmt didn't move when they became public:
	 * a scheduled post (core publishes it by changing post_status alone, so
	 * the date stays at the time it was scheduled) and a post created as
	 * published with an earlier date (an import; the date is then the post's
	 * own). Neither would ever reach a client that synced in between. They
	 * come out with their old `updated_at`, at the start of the order.
	 *
	 * Deliberately inclusive ("modified_after" reads as ">=", not the
	 * stricter ">" a caller might expect from the name): post_modified_gmt
	 * is only second-precision, and a client that passes back a time it has
	 * already seen would otherwise permanently drop any other post saved
	 * within that exact same second (a routine bulk-update scenario, not a
	 * rare race). The tradeoff is a client occasionally re-receiving a
	 * boundary-second record it already has, which an upsert-by-id consumer
	 * handles idempotently (Codex review).
	 *
	 * Sorts by post_modified_gmt (the column modified_after/updated_at both
	 * compare against), then by ID, since several posts can share the same
	 * second (e.g. after a bulk import). The cursor keeps only the rows
	 * sorting after it. Because it compares positions, not row counts, an
	 * already exported post that is updated (and so moves to the end) can't
	 * push an unread one onto a page already served. The LIMIT is set here
	 * as well because another plugin may have changed posts_per_page, and
	 * next_cursor is worked out from the requested page size.
	 *
	 * @param string[]  $clauses The clauses core built.
	 * @param \WP_Query $query   The query being filtered.
	 * @return string[]
	 */
	public function export_clauses( $clauses, \WP_Query $query ) {
		if ( ! $query->get( 'saai_export_query' ) ) {
			return $clauses;
		}

		global $wpdb;

		list( $offset, $row_count ) = $query->get( 'saai_export_limit' );

		$clauses['orderby'] = "{$wpdb->posts}.post_modified_gmt ASC, {$wpdb->posts}.ID ASC";
		$clauses['limits']  = $wpdb->prepare( 'LIMIT %d, %d', $offset, $row_count );

		$after = (string) $query->get( 'saai_export_after' );

		if ( '' !== $after && $query->get( 'saai_export_log' ) ) {
			$clauses['where'] .= $wpdb->prepare(
				" AND ( {$wpdb->posts}.post_modified_gmt >= %s OR {$wpdb->posts}.ID IN ( SELECT post_id FROM %i WHERE event = %s AND changed_gmt >= %s ) )",
				$after,
				Export_Log::table_name(),
				Export_Log::EVENT_PUBLISHED,
				$after
			);
		} elseif ( '' !== $after ) {
			$clauses['where'] .= $wpdb->prepare( " AND {$wpdb->posts}.post_modified_gmt >= %s", $after );
		}

		$cursor = $query->get( 'saai_export_cursor' );

		if ( is_array( $cursor ) && isset( $cursor['entered_gmt'] ) ) {
			$clauses['join']   .= $wpdb->prepare( " INNER JOIN %i AS saai_export_entered ON saai_export_entered.post_id = {$wpdb->posts}.ID", Export_Log::table_name() );
			$clauses['fields'] .= ', saai_export_entered.changed_gmt AS ' . self::ENTERED_FIELD;
			$clauses['orderby'] = "saai_export_entered.changed_gmt ASC, {$wpdb->posts}.ID ASC";
			$clauses['where']  .= $wpdb->prepare(
				" AND saai_export_entered.event = %s AND ( saai_export_entered.changed_gmt > %s OR ( saai_export_entered.changed_gmt = %s AND {$wpdb->posts}.ID > %d ) )",
				Export_Log::EVENT_PUBLISHED,
				$cursor['entered_gmt'],
				$cursor['entered_gmt'],
				$cursor['id']
			);
		} elseif ( is_array( $cursor ) ) {
			$clauses['where'] .= $wpdb->prepare(
				" AND ( {$wpdb->posts}.post_modified_gmt > %s OR ( {$wpdb->posts}.post_modified_gmt = %s AND {$wpdb->posts}.ID > %d ) )",
				$cursor['modified_gmt'],
				$cursor['modified_gmt'],
				$cursor['id']
			);
		}

		return $clauses;
	}

	/**
	 * Makes the export query read whole rows at once — see the
	 * 'cache_results' comment in query_records().
	 *
	 * @param bool      $split Whether core would read the IDs first.
	 * @param \WP_Query $query The query being filtered.
	 * @return bool
	 */
	public function do_not_split_the_query( $split, \WP_Query $query ): bool {
		return $query->get( 'saai_export_query' ) ? false : (bool) $split;
	}

	/**
	 * Undoes another plugin's posts_pre_query short-circuit (a search engine
	 * or query cache) for the export query: rows that didn't come from its
	 * own SQL don't follow the cursor, so the sync could lose posts or never
	 * end.
	 *
	 * @param array<int, mixed>|null $posts The rows another plugin supplied, or null.
	 * @param \WP_Query              $query The query being filtered.
	 * @return array<int, mixed>|null
	 */
	public function read_from_the_database( $posts, \WP_Query $query ) {
		return $query->get( 'saai_export_query' ) ? null : $posts;
	}

	/**
	 * Builds one export record (docs/DESIGN.md section 7.4).
	 *
	 * @param \WP_Post $post     The post to export.
	 * @param string   $type_key 'faq'/'kb'/'glossary'.
	 * @param string   $format   'json'/'jsonl'/'csv' — passed through to the saai_export_record filter.
	 * @return array<string, mixed>
	 */
	private function build_record( \WP_Post $post, string $type_key, string $format ): array {
		$previous_post    = $GLOBALS['post'] ?? null;
		$previous_globals = array();

		foreach ( self::POSTDATA_GLOBALS as $var ) {
			$previous_globals[ $var ] = $GLOBALS[ $var ] ?? null;
		}

		// setup_postdata() (really WP_Query::setup_postdata()) only sets
		// $id/$authordata/etc — it never assigns $GLOBALS['post'] itself
		// (that normally only happens inside WP_Query::the_post()'s own
		// `$post = $this->next_post();`, which nothing in this REST/admin
		// context ever runs). Without this assignment, a shortcode or
		// dynamic block inside the post's content that calls the argument-less
		// get_post() would see whatever post happened to be the stale global
		// from a previous request on the same persistent worker (or none at
		// all), not this one — same fix Faq_List::render_answer() already
		// applies for the identical reason (Copilot/Codex review).
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- deliberately scoping this post as "current" for its own the_content render; restored in the finally block.
		setup_postdata( $post );

		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- invoking WordPress core's own the_content filter (same as Markdown_Output::render()), not defining a new hook.
			$content_html = apply_filters( 'the_content', $post->post_content );
			$content_html = is_string( $content_html ) ? $content_html : '';

			$record = array(
				'id'               => $post->ID,
				'type'             => $type_key,
				'title'            => html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' ),
				// Markdown_Output::render() (the *uncached* method), not
				// render_cached(): the cached variant shares one
				// site-wide-per-post transient with the public
				// `?format=markdown` endpoint, but Autolinker::process_content()
				// unconditionally skips while REST_REQUEST is defined (true
				// for every request through this class's own REST route) or
				// is_admin() (true for the admin-post.php download route
				// too) — so whichever of "a real ?format=markdown visitor" or
				// "this export" happens to populate that shared cache first
				// would silently serve its own (autolinked or not) version to
				// the other for up to a day (Codex review). Calling render()
				// directly here still produces exactly the same content this
				// context always would (Autolinker skips either way, so
				// nothing is lost) without ever writing into the cache the
				// other, autolink-eligible context depends on. The
				// self-contained "# Title" heading it includes is a
				// deliberate, harmless duplication of the `title` field
				// above: many embedding pipelines expect each chunk of text
				// to carry its own context rather than relying on a sibling
				// JSON field. $content_html (already computed above) is
				// passed through so render() doesn't apply `the_content` a
				// second time — a stateful shortcode/dynamic block would
				// otherwise run twice per record, and its output could
				// disagree between this field and content_plain/sections
				// (Codex review).
				'content_markdown' => $this->markdown_output->render( $post, $content_html ),
				'content_plain'    => Markdown_Converter::to_plain_text( $content_html ),
				'categories'       => $this->term_names( $post, 'saai_category' ),
				'tags'             => $this->term_names( $post, 'saai_tag' ),
				'url'              => (string) get_permalink( $post ),
				'updated_at'       => self::utc_datetime( $post->post_modified_gmt ),
			);

			if ( 'kb' === $type_key ) {
				$record['sections'] = $this->build_sections( $post, $content_html );
			}
		} finally {
			$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restoring the exact pre-render value saved above.

			foreach ( $previous_globals as $var => $value ) {
				$GLOBALS[ $var ] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- restoring the exact pre-render values of WordPress's own postdata globals saved above.
			}
		}

		/**
		 * Filters one RAG export record. The paid add-on uses this to attach
		 * product ID/SKU/category metadata (docs/DESIGN-HOOKS-API.md section 3.4).
		 *
		 * @since 0.7.0
		 *
		 * @param array<string, mixed> $record  The record, shape per docs/DESIGN.md section 7.4.
		 * @param \WP_Post              $post   The post the record was built from.
		 * @param string               $format 'json', 'jsonl', or 'csv'.
		 */
		$filtered = apply_filters( 'saai_export_record', $record, $post, $format );

		// @phpstan-ignore ternary.elseUnreachable (PHPStan trusts the docblock @param type above, but a third-party saai_export_record callback can violate it at runtime.)
		return is_array( $filtered ) ? $filtered : $record;
	}

	/**
	 * Splits a KB article's rendered content into per-h2 chunks for the
	 * export record's `sections` field — deliberately not applied to
	 * FAQ/glossary, whose single-answer/single-definition content is already
	 * one coherent chunk (docs/DESIGN.md section 7.4). Dispatches to
	 * build_sections_via_dom() when DOMDocument is available (the common
	 * case, and the more faithful one — see that method), falling back to
	 * build_sections_via_blocks() otherwise so this field is never simply
	 * empty on an environment lacking that extension (Codex review).
	 *
	 * Known limitation (both implementations): only an `<h2>` that renders as a direct child of the
	 * document body starts a new section — the common case for a flat KB
	 * article built from top-level core blocks. An h2 nested inside a
	 * wrapper block (Group, Columns) is not detected as a section boundary
	 * here, the same class of positional limitation Heading_Anchors
	 * documents for its own tag walk. A section's `anchor` is matched
	 * positionally against Heading_Anchors::extract()'s *top-level* level-2
	 * headings only (in the same document order), so it agrees with the id
	 * add_anchors() would inject into that same heading on the real
	 * front-end page — restricting the candidate list to top_level headings
	 * is what actually keeps this alignment correct (a nested h2 would
	 * otherwise still occupy a slot in extract()'s full list and shift every
	 * later section's position out of sync with it, even one that happens to
	 * share the same heading text as its neighbor); matching_anchor()'s own
	 * text-agreement check is a second, defensive layer on top of that,
	 * falling back to a locally derived slug on any remaining mismatch.
	 *
	 * @param \WP_Post $post         The KB post.
	 * @param string   $content_html Its fully rendered (`the_content`-filtered) HTML.
	 * @return array<int, array{heading: string, anchor: string, content_markdown: string}>
	 */
	private function build_sections( \WP_Post $post, string $content_html ): array {
		if ( '' === trim( $content_html ) ) {
			return array();
		}

		if ( class_exists( '\DOMDocument' ) ) {
			$sections = $this->build_sections_via_dom( $post, $content_html );

			if ( null !== $sections ) {
				return $sections;
			}
		}

		// No DOMDocument (not a guaranteed extension — Markdown_Converter
		// itself explicitly supports its absence), or it failed to parse
		// this content: parse_blocks() has no such dependency, so KB
		// records still get their documented h2-chunked `sections` instead
		// of silently, indistinguishably losing them on every export from
		// an environment lacking it (Codex review).
		return $this->build_sections_via_blocks( $post );
	}

	/**
	 * The build_sections() primary implementation: walks the fully rendered
	 * DOM. Returns null (rather than an empty array) when the DOM path
	 * itself is inapplicable — content that failed to parse — so the caller
	 * can fall back to build_sections_via_blocks() instead of reporting
	 * "no sections" for content that was never actually examined.
	 *
	 * @param \WP_Post $post         The KB post.
	 * @param string   $content_html Its fully rendered (`the_content`-filtered) HTML, already confirmed non-empty.
	 * @return array<int, array{heading: string, anchor: string, content_markdown: string}>|null
	 */
	private function build_sections_via_dom( \WP_Post $post, string $content_html ): ?array {
		$dom             = new \DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );
		$loaded          = $dom->loadHTML(
			'<?xml encoding="UTF-8"?><!DOCTYPE html><html><body>' . $content_html . '</body></html>',
			LIBXML_NOERROR | LIBXML_NOWARNING
		);

		libxml_clear_errors();
		libxml_use_internal_errors( $previous_errors );

		if ( ! $loaded ) {
			return null;
		}

		$body = $dom->getElementsByTagName( 'body' )->item( 0 );

		if ( ! $body instanceof \DOMElement ) {
			return null;
		}

		$chunks  = array();
		$current = null;

		foreach ( $body->childNodes as $node ) {
			if ( $node instanceof \DOMElement && 'h2' === strtolower( $node->tagName ) ) {
				if ( null !== $current ) {
					$chunks[] = $current;
				}

				$current = array(
					'heading' => html_entity_decode( trim( wp_strip_all_tags( (string) $dom->saveHTML( $node ) ) ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' ),
					'nodes'   => array(),
				);
				continue;
			}

			if ( null !== $current ) {
				$current['nodes'][] = $node;
			}
		}

		if ( null !== $current ) {
			$chunks[] = $current;
		}

		$level_2_headings = $this->top_level_level_2_headings( $post );
		$sections         = array();

		foreach ( $chunks as $index => $chunk ) {
			if ( '' === $chunk['heading'] ) {
				continue;
			}

			$fragment_html = '';

			foreach ( $chunk['nodes'] as $node ) {
				$fragment_html .= (string) $dom->saveHTML( $node );
			}

			$body_markdown = Markdown_Converter::convert( $fragment_html );
			$anchor        = self::matching_anchor( $level_2_headings[ $index ] ?? null, $chunk['heading'] );

			$sections[] = array(
				'heading'          => $chunk['heading'],
				'anchor'           => $anchor,
				'content_markdown' => self::section_markdown( $chunk['heading'], $body_markdown ),
			);
		}

		return $sections;
	}

	/**
	 * The build_sections() no-DOMDocument fallback: splits the post's own
	 * *source* blocks (parse_blocks(), never the rendered HTML) into
	 * per-top-level-h2 chunks and renders each chunk's blocks individually
	 * via render_block(). A lower-fidelity path than build_sections_via_dom()
	 * — it renders each block on its own rather than through the full
	 * `the_content` filter chain (no wptexturize()/wpautop()/shortcode_unautop()
	 * pass across the chunk as a whole) — but produces real, non-empty
	 * sections instead of none at all when DOMDocument is unavailable.
	 *
	 * @param \WP_Post $post The KB post.
	 * @return array<int, array{heading: string, anchor: string, content_markdown: string}>
	 */
	private function build_sections_via_blocks( \WP_Post $post ): array {
		$chunks  = array();
		$current = null;

		foreach ( parse_blocks( $post->post_content ) as $block ) {
			$is_top_level_h2 = 'core/heading' === ( $block['blockName'] ?? null )
				&& 2 === (int) ( $block['attrs']['level'] ?? 2 );

			if ( $is_top_level_h2 ) {
				if ( null !== $current ) {
					$chunks[] = $current;
				}

				$current = array(
					'heading' => html_entity_decode( trim( wp_strip_all_tags( $block['innerHTML'] ) ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' ),
					'blocks'  => array(),
				);
				continue;
			}

			if ( null !== $current ) {
				$current['blocks'][] = $block;
			}
		}

		if ( null !== $current ) {
			$chunks[] = $current;
		}

		$level_2_headings = $this->top_level_level_2_headings( $post );
		$sections         = array();

		foreach ( $chunks as $index => $chunk ) {
			if ( '' === $chunk['heading'] ) {
				continue;
			}

			$fragment_html = '';

			foreach ( $chunk['blocks'] as $block ) {
				$fragment_html .= render_block( $block );
			}

			$body_markdown = Markdown_Converter::convert( $fragment_html );
			$anchor        = self::matching_anchor( $level_2_headings[ $index ] ?? null, $chunk['heading'] );

			$sections[] = array(
				'heading'          => $chunk['heading'],
				'anchor'           => $anchor,
				'content_markdown' => self::section_markdown( $chunk['heading'], $body_markdown ),
			);
		}

		return $sections;
	}

	/**
	 * A section's self-contained `content_markdown`: its heading as a "## "
	 * line, then its body. Shared by build_sections_via_dom() and
	 * build_sections_via_blocks().
	 *
	 * The heading's line endings become spaces, as Markdown_Output and
	 * Llms_Index do for a title in their own headings: an ATX heading is a
	 * single line, so a heading of "Setup⏎~~~" ended at the newline and the
	 * `~~~` line after it opened a fence, which a `~~~` line in a code
	 * sample below closed, leaving the rest of that sample's `<script>`
	 * outside any fence (Issue #84). Only this Markdown line changes: the
	 * plain `heading` field keeps the text as it is, which is also what
	 * matching_anchor() compares with Heading_Anchors' own heading text.
	 *
	 * @param string $heading       The section's (decoded) heading text.
	 * @param string $body_markdown The section's body, already converted to Markdown.
	 * @return string
	 */
	private static function section_markdown( string $heading, string $body_markdown ): string {
		$heading_line = '## ' . Markdown_Converter::escape_text( str_replace( array( "\r", "\n" ), ' ', $heading ) );

		return trim( $heading_line . "\n\n" . $body_markdown );
	}

	/**
	 * The post's level-2 headings, restricted to ones Heading_Anchors::extract()
	 * flags as top_level — shared by both build_sections_via_dom() and
	 * build_sections_via_blocks(), which each independently walk only the
	 * post's top-level h2 boundaries and therefore need this same candidate
	 * list to stay positionally aligned with their own chunks. A heading
	 * nested inside a wrapper block (Group/Columns) is invisible to either
	 * walk, so leaving it in this list would shift every later top-level
	 * section's position out of alignment with it — including defeating
	 * matching_anchor()'s own text-agreement check whenever the nested and
	 * top-level headings happen to share identical wording (Codex review).
	 *
	 * @param \WP_Post $post The KB post.
	 * @return array<int, array{id: string, text: string, level: int, top_level: bool}>
	 */
	private function top_level_level_2_headings( \WP_Post $post ): array {
		return array_values(
			array_filter(
				( new Heading_Anchors() )->extract( $post ),
				static function ( array $heading ): bool {
					return 2 === $heading['level'] && ! empty( $heading['top_level'] );
				}
			)
		);
	}

	/**
	 * Resolves one section's anchor from Heading_Anchors::extract()'s
	 * positionally-matched entry, only trusting it when that entry's heading
	 * text actually agrees with this section's own heading text (both
	 * entity-decoded the same way, since extract()'s 'text' is not itself
	 * decoded). build_sections()' own docblock documents why the position
	 * can drift (a wrapper-block-nested h2 shifts Heading_Anchors' recursive
	 * count without shifting this class's top-level-only walk) — without
	 * this check, a drifted position would silently attribute a *different*
	 * heading's anchor to this section instead of just being absent, which
	 * for a citation-generating RAG pipeline is a worse failure than falling
	 * back to a locally derived (if potentially non-matching-the-live-page)
	 * slug.
	 *
	 * @param array<string, mixed>|null $candidate Heading_Anchors::extract() entry at the same position, if any.
	 * @param string                    $heading   This section's own (decoded) heading text.
	 * @return string
	 */
	private static function matching_anchor( ?array $candidate, string $heading ): string {
		if ( null !== $candidate && isset( $candidate['id'], $candidate['text'] ) ) {
			$candidate_text = html_entity_decode( (string) $candidate['text'], ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );

			if ( $candidate_text === $heading ) {
				return (string) $candidate['id'];
			}
		}

		return sanitize_title( $heading );
	}

	/**
	 * A post's saai_category/saai_tag term names, decoded plain text. Empty
	 * for saai_glossary, which neither taxonomy applies to (Taxonomies::OBJECT_TYPES).
	 *
	 * @param \WP_Post $post     The post.
	 * @param string   $taxonomy 'saai_category' or 'saai_tag'.
	 * @return string[]
	 */
	private function term_names( \WP_Post $post, string $taxonomy ): array {
		if ( ! in_array( $post->post_type, array( 'saai_faq', 'saai_kb' ), true ) ) {
			return array();
		}

		$terms = get_the_terms( $post, $taxonomy );

		if ( ! is_array( $terms ) || ! $terms ) {
			return array();
		}

		return array_values(
			array_map(
				static function ( $term ) {
					return html_entity_decode( wp_strip_all_tags( $term->name ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
				},
				$terms
			)
		);
	}

	/**
	 * JSON Schema for the export envelope, exposed via the route's `schema`
	 * callback (OPTIONS discovery).
	 *
	 * @return array<string, mixed>
	 */
	public function item_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'saai-knowledge-export',
			'type'       => 'object',
			'properties' => array(
				'page'        => array( 'type' => 'integer' ),
				'per_page'    => array( 'type' => 'integer' ),
				'total_items' => array( 'type' => 'integer' ),
				'total_pages' => array( 'type' => 'integer' ),
				'next_cursor' => array(
					'description' => __( 'The cursor for the next page, or null on the last one.', 'saai-knowledge' ),
					'type'        => array( 'string', 'null' ),
				),
				'records'     => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'id'               => array( 'type' => 'integer' ),
							'type'             => array( 'type' => 'string' ),
							'title'            => array( 'type' => 'string' ),
							'content_markdown' => array( 'type' => 'string' ),
							'content_plain'    => array( 'type' => 'string' ),
							'categories'       => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
							'tags'             => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
							'url'              => array(
								'type'   => 'string',
								'format' => 'uri',
							),
							'updated_at'       => array(
								'type'   => 'string',
								'format' => 'date-time',
							),
							'sections'         => array(
								'description' => __( 'KB records only: per-h2 chunks.', 'saai-knowledge' ),
								'type'        => 'array',
								'items'       => array(
									'type'       => 'object',
									'properties' => array(
										'heading'          => array( 'type' => 'string' ),
										'anchor'           => array( 'type' => 'string' ),
										'content_markdown' => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * JSON Schema for the deleted route's envelope, exposed via the route's
	 * `schema` callback (OPTIONS discovery).
	 *
	 * @return array<string, mixed>
	 */
	public function deleted_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'saai-knowledge-export-deleted',
			'type'       => 'object',
			'properties' => array(
				'per_page'       => array( 'type' => 'integer' ),
				'next_cursor'    => array(
					'description' => __( 'The cursor for the next page, or null on the last one.', 'saai-knowledge' ),
					'type'        => array( 'string', 'null' ),
				),
				'complete_since' => array(
					'description' => __( 'The list is complete from this date-time (UTC) on. If your modified_after is earlier, do a full sync instead.', 'saai-knowledge' ),
					'type'        => 'string',
					'format'      => 'date-time',
				),
				'deleted'        => array(
					'description' => __( 'Content that is no longer public: trashed, deleted, unpublished, or password-protected.', 'saai-knowledge' ),
					'type'        => 'array',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'id'         => array( 'type' => 'integer' ),
							'type'       => array( 'type' => 'string' ),
							'deleted_at' => array(
								'description' => __( 'When the content stopped being public (UTC).', 'saai-knowledge' ),
								'type'        => 'string',
								'format'      => 'date-time',
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Adds the "RAG Export" admin screen under the SAAI Knowledge settings menu.
	 */
	public function register_menu(): void {
		add_submenu_page(
			Settings::PAGE_SLUG,
			__( 'RAG Export', 'saai-knowledge' ),
			__( 'RAG Export', 'saai-knowledge' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Renders the download screen: two links to handle_download(), each
	 * carrying a nonce.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'RAG Export', 'saai-knowledge' ); ?></h1>
			<p>
				<?php
				printf(
					/* translators: %s: MAX_DOWNLOAD_ITEMS, formatted with thousands separators. */
					esc_html__( 'Download every published FAQ, Knowledge Base, and Glossary entry (up to %s per file) for use in a custom support AI / RAG pipeline.', 'saai-knowledge' ),
					esc_html( number_format_i18n( self::MAX_DOWNLOAD_ITEMS ) )
				);
				?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $this->download_url( 'jsonl' ) ); ?>"><?php esc_html_e( 'Download JSONL', 'saai-knowledge' ); ?></a>
				<a class="button" href="<?php echo esc_url( $this->download_url( 'csv' ) ); ?>"><?php esc_html_e( 'Download CSV', 'saai-knowledge' ); ?></a>
			</p>
			<p class="description">
				<?php
				printf(
					/* translators: 1: REST endpoint path, 2: the name of the paging parameter, 3: the name of the date parameter. */
					esc_html__( 'For incremental sync, or a site with more items than this download covers, use the REST endpoint (%1$s) with the %2$s and %3$s parameters instead.', 'saai-knowledge' ),
					'<code>/wp-json/' . esc_html( self::NAMESPACE_ROUTE . self::ROUTE ) . '</code>',
					'<code>cursor</code>',
					'<code>modified_after</code>'
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Builds one download link's nonced admin-post.php URL.
	 *
	 * @param string $format 'jsonl' or 'csv'.
	 * @return string
	 */
	private function download_url( string $format ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::DOWNLOAD_ACTION,
					'format' => $format,
				),
				admin_url( 'admin-post.php' )
			),
			self::DOWNLOAD_NONCE
		);
	}

	/**
	 * The admin-post.php handler: sends up to MAX_DOWNLOAD_ITEMS published
	 * FAQ/KB/glossary records as a JSONL or CSV file attachment — a site
	 * with more published items than that gets a silently truncated file
	 * unless it notices the `X-SAAI-Export-Truncated` response header (see
	 * below); render_page()'s own copy points such a site at the REST
	 * endpoint's cursor pagination instead (Copilot review: the
	 * docblock previously claimed "every" record unconditionally).
	 *
	 * The file is built in a temporary stream first and sent once it is
	 * complete: a failure on any page is still an error page, not a file
	 * that ends early and looks whole.
	 */
	public function handle_download(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'saai-knowledge' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::DOWNLOAD_NONCE );

		$format = isset( $_GET['format'] ) ? sanitize_key( wp_unslash( $_GET['format'] ) ) : 'jsonl';

		if ( ! in_array( $format, array( 'jsonl', 'csv' ), true ) ) {
			wp_die( esc_html__( 'Unsupported export format.', 'saai-knowledge' ), '', array( 'response' => 400 ) );
		}

		// A site with a few thousand real published items, each carrying a
		// full content_markdown/content_plain (and, for KB, sections) body,
		// can take longer to build than a typical host's default
		// max_execution_time — same rationale WooCommerce's own CSV
		// exporters use for calling this before their own bulk queries.
		// Best-effort: silently no-ops under a hosting restriction
		// (open_basedir/safe mode-like setups, or when disabled entirely).
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_set_time_limit, Squiz.PHP.DiscouragedFunctions.Discouraged
		}

		// Kept in memory up to 2 MB, then in a file in the server's temporary
		// directory that PHP removes itself, however the request ends.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a temporary stream; WP_Filesystem has no equivalent.
		$handle = fopen( 'php://temp', 'w+b' );

		if ( false === $handle ) {
			wp_die( esc_html( self::spool_error()->get_error_message() ), '', array( 'response' => 500 ) );
		}

		$result = $this->spool_download( $handle, $format );

		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 500 ) );
		}

		rewind( $handle );

		// Through an output buffer, the whole file could be in memory again.
		// Dropped rather than sent: whatever another plugin printed is not
		// part of the file. PHP's own compression (zlib.output_compression)
		// stays: it passes the output on in small parts.
		while ( ob_get_level() > 0 ) {
			$buffer = ob_get_status();

			if ( 'zlib output compression' === $buffer['name'] || ! ( $buffer['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE ) ) {
				break;
			}

			ob_end_clean();
		}

		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="saai-knowledge-export-' . gmdate( 'Y-m-d' ) . '.' . $format . '"' );

		// found_posts (spool_download()'s 'total_items') reflects the *true*
		// matching count regardless of the MAX_DOWNLOAD_ITEMS cap applied
		// above — comparing the two here is how a caller that only looks at
		// the downloaded file's own content (with no visibility into how
		// many records actually matched) can detect that it was silently
		// truncated, rather than assuming it received everything (Copilot
		// review).
		if ( $result['total_items'] > self::MAX_DOWNLOAD_ITEMS ) {
			header( 'X-SAAI-Export-Truncated: 1' );
			header( 'X-SAAI-Export-Total-Items: ' . $result['total_items'] );
		}

		if ( 'csv' === $format ) {
			$this->stream_csv( self::spooled_rows( $handle ), $result['extra_columns'] );
		} else {
			$this->stream_jsonl( $handle );
		}

		exit;
	}

	/**
	 * Writes the download's records into a stream, one page of them in memory
	 * at a time (Issue #50): the file's own lines for JSONL, spooled_rows()'
	 * rows for CSV, whose header can't be written before the last record is
	 * known (see `extra_columns`).
	 *
	 * Pages by position in the query's order, as the REST endpoint's cursor
	 * does: with page numbers, a post updated in the meantime would move to
	 * the end and push an unread one onto a page already read. Such a post
	 * comes up again at the end, and is not built and written a second time:
	 * the file has one record per post, and a post whose own rendering
	 * updates it can't keep this going.
	 *
	 * @param resource $handle   Stream to write to.
	 * @param string   $format   'jsonl' or 'csv'.
	 * @param int      $limit    The most records to write.
	 * @param int      $per_page Records to hold in memory at a time.
	 * @return array{total_items: int, extra_columns: array<int, int|string>}|\WP_Error `total_items` is how many posts matched, whatever the limit. `extra_columns` are the CSV columns beyond CSV_BASE_COLUMNS: every other key present on any record, sorted for a stable, deterministic column order regardless of which record a given key first appears on.
	 */
	private function spool_download( $handle, string $format, int $limit = self::MAX_DOWNLOAD_ITEMS, int $per_page = self::MAX_PER_PAGE ) {
		$type_keys     = array_keys( $this->post_types() );
		$position      = null;
		$total_items   = null;
		$written       = array();
		$extra_columns = array();

		do {
			$result = $this->query_records( $type_keys, '', 1, $per_page, $format, $position, '', $written );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			// The first page's: only that one counts every matching post.
			$total_items = $total_items ?? $result['total_items'];

			foreach ( $result['records'] as $index => $record ) {
				if ( count( $written ) >= $limit ) {
					break;
				}

				if ( 'csv' === $format ) {
					$row            = self::csv_row( $record );
					$extra_columns += array_fill_keys( array_keys( array_diff_key( $row, array_flip( self::CSV_BASE_COLUMNS ) ) ), true );

					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- strings only (csv_row()), read back by spooled_rows() in this same request.
					$line = serialize( $row );
					$line = strlen( $line ) . "\n" . $line;
				} else {
					$line = self::jsonl_line( $record );
				}

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the temporary stream handle_download() opened.
				if ( strlen( $line ) !== fwrite( $handle, $line ) ) {
					return self::spool_error();
				}

				$written[ $result['post_ids'][ $index ] ] = true;
			}

			$previous = $position;
			$position = $result['next_position'];

			// Another plugin rewriting the finished SQL can take the position
			// out of it. Every page would then be the same one, and there is
			// no time limit here to end that.
			if ( null !== $previous && null !== $position && array_values( $position ) <= array_values( $previous ) ) {
				return self::query_failed();
			}

			// Not only the records: the posts, meta, and terms of every page
			// would stay in the object cache until the request ends, and the
			// headings of every article in their memo.
			unset( $result, $record );
			Heading_Anchors::forget();

			if ( wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}

			$is_full = count( $written ) >= $limit;
		} while ( null !== $position && ! $is_full );

		$extra_columns = array_keys( $extra_columns );
		sort( $extra_columns );

		return array(
			'total_items'   => (int) $total_items,
			'extra_columns' => $extra_columns,
		);
	}

	/**
	 * Streams the JSONL lines spool_download() wrote to the current output
	 * buffer.
	 *
	 * Not fpassthru(): it can hand over a file as a single string, all of
	 * which an output buffer would then hold.
	 *
	 * @param resource $handle Stream, at its start.
	 */
	private function stream_jsonl( $handle ): void {
		// See maybe_serve_jsonl()'s identical guard.
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/x-ndjson; charset=utf-8' );
		}

		while ( ! feof( $handle ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.file_system_operations_fread -- newline-delimited JSON body, not HTML, from the temporary stream handle_download() opened.
			echo fread( $handle, 65536 );
		}
	}

	/**
	 * Reads back the CSV rows spool_download() wrote, one at a time. Each is
	 * its length on a line of its own, then the row: a cell can have line
	 * breaks in it.
	 *
	 * @param resource $handle Stream, at its start.
	 * @return \Generator<int, array<int|string, string>>
	 */
	private static function spooled_rows( $handle ): \Generator {
		$length = fgets( $handle );

		while ( false !== $length ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- strings only, written by spool_download() in this same request.
			$row = unserialize( (string) stream_get_contents( $handle, (int) $length ), array( 'allowed_classes' => false ) );

			if ( is_array( $row ) ) {
				yield $row;
			}

			$length = fgets( $handle );
		}
	}

	/**
	 * The error for a query whose answer can't be used.
	 *
	 * @return \WP_Error
	 */
	private static function query_failed(): \WP_Error {
		return new \WP_Error( 'saai_export_query_failed', __( 'The content could not be read from the database. Please try again.', 'saai-knowledge' ), array( 'status' => 500 ) );
	}

	/**
	 * The error for a download that can't be written to the temporary stream:
	 * the server's disk is full, or its temporary directory isn't writable.
	 *
	 * @return \WP_Error
	 */
	private static function spool_error(): \WP_Error {
		return new \WP_Error( 'saai_export_spool_failed', __( 'The export file could not be written to the temporary directory of the server. Please check its free space and permissions, and try again.', 'saai-knowledge' ), array( 'status' => 500 ) );
	}

	/**
	 * The CSV column names built directly from every record, in a fixed
	 * order — every other key present on any record becomes an extra
	 * trailing column (see spool_download()).
	 *
	 * @var string[]
	 */
	private const CSV_BASE_COLUMNS = array( 'id', 'type', 'title', 'content_markdown', 'content_plain', 'categories', 'tags', 'url', 'updated_at' );

	/**
	 * One record's CSV cells by column name. Nested base fields
	 * (categories/tags) are flattened to a "; "-joined string; `sections`
	 * (KB only) is omitted entirely — a flat spreadsheet row has no natural
	 * place for a nested chunk list, which is exactly what the JSONL/JSON
	 * formats are for. Any *other* key a `saai_export_record` callback added
	 * (the paid add-on's product ID/SKU/category metadata, per
	 * docs/DESIGN-HOOKS-API.md section 3.4) becomes its own trailing column
	 * instead of being silently dropped — the admin CSV download is
	 * documented as carrying "the same content" as JSON/JSONL, which would
	 * otherwise not hold for that metadata (Codex review).
	 *
	 * @param array<int|string, mixed> $record Record, see build_record().
	 * @return array<int|string, string>
	 */
	private static function csv_row( array $record ): array {
		$row = array(
			'id'               => self::csv_cell_value( $record['id'] ?? '' ),
			'type'             => self::csv_cell_value( $record['type'] ?? '' ),
			'title'            => self::escape_csv_formula( $record['title'] ?? '' ),
			'content_markdown' => self::escape_csv_formula( $record['content_markdown'] ?? '' ),
			'content_plain'    => self::escape_csv_formula( $record['content_plain'] ?? '' ),
			// csv_cell_value() (not a bare implode()): saai_export_record
			// is a public filter, so categories/tags aren't guaranteed to
			// stay an array of plain strings — an implode() over an
			// array containing a nested array/object emits a PHP
			// "Array to string conversion" warning, which under
			// WP_DEBUG + display_errors gets echoed straight into this
			// CSV response, corrupting the download (Copilot review).
			'categories'       => self::escape_csv_formula( self::csv_cell_value( $record['categories'] ?? array() ) ),
			'tags'             => self::escape_csv_formula( self::csv_cell_value( $record['tags'] ?? array() ) ),
			'url'              => self::csv_cell_value( $record['url'] ?? '' ),
			'updated_at'       => self::csv_cell_value( $record['updated_at'] ?? '' ),
		);

		foreach ( $record as $key => $value ) {
			if ( ! in_array( $key, self::CSV_BASE_COLUMNS, true ) && 'sections' !== $key ) {
				$row[ $key ] = self::escape_csv_formula( self::csv_cell_value( $value ) );
			}
		}

		return $row;
	}

	/**
	 * Streams rows as CSV to the current output buffer. Not every row
	 * necessarily has every extra column (e.g. only product-linked FAQs
	 * might get a `product_id`): a missing one is an empty cell.
	 *
	 * @param iterable<array<int|string, string>> $rows          Rows, see csv_row().
	 * @param array<int, int|string>              $extra_columns Columns to add after CSV_BASE_COLUMNS, see spool_download().
	 */
	private function stream_csv( iterable $rows, array $extra_columns ): void {
		// See maybe_serve_jsonl()'s identical guard: false for every real
		// request at this point, only relevant when this method is called
		// directly (e.g. from a test) after some earlier, unrelated output
		// already started the response body.
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/csv; charset=utf-8' );
		}

		// A UTF-8 BOM makes Excel — still the most common CSV consumer, and
		// this plugin's own content is frequently Japanese — detect the
		// encoding instead of mis-rendering multi-byte text as mojibake.
		echo "\xEF\xBB\xBF"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a raw byte-order-mark, not HTML.

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a CSV directly to the browser response body (php://output), not touching the filesystem; WP_Filesystem has no equivalent stream API.
		$handle = fopen( 'php://output', 'w' );

		if ( false === $handle ) {
			return;
		}

		$columns = array_merge( self::CSV_BASE_COLUMNS, $extra_columns );

		// PHP 8.4 deprecates omitting $escape (a future version changes its
		// default from "\" to ""); passing "" explicitly here opts in early
		// to that future default, which also happens to be the behavior
		// most other CSV consumers (Excel, Python's csv module) already
		// assume: a field is escaped solely by doubling its enclosure
		// character (RFC 4180), not by a preceding backslash.
		fputcsv( $handle, $columns, ',', '"', '' );

		foreach ( $rows as $row ) {
			$cells = array();

			foreach ( $columns as $column ) {
				$cells[] = $row[ $column ] ?? '';
			}

			fputcsv( $handle, $cells, ',', '"', '' );
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing the php://output stream opened above, not a filesystem handle.
	}

	/**
	 * Renders one extra (filter-added) field's value as a single CSV cell.
	 * A scalar is used as-is; a flat array of scalars is "; "-joined (same
	 * convention as the built-in categories/tags columns); anything else
	 * (a nested/mixed array, an object) falls back to a JSON-encoded string
	 * rather than risking a PHP "Array to string conversion" or losing the
	 * value's shape entirely.
	 *
	 * @param mixed $value Raw field value.
	 * @return string
	 */
	private static function csv_cell_value( $value ): string {
		if ( is_scalar( $value ) || $value instanceof \Stringable ) {
			return (string) $value;
		}

		if ( is_array( $value ) && array_filter( $value, 'is_scalar' ) === $value ) {
			return implode( '; ', array_map( 'strval', $value ) );
		}

		if ( is_array( $value ) ) {
			$json = wp_json_encode( $value );

			return is_string( $json ) ? $json : '';
		}

		return '';
	}

	/**
	 * Neutralizes CSV/DDE formula injection (CWE-1236): title/content/term
	 * names are arbitrary editable strings, and a value starting with `=`,
	 * `+`, `-`, or `@` (or a leading tab/CR) is read as a formula by
	 * Excel/Google Sheets/LibreOffice once this file is opened, regardless
	 * of fputcsv()'s own quoting (which only protects the CSV *syntax*, not
	 * how a spreadsheet app interprets a cell's content). Prefixing a single
	 * quote is the standard mitigation (OWASP CSV Injection cheat sheet):
	 * every affected app renders the cell as literal text instead.
	 *
	 * Deliberately untyped: `saai_export_record` is a public filter, so a
	 * third-party callback could replace `title`/`content_markdown`/etc.
	 * with a non-scalar value (an array, say) — a strict `string` parameter
	 * here would throw a TypeError on that input and fatal the entire CSV
	 * download rather than just that one field, same class of risk this
	 * plugin's other public-filter consumers (e.g. Llms_Index::is_valid_index_item())
	 * already guard against.
	 *
	 * @param mixed $value Raw field value.
	 * @return string
	 */
	private static function escape_csv_formula( $value ): string {
		$value = is_scalar( $value ) ? (string) $value : '';

		// A leading LF ("\n") needs the same guard as tab/CR: nothing in
		// core (sanitize_post_field(), title_save_pre, etc.) strips a
		// newline from a title/content field saved via the REST API, and a
		// spreadsheet app can still read a formula starting after a leading
		// LF as a trigger (Codex review).
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r", "\n" ), true ) ) {
			return "'" . $value;
		}

		return $value;
	}
}
