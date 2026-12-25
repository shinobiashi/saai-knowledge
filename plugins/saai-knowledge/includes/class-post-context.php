<?php
/**
 * Runs code with a given post as the current post.
 *
 * @package SAAI\Knowledge
 */

namespace SAAI\Knowledge;

defined( 'ABSPATH' ) || exit;

/**
 * Makes a post the current one outside the Loop, and puts the previous state
 * back afterwards.
 */
final class Post_Context {

	/**
	 * The globals WP_Query::setup_postdata() changes besides $post. Same
	 * list as Faq_List::POSTDATA_GLOBALS.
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
	 * Calls $callback while $post is the current post, and returns its
	 * result.
	 *
	 * Passing a post to a template function such as get_the_excerpt() doesn't
	 * make it the current one, but the callbacks that run inside (a
	 * membership plugin's the_content filter, say) commonly ask for it with
	 * get_the_ID() or an argument-less get_post(). setup_postdata() alone
	 * isn't enough either: it doesn't assign $GLOBALS['post'].
	 *
	 * The previous state comes back even when a callback throws. The previous
	 * post is also set up again rather than only assigned, because plugins
	 * keep state of their own from `the_post`: WooCommerce drops
	 * $GLOBALS['product'] for a post that isn't a product. A REST request
	 * dispatched while a page is rendering would leave that page without its
	 * product otherwise. See Faq_List::render_answer_uncached(), where this
	 * comes from (Issue #68).
	 *
	 * @template T
	 *
	 * @param \WP_Post      $post     The post to make current.
	 * @param callable(): T $callback Called without arguments.
	 * @return T The callback's result.
	 */
	public static function run( \WP_Post $post, callable $callback ) {
		$previous_post    = $GLOBALS['post'] ?? null;
		$previous_globals = array();

		foreach ( self::POSTDATA_GLOBALS as $var ) {
			$previous_globals[ $var ] = $GLOBALS[ $var ] ?? null;
		}

		try {
			$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- deliberately making this post the current one for the callback; restored in the finally block.
			setup_postdata( $post );

			return $callback();
		} finally {
			$GLOBALS['post'] = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restoring the exact value saved above.

			// The inner finally puts the postdata back to its exact previous
			// values even when a `the_post` callback throws.
			try {
				if ( $previous_post instanceof \WP_Post ) {
					setup_postdata( $previous_post );
				}
			} finally {
				foreach ( $previous_globals as $var => $value ) {
					$GLOBALS[ $var ] = $value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- restoring the exact values of WordPress's own postdata globals saved above.
				}
			}
		}
	}
}
