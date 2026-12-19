<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Tests\Fixtures;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The framework's mock response factory: answers a HubSpot account call and keeps the options of every request.
 */
final class RecordingHttpResponses
{
    /** @var list<array<string, mixed>> */
    public array $options = [];

    /**
     * Records the request options and answers.
     *
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options): MockResponse
    {
        $this->options[] = $options;

        return new MockResponse('{"portalId": 1}');
    }
}
