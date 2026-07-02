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
	public static function swap_domain( string $content, string $source_base, string $target_base ): string {
		$source_base = rtrim( $source_base, '/' );
		$target_base = rtrim( $target_base, '/' );
		if ( '' === $source_base || $source_base === $target_base ) {
			return $content;
		}
		return (string) preg_replace( '#' . preg_quote( $source_base, '#' ) . '(?=/|")#', $target_base, $content );
	}
}
