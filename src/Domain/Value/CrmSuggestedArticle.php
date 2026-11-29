<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Domain\Value;

use InvalidArgumentException;

use function mb_check_encoding;
use function mb_strlen;
use function preg_match;
use function strlen;
use function trim;

/**
 * A published knowledge-base article suggested for a ticket reply (0.16.0, Beacon spec 254 FR-081): its title, its
 * public absolute `https` / `http` URL and a plain-text excerpt. Host text: shown escaped, never as HTML.
 */
final readonly class CrmSuggestedArticle
{
    /** Longest title, in characters. */
    public const MAX_TITLE = 200;

    /** Longest URL, in bytes. */
    public const MAX_URL = 2048;

    /** Longest excerpt, in characters. */
    public const MAX_EXCERPT = 500;

    /**
     * @throws InvalidArgumentException a title that is not one line of 1–200 characters, a URL that is not an absolute
     *                                  http(s) URL of at most 2048 bytes, or an excerpt longer than 500 characters
     */
    public function __construct(public string $title, public string $url, public string $excerpt = '')
    {
        if (trim($title) === '' || !mb_check_encoding($title, 'UTF-8') || mb_strlen($title, 'UTF-8') > self::MAX_TITLE || preg_match('/\p{Cc}/u', $title) === 1) {
            throw new InvalidArgumentException('An article title is one line of 1 to 200 characters.');
        }
        if (strlen($url) > self::MAX_URL || preg_match('#\Ahttps?://[^\s/?\#@]+(?:[/?\#][^\s]*)?\z#iD', $url) !== 1) {
            throw new InvalidArgumentException('An article URL is an absolute http(s) URL of at most 2048 bytes.');
        }
        if (!mb_check_encoding($excerpt, 'UTF-8') || mb_strlen($excerpt, 'UTF-8') > self::MAX_EXCERPT) {
            throw new InvalidArgumentException('An article excerpt is at most 500 characters.');
        }
    }
}
