<?php
/**
 * Content URL rewriting for the connector.
 *
 * V1 scope: inline media are matched by URL (not by Gutenberg block id). After
 * the migrator sideloads each referenced file it builds a source→target URL map
 * and rewrites the content so the target no longer depends on the source site.
 * Gutenberg block `id`/`mediaId` attributes keep their source values — the image
 * still renders via its rewritten `src` (full ID remapping is a V2 item).
 *
 * @package WPMoveConnector
 */

defined( 'ABSPATH' ) || exit;

class WPMVC_Rewriter {

	/**
	 * Extract distinct media file URLs referenced in $content that live under a
	 * WordPress uploads directory. Size variants (…-300x200.jpg) are collapsed to
	 * their original filename so each file is sideloaded once.
	 *
	 * @return string[] Absolute URLs.
	 */
	public static function extract_media_urls( string $content ): array {
		$out = array();
		if ( preg_match_all( '#https?://[^\s"\'<>()]+?/wp-content/uploads/[^\s"\'<>()]+?\.(?:jpe?g|png|gif|webp|avif|svg|bmp|tiff?|ico|pdf|mp4|m4v|mov|webm|mp3|wav|ogg|zip)#i', $content, $m ) ) {
			foreach ( $m[0] as $url ) {
				$out[ self::strip_size_suffix( $url ) ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Remove a WordPress size suffix (-WxH) from just before the extension.
	 */
	public static function strip_size_suffix( string $url ): string {
		return (string) preg_replace( '#-\d+x\d+(?=\.[A-Za-z0-9]+$)#', '', $url );
	}

	/**
	 * Read the upload year/month from a media URL so migrations preserve the
	 * original `/uploads/YYYY/MM/` folder (and attachment date) instead of
	 * landing in the current month.
	 *
	 * @return array{Y:string, m:string, date:string}|null
	 */
	public static function upload_date_from_url( string $url ): ?array {
		if ( ! preg_match( '#/uploads/(\d{4})/(\d{2})/#', $url, $m ) ) {
			return null;
		}
		return array(
			'Y'    => $m[1],
			'm'    => $m[2],
			'date' => $m[1] . '-' . $m[2] . '-01 00:00:00',
		);
	}

	/**
	 * Rewrite content media URLs given a map of original-source-URL → target-URL.
	 * Also catches the source's size variants and points them at the target base
	 * (the target regenerates its own variants, served from the same base name).
	 *
	 * @param array<string,string> $url_map source original URL => target original URL.
	 */
	public static function rewrite_media_urls( string $content, array $url_map ): string {
		foreach ( $url_map as $src => $tgt ) {
			if ( '' === $src || '' === $tgt ) {
				continue;
			}
			$src_ext  = strtolower( pathinfo( $src, PATHINFO_EXTENSION ) );
			$tgt_ext  = strtolower( pathinfo( $tgt, PATHINFO_EXTENSION ) );
			$src_base = $src_ext ? substr( $src, 0, -( strlen( $src_ext ) + 1 ) ) : $src;
			$tgt_base = $tgt_ext ? substr( $tgt, 0, -( strlen( $tgt_ext ) + 1 ) ) : $tgt;

			$content = (string) preg_replace(
				'#' . preg_quote( $src_base, '#' ) . '(-\d+x\d+)?\.' . preg_quote( $src_ext, '#' ) . '#i',
				$tgt_base . '$1.' . $tgt_ext,
				$content
			);
		}
		return $content;
	}

	/**
	 * Swap any remaining source domain references for the target domain.
	 */
	/**
	 * Domain swap for a meta value of any shape: arrays are walked, and a
	 * string holding JSON (a page builder's layout, with its `\/`-escaped
	 * URLs) is decoded, swapped, re-encoded — a plain replacement would miss
	 * every escaped URL inside it.
	 *
	 * @param mixed    $value
	 * @param string[] $foreign_paths See swap_domain().
	 * @return mixed
	 */
	public static function swap_domain_deep( $value, string $source_base, string $target_base, array $foreign_paths = array() ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = self::swap_domain_deep( $item, $source_base, $target_base, $foreign_paths );
			}
			return $value;
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}
		$trimmed = ltrim( $value );
		if ( '' !== $trimmed && ( '{' === $trimmed[0] || '[' === $trimmed[0] ) ) {
			$decoded = json_decode( $value, true );
			if ( is_array( $decoded ) ) {
				$encoded = wp_json_encode( self::swap_domain_deep( $decoded, $source_base, $target_base, $foreign_paths ) );
				if ( false !== $encoded ) {
					return $encoded;
				}
			}
		}
		return self::swap_domain( $value, $source_base, $target_base, $foreign_paths );
	}

	/**
	 * Identité canonique d'un site : hôte (sans `www.`, en minuscules) + chemin,
	 * sans slash final ni écran d'administration ou d'API saisi par erreur. Même
	 * règle que le Premium et le SaaS — c'est elle qui compose la provenance
	 * (WPMVC_Receiver::ORIGIN_KEY), qui doit donc s'écrire pareil partout.
	 */
	public static function site_identity( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}
		if ( ! preg_match( '#^[a-z][a-z0-9+.-]*://#i', $url ) ) {
			$url = 'http://' . $url;
		}
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$host = (string) preg_replace( '/^www\./', '', strtolower( ltrim( $host, '.' ) ) );
		$path = strtolower( rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' ) );
		$path = (string) preg_replace( '#/(wp-admin|wp-json|wp-login\.php|index\.php)(/.*)?$#', '', $path );
		return '' === $host ? '' : $host . $path;
	}

	/** Markup that WordPress removes from a content written without `unfiltered_html`. */
	const FILTERED_MARKUP = array(
		'iframe'           => '/<iframe\b/i',
		'script'           => '/<script\b/i',
		'embed'            => '/<embed\b/i',
		'object'           => '/<object\b/i',
		'form'             => '/<form\b/i',
		'event attributes' => '/<[a-z][^>]*\son[a-z]+\s*=/i',
	);

	/**
	 * What this site removed from a content it stored (2.1.17). On a multisite
	 * network only super admins have `unfiltered_html`: imported by a site
	 * administrator, a content silently loses its iframes, scripts and `on*`
	 * attributes.
	 *
	 * @return string[] Kinds of markup present in $sent and fewer in $stored.
	 */
	public static function stripped_markup( string $sent, string $stored ): array {
		$lost = array();
		foreach ( self::FILTERED_MARKUP as $label => $pattern ) {
			$before = preg_match_all( $pattern, $sent );
			if ( $before && preg_match_all( $pattern, $stored ) < $before ) {
				$lost[] = $label;
			}
		}
		return $lost;
	}

	/**
	 * Swap the source address for this site's.
	 *
	 * 🔴 Multisite (21/10/2026): when the source is a network ROOT, every URL of
	 * its subsites starts with the root's address — a link to `/sub2/page/` or a
	 * file under `/sub2/wp-content/uploads/sites/2/` was swapped to the target,
	 * where nothing answers. Those URLs are left alone: the subsites named in
	 * $foreign_paths (WPMVC_Receiver::network_paths(), carried by the file), and
	 * in any case a `…/wp-content/uploads/sites/N/` file one level down.
	 *
	 * @param string[] $foreign_paths Other network sites under the source, relative to it.
	 */
	public static function swap_domain( string $content, string $source_base, string $target_base, array $foreign_paths = array() ): string {
		$source_base = rtrim( $source_base, '/' );
		$target_base = rtrim( $target_base, '/' );
		if ( '' === $source_base || $source_base === $target_base ) {
			return $content;
		}
		$foreign = '(?!/[^/"\'\s?\#]+/wp-content/uploads/sites/\d+/)';
		$paths   = array_filter( array_map( static fn( $p ) => preg_quote( trim( (string) $p, '/' ), '#' ), $foreign_paths ) );
		if ( $paths ) {
			$foreign .= '(?!/(?:' . implode( '|', $paths ) . ')(?:[/"\'\s?\#<]|$))';
		}
		return (string) preg_replace( '#' . preg_quote( $source_base, '#' ) . '(?=/|")' . $foreign . '#', $target_base, $content );
	}

	/**
	 * Distinct wp_block IDs referenced via `<!-- wp:block {"ref":N} /-->` in
	 * $content — a Gutenberg reusable block. Deliberately NOT a regex on any
	 * `"ref":\d+` inside a block comment: `core/navigation` ALSO has a `ref`
	 * attribute, pointing at a `wp_navigation` post — a small integer id-space
	 * where a collision with an unrelated wp_block id is entirely plausible.
	 * Scoping to `core/block` via parse_blocks() avoids rewriting the wrong
	 * post type's reference. Recurses into inner blocks, not into the
	 * referenced block's own content (a separate post, resolved by the
	 * caller — see WPMVC_Portable::export_referenced_blocks()/
	 * import_referenced_blocks()).
	 *
	 * @return int[] De-duplicated, insertion-ordered source IDs.
	 */
	public static function extract_block_refs( string $content ): array {
		if ( '' === $content || false === strpos( $content, 'wp:block' ) ) {
			return array();
		}
		$refs = array();
		self::collect_block_refs( parse_blocks( $content ), $refs );
		return array_keys( $refs );
	}

	/**
	 * @param array<int, array> $blocks parse_blocks() output.
	 * @param array<int, bool>  $refs   Accumulator keyed by ref ID, by reference.
	 */
	private static function collect_block_refs( array $blocks, array &$refs ): void {
		foreach ( $blocks as $block ) {
			if ( 'core/block' === ( $block['blockName'] ?? '' ) && ! empty( $block['attrs']['ref'] ) ) {
				$refs[ (int) $block['attrs']['ref'] ] = true;
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				self::collect_block_refs( $block['innerBlocks'], $refs );
			}
		}
	}

	/**
	 * Point every `core/block` ref found in $content at its migrated target
	 * ID, per $id_map — a source ref with no entry is left exactly as-is.
	 * Uses parse_blocks()/serialize_blocks() (the same round trip the block
	 * editor performs on save), not a text substitution on the raw comment.
	 *
	 * @param array<int,int> $id_map source ref ID => target ID.
	 */
	public static function rewrite_block_refs( string $content, array $id_map ): string {
		if ( empty( $id_map ) || '' === $content || false === strpos( $content, 'wp:block' ) ) {
			return $content;
		}
		$changed = false;
		$blocks  = self::apply_block_ref_map( parse_blocks( $content ), $id_map, $changed );
		return $changed ? serialize_blocks( $blocks ) : $content;
	}

	/**
	 * @param array<int, array> $blocks parse_blocks() output.
	 * @param array<int, int>   $id_map source ref ID => target ID.
	 */
	private static function apply_block_ref_map( array $blocks, array $id_map, bool &$changed ): array {
		foreach ( $blocks as &$block ) {
			if ( 'core/block' === ( $block['blockName'] ?? '' ) && ! empty( $block['attrs']['ref'] ) ) {
				$ref = (int) $block['attrs']['ref'];
				if ( isset( $id_map[ $ref ] ) && $id_map[ $ref ] !== $ref ) {
					$block['attrs']['ref'] = $id_map[ $ref ];
					$changed               = true;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = self::apply_block_ref_map( $block['innerBlocks'], $id_map, $changed );
			}
		}
		return $blocks;
	}
}
