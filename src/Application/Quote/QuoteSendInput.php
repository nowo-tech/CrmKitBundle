<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Application\Quote;

use Nowo\CrmKitBundle\Domain\Value\EmailAddress;

/**
 * A send (or a resend) of a quote revision (0.16.0): the recipient and the name to greet, the subject and the message
 * of the e-mail (null = the translated defaults) and the locale of the PDF and the defaults (one of the kit's seven).
 */
final readonly class QuoteSendInput
{
    /** The locales of the documents. */
    public const LOCALES = ['en', 'es', 'fr', 'de', 'it', 'pt', 'nl'];

    /** Longest message. */
    public const MAX_MESSAGE = 5000;

    /**
     * Wires the input.
     */
    public function __construct(
        public EmailAddress $to,
        public string $toName = '',
        public ?string $subject = null,
        public ?string $message = null,
        public string $locale = 'en',
    ) {
    }
}
