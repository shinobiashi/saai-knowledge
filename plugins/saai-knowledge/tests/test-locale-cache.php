<?php
/**
 * Tests for the Locale_Cache helper and the three lists that use it.
 *
 * @package SAAI\Knowledge
 */

use SAAI\Knowledge\Glossary_Index;
use SAAI\Knowledge\Llms_Index;
use SAAI\Knowledge\Locale_Cache;
use SAAI\Knowledge\Sidebar_Tree;

/**
 * Class Test_Locale_Cache.
 */
class Test_Locale_Cache extends WP_UnitTestCase {

	/**
	 * The locale the `locale` filter returns.
	 *
	 * @var string
	 */
	private $locale = 'en_US';

	/**
	 * Lets each test switch the locale the way a multilingual plugin does.
	 */
	public function set_up() {
		parent::set_up();

		$this->locale = 'en_US';

		add_filter(
			'locale',
			function () {
				return $this->locale;
			}
		);
	}

	/**
	 * Each locale has its own value, and the second call for a locale is
	 * served from the cache.
	 */
	public function test_remember_keeps_one_value_per_locale() {
		$cache  = new Locale_Cache( 'saai_test_list', HOUR_IN_SECONDS );
		$builds = array();
		$build  = function () use ( &$builds ) {
			$builds[] = get_locale();

			return 'list for ' . get_locale();
		};

		$this->assertSame( 'list for en_US', $cache->remember( $build ) );
		$this->locale = 'ja';
		$this->assertSame( 'list for ja', $cache->remember( $build ) );
		$this->assertSame( 'list for ja', $cache->remember( $build ) );
		$this->locale = 'en_US';
		$this->assertSame( 'list for en_US', $cache->remember( $build ) );

		$this->assertSame( array( 'en_US', 'ja' ), $builds );
	}

	/**
	 * An empty value is a cached value, not a miss.
	 */
	public function test_remember_caches_an_empty_value() {
		$cache  = new Locale_Cache( 'saai_test_list', HOUR_IN_SECONDS );
		$builds = 0;
		$build  = static function () use ( &$builds ) {
			++$builds;

			return array();
		};

		$cache->remember( $build );

		$this->assertSame( array(), $cache->remember( $build ) );
		$this->assertSame( 1, $builds );
	}

	/**
	 * A flush() while the value is being built (a post saved by another
	 * request) must not be lost: the value may be from before that save.
	 */
	public function test_flush_during_a_build_makes_the_result_stale() {
		$cache = new Locale_Cache( 'saai_test_list', HOUR_IN_SECONDS );

		$cache->remember(
			static function () use ( $cache ) {
				$cache->flush();

				return 'old';
			}
		);

		$this->assertSame(
			'new',
			$cache->remember(
				static function () {
					return 'new';
				}
			)
		);
	}

	/**
	 * A REST or admin request (the editor's block preview) has no language of
	 * its own, so what it builds must not reach the front end, and it doesn't
	 * get a visitor's list either.
	 */
	public function test_rest_and_admin_requests_leave_the_cache_alone() {
		$cache   = new Locale_Cache( 'saai_test_list', HOUR_IN_SECONDS );
		$preview = static fn() => 'every language';
		$front   = static fn() => 'one language';

		foreach ( array( 'rest', 'admin' ) as $context ) {
			$cache->flush();

			$in_context = static function () use ( $cache, $preview, $context ) {
				if ( 'admin' === $context ) {
					set_current_screen( 'edit-post' );
				} else {
					add_filter( 'wp_is_rest_endpoint', '__return_true' );
				}

				try {
					return $cache->remember( $preview );
				} finally {
					remove_filter( 'wp_is_rest_endpoint', '__return_true' );
					unset( $GLOBALS['current_screen'] );
				}
			};

			$this->assertSame( 'every language', $in_context(), "$context, nothing cached" );
			$this->assertSame( 'one language', $cache->remember( $front ), "front end after $context" );
			$this->assertSame( 'every language', $in_context(), "$context, front end cached" );
			$this->assertSame( 'one language', $cache->remember( $preview ), "front end still cached after $context" );
		}
	}

	/**
	 * Two caches don't share values or generations.
	 */
	public function test_caches_are_independent() {
		$first  = new Locale_Cache( 'saai_test_first', HOUR_IN_SECONDS );
		$second = new Locale_Cache( 'saai_test_second', HOUR_IN_SECONDS );
		$one    = static fn() => 'one';
		$two    = static fn() => 'two';

		$first->remember( $one );
		$second->remember( $two );
		$first->flush();

		$this->assertSame( 'two', $first->remember( $two ) );
		$this->assertSame( 'two', $second->remember( $one ) );
	}

	/**
	 * The three lists: name, how to read the cached list as text, the post
	 * type it lists, the slug setting its URLs come from, and its option.
	 *
	 * @return array<string, array{0: callable, 1: string, 2: string, 3: string}>
	 */
	public function data_lists(): array {
		return array(
			'llms.txt'       => array( static fn() => ( new Llms_Index() )->build_index_cached(), 'saai_kb', 'slug_kb', 'saai_llms_index_generation' ),
			'glossary index' => array( static fn() => (string) wp_json_encode( ( new Glossary_Index() )->grouped_items() ), 'saai_glossary', 'slug_glossary', 'saai_glossary_index_generation' ),
			'KB sidebar'     => array( static fn() => (string) wp_json_encode( ( new Sidebar_Tree() )->build() ), 'saai_kb', 'slug_kb', 'saai_kb_sidebar_tree_generation' ),
		);
	}

	/**
	 * Creates a published post that all three lists can show.
	 *
	 * @param string $post_type Post type.
	 * @param string $title     Post title.
	 * @return int Post ID.
	 */
	private function create_listed_post( string $post_type, string $title ): int {
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => $post_type,
				'post_title'  => $title,
				'post_status' => 'publish',
			)
		);

		if ( 'saai_kb' === $post_type ) {
			wp_set_object_terms( $post_id, array( self::factory()->term->create( array( 'taxonomy' => 'saai_category' ) ) ), 'saai_category' );
		}

		return $post_id;
	}

	/**
	 * A list built in one language is not served in another (Issue #134).
	 *
	 * @dataProvider data_lists
	 *
	 * @param callable $read      Reads the cached list as text.
	 * @param string   $post_type Post type the list shows.
	 */
	public function test_lists_do_not_leak_between_locales( callable $read, string $post_type ) {
		$this->create_listed_post( $post_type, 'Listed' );

		// Stands in for a multilingual plugin's translated titles.
		add_filter(
			'the_title',
			static function ( $title ) {
				return $title . ' in ' . get_locale();
			}
		);

		$this->assertStringContainsString( 'Listed in en', $read() );

		$this->locale = 'ja';
		$list         = $read();

		$this->assertStringContainsString( 'Listed in ja', $list );
		$this->assertStringNotContainsString( 'Listed in en', $list );
	}

	/**
	 * Saving, trashing, and deleting a post, and changing a slug, make the
	 * list stale in every language, not just in the one of that request.
	 * The hooks are those of the instances Plugin::boot() registered.
	 *
	 * @dataProvider data_lists
	 *
	 * @param callable $read      Reads the cached list as text.
	 * @param string   $post_type Post type the list shows.
	 * @param string   $slug_key  Settings key of the slug in the list's URLs.
	 */
	public function test_changes_make_the_lists_stale_in_every_locale( callable $read, string $post_type, string $slug_key ) {
		$renamed = $this->create_listed_post( $post_type, 'Before' );
		$trashed = $this->create_listed_post( $post_type, 'Trashed' );
		$deleted = $this->create_listed_post( $post_type, 'Deleted' );

		$changes = array(
			'save'   => static fn() => wp_update_post(
				array(
					'ID'         => $renamed,
					'post_title' => 'After',
				)
			),
			'trash'  => static fn() => wp_trash_post( $trashed ),
			'delete' => static fn() => wp_delete_post( $deleted, true ),
		);
		$gone    = array(
			'save'   => 'Before',
			'trash'  => 'Trashed',
			'delete' => 'Deleted',
		);

		foreach ( $changes as $name => $change ) {
			foreach ( array( 'en_US', 'ja' ) as $locale ) {
				$this->locale = $locale;
				$this->assertStringContainsString( $gone[ $name ], $read(), "setup: $name in $locale" );
			}

			$this->locale = 'en_US';
			$change();

			foreach ( array( 'en_US', 'ja' ) as $locale ) {
				$this->locale = $locale;
				$this->assertStringNotContainsString( $gone[ $name ], $read(), "$name in $locale" );
			}
		}

		// Both the first save of the settings (add_option()) and a later one.
		delete_option( 'saai_knowledge_settings' );

		foreach ( array( 'first', 'second' ) as $slug ) {
			$builds = $this->builds_per_locale( $read );
			$this->assertSame( array( 0, 0 ), $builds, "setup: warm before the $slug slug" );

			$this->locale = 'en_US';
			update_option( 'saai_knowledge_settings', array( $slug_key => $slug ) );

			$this->assertSame( array( 1, 1 ), $this->builds_per_locale( $read ), "the $slug slug" );
		}
	}

	/**
	 * Reads the list in both locales and reports which reads built it anew.
	 *
	 * @param callable $read Reads the cached list as text.
	 * @return int[] 1 for each locale whose list was built, 0 when it came from the cache.
	 */
	private function builds_per_locale( callable $read ): array {
		$builds = array();

		foreach ( array( 'en_US', 'ja' ) as $locale ) {
			$this->locale = $locale;
			$queries      = 0;
			$count        = static function () use ( &$queries ) {
				++$queries;
			};

			add_action( 'pre_get_posts', $count );
			$read();
			remove_action( 'pre_get_posts', $count );

			$builds[] = $queries > 0 ? 1 : 0;
		}

		return $builds;
	}

	/**
	 * A post the list doesn't show leaves it alone when it is trashed or
	 * deleted: each flush writes an option.
	 *
	 * @dataProvider data_lists
	 *
	 * @param callable $read              Reads the cached list as text.
	 * @param string   $post_type         Post type the list shows.
	 * @param string   $slug_key          Settings key of the slug in the list's URLs.
	 * @param string   $generation_option Option that a flush rewrites.
	 */
	public function test_removing_other_posts_does_not_flush( callable $read, string $post_type, string $slug_key, string $generation_option ) {
		$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->create_listed_post( $post_type, 'Listed' );

		$generation = get_option( $generation_option );
		$this->assertNotEmpty( $generation, 'setup: saving a listed post flushes' );

		wp_trash_post( $page_id );
		wp_delete_post( $page_id, true );

		$this->assertSame( $generation, get_option( $generation_option ) );
	}
}
