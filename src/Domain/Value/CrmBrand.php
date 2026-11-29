<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;

use function mb_check_encoding;
use function mb_strlen;
use function preg_match;
use function strlen;

/**
 * The organisation brand a CRM document carries (0.16.0, quote PDFs): its name, an optional logo as a `data:` URI
 * (PNG, JPEG, WebP or SVG, base64, at most 512 KiB; the closed PDF runner loads nothing else) and two colours. The
 * default ({@see self::neutral()}) is the kit's neutral brand.
 */
final readonly class CrmBrand
{
    /** Longest logo data URI, in bytes. */
    public const MAX_LOGO = 524288;

    /**
     * @param string $name the organisation name shown on documents (may be empty: no name line)
     * @param string|null $logoDataUri `data:image/(png|jpeg|webp|svg+xml);base64,…`
     * @param string $primaryColor `#rrggbb` of headings and rules
     * @param string $textColor `#rrggbb` of the text
     *
     * @throws InvalidArgumentException a name over 200 characters or with control characters, a logo that is not such
     *                                  a data URI, a colour that is not `#rrggbb`
     */
    public function __construct(
        public string $name,
        public ?string $logoDataUri = null,
        public string $primaryColor = '#1f2937',
        public string $textColor = '#111827',
    ) {
        if (!mb_check_encoding($name, 'UTF-8') || mb_strlen($name, 'UTF-8') > 200 || preg_match('/\p{Cc}/u', $name) === 1) {
            throw new InvalidArgumentException('A brand name is one line of at most 200 characters.');
        }
        if ($logoDataUri !== null && (strlen($logoDataUri) > self::MAX_LOGO || preg_match('#\Adata:image/(?:png|jpeg|webp|svg\+xml);base64,[A-Za-z0-9+/]+={0,2}\z#D', $logoDataUri) !== 1)) {
            throw new InvalidArgumentException('A brand logo is a base64 data URI of a PNG, JPEG, WebP or SVG image, at most 512 KiB.');
        }
        foreach ([$primaryColor, $textColor] as $color) {
            if (preg_match('/\A#[0-9a-fA-F]{6}\z/D', $color) !== 1) {
                throw new InvalidArgumentException('A brand colour is #rrggbb.');
            }
        }
    }

    /**
     * The kit's neutral brand: no name, no logo, grey tones.
     */
    public static function neutral(): self
    {
        return new self('');
    }
}
