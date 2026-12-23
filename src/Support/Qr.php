<?php

namespace Goldnead\Tickets\Support;

use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

class Qr
{
    /** For a page: sharp at any size, on paper too. */
    public static function svg(string $text): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(240, 2), new SvgImageBackEnd)))->writeString($text);

        // Without the XML declaration it can stand inside HTML.
        return (string) preg_replace('/^<\?xml[^>]*\?>\s*/', '', $svg);
    }

    /** For an e-mail: mail programs do not show SVG. */
    public static function png(string $text): string
    {
        return (new Writer(new GDLibRenderer(360, 2)))->writeString($text);
    }
}
