<?php

declare(strict_types=1);

namespace Signalbox\Tests\Fixtures;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * What the fake partner answers, in order; once the list is empty, 200 with an empty object. The requests are
 * kept, to look at what Signalbox sent.
 */
final class PartnerResponses
{
    /** @var list<MockResponse> */
    public array $next = [];

    /** @var list<array{method: string, url: string, headers: list<string>}> */
    public array $requests = [];

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options = []): MockResponse
    {
        $headers = $options['headers'] ?? [];
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => \is_array($headers) ? array_values(array_filter($headers, 'is_string')) : []];

        return array_shift($this->next) ?? new MockResponse('{}', ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
    }
}
