<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Port;

use Nowo\CrmKitBundle\Domain\Port\CrmSignatureProviderInterface;
use Nowo\CrmKitBundle\Domain\Value\QuoteSignatureRequest;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The default signature provider (0.16.0, owner answer 2 of spec 254): the kit's own answer page,
 * `nowo_crm_kit_quote_answer` with the token, as an absolute URL (the host imports the `nowo_crm_kit_public` routes).
 */
final readonly class OwnLinkSignatureProvider implements CrmSignatureProviderInterface
{
    /** The route of the answer page. */
    public const ROUTE = 'nowo_crm_kit_quote_answer';

    /**
     * Wires the router.
     */
    public function __construct(private UrlGeneratorInterface $urls)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function key(): string
    {
        return 'link';
    }

    /**
     * {@inheritDoc}
     */
    public function answerUrl(QuoteSignatureRequest $request): string
    {
        return $this->urls->generate(self::ROUTE, ['token' => $request->token], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
