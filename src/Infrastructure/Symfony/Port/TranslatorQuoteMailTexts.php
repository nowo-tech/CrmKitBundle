<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Port;

use Nowo\CrmKitBundle\Application\Quote\Port\QuoteMailTextsInterface;
use Nowo\CrmKitBundle\Domain\TranslationDomain;
use Symfony\Contracts\Translation\TranslatorInterface;

use function trim;

/**
 * The default texts of a quote e-mail from the kit's catalogue (0.16.0, keys `quote.mail.subject` and
 * `quote.mail.message` of the NowoCrmKitBundle domain, in the send's locale).
 *
 * @internal
 */
final readonly class TranslatorQuoteMailTexts implements QuoteMailTextsInterface
{
    /**
     * Wires the translator.
     */
    public function __construct(private TranslatorInterface $translator)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function texts(string $locale, string $number, string $title, string $validUntil, string $organisation): array
    {
        $params = ['%number%' => $number, '%title%' => $title, '%valid_until%' => $validUntil, '%organisation%' => trim($organisation)];

        return [
            'subject' => $this->translator->trans('quote.mail.subject', $params, TranslationDomain::NAME, $locale),
            'message' => $this->translator->trans('quote.mail.message', $params, TranslationDomain::NAME, $locale),
        ];
    }
}
