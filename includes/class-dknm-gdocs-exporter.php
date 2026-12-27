<?php
/**
 * Turns a post into the HTML that Drive converts into a Google Doc.
 *
 * Layout: title, a details table (URL, dates, author, categories, tags, SEO
 * meta, featured image…), the featured image, the rendered post content, and
 * a list of every image URL with its alt text. Formatting is best-effort;
 * the goal is that everything about the post is in the Doc and readable.
 *
 * The output must be deterministic for unchanged posts, because its hash is
 * what decides whether a Doc needs re-uploading. That is why class/id/style
 * and data-* attributes are stripped (block supports generate per-request
 * counter IDs) and nothing time-of-sync goes into the HTML.
 *
 * @package DK_Post_Sync_For_Google_Docs
 */

defined( 'ABSPATH' ) || exit;

// DOMDocument properties are camelCase.
// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

/**
 * Post to HTML exporter.
 */
final class DKNM_GDOCS_Exporter {

	const MAX_IMG_WIDTH = 600;

	/**
	 * Builds the Doc name, description and HTML for a post.
	 *
	 * @param WP_Post $post Post.
	 * @return array{name:string,description:string,html:string}
	 */
	public static function build( WP_Post $post ): array {
		$title = trim( wp_specialchars_decode( $post->post_title, ENT_QUOTES ) );
		$name  = '' !== $title ? $title : '(no title) #' . $post->ID;
		$url   = get_permalink( $post );

		$images = array();

		// Featured image.
		$featured_html = '';
		$thumb_id      = (int) get_post_thumbnail_id( $post );
		$featured_url  = '';
		$featured_alt  = '';
		if ( $thumb_id ) {
			$src          = wp_get_attachment_image_src( $thumb_id, 'large' );
			$featured_url = (string) wp_get_attachment_url( $thumb_id );
			$featured_alt = (string) get_post_meta( $thumb_id, '_wp_attachment_image_alt', true );
			if ( $featured_url ) {
				$images[ $featured_url ] = $featured_alt;
				$w                       = $src ? (int) $src[1] : 0;
				$h                       = $src ? (int) $src[2] : 0;
				[ $w, $h ]               = self::fit( $w, $h );
				$featured_html           = '<p><img src="' . esc_url( $src ? $src[0] : $featured_url ) . '" alt="' . esc_attr( $featured_alt ) . '"'
					. ( $w ? ' width="' . $w . '"' : '' ) . ( $h ? ' height="' . $h . '"' : '' ) . '></p>';
			}
		}

		[ $content, $content_images ] = self::clean( self::render_content( $post ) );
		$images                      += $content_images;

		[ $header_html, $header_images ] = self::header_block( $post );
		$images                          = $header_images + $images;

		$rows = array(
			'Title'              => esc_html( $name ),
			'URL'                => '<a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a>',
			'WordPress Post ID'  => (string) $post->ID,
			'Slug'               => esc_html( $post->post_name ),
			'Status'             => esc_html( $post->post_status ),
			'Published'          => esc_html( get_post_time( 'Y-m-d H:i T', false, $post ) ),
			'Last Modified'      => esc_html( get_post_modified_time( 'Y-m-d H:i T', false, $post ) ),
			'Author'             => esc_html( get_the_author_meta( 'display_name', (int) $post->post_author ) ),
			'Categories'         => esc_html( self::terms( $post, 'category' ) ),
			'Tags'               => esc_html( self::terms( $post, 'post_tag' ) ),
			'Excerpt'            => esc_html( self::excerpt( $post ) ),
			'SEO Title'          => esc_html( self::seo( $post, 'title' ) ),
			'Meta Description'   => esc_html( self::seo( $post, 'description' ) ),
			'Focus Keyword'      => esc_html( self::seo( $post, 'keyword' ) ),
			'Canonical URL'      => esc_html( self::seo( $post, 'canonical' ) ),
			'Featured Image'     => $featured_url ? '<a href="' . esc_url( $featured_url ) . '">' . esc_html( $featured_url ) . '</a>' : '',
			'Featured Image Alt' => esc_html( $featured_alt ),
			'Word Count'         => (string) str_word_count( wp_strip_all_tags( $content ) ),
		);

		$table = '<table border="1" cellpadding="4" cellspacing="0">';
		foreach ( $rows as $label => $value ) {
			$table .= '<tr><td><b>' . esc_html( $label ) . '</b></td><td>' . ( '' === $value ? '—' : $value ) . '</td></tr>';
		}
		$table .= '</table>';

		$list = '';
		foreach ( $images as $src => $alt ) {
			$list .= '<li><a href="' . esc_url( $src ) . '">' . esc_html( $src ) . '</a>' . ( '' !== $alt ? ' — alt: ' . esc_html( $alt ) : ' — (no alt text)' ) . '</li>';
		}

		$html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . esc_html( $name ) . '</title></head><body>'
			. $header_html
			. '<h1>' . esc_html( $name ) . '</h1>'
			. '<h2>Post Details</h2>' . $table
			. ( $featured_html ? '<h2>Featured Image</h2>' . $featured_html : '' )
			. '<h2>Post Content</h2>' . $content
			. '<h2>Images in This Post</h2>' . ( $list ? '<ol>' . $list . '</ol>' : '<p>None.</p>' )
			. '</body></html>';

		return array(
			'name'        => $name,
			'description' => $url . ' — ' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . ' post #' . $post->ID,
			'html'        => $html,
		);
	}

	/**
	 * Optional HTML header from settings, with placeholders replaced and
	 * cleaned the same way as post content. Empty when no header is set.
	 *
	 * @param WP_Post $post Post.
	 * @return array{0:string,1:array<string,string>} HTML and images.
	 */
	private static function header_block( WP_Post $post ) {
		$raw = DKNM_GDOCS_Settings::doc_header();
		if ( '' === trim( $raw ) ) {
			return array( '', array() );
		}
		$replaced = str_replace(
			array( '{post_title}', '{permalink}', '{date}' ),
			array(
				esc_html( trim( wp_specialchars_decode( $post->post_title, ENT_QUOTES ) ) ),
				esc_url( (string) get_permalink( $post ) ),
				esc_html( (string) get_the_date( (string) get_option( 'date_format' ), $post ) ),
			),
			$raw
		);
		return self::clean( $replaced );
	}

	/**
	 * Renders post content the way the site does, without letting it echo or fatal.
	 *
	 * @param WP_Post $post Post.
	 */
	private static function render_content( WP_Post $post ): string {
		$saved_post      = $GLOBALS['post'] ?? null;
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		setup_postdata( $post );
		ob_start();
		try {
			$out = (string) apply_filters( 'the_content', $post->post_content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.
		} catch ( \Throwable $e ) {
			$out = wpautop( do_blocks( $post->post_content ) );
		}
		ob_end_clean();
		$GLOBALS['post'] = $saved_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		if ( $saved_post instanceof WP_Post ) {
			setup_postdata( $saved_post );
		}
		return $out;
	}

	/**
	 * Strips scripts/forms/styling, makes image URLs absolute and sized for a
	 * Doc, turns embeds into links, and collects every image.
	 *
	 * @param string $html Rendered content.
	 * @return array{0:string,1:array<string,string>}
	 */
	private static function clean( string $html ): array {
		$images = array();
		if ( '' === trim( $html ) ) {
			return array( '<p>(empty)</p>', $images );
		}

		$dom = new DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?><div id="dknm-gdocs-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		$root = $dom->getElementById( 'dknm-gdocs-root' );
		if ( ! $root ) {
			return array( wp_kses_post( $html ), $images );
		}
		$xp = new DOMXPath( $dom );

		foreach ( iterator_to_array( $xp->query( './/script|.//style|.//noscript|.//form|.//svg|.//input|.//select|.//textarea|.//button|.//source|.//template|.//link|.//meta', $root ) ) as $n ) {
			$n->parentNode && $n->parentNode->removeChild( $n );
		}

		foreach ( iterator_to_array( $xp->query( './/iframe|.//video|.//audio|.//embed|.//object', $root ) ) as $n ) {
			$src = $n->getAttribute( 'src' );
			if ( ! $src ) {
				$src = $n->getAttribute( 'data' );
			}
			if ( ! $src ) {
				$n->parentNode->removeChild( $n );
				continue;
			}
			$src = self::absolute( $src );
			$p   = $dom->createElement( 'p' );
			$p->appendChild( $dom->createTextNode( 'Embedded ' . $n->nodeName . ': ' ) );
			$a = $dom->createElement( 'a' );
			$a->setAttribute( 'href', $src );
			$a->appendChild( $dom->createTextNode( $src ) );
			$p->appendChild( $a );
			$n->parentNode->replaceChild( $p, $n );
		}

		foreach ( iterator_to_array( $xp->query( './/img', $root ) ) as $img ) {
			$src = $img->getAttribute( 'src' );
			if ( ! $src || 0 === strpos( $src, 'data:' ) ) {
				$src = $img->getAttribute( 'data-src' );
				if ( ! $src ) {
					$src = $img->getAttribute( 'data-lazy-src' );
				}
			}
			if ( ! $src || 0 === strpos( $src, 'data:' ) ) {
				$img->parentNode->removeChild( $img );
				continue;
			}
			$src       = self::absolute( $src );
			$alt       = trim( $img->getAttribute( 'alt' ) );
			[ $w, $h ] = self::fit( (int) $img->getAttribute( 'width' ), (int) $img->getAttribute( 'height' ) );
			if ( ! isset( $images[ $src ] ) ) {
				$images[ $src ] = $alt;
			}
			foreach ( iterator_to_array( $img->attributes ) as $attr ) {
				$img->removeAttribute( $attr->nodeName );
			}
			$img->setAttribute( 'src', $src );
			$img->setAttribute( 'alt', $alt );
			if ( $w ) {
				$img->setAttribute( 'width', (string) $w );
			}
			if ( $h ) {
				$img->setAttribute( 'height', (string) $h );
			}
		}

		$keep = array( 'href', 'src', 'alt', 'width', 'height', 'colspan', 'rowspan', 'start', 'type' );
		foreach ( iterator_to_array( $xp->query( './/*', $root ) ) as $el ) {
			foreach ( iterator_to_array( $el->attributes ) as $attr ) {
				if ( ! in_array( strtolower( $attr->nodeName ), $keep, true ) ) {
					$el->removeAttribute( $attr->nodeName );
				}
			}
			if ( 'a' === $el->nodeName && $el->getAttribute( 'href' ) ) {
				$href = $el->getAttribute( 'href' );
				if ( 0 !== strpos( $href, '#' ) && ! preg_match( '~^(mailto|tel):~i', $href ) ) {
					$el->setAttribute( 'href', self::absolute( $href ) );
				}
			}
		}

		$out = '';
		foreach ( $root->childNodes as $child ) {
			$out .= $dom->saveHTML( $child );
		}
		// Collapse runs of blank lines left behind by removed nodes.
		$out = preg_replace( "/\n{3,}/", "\n\n", $out );
		return array( '' === trim( wp_strip_all_tags( $out ) ) && ! $images ? '<p>(empty)</p>' : $out, $images );
	}

	/**
	 * Absolute.
	 *
	 * @param string $url Url.
	 */
	private static function absolute( string $url ): string {
		$url = trim( $url );
		if ( 0 === strpos( $url, '//' ) ) {
			return 'https:' . $url;
		}
		if ( 0 === strpos( $url, '/' ) ) {
			return home_url( $url );
		}
		return $url;
	}

	/**
	 * Scales width/height down to the Doc's usable width, keeping the ratio.
	 *
	 * @param int $w Width.
	 * @param int $h Height.
	 */
	private static function fit( int $w, int $h ): array {
		if ( $w > self::MAX_IMG_WIDTH ) {
			$h = $h ? (int) round( $h * self::MAX_IMG_WIDTH / $w ) : 0;
			$w = self::MAX_IMG_WIDTH;
		}
		return array( $w, $h );
	}

	/**
	 * Terms.
	 *
	 * @param WP_Post $post     Post.
	 * @param string  $taxonomy Taxonomy.
	 */
	private static function terms( WP_Post $post, string $taxonomy ): string {
		$terms = get_the_terms( $post, $taxonomy );
		if ( ! is_array( $terms ) ) {
			return '';
		}
		$names = array_map( static fn( $t ) => wp_specialchars_decode( $t->name, ENT_QUOTES ), $terms );
		sort( $names, SORT_NATURAL | SORT_FLAG_CASE );
		return implode( ', ', $names );
	}

	/**
	 * Excerpt.
	 *
	 * @param WP_Post $post Post.
	 */
	private static function excerpt( WP_Post $post ): string {
		if ( '' !== trim( $post->post_excerpt ) ) {
			return wp_specialchars_decode( $post->post_excerpt, ENT_QUOTES );
		}
		return wp_trim_words( wp_strip_all_tags( strip_shortcodes( excerpt_remove_blocks( $post->post_content ) ) ), 55, '…' );
	}

	/**
	 * SEO meta keys by field, for Rank Math and Yoast SEO. Read only when
	 * present; neither plugin is required.
	 */
	const SEO_KEYS = array(
		'title'       => array( 'rank_math_title', '_yoast_wpseo_title' ),
		'description' => array( 'rank_math_description', '_yoast_wpseo_metadesc' ),
		'keyword'     => array( 'rank_math_focus_keyword', '_yoast_wpseo_focuskw' ),
		'canonical'   => array( 'rank_math_canonical_url', '_yoast_wpseo_canonical' ),
	);

	/**
	 * Every SEO meta key, so the queue can resync a post when one changes.
	 *
	 * @return string[]
	 */
	public static function seo_meta_keys() {
		return array_merge( ...array_values( self::SEO_KEYS ) );
	}

	/**
	 * An SEO field from Rank Math or Yoast SEO, with template variables
	 * resolved when that plugin is active.
	 *
	 * @param WP_Post $post  Post.
	 * @param string  $field title|description|keyword|canonical.
	 * @return string
	 */
	private static function seo( WP_Post $post, $field ) {
		foreach ( self::SEO_KEYS[ $field ] as $key ) {
			$raw = (string) get_post_meta( $post->ID, $key, true );
			if ( '' === $raw ) {
				continue;
			}
			if ( 0 === strpos( $key, 'rank_math_' ) && class_exists( '\RankMath\Helper' ) && method_exists( '\RankMath\Helper', 'replace_vars' ) ) {
				try {
					return wp_specialchars_decode( (string) \RankMath\Helper::replace_vars( $raw, $post ), ENT_QUOTES );
				} catch ( \Throwable $e ) {
					return $raw;
				}
			}
			if ( 0 === strpos( $key, '_yoast_' ) && function_exists( 'wpseo_replace_vars' ) ) {
				try {
					return wp_specialchars_decode( (string) wpseo_replace_vars( $raw, $post ), ENT_QUOTES );
				} catch ( \Throwable $e ) {
					return $raw;
				}
			}
			return $raw;
		}
		return '';
	}
}
