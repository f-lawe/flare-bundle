<?php

declare(strict_types=1);

namespace Flawe\FlareBundle\Tests\Support;

use Spatie\FlareClient\Enums\FlareEntityType;
use Spatie\FlareClient\Senders\Sender;
use Spatie\FlareClient\Senders\Support\Response;

/**
 * @phpstan-type RecordedRequest array{endpoint: string, payload: array<array-key, mixed>, type: FlareEntityType}
 */
final class RecordingSender implements Sender
{
    /** @var list<RecordedRequest> */
    private array $requests = [];

    /**
     * @param array<array-key, mixed>  $payload
     * @param \Closure(Response): void $callback
     */
    public function post(string $endpoint, string $apiToken, array $payload, FlareEntityType $type, bool $test, \Closure $callback): void
    {
        $this->requests[] = [
            'endpoint' => $endpoint,
            'payload'  => $payload,
            'type'     => $type,
        ];

        $callback(new Response(200, []));
    }

    /** @return list<RecordedRequest> */
    public function requests(): array
    {
        return $this->requests;
    }

    /** @return list<RecordedRequest> */
    public function requestsFor(FlareEntityType $type): array
    {
        return array_values(array_filter(
            $this->requests,
            static fn (array $request): bool => $request['type'] === $type,
        ));
    }
}
