<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Quote\Port;

/**
 * The default subject and message of a quote e-mail in a locale (0.16.0; translated by the kit's catalogue).
 *
 * @internal
 */
interface QuoteMailTextsInterface
{
    /**
     * The subject and the message; the answer link is appended to the message by the caller.
     *
     * @return array{subject: string, message: string}
     */
    public function texts(string $locale, string $number, string $title, string $validUntil, string $organisation): array;
}
