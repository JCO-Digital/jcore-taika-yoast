<?php
/**
 * Registers the add-on's abilities through Taika's registrar.
 *
 * @package Jcore\TaikaYoast
 */

namespace Jcore\TaikaYoast;

use Jcore\Taika\Registrar;
use Jcore\Taika\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Declares get-seo, update-seo and publish-seo.
 *
 * Ability names and schemas are a public contract with the gateway: add
 * fields and bump the schema version, never rename or remove one.
 */
final class Abilities {

	/**
	 * Module slug, and the namespace of the ability IDs.
	 */
	public const MODULE = 'jcore-taika-yoast';

	/**
	 * Registers the abilities. Hooked to `jcore_taika_register`.
	 *
	 * The module is always reported, so the gateway can tell the add-on is
	 * installed; its abilities only while Yoast SEO is active. Requires Plugins
	 * keeps Yoast active in normal use; this check covers a site that bypasses
	 * it, such as a must-use or Composer-loaded setup.
	 *
	 * The last argument is the gateway tool. Its description is what the
	 * gateway's clients read, so it names tools and stays untranslated.
	 *
	 * @param Registrar $registrar Taika's registrar.
	 *
	 * @return void
	 */
	public static function register( Registrar $registrar ): void {
		$module = $registrar->module( self::MODULE, JCORE_TAIKA_YOAST_VERSION );

		if ( ! Seo::yoast_active() ) {
			return;
		}

		$module->ability(
			'get-seo',
			array(
				'label'               => __( 'Get SEO settings', 'jcore-taika-yoast' ),
				'description'         => __( 'Returns the Yoast SEO settings of a post or page: SEO title, meta description, focus keyphrase, robots, canonical URL, social previews and primary terms, the templates used when they are empty, what visitors and search engines get, the analysis scores, and a version token for update-seo and publish-seo.', 'jcore-taika-yoast' ),
				'input_schema'        => Schema::object( array( 'id' => Schema::id() ), array( 'id' ) ),
				'execute_callback'    => array( Seo::class, 'get_seo' ),
				'permission_callback' => array( Seo::class, 'can_edit' ),
			),
			Registrar::READ,
			1,
			array(
				'name'        => 'get_seo',
				'description' => 'Returns the Yoast SEO settings of a post or page: seo (SEO title, meta description, focus keyphrase, robots, canonical, social titles, descriptions and images, primary terms), editable (which of those this user may change here), defaults (the title and description templates used when a field is empty), resolved (the title, description, canonical and robots search engines get, once the post has been saved) and scores (Yoast\'s SEO and readability ratings, as of the last save in the editor). Also a version token: pass it as expected_version to update_seo or publish_seo.',
			)
		);

		$module->ability(
			'update-seo',
			array(
				'label'               => __( 'Update SEO settings', 'jcore-taika-yoast' ),
				'description'         => __( 'Changes Yoast SEO settings on a post or page that is not live yet; only the given settings change. Refuses live posts: use publish-seo for those.', 'jcore-taika-yoast' ),
				'input_schema'        => self::write_schema(),
				'execute_callback'    => array( Seo::class, 'update_seo' ),
				'permission_callback' => array( Seo::class, 'can_edit' ),
			),
			Registrar::WRITE,
			1,
			array(
				'name'        => 'update_seo',
				'description' => 'Changes Yoast SEO settings on a post or page that is not live yet; only the settings given in seo change, and an empty string puts a text setting back to its template. Live posts are refused: use publish_seo for those.',
			)
		);

		$module->ability(
			'publish-seo',
			array(
				'label'               => __( 'Publish SEO settings', 'jcore-taika-yoast' ),
				'description'         => __( 'Changes Yoast SEO settings on a post or page that is already live, so search engines and social shares see the change. Confirm with the user before calling.', 'jcore-taika-yoast' ),
				'input_schema'        => self::write_schema(),
				'execute_callback'    => array( Seo::class, 'publish_seo' ),
				'permission_callback' => array( Seo::class, 'can_publish' ),
			),
			Registrar::DESTRUCTIVE,
			1,
			array(
				'name'        => 'publish_seo',
				'description' => 'Changes Yoast SEO settings on a post or page that is already live, so search engines and social shares see the change. Takes the same seo object as update_seo. Confirm with the user first, and say so plainly before changing noindex, nofollow or canonical, which can take a page out of search results.',
			)
		);
	}

	/**
	 * Input schema shared by the two writing abilities.
	 *
	 * @return array<string, mixed>
	 */
	private static function write_schema(): array {
		$text = static function ( string $description ): array {
			return array(
				'type'        => 'string',
				'description' => $description,
			);
		};

		$image = static function ( string $description ): array {
			return array(
				'type'        => 'integer',
				'minimum'     => 0,
				'description' => $description,
			);
		};

		$seo = Schema::object(
			array(
				'title'               => $text( __( 'SEO title. May use Yoast variables such as %%title%%, %%sep%% and %%sitename%%. Empty uses the post type\'s template.', 'jcore-taika-yoast' ) ),
				'description'         => $text( __( 'Meta description. May use Yoast variables. Empty uses the post type\'s template.', 'jcore-taika-yoast' ) ),
				'focus_keyphrase'     => $text( __( 'The phrase Yoast\'s analysis checks the content against.', 'jcore-taika-yoast' ) ),
				'canonical'           => $text( __( 'Canonical URL. Empty uses the post\'s own address.', 'jcore-taika-yoast' ) ),
				'noindex'             => array(
					'type'        => 'string',
					'enum'        => array( 'default', 'noindex', 'index' ),
					'description' => __( 'Whether search engines may show the post; default follows the post type\'s setting.', 'jcore-taika-yoast' ),
				),
				'nofollow'            => array(
					'type'        => 'boolean',
					'description' => __( 'Ask search engines not to follow the links on the post.', 'jcore-taika-yoast' ),
				),
				'robots_advanced'     => array(
					'type'        => 'array',
					'items'       => array(
						'type' => 'string',
						'enum' => array( 'noimageindex', 'noarchive', 'nosnippet' ),
					),
					'uniqueItems' => true,
					'description' => __( 'Extra robots directives. An empty array removes them.', 'jcore-taika-yoast' ),
				),
				'breadcrumb_title'    => $text( __( 'Title in Yoast breadcrumbs. Empty uses the post title.', 'jcore-taika-yoast' ) ),
				'cornerstone'         => array(
					'type'        => 'boolean',
					'description' => __( 'Mark the post as cornerstone content.', 'jcore-taika-yoast' ),
				),
				'og_title'            => $text( __( 'Title for Facebook and other Open Graph shares. Empty uses the SEO title.', 'jcore-taika-yoast' ) ),
				'og_description'      => $text( __( 'Description for Open Graph shares. Empty uses the meta description.', 'jcore-taika-yoast' ) ),
				'og_image'            => $image( __( 'Attachment ID from upload-media for Open Graph shares, 0 for none (the featured image is used).', 'jcore-taika-yoast' ) ),
				'twitter_title'       => $text( __( 'Title for X (Twitter) shares. Empty uses the Open Graph title.', 'jcore-taika-yoast' ) ),
				'twitter_description' => $text( __( 'Description for X (Twitter) shares. Empty uses the Open Graph description.', 'jcore-taika-yoast' ) ),
				'twitter_image'       => $image( __( 'Attachment ID from upload-media for X (Twitter) shares, 0 for none.', 'jcore-taika-yoast' ) ),
				'primary_terms'       => array(
					'type'                 => 'object',
					'additionalProperties' => array(
						'type'    => 'integer',
						'minimum' => 0,
					),
					'description'          => __( 'Taxonomy name => ID of the term shown as primary, for example {"category": 12}. The post must already have the term; 0 clears it.', 'jcore-taika-yoast' ),
				),
			)
		);

		unset( $seo['default'] );
		$seo['minProperties'] = 1;
		$seo['description']   = __( 'The settings to change. Leave out the ones that stay as they are.', 'jcore-taika-yoast' );

		return Schema::object(
			array(
				'id'               => Schema::id(),
				'expected_version' => array(
					'type'        => 'string',
					'description' => __( 'The version value from get-seo. The write is refused if the post or its SEO settings changed since.', 'jcore-taika-yoast' ),
				),
				'seo'              => $seo,
			),
			array( 'id', 'expected_version', 'seo' )
		);
	}
}
