<?php

declare(strict_types=1);

namespace Tkotosz\PersonalHubFlysystem\Tests\Fake;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/** Counts how often it is asked to go on with its responses. */
final class CountingClient implements HttpClientInterface
{
    public int $runs = 0;

    public function __construct(private readonly HttpClientInterface $client)
    {
    }

    /** @param array<mixed> $options */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        return $this->client->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        ++$this->runs;
        return $this->client->stream($responses, $timeout);
    }

    /** @param array<mixed> $options */
    public function withOptions(array $options): static
    {
        return new static($this->client->withOptions($options));
    }
}
