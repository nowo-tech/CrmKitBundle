<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Api\Input;

use InvalidArgumentException;
use Nowo\CrmKitBundle\Api\CrmApiRefusal;
use Nowo\CrmKitBundle\Domain\Value\EmailAddress;

/**
 * A send of a quote for `quote.send` (0.16.0): `to` (required), `to_name`, `subject` and `message` (absent = the
 * translated defaults), `locale` (en, es, fr, de, it, pt, nl; default en).
 */
final readonly class CrmApiQuoteSend implements CrmApiInput
{
    /**
     * Wires the send.
     */
    public function __construct(
        public EmailAddress $to,
        public string $toName = '',
        public ?string $subject = null,
        public ?string $message = null,
        public string $locale = 'en',
    ) {
    }

    /**
     * From an input array.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        CrmApiFields::only($data, ['to', 'to_name', 'subject', 'message', 'locale']);
        $to = CrmApiFields::requiredText($data, 'to', 254);
        try {
            $address = new EmailAddress($to);
        } catch (InvalidArgumentException) {
            throw CrmApiRefusal::malformed('to');
        }

        return new self($address, CrmApiFields::text($data, 'to_name', 400) ?? '', CrmApiFields::text($data, 'subject', 600), CrmApiFields::text($data, 'message', 10000), CrmApiFields::text($data, 'locale', 5) ?? 'en');
    }

    /**
     * {@inheritDoc}
     */
    public function canonical(): array
    {
        return ['to' => $this->to->value, 'to_name' => $this->toName, 'subject' => $this->subject, 'message' => $this->message, 'locale' => $this->locale];
    }
}
