<?php
/**
 * Adds the "Linked Products" panel to the block editor sidebar.
 *
 * @package SAAI\KnowledgeWoo
 */

namespace SAAI\KnowledgeWoo;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues the PluginDocumentSettingPanel script on FAQ, knowledge base, and
 * glossary edit screens (docs/DESIGN.md section 6.1, content side).
 */
final class Content_Editor {

	/**
	 * Script handle.
	 *
	 * @var string
	 */
	public const HANDLE = 'saai-knowledge-woo-linked-products-panel';

	/**
	 * Statuses the panel names next to a linked product. Published ones go
	 * without.
	 *
	 * @var string[]
	 */
	private const NAMED_STATUSES = array( 'draft', 'pending', 'future', 'private' );

	/**
	 * Hooks the editor asset registration into WordPress.
	 */
	public function register(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_panel_script' ) );
	}

	/**
	 * Enqueues the panel script only while editing linkable content.
	 */
	public function enqueue_panel_script(): void {
		$screen = get_current_screen();

		if ( ! $screen || ! in_array( $screen->post_type, Post_Meta::POST_TYPES, true ) ) {
			return;
		}

		$asset_file = SAAI_KNOWLEDGE_WOO_DIR . 'assets/js/linked-products-panel.asset.php';
		// wp-edit-post is declared because the script falls back to
		// wp.editPost.PluginDocumentSettingPanel when wp.editor does not
		// expose it; without the dependency that fallback could never load and
		// the panel would silently not render. Matches the free plugin's
		// Glossary_Editor (Copilot review).
		$dependencies = array( 'wp-components', 'wp-compose', 'wp-core-data', 'wp-data', 'wp-edit-post', 'wp-editor', 'wp-element', 'wp-html-entities', 'wp-i18n', 'wp-plugins' );
		$version      = SAAI_KNOWLEDGE_WOO_VERSION;

		// The script is hand-written rather than bundled today (the add-on has
		// no build step until the product blocks land in M5-3). Reading an
		// asset file when one exists keeps this call site unchanged once
		// wp-scripts starts generating one, matching the free plugin's
		// Glossary_Editor.
		if ( file_exists( $asset_file ) ) {
			$asset        = require $asset_file;
			$dependencies = $asset['dependencies'];
			$version      = $asset['version'];
		}

		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/js/linked-products-panel.js', SAAI_KNOWLEDGE_WOO_DIR . 'saai-knowledge-for-woocommerce.php' ),
			$dependencies,
			$version,
			true
		);

		// JSON_HEX_TAG: the labels are translations, printed inside a <script>.
		wp_add_inline_script(
			self::HANDLE,
			'window.saaiKnowledgeWooLinkedProducts = ' . wp_json_encode( $this->script_config(), JSON_HEX_TAG ) . ';',
			'before'
		);

		wp_set_script_translations( self::HANDLE, 'saai-knowledge-for-woocommerce' );

		// Deliberately not $version: once a build generates the asset file,
		// that variable becomes the JS bundle's hash, which would not change
		// when only this stylesheet is edited.
		wp_enqueue_style(
			self::HANDLE,
			plugins_url( 'assets/css/linked-products-panel.css', SAAI_KNOWLEDGE_WOO_DIR . 'saai-knowledge-for-woocommerce.php' ),
			array( 'wp-components' ),
			SAAI_KNOWLEDGE_WOO_VERSION
		);
	}

	/**
	 * What the panel script needs to know from the server.
	 *
	 * @return array{canQueryUnpublishedProducts: bool, statusLabels: array<string, string>}
	 */
	private function script_config(): array {
		$labels = array();

		foreach ( self::NAMED_STATUSES as $status ) {
			$object = get_post_status_object( $status );

			if ( null !== $object ) {
				$labels[ $status ] = (string) $object->label;
			}
		}

		return array(
			'canQueryUnpublishedProducts' => $this->can_query_unpublished_products(),
			'statusLabels'                => $labels,
		);
	}

	/**
	 * Whether core's /wp/v2/product accepts a status other than `publish`
	 * from the current user.
	 *
	 * The capability WP_REST_Posts_Controller::sanitize_post_statuses() asks
	 * for. Without it core answers 400 to the whole request rather than
	 * leaving the unpublished products out, so the panel has to know before
	 * it asks. Products the user can't read are still left out by core.
	 */
	private function can_query_unpublished_products(): bool {
		$post_type = get_post_type_object( Link_Resolver::PRODUCT_POST_TYPE );

		return null !== $post_type && current_user_can( $post_type->cap->edit_posts );
	}
}
