<?php
/**
 * The export log: which posts left or entered the RAG export, and when.
 *
 * @package SAAI\Knowledge
 */

namespace SAAI\Knowledge;

defined( 'ABSPATH' ) || exit;

/**
 * Records, one row per post in its own table, the last time a post left the
 * RAG export (trashed, deleted, unpublished, password-protected) or entered
 * it (published), so an incremental sync can be told about both — see
 * docs/DESIGN.md section 7.4.
 *
 * Without it a post that is no longer public just stops appearing in
 * `GET /saai-knowledge/v1/export`, which a client can't tell from "nothing
 * changed" (Issue #52), and a scheduled post never appears at all: core
 * publishes it without touching post_modified_gmt, the column
 * `modified_after` compares with.
 */
final class Export_Log {

	/**
	 * The table name, without the site's prefix. uninstall.php, which runs
	 * without this class, repeats it.
	 *
	 * @var string
	 */
	public const TABLE = 'saai_export_log';

	/**
	 * The event of a post that left the export.
	 *
	 * @var string
	 */
	public const EVENT_REMOVED = 'removed';

	/**
	 * The event of a post that entered the export.
	 *
	 * @var string
	 */
	public const EVENT_PUBLISHED = 'published';

	/**
	 * How long a row is kept. A client that syncs less often than this has
	 * to start over with a full sync, which complete_since() tells it.
	 *
	 * @var int
	 */
	public const RETENTION_DAYS = 90;

	/**
	 * Option holding the installed schema version, or "retry:<timestamp>"
	 * after a failed install. Autoloaded: maybe_install() reads it on every
	 * request.
	 *
	 * @var string
	 */
	public const SCHEMA_OPTION = 'saai_export_log_schema';

	/**
	 * Option holding the UTC date-time the log has been complete since: the
	 * last time it started (see install()). Absent while the log is stopped
	 * (see stop()). Autoloaded: is_ready() reads it on every request.
	 *
	 * @var string
	 */
	public const SINCE_OPTION = 'saai_export_log_since';

	/**
	 * The post types the export covers — the same three as Export::post_types().
	 *
	 * @var string[]
	 */
	public const POST_TYPES = array( 'saai_faq', 'saai_kb', 'saai_glossary' );

	/**
	 * The current schema version. Raise it together with schema().
	 *
	 * @var int
	 */
	private const SCHEMA_VERSION = 1;

	/**
	 * The earliest DATETIME MySQL accepts: "no lower bound" for the
	 * conditions of removed().
	 *
	 * @var string
	 */
	private const EARLIEST = '1000-01-01 00:00:00';

	/**
	 * When this instance last deleted the expired rows, as a Unix timestamp.
	 *
	 * @var int
	 */
	private $purged_at = 0;

	/**
	 * Hooks the install check and the three post events into WordPress.
	 * Not limited to the admin: a REST `force=true` delete, WP-CLI, and the
	 * cron jobs that publish scheduled posts and empty the trash all change
	 * what the export returns.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'maybe_install' ) );
		add_action( 'post_updated', array( $this, 'handle_post_updated' ), 10, 3 );
		add_action( 'transition_post_status', array( $this, 'handle_status_transition' ), 10, 3 );
		add_action( 'deleted_post', array( $this, 'handle_post_deleted' ), 10, 2 );
	}

	/**
	 * The table name with the current site's prefix.
	 *
	 * @return string
	 */
	public static function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Whether the export returns this post: one of its three types,
	 * published, and not password-protected. The same conditions as
	 * Export::query_records() (`post_status => 'publish'`,
	 * `has_password => false`).
	 *
	 * @param \WP_Post $post The post.
	 * @return bool
	 */
	public static function is_exportable( \WP_Post $post ): bool {
		return self::is_exported( (string) $post->post_type, (string) $post->post_status, (string) $post->post_password );
	}

	/**
	 * The conditions of is_exportable(), for a post that is not a WP_Post:
	 * record() reads the three columns from the table.
	 *
	 * @param string $post_type     The post's type.
	 * @param string $post_status   The post's status.
	 * @param string $post_password The post's password.
	 * @return bool
	 */
	private static function is_exported( string $post_type, string $post_status, string $post_password ): bool {
		return in_array( $post_type, self::POST_TYPES, true )
			&& 'publish' === $post_status
			&& '' === $post_password;
	}

	/**
	 * Whether the log is running: the table is installed, as far as this
	 * site knows, and the log has a start.
	 *
	 * @return bool
	 */
	public function is_ready(): bool {
		return (string) self::SCHEMA_VERSION === (string) get_option( self::SCHEMA_OPTION )
			&& self::is_datetime( get_option( self::SINCE_OPTION ) );
	}

	/**
	 * Installs the table when this site doesn't have the current schema
	 * yet. Runs on `init` rather than only on activation: an update through
	 * WordPress.org never runs the activation hook, and neither does a site
	 * added to a network the plugin is already active on.
	 *
	 * A failed install (a database user that may not create tables) is
	 * tried again an hour later, not on every request. A change in that
	 * hour is not recorded and stops the log (record()), so the install
	 * that succeeds starts it over.
	 */
	public function maybe_install(): void {
		if ( $this->is_ready() ) {
			return;
		}

		$state = get_option( self::SCHEMA_OPTION );

		if ( is_string( $state ) && str_starts_with( $state, 'retry:' ) && time() < (int) substr( $state, 6 ) ) {
			return;
		}

		if ( ! $this->install() ) {
			update_option( self::SCHEMA_OPTION, 'retry:' . ( time() + HOUR_IN_SECONDS ), true );
		}
	}

	/**
	 * Creates or updates the table and records since when the log is
	 * complete.
	 *
	 * The log starts over, from now, whenever changes may have gone
	 * unrecorded before: the table didn't exist, the plugin was inactive
	 * ($restart, from the activation hook), or the log was stopped — see
	 * stop() — because a row was not written. An install that fails on a
	 * table that is there doesn't stop the log by itself: if nothing changes
	 * until one succeeds, the log is still complete.
	 *
	 * Starting over also empties the table. A row from before can be wrong
	 * — a post trashed, then published again unrecorded, still has its
	 * `removed` row, and the list would go on telling clients to delete a
	 * post that is public — and no client needs one: whoever asks that far
	 * back is told to do a full sync.
	 *
	 * @param bool $restart Whether the log starts over from now.
	 * @return bool Whether the table is installed and, if it had to, the log has started over.
	 */
	public function install( bool $restart = false ): bool {
		// A table that is not there has no history, whatever the options say.
		$starts_over = $restart || ! $this->table_exists();

		if ( $starts_over ) {
			// Before the table is touched: an install that ends after this
			// — a restart that fails there, a table created by a request
			// that is then cut short — is finished by the next one. With
			// the old start kept, that one would find a table that exists
			// and a start that looks fine, and go on from a log that has
			// no rows for the time in between.
			$this->stop();
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( $this->schema() );

		// dbDelta() reports nothing on failure.
		if ( ! $this->table_exists() ) {
			return false;
		}

		// $starts_over again, although the start should be gone by now:
		// stop() cannot tell when its own query failed (delete_option()
		// takes that for "no such option"). It is tried once more, before
		// the rows are touched, and the new start below overwrites the old
		// one.
		if ( $starts_over || ! self::is_datetime( get_option( self::SINCE_OPTION ) ) ) {
			$this->stop();

			if ( ! $this->delete_rows() ) {
				return false;
			}

			update_option( self::SINCE_OPTION, gmdate( 'Y-m-d H:i:s' ), true );
		}

		update_option( self::SCHEMA_OPTION, (string) self::SCHEMA_VERSION, true );

		return true;
	}

	/**
	 * The table's definition, in the layout dbDelta() expects (one column
	 * per line, two spaces after PRIMARY KEY).
	 *
	 * One row per post: only the last event matters to a client, and a post
	 * published again takes its own row out of the removed ones. The key
	 * serves both readers: removed(), and Export's "published since"
	 * condition.
	 *
	 * @return string
	 */
	private function schema(): string {
		global $wpdb;

		$table   = self::table_name();
		$collate = $wpdb->get_charset_collate();

		return "CREATE TABLE {$table} (
			post_id bigint(20) unsigned NOT NULL,
			post_type varchar(20) NOT NULL,
			event varchar(10) NOT NULL,
			changed_gmt datetime NOT NULL,
			PRIMARY KEY  (post_id),
			KEY event_changed (event,changed_gmt,post_id)
		) {$collate};";
	}

	/**
	 * Deletes every row. DELETE, not TRUNCATE: that one commits the
	 * transaction it runs in.
	 *
	 * @return bool Whether the rows are gone.
	 */
	private function delete_rows(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; its rows are never cached.
		return false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table_name() ) );
	}

	/**
	 * Whether the table is really there. DESCRIBE, not SHOW TABLES: it also
	 * sees a temporary table, which is what the test suite turns every
	 * CREATE TABLE into.
	 *
	 * @return bool
	 */
	private function table_exists(): bool {
		global $wpdb;

		// A missing table is an expected answer here, not an error to report.
		$suppressed = $wpdb->suppress_errors( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; asked once per install, never cached.
		$columns = $wpdb->get_results( $wpdb->prepare( 'DESCRIBE %i', self::table_name() ) );

		$wpdb->suppress_errors( $suppressed );

		return ! empty( $columns );
	}

	/**
	 * Stops the log, by taking its start away: nothing is written or listed
	 * until the next request installs it again, and that install starts it
	 * over. For whenever a change was, or may be, not recorded.
	 *
	 * The log runs only while it has a start. Were the start kept, a time
	 * without recording — the hour before a failed install is tried again,
	 * the rest of a long-running process — would end up inside a log that
	 * says it is complete.
	 */
	private function stop(): void {
		delete_option( self::SINCE_OPTION );
	}

	/**
	 * After a query on the table failed: stops the log when the table is
	 * gone. A site moved without its custom tables keeps both options, and
	 * this is what has the next request create the table. A table that is
	 * still there had a passing failure, and a failed read lost nothing:
	 * the log stays as it is.
	 */
	public function check_table(): void {
		if ( ! $this->table_exists() ) {
			$this->stop();
		}
	}

	/**
	 * `post_updated`: every wp_update_post(), including the one in
	 * wp_trash_post(). Comparing the post before and after catches whatever
	 * takes it out of the export — a status change, a password, a change of
	 * type — and only when it was in it: a draft moved to the trash was
	 * never public, and this log is.
	 *
	 * @param mixed $post_id     Post ID.
	 * @param mixed $post_after  The post after the update.
	 * @param mixed $post_before The post before the update.
	 */
	public function handle_post_updated( $post_id, $post_after = null, $post_before = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- $post_id kept to match the post_updated hook signature.
		if ( ! $post_after instanceof \WP_Post || ! $post_before instanceof \WP_Post ) {
			return;
		}

		$was = self::is_exportable( $post_before );
		$is  = self::is_exportable( $post_after );

		if ( $was === $is ) {
			return;
		}

		if ( $is ) {
			$this->record( (int) $post_after->ID, $post_after->post_type, self::EVENT_PUBLISHED );
			return;
		}

		// The type the client knew the post under, also when the type changed.
		$this->record( (int) $post_before->ID, $post_before->post_type, self::EVENT_REMOVED );
	}

	/**
	 * `transition_post_status`: the two ways into the export that
	 * `post_updated` doesn't see — a post created as published, and
	 * wp_publish_post(), which is how core publishes a scheduled post. That
	 * one changes post_status alone, so post_modified_gmt stays at the time
	 * the post was scheduled.
	 *
	 * @param mixed $new_status The new status.
	 * @param mixed $old_status The old status.
	 * @param mixed $post       The post.
	 */
	public function handle_status_transition( $new_status, $old_status = null, $post = null ): void {
		if ( 'publish' !== $new_status || 'publish' === $old_status || ! $post instanceof \WP_Post ) {
			return;
		}

		if ( self::is_exportable( $post ) ) {
			$this->record( (int) $post->ID, $post->post_type, self::EVENT_PUBLISHED );
		}
	}

	/**
	 * `deleted_post`: wp_delete_post() on a post that was still in the
	 * export, which never goes through wp_trash_post() (REST `force=true`,
	 * `wp post delete --force`). A post deleted from the trash keeps the row
	 * it got when it was trashed.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    The deleted post.
	 */
	public function handle_post_deleted( $post_id, $post = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- $post_id kept to match the deleted_post hook signature.
		if ( $post instanceof \WP_Post && self::is_exportable( $post ) ) {
			$this->record( (int) $post->ID, $post->post_type, self::EVENT_REMOVED );
		}
	}

	/**
	 * Writes a post's row, replacing the one it had.
	 *
	 * The hook that calls this says that the post went in or out, and under
	 * which type. Which of the two is written is read from the post as it
	 * is stored at this moment: hooks run some time after the write they
	 * are about, and another request may have changed the post since. Its
	 * row is then the newer one, and the event this hook brings would turn
	 * it back — a public post listed as removed, or a withdrawn one never
	 * listed. The read is from the table: the object cache holds this
	 * process's own copy of the post.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type The post's type, as the hook knows it.
	 * @param string $event     EVENT_REMOVED or EVENT_PUBLISHED, as the hook knows it.
	 */
	private function record( int $post_id, string $post_type, string $event ): void {
		if ( ! $this->is_ready() ) {
			// Not recorded. The start is usually gone already, but not in a
			// process that began before another request started the log
			// again: stop() asks the database, not this process's cache.
			$this->stop();

			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the stored post is the point: get_post() answers from this process's cache.
		$stored = $wpdb->get_row( $wpdb->prepare( "SELECT post_type, post_status, post_password FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );

		if ( is_object( $stored ) && self::is_exported( (string) $stored->post_type, (string) $stored->post_status, (string) $stored->post_password ) ) {
			$event     = self::EVENT_PUBLISHED;
			$post_type = (string) $stored->post_type;
		} elseif ( '' === $wpdb->last_error ) {
			// Stored and not in the export, or deleted. The type stays the
			// one the hook gave: the one the client knew the post under.
			$event = self::EVENT_REMOVED;
		}

		// A read that failed leaves the hook's own event: the change is
		// still recorded, so the log goes on.

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; its rows are never cached, so a write has nothing to invalidate.
		$written = $wpdb->replace(
			self::table_name(),
			array(
				'post_id'     => $post_id,
				'post_type'   => $post_type,
				'event'       => $event,
				'changed_gmt' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%s', '%s', '%s' )
		);

		if ( false === $written ) {
			// This change is lost, so the log is not complete any more: the
			// next install() begins a new, empty one, and clients do a full
			// sync.
			$this->stop();

			return;
		}

		$this->purge_expired();
	}

	/**
	 * Deletes the rows older than RETENTION_DAYS, once per instance — per
	 * request, that is, and once an hour in a long-running process: moving a
	 * thousand posts to the trash in one request writes a thousand rows.
	 * Done while writing, the only time the table grows, so the plugin needs
	 * no cron job for it.
	 */
	private function purge_expired(): void {
		if ( time() - $this->purged_at < HOUR_IN_SECONDS ) {
			return;
		}

		$this->purged_at = time();

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE changed_gmt < %s', self::table_name(), self::retention_start() ) );
	}

	/**
	 * The posts that left the export, oldest first.
	 *
	 * The query is the same for every request: an absent cursor becomes the
	 * earliest date, and the list of types is padded to its full length with
	 * a type it already contains. The lower bound is the later of the one
	 * asked for and the start of the retention.
	 *
	 * @param string[] $post_types Post types to include, from POST_TYPES. Empty means no rows.
	 * @param string   $after_gmt  UTC "Y-m-d H:i:s" lower bound, inclusive, or '' for none.
	 * @param array    $cursor     Position to continue after, or null to start from the first row.
	 * @param int      $limit      The most rows to return.
	 * @phpstan-param array{modified_gmt: string, id: int}|null $cursor
	 * @return array<int, array{id: int, post_type: string, changed_gmt: string}>|\WP_Error
	 */
	public function removed( array $post_types, string $after_gmt, ?array $cursor, int $limit ) {
		$unavailable = new \WP_Error( 'saai_export_log_unavailable', __( 'The list of removed content could not be read from the database. Please try again.', 'saai-knowledge' ), array( 'status' => 500 ) );

		if ( ! $this->is_ready() ) {
			return $unavailable;
		}

		$post_types = array_values( array_intersect( self::POST_TYPES, $post_types ) );

		if ( ! $post_types ) {
			return array();
		}

		// Never further back than the retention, whatever was asked for: the
		// expired rows are deleted when a row is written, and a site that
		// publishes and withdraws nothing for months writes none. They would
		// stay on this public route for as long.
		$post_types = array_pad( $post_types, count( self::POST_TYPES ), $post_types[0] );
		$after_gmt  = max( $after_gmt, self::retention_start() );
		$cursor_gmt = null === $cursor ? self::EARLIEST : $cursor['modified_gmt'];
		$cursor_id  = null === $cursor ? 0 : $cursor['id'];

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a sync has to read what is there now.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT post_id, post_type, changed_gmt FROM %i
				WHERE event = %s AND post_type IN ( %s, %s, %s ) AND changed_gmt >= %s
				AND ( changed_gmt > %s OR ( changed_gmt = %s AND post_id > %d ) )
				ORDER BY changed_gmt ASC, post_id ASC
				LIMIT %d',
				self::table_name(),
				self::EVENT_REMOVED,
				$post_types[0],
				$post_types[1],
				$post_types[2],
				$after_gmt,
				$cursor_gmt,
				$cursor_gmt,
				$cursor_id,
				max( 1, $limit )
			)
		);

		// An empty list would read as "nothing was removed".
		if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
			$this->check_table();

			return $unavailable;
		}

		return array_map(
			static function ( $row ): array {
				return array(
					'id'          => (int) $row->post_id,
					'post_type'   => (string) $row->post_type,
					'changed_gmt' => (string) $row->changed_gmt,
				);
			},
			$rows
		);
	}

	/**
	 * Whether a post of the given types entered the export at or after a
	 * time, going by the rows alone. The export asks at the end of a sync by
	 * cursor, to know whether to go on with what entered while it ran; a row
	 * whose post it then doesn't return costs one empty page.
	 *
	 * @param string[] $post_types Post types to look for, from POST_TYPES.
	 * @param string   $since_gmt  UTC "Y-m-d H:i:s", inclusive.
	 * @return bool|null False while the log is not running. Null when the rows could not be read.
	 */
	public function entered_since( array $post_types, string $since_gmt ): ?bool {
		$post_types = array_values( array_intersect( self::POST_TYPES, $post_types ) );

		if ( ! $post_types || ! $this->is_ready() ) {
			return false;
		}

		$post_types = array_pad( $post_types, count( self::POST_TYPES ), $post_types[0] );

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table; a sync has to read what is there now.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT post_id FROM %i WHERE event = %s AND post_type IN ( %s, %s, %s ) AND changed_gmt >= %s LIMIT 1',
				self::table_name(),
				self::EVENT_PUBLISHED,
				$post_types[0],
				$post_types[1],
				$post_types[2],
				$since_gmt
			)
		);

		// "Nothing entered" would end the sync.
		if ( '' !== (string) $wpdb->last_error ) {
			$this->check_table();

			return null;
		}

		return null !== $found;
	}

	/**
	 * The UTC date-time ("Y-m-d H:i:s") this log is complete from: every
	 * post that left or entered the export at or after it has its row.
	 * Before it, rows may never have been written (the plugin was inactive,
	 * or older than this table) or have expired, so a client whose
	 * `modified_after` is earlier has to do a full sync.
	 *
	 * Now, when there is no usable start (the log is stopped): that sends
	 * every client to a full sync, the safe side.
	 *
	 * @return string
	 */
	public function complete_since(): string {
		$since = get_option( self::SINCE_OPTION );

		if ( ! self::is_datetime( $since ) ) {
			return gmdate( 'Y-m-d H:i:s' );
		}

		return max( $since, self::retention_start() );
	}

	/**
	 * The UTC date-time before which rows are expired.
	 *
	 * @return string
	 */
	private static function retention_start(): string {
		return gmdate( 'Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS );
	}

	/**
	 * Whether a stored value is a "Y-m-d H:i:s" date-time.
	 *
	 * @param mixed $value The value.
	 * @return bool
	 * @phpstan-assert-if-true string $value
	 */
	private static function is_datetime( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $value );
	}
}
