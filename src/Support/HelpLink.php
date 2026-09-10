<?php
namespace Nabz\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a consistent contextual-help link for plugin admin sections.
 */
class HelpLink {
    private const BASE_URL = 'https://nabz.business/help/';

    /**
     * Return a small accessible help icon that opens the requested article.
     */
    public static function get( string $topic, string $label ): string {
        $topic = sanitize_key( $topic );
        $url   = self::BASE_URL . ( $topic !== '' ? $topic . '/' : '' );
        $title = sprintf( 'راهنمای %s (باز شدن در تب جدید)', $label );

        return '<a class="nbz-help-link" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer"'
            . ' aria-label="' . esc_attr( $title ) . '" title="' . esc_attr( $title ) . '">'
            . Icons::get( 'help-circle' )
            . '<span class="screen-reader-text">' . esc_html( $title ) . '</span>'
            . '</a>';
    }

    /**
     * Restrictive KSES allowlist for contextual help-link markup.
     *
     * @return array<string,array<string,bool>>
     */
    public static function allowed_html(): array {
        return array_merge(
            Icons::allowed_html(),
            [
                'a'    => [
                    'aria-label' => true,
                    'class'      => true,
                    'href'       => true,
                    'rel'        => true,
                    'target'     => true,
                    'title'      => true,
                ],
                'span' => [ 'class' => true ],
            ]
        );
    }
}
