<?php
/**
 * Tests for the Post_Context helper.
 *
 * @package SAAI\Knowledge
 */

use SAAI\Knowledge\Post_Context;

/**
 * Class Test_Post_Context.
 */
class Test_Post_Context extends WP_UnitTestCase {

	/**
	 * The postdata globals and a value for each that setup_postdata() would
	 * not produce, so that only an exact restore passes.
	 *
	 * @var array<string, mixed>
	 */
	private const SENTINELS = array(
		'id'           => 'sentinel id',
		'authordata'   => 'sentinel author',
		'currentday'   => 'sentinel day',
		'currentmonth' => 'sentinel month',
		'page'         => 71,
		'pages'        => array( 'sentinel page' ),
		'multipage'    => 72,
		'more'         => 73,
		'numpages'     => 74,
	);

	/**
	 * Puts the sentinels in place. WP_UnitTestCase::tear_down() resets them.
	 */
	private function set_sentinels(): void {
		foreach ( self::SENTINELS as $name => $value ) {
			$GLOBALS[ $name ] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- test state.
		}
	}

	/**
	 * The current values of the postdata globals.
	 *
	 * @return array<string, mixed>
	 */
	private function postdata(): array {
		return array_intersect_key( $GLOBALS, self::SENTINELS );
	}

	/**
	 * The callback sees the post through every way of asking for it, and its
	 * result is returned.
	 */
	public function test_run_makes_the_post_current() {
		$post = self::factory()->post->create_and_get( array( 'post_content' => 'one<!--nextpage-->two' ) );

		$seen = Post_Context::run(
			$post,
			static fn() => array( get_the_ID(), get_post()->ID, $GLOBALS['id'], $GLOBALS['numpages'] )
		);

		$this->assertSame( array( $post->ID, $post->ID, $post->ID, 2 ), $seen );
	}

	/**
	 * The previous post and postdata come back exactly, whether or not there
	 * was a previous post.
	 */
	public function test_run_restores_the_previous_state() {
		$post     = self::factory()->post->create_and_get();
		$previous = self::factory()->post->create_and_get();

		foreach ( array( null, $previous ) as $before ) {
			$GLOBALS['post'] = $before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test state.
			$this->set_sentinels();

			Post_Context::run( $post, '__return_true' );

			$this->assertSame( $before, $GLOBALS['post'] );
			$this->assertEquals( self::SENTINELS, $this->postdata() );
		}
	}

	/**
	 * `the_post` runs again for the previous post, which is what plugins that
	 * keep their own state from it need (WooCommerce's $product).
	 */
	public function test_run_sets_the_previous_post_up_again() {
		$post     = self::factory()->post->create_and_get();
		$previous = self::factory()->post->create_and_get();
		$seen     = array();

		$GLOBALS['post'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test state.

		add_action(
			'the_post',
			static function ( $current ) use ( &$seen ) {
				$seen[] = $current->ID;
			}
		);

		Post_Context::run( $post, '__return_true' );

		$this->assertSame( array( $post->ID, $previous->ID ), $seen );
	}

	/**
	 * The previous state comes back when the callback throws, and when a
	 * `the_post` callback does, for this post or for the previous one.
	 */
	public function test_run_restores_the_previous_state_after_an_exception() {
		$post     = self::factory()->post->create_and_get();
		$previous = self::factory()->post->create_and_get();
		$fail_on  = 0;
		$fail     = static function () {
			throw new RuntimeException( 'failed' );
		};

		add_action(
			'the_post',
			static function ( $current ) use ( &$fail_on, $fail ) {
				if ( $current->ID === $fail_on ) {
					$fail();
				}
			}
		);

		foreach ( array( 'callback', 'setup', 'restore' ) as $case ) {
			$GLOBALS['post'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- test state.
			$fail_on         = array(
				'callback' => 0,
				'setup'    => $post->ID,
				'restore'  => $previous->ID,
			)[ $case ];
			$this->set_sentinels();

			$caught = null;

			try {
				Post_Context::run( $post, 'callback' === $case ? $fail : '__return_true' );
			} catch ( RuntimeException $exception ) {
				$caught = $exception;
			}

			$this->assertNotNull( $caught, $case );
			$this->assertSame( $previous, $GLOBALS['post'], $case );
			$this->assertEquals( self::SENTINELS, $this->postdata(), $case );
		}
	}
}
