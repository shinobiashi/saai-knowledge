<?php
/**
 * A cached value that differs by language, cleared for every language at once.
 *
 * @package SAAI\Knowledge
 */

namespace SAAI\Knowledge;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps one transient per locale for a list built from the site's content
 * (Llms_Index, Glossary_Index, Sidebar_Tree).
 *
 * A multilingual plugin (WPML, Polylang) filters get_locale(), and with it
 * the queries, titles, and permalinks those lists are built from, to the
 * language of the current request. One site-wide transient would hand the
 * list of whichever language was requested first to every other language
 * until it expires (Issue #134).
 *
 * The transients of the other languages can't be listed, so flush() doesn't
 * delete anything: it replaces a generation kept in an option, and an entry
 * is only used while the generation saved with it is still the current one.
 * The generation is part of the value rather than of the key so that a flush
 * leaves no unreachable rows behind: the next build overwrites the entry.
 */
final class Locale_Cache {

	/**
	 * Transient key prefix; the locale's hash follows it.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Name of the option that holds the current generation. Listed in
	 * uninstall.php, which runs without this class.
	 *
	 * @var string
	 */
	private string $generation_option;

	/**
	 * How long an entry is kept, in seconds.
	 *
	 * @var int
	 */
	private int $ttl;

	/**
	 * Sets up the cache of one list.
	 *
	 * @param string $name Unique name, used for the transient and option names.
	 * @param int    $ttl  How long an entry is kept, in seconds.
	 */
	public function __construct( string $name, int $ttl ) {
		$this->prefix            = $name . '_cache_';
		$this->generation_option = $name . '_generation';
		$this->ttl               = $ttl;
	}

	/**
	 * Returns the current locale's value, building and saving it on a miss.
	 *
	 * The generation is read before building: when a post is saved while the
	 * list is being built, the entry carries the generation from before that
	 * save and the next call builds it again.
	 *
	 * REST and admin requests neither read nor write the cache. The editor's
	 * block previews come from there, and they don't say which language they
	 * are for: Polylang then doesn't filter the queries, while get_locale()
	 * still returns the site's default, so the preview's list of every
	 * language would be saved as the default language's and shown to visitors.
	 *
	 * @param callable $build Builds the value. Called without arguments.
	 * @return mixed
	 */
	public function remember( callable $build ) {
		if ( is_admin() || wp_is_rest_endpoint() ) {
			return $build();
		}

		$key        = $this->prefix . md5( get_locale() );
		$generation = $this->generation();
		$cached     = get_transient( $key );

		if ( is_array( $cached ) && array_key_exists( 'value', $cached ) && ( $cached['generation'] ?? null ) === $generation ) {
			return $cached['value'];
		}

		$value = $build();

		set_transient(
			$key,
			array(
				'generation' => $generation,
				'value'      => $value,
			),
			$this->ttl
		);

		return $value;
	}

	/**
	 * Makes the entries of every locale stale.
	 *
	 * A unique value rather than a counter: two posts saved at the same time
	 * could both read the same number and write the same next one, and a list
	 * built between the two writes would still count as current after the
	 * second.
	 */
	public function flush(): void {
		update_option( $this->generation_option, wp_generate_uuid4(), false );
	}

	/**
	 * The current generation; empty until the first flush().
	 *
	 * @return string
	 */
	private function generation(): string {
		$generation = get_option( $this->generation_option, '' );

		return is_string( $generation ) ? $generation : '';
	}
}
