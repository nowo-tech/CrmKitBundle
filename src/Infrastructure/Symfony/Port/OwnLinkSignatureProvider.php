<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\Port;

use Nowo\CrmKitBundle\Domain\Port\CrmSignatureProviderInterface;
use Nowo\CrmKitBundle\Domain\Value\QuoteSignatureRequest;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function rtrim;

/**
 * The default signature provider (0.16.0, owner answer 2 of spec 254): the kit's own answer page,
 * `nowo_crm_kit_quote_answer` with the token, as an absolute URL (the host imports the `nowo_crm_kit_public` routes).
 * With `quotes.public_base_url` (audit ZEP-I2) the URL is that base and the route's path, whatever the current request
 * or the CLI's router context; otherwise the router's context (set `framework.trusted_hosts`, and `router.default_uri`
 * for sends from the console or Messenger).
 */
final readonly class OwnLinkSignatureProvider implements CrmSignatureProviderInterface
{
    /** The route of the answer page. */
    public const ROUTE = 'nowo_crm_kit_quote_answer';

    /**
     * Wires the router (`$baseUrl`: `quotes.public_base_url`, e.g. `https://crm.example.com`).
     */
    public function __construct(private UrlGeneratorInterface $urls, private ?string $baseUrl = null)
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
        if ($this->baseUrl !== null) {
            return rtrim($this->baseUrl, '/') . $this->urls->generate(self::ROUTE, ['token' => $request->token], UrlGeneratorInterface::ABSOLUTE_PATH);
        }

        return $this->urls->generate(self::ROUTE, ['token' => $request->token], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
