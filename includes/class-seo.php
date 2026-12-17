<?php
/**
 * Reading and writing Yoast SEO post settings on behalf of Taika.
 *
 * @package Jcore\TaikaYoast
 */

namespace Jcore\TaikaYoast;

use Jcore\Taika\Abilities\Posts;
use Jcore\Taika\Write_Guard;
use WP_Error;
use WP_Post;
use WP_Post_Type;
use WPSEO_Meta;
use WPSEO_Options;
use WPSEO_Primary_Term;
use WPSEO_Utils;
use Yoast\WP\SEO\Memoizers\Meta_Tags_Context_Memoizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Execute and permission callbacks for the SEO abilities, and the SEO
 * details added to describe-site.
 *
 * Values are stored through `WPSEO_Meta`, the same post meta the Yoast
 * metabox writes, so Yoast's own sanitising and default handling applies.
 * Saving the post afterwards lets Yoast rebuild its indexable and primary
 * terms, as it does after an edit in the editor.
 */
final class Seo {

	/**
	 * Settings Taika may change: name => Yoast meta key (without prefix),
	 * value kind and the group that decides whether it is available.
	 *
	 * Groups: general is always available; advanced follows Yoast's "Security:
	 * no advanced or schema settings for authors" option; opengraph and twitter
	 * only exist while those social features are on.
	 */
	private const FIELDS = array(
		'title'               => array( 'title', 'text', 'general' ),
		'description'         => array( 'metadesc', 'text', 'general' ),
		'focus_keyphrase'     => array( 'focuskw', 'text', 'general' ),
		'cornerstone'         => array( 'is_cornerstone', 'bool', 'general' ),
		'canonical'           => array( 'canonical', 'url', 'advanced' ),
		'noindex'             => array( 'meta-robots-noindex', 'noindex', 'advanced' ),
		'nofollow'            => array( 'meta-robots-nofollow', 'bool', 'advanced' ),
		'robots_advanced'     => array( 'meta-robots-adv', 'robots', 'advanced' ),
		'breadcrumb_title'    => array( 'bctitle', 'text', 'advanced' ),
		'og_title'            => array( 'opengraph-title', 'text', 'opengraph' ),
		'og_description'      => array( 'opengraph-description', 'text', 'opengraph' ),
		'og_image'            => array( 'opengraph-image', 'image', 'opengraph' ),
		'twitter_title'       => array( 'twitter-title', 'text', 'twitter' ),
		'twitter_description' => array( 'twitter-description', 'text', 'twitter' ),
		'twitter_image'       => array( 'twitter-image', 'image', 'twitter' ),
	);

	/**
	 * Stored `meta-robots-noindex` values and what they are called here.
	 */
	private const NOINDEX = array(
		'0' => 'default',
		'1' => 'noindex',
		'2' => 'index',
	);

	/**
	 * Directives `meta-robots-adv` accepts.
	 */
	private const ROBOTS_ADVANCED = array( 'noimageindex', 'noarchive', 'nosnippet' );

	/**
	 * Statuses whose content visitors can already see, or will at a set time.
	 */
	private const LIVE_STATUSES = array( 'publish', 'future', 'private' );

	/**
	 * Whether Yoast SEO is active.
	 *
	 * @return bool
	 */
	public static function yoast_active(): bool {
		return defined( 'WPSEO_VERSION' ) && class_exists( WPSEO_Meta::class ) && class_exists( WPSEO_Options::class );
	}

	/**
	 * Adds a post type's Yoast templates to its describe-site entry.
	 *
	 * @param mixed        $description Post type description.
	 * @param WP_Post_Type $type        Post type.
	 *
	 * @return mixed
	 */
	public static function describe_type( mixed $description, WP_Post_Type $type ): mixed {
		if ( ! is_array( $description ) || ! self::yoast_active() ) {
			return $description;
		}

		$description['seo'] = array(
			'enabled'            => self::enabled_for( $type->name ),
			'primary_taxonomies' => self::primary_taxonomies( $type->name ),
		) + self::defaults( $type->name );

		return $description;
	}

	/**
	 * Permission for get-seo and update-seo: may the user edit the post?
	 *
	 * @param mixed $input Ability input.
	 *
	 * @return bool
	 */
	public static function can_edit( mixed $input = null ): bool {
		$post = self::find( $input );

		return null !== $post && current_user_can( 'edit_post', $post->ID );
	}

	/**
	 * Permission for publish-seo: may the user edit and publish the post?
	 *
	 * @param mixed $input Ability input.
	 *
	 * @return bool
	 */
	public static function can_publish( mixed $input = null ): bool {
		$post = self::find( $input );
		if ( null === $post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return false;
		}

		$type = get_post_type_object( $post->post_type );

		return null !== $type && current_user_can( $type->cap->publish_posts );
	}

	/**
	 * Returns the post's SEO settings and a version token.
	 *
	 * @param mixed $input Ability input.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get_seo( mixed $input = null ): array|WP_Error {
		$post = self::find( $input );

		return null === $post ? self::not_found() : self::read( $post );
	}

	/**
	 * Changes SEO settings on a post that is not live yet.
	 *
	 * @param mixed $input Ability input.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update_seo( mixed $input = null ): array|WP_Error {
		$post = self::find( $input );
		if ( null === $post ) {
			return self::not_found();
		}

		if ( in_array( $post->post_status, self::LIVE_STATUSES, true ) ) {
			return new WP_Error(
				'jcore_taika_post_is_live',
				__( 'This post is live. Use publish-seo to change its SEO settings, after confirming with the user.', 'jcore-taika-yoast' ),
				array( 'status' => 409 )
			);
		}

		return self::write( $post, (array) $input );
	}

	/**
	 * Changes SEO settings on a post that is already live.
	 *
	 * @param mixed $input Ability input.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function publish_seo( mixed $input = null ): array|WP_Error {
		$post = self::find( $input );
		if ( null === $post ) {
			return self::not_found();
		}

		if ( ! in_array( $post->post_status, self::LIVE_STATUSES, true ) ) {
			return new WP_Error(
				'jcore_taika_post_not_live',
				__( 'This post is not live yet. Use update-seo to change its SEO settings.', 'jcore-taika-yoast' ),
				array( 'status' => 409 )
			);
		}

		return self::write( $post, (array) $input );
	}

	/**
	 * Validates and saves the given settings, then returns the post's settings.
	 *
	 * Every value is checked before anything is saved, so a bad value leaves
	 * the post as it was.
	 *
	 * @param WP_Post              $post  Post.
	 * @param array<string, mixed> $input Ability input.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private static function write( WP_Post $post, array $input ): array|WP_Error {
		if ( ! self::enabled_for( $post->post_type ) ) {
			return new WP_Error(
				'jcore_taika_yoast_not_enabled',
				__( 'Yoast SEO settings are turned off for this content type on this site.', 'jcore-taika-yoast' ),
				array( 'status' => 409 )
			);
		}

		$lock = Write_Guard::check_lock( $post );
		if ( null !== $lock ) {
			return $lock;
		}

		$current = self::read( $post );
		if ( ! isset( $input['expected_version'] ) || ! is_string( $input['expected_version'] ) || ! hash_equals( $current['version'], $input['expected_version'] ) ) {
			return new WP_Error(
				'jcore_taika_post_changed',
				__( 'The post or its SEO settings changed after they were read. Fetch them again with get-seo, reapply the changes and retry.', 'jcore-taika-yoast' ),
				array( 'status' => 409 )
			);
		}

		$changes = isset( $input['seo'] ) && is_array( $input['seo'] ) ? $input['seo'] : array();
		if ( array() === $changes ) {
			return new WP_Error(
				'jcore_taika_no_seo',
				__( 'Give at least one SEO setting to change.', 'jcore-taika-yoast' ),
				array( 'status' => 400 )
			);
		}

		$meta    = array();
		$primary = array();
		foreach ( $changes as $name => $value ) {
			$name = (string) $name;

			if ( 'primary_terms' === $name ) {
				$checked = self::check_primary_terms( $post, $value );
				if ( is_wp_error( $checked ) ) {
					return $checked;
				}
				$primary = $checked;
				continue;
			}

			if ( ! isset( self::FIELDS[ $name ] ) ) {
				/* translators: %s: setting name. */
				return self::invalid( sprintf( __( 'There is no SEO setting named %s.', 'jcore-taika-yoast' ), $name ) );
			}

			if ( ! self::available( $name ) ) {
				/* translators: %s: setting name. */
				return self::invalid( sprintf( __( '%s cannot be changed on this site, or not by you: get-seo lists the settings you can change under editable.', 'jcore-taika-yoast' ), $name ) );
			}

			$normalized = self::normalize( $name, $value );
			if ( is_wp_error( $normalized ) ) {
				return $normalized;
			}
			$meta += $normalized;
		}

		foreach ( $meta as $key => $value ) {
			WPSEO_Meta::set_value( $key, $value, $post->ID );
		}
		foreach ( $primary as $taxonomy => $term_id ) {
			( new WPSEO_Primary_Term( $taxonomy, $post->ID ) )->set_primary_term( 0 === $term_id ? '' : (string) $term_id );
		}

		// Bumps the modified time, so the post's own version changes too and a
		// stale update-post from someone else is refused. Saving also makes
		// Yoast rebuild the post's indexable and primary terms from the meta.
		wp_update_post( array( 'ID' => $post->ID ) );
		Write_Guard::mark( $post->ID );

		clean_post_cache( $post->ID );
		self::forget_resolved();
		$updated = get_post( $post->ID );

		return $updated instanceof WP_Post ? self::read( $updated ) : self::not_found();
	}

	/**
	 * The post's settings, what they resolve to and a token covering both the
	 * post and its settings.
	 *
	 * @param WP_Post $post Post.
	 *
	 * @return array<string, mixed>
	 */
	private static function read( WP_Post $post ): array {
		$seo = array();
		foreach ( array_keys( self::FIELDS ) as $name ) {
			if ( self::exists( $name ) ) {
				$seo[ $name ] = self::value( $name, $post->ID );
			}
		}

		$taxonomies = self::primary_taxonomies( $post->post_type );
		if ( array() !== $taxonomies ) {
			$seo['primary_terms'] = array();
			foreach ( $taxonomies as $taxonomy ) {
				$term = ( new WPSEO_Primary_Term( $taxonomy, $post->ID ) )->get_primary_term();

				$seo['primary_terms'][ $taxonomy ] = (int) $term;
			}
		}

		$editable = array();
		if ( self::enabled_for( $post->post_type ) ) {
			$editable = array_values( array_filter( array_keys( self::FIELDS ), array( self::class, 'available' ) ) );
			if ( array() !== $taxonomies ) {
				$editable[] = 'primary_terms';
			}
		}

		$result = array(
			'id'       => $post->ID,
			'type'     => $post->post_type,
			'status'   => $post->post_status,
			'version'  => substr( hash( 'sha256', Write_Guard::version( $post ) . (string) wp_json_encode( $seo ) ), 0, 16 ),
			'seo'      => $seo,
			'editable' => $editable,
			'defaults' => self::defaults( $post->post_type ),
			'scores'   => array(
				'seo'         => self::rating( WPSEO_Meta::get_value( 'linkdex', $post->ID ) ),
				'readability' => self::rating( WPSEO_Meta::get_value( 'content_score', $post->ID ) ),
			),
		);

		$resolved = self::resolved( $post->ID );
		if ( null !== $resolved ) {
			$result['resolved'] = $resolved;
		}

		return $result;
	}

	/**
	 * A setting's stored value, in the shape `normalize()` accepts back.
	 *
	 * @param string $name    Setting name.
	 * @param int    $post_id Post ID.
	 *
	 * @return mixed
	 */
	private static function value( string $name, int $post_id ): mixed {
		[ $key, $kind ] = self::FIELDS[ $name ];

		$value = WPSEO_Meta::get_value( 'image' === $kind ? $key . '-id' : $key, $post_id );
		$value = is_scalar( $value ) ? (string) $value : '';

		return match ( $kind ) {
			'bool'    => '1' === $value,
			'image'   => (int) $value,
			'noindex' => self::NOINDEX[ $value ] ?? 'default',
			'robots'  => array_values( array_intersect( array_map( 'trim', explode( ',', $value ) ), self::ROBOTS_ADVANCED ) ),
			default   => $value,
		};
	}

	/**
	 * Checks a value for a setting and returns the meta to store for it.
	 *
	 * @param string $name  Setting name.
	 * @param mixed  $value Value from the assistant.
	 *
	 * @return array<string, string>|WP_Error Meta key (without prefix) => value.
	 */
	private static function normalize( string $name, mixed $value ): array|WP_Error {
		[ $key, $kind ] = self::FIELDS[ $name ];

		switch ( $kind ) {
			case 'text':
				if ( ! is_string( $value ) ) {
					/* translators: %s: setting name. */
					return self::invalid( sprintf( __( '%s takes a string.', 'jcore-taika-yoast' ), $name ) );
				}
				// Meta tags are one line: Yoast's own sanitiser flattens them the same way.
				return array( $key => sanitize_text_field( str_replace( array( "\r", "\n", "\t" ), ' ', $value ) ) );

			case 'url':
				if ( ! is_string( $value ) || ( '' !== $value && false === wp_http_validate_url( $value ) ) ) {
					/* translators: %s: setting name. */
					return self::invalid( sprintf( __( '%s takes a full http or https URL, or an empty string.', 'jcore-taika-yoast' ), $name ) );
				}
				return array( $key => '' === $value ? '' : esc_url_raw( $value ) );

			case 'bool':
				if ( ! is_bool( $value ) ) {
					/* translators: %s: setting name. */
					return self::invalid( sprintf( __( '%s takes true or false.', 'jcore-taika-yoast' ), $name ) );
				}
				return array( $key => $value ? '1' : '0' );

			case 'noindex':
				$stored = is_string( $value ) ? array_search( $value, self::NOINDEX, true ) : false;
				if ( false === $stored ) {
					/* translators: %s: setting name. */
					return self::invalid( sprintf( __( '%s takes default, noindex or index.', 'jcore-taika-yoast' ), $name ) );
				}
				return array( $key => (string) $stored );

			case 'robots':
				if ( ! is_array( $value ) || array() !== array_diff( $value, self::ROBOTS_ADVANCED ) ) {
					/* translators: 1: setting name, 2: allowed values. */
					return self::invalid( sprintf( __( '%1$s takes an array of %2$s.', 'jcore-taika-yoast' ), $name, implode( ', ', self::ROBOTS_ADVANCED ) ) );
				}
				// Stored in Yoast's own order, so the version token doesn't change with the order given.
				return array( $key => implode( ',', array_values( array_intersect( self::ROBOTS_ADVANCED, $value ) ) ) );

			case 'image':
				$id = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
				if ( 0 === $id ) {
					return array(
						$key         => '',
						$key . '-id' => '',
					);
				}
				if ( false === $id || ! wp_attachment_is_image( $id ) || ! current_user_can( 'read_post', $id ) ) {
					/* translators: %s: setting name. */
					return self::invalid( sprintf( __( '%s takes the ID of an image from upload-media, or 0 for none.', 'jcore-taika-yoast' ), $name ) );
				}
				return array(
					$key         => (string) wp_get_attachment_url( $id ),
					$key . '-id' => (string) $id,
				);
		}

		/* translators: %s: setting name. */
		return self::invalid( sprintf( __( 'There is no SEO setting named %s.', 'jcore-taika-yoast' ), $name ) );
	}

	/**
	 * Checks primary terms: each taxonomy must offer one and the post must
	 * already have the term.
	 *
	 * @param WP_Post $post  Post.
	 * @param mixed   $value Taxonomy => term ID.
	 *
	 * @return array<string, int>|WP_Error
	 */
	private static function check_primary_terms( WP_Post $post, mixed $value ): array|WP_Error {
		$taxonomies = self::primary_taxonomies( $post->post_type );

		if ( ! is_array( $value ) || array() === $value ) {
			return self::invalid( __( 'primary_terms takes an object of taxonomy name => term ID.', 'jcore-taika-yoast' ) );
		}

		$checked = array();
		foreach ( $value as $taxonomy => $term ) {
			$taxonomy = (string) $taxonomy;
			if ( ! in_array( $taxonomy, $taxonomies, true ) ) {
				return self::invalid(
					array() === $taxonomies
						? __( 'This content type has no taxonomy with a primary term.', 'jcore-taika-yoast' )
						/* translators: 1: taxonomy name, 2: comma-separated taxonomy names. */
						: sprintf( __( '%1$s has no primary term here. Taxonomies with one: %2$s.', 'jcore-taika-yoast' ), $taxonomy, implode( ', ', $taxonomies ) )
				);
			}

			// Read abilities' digit strings reach writes too when a client sends them.
			$id = filter_var( $term, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
			if ( false === $id || ( 0 !== $id && ! has_term( $id, $taxonomy, $post ) ) ) {
				return self::invalid(
					/* translators: %s: taxonomy name. */
					sprintf( __( 'The primary %s must be one of the terms the post already has, or 0 for none. Add the term with update-post first.', 'jcore-taika-yoast' ), $taxonomy )
				);
			}

			$checked[ $taxonomy ] = $id;
		}

		return $checked;
	}

	/**
	 * What search engines get for the post, as Yoast resolves it from the
	 * settings and templates. Null until Yoast has indexed the post.
	 *
	 * @param int $post_id Post ID.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function resolved( int $post_id ): ?array {
		if ( ! function_exists( 'YoastSEO' ) ) {
			return null;
		}

		try {
			$meta = YoastSEO()->meta->for_post( $post_id );
			if ( false === $meta ) {
				return null;
			}

			$robots = $meta->robots;

			return array(
				'title'       => (string) $meta->title,
				'description' => (string) $meta->description,
				'canonical'   => (string) $meta->canonical,
				'robots'      => is_array( $robots ) ? array_values( array_filter( array_map( 'strval', $robots ) ) ) : array(),
			);
		} catch ( \Throwable $error ) {
			// Yoast's surfaces throw on half-built indexables; the stored settings still stand.
			return null;
		}
	}

	/**
	 * Drops what Yoast memoized while resolving the post earlier in this
	 * request, so the write's response shows the new title and robots rather
	 * than those from the version check.
	 *
	 * @return void
	 */
	private static function forget_resolved(): void {
		if ( ! function_exists( 'YoastSEO' ) || ! class_exists( Meta_Tags_Context_Memoizer::class ) ) {
			return;
		}

		try {
			YoastSEO()->classes->get( Meta_Tags_Context_Memoizer::class )->clear();
		} catch ( \Throwable $error ) {
			// Only the response's resolved values are stale; the next read is right.
			return;
		}
	}

	/**
	 * The templates and robots default a post type falls back to.
	 *
	 * @param string $post_type Post type.
	 *
	 * @return array<string, mixed>
	 */
	private static function defaults( string $post_type ): array {
		return array(
			'title_template'       => (string) WPSEO_Options::get( 'title-' . $post_type, '' ),
			'description_template' => (string) WPSEO_Options::get( 'metadesc-' . $post_type, '' ),
			'noindex_by_default'   => (bool) WPSEO_Options::get( 'noindex-' . $post_type, false ),
		);
	}

	/**
	 * A Yoast score as the rating the editor shows.
	 *
	 * Yoast scores in the editor and stores the result on save, so this is as
	 * of the last save there and not updated by Taika's writes.
	 *
	 * @param mixed $score Stored score, 0-100.
	 *
	 * @return array<string, mixed>
	 */
	private static function rating( mixed $score ): array {
		$score = is_numeric( $score ) ? (int) $score : 0;

		return array(
			'score'  => $score,
			'rating' => match ( true ) {
				$score >= 71 => 'good',
				$score >= 41 => 'ok',
				$score >= 1  => 'bad',
				default      => 'not analysed',
			},
		);
	}

	/**
	 * Whether Yoast keeps this setting on this site at all.
	 *
	 * @param string $name Setting name.
	 *
	 * @return bool
	 */
	private static function exists( string $name ): bool {
		$group = self::FIELDS[ $name ][2];

		if ( 'opengraph' === $group || 'twitter' === $group ) {
			// WPSEO_Meta only registers the social fields while the feature is on.
			return isset( WPSEO_Meta::$fields_index[ WPSEO_Meta::$meta_prefix . self::FIELDS[ $name ][0] ] );
		}

		return true;
	}

	/**
	 * Whether the current user may change this setting on this site.
	 *
	 * @param string $name Setting name.
	 *
	 * @return bool
	 */
	private static function available( string $name ): bool {
		if ( ! self::exists( $name ) ) {
			return false;
		}

		// The same gate as the advanced tab of the Yoast metabox. Like Yoast's
		// WPSEO_Capability_Utils, managing Yoast's options implies the
		// capability, which is how administrators have it.
		if ( 'advanced' === self::FIELDS[ $name ][2] ) {
			return ! WPSEO_Options::get( 'disableadvanced_meta', true )
				|| current_user_can( 'wpseo_edit_advanced_metadata' )
				|| current_user_can( 'wpseo_manage_options' );
		}

		return true;
	}

	/**
	 * Whether the Yoast metabox is on for the post type.
	 *
	 * @param string $post_type Post type.
	 *
	 * @return bool
	 */
	private static function enabled_for( string $post_type ): bool {
		if ( ! class_exists( WPSEO_Utils::class ) || ! method_exists( WPSEO_Utils::class, 'is_metabox_active' ) ) {
			return true;
		}

		return (bool) WPSEO_Utils::is_metabox_active( $post_type, 'post_type' );
	}

	/**
	 * Taxonomies of the post type for which Yoast offers a primary term.
	 *
	 * Mirrors Yoast's Primary_Term_Helper: hierarchical taxonomies, through
	 * Yoast's own filter.
	 *
	 * @param string $post_type Post type.
	 *
	 * @return string[]
	 */
	private static function primary_taxonomies( string $post_type ): array {
		$all          = get_object_taxonomies( $post_type, 'objects' );
		$hierarchical = array_filter( $all, static fn( $taxonomy ): bool => (bool) $taxonomy->hierarchical );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Yoast's filter, applied as Yoast applies it.
		$taxonomies = (array) apply_filters( 'wpseo_primary_term_taxonomies', $hierarchical, $post_type, $all );

		$names = array();
		foreach ( $taxonomies as $taxonomy ) {
			if ( is_object( $taxonomy ) && isset( $taxonomy->name ) ) {
				$names[] = (string) $taxonomy->name;
			}
		}

		return $names;
	}

	/**
	 * Finds the post named by `id`, limited to the post types Taika works on.
	 *
	 * @param mixed $input Ability input.
	 *
	 * @return WP_Post|null
	 */
	private static function find( mixed $input ): ?WP_Post {
		if ( ! is_array( $input ) || ! isset( $input['id'] ) ) {
			return null;
		}

		// Read abilities are called with GET, so the ID can arrive as "42".
		$id = filter_var( $input['id'], FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		if ( false === $id ) {
			return null;
		}

		$post = get_post( $id );

		return $post instanceof WP_Post && in_array( $post->post_type, Posts::post_types(), true ) ? $post : null;
	}

	/**
	 * The error for a post that doesn't exist or isn't one Taika works on.
	 *
	 * @return WP_Error
	 */
	private static function not_found(): WP_Error {
		return new WP_Error(
			'jcore_taika_post_not_found',
			__( 'No post with that ID that you can edit here.', 'jcore-taika-yoast' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * A 400 error for a value the setting doesn't take.
	 *
	 * @param string $message Translated message.
	 *
	 * @return WP_Error
	 */
	private static function invalid( string $message ): WP_Error {
		return new WP_Error( 'jcore_taika_invalid_seo', $message, array( 'status' => 400 ) );
	}
}
