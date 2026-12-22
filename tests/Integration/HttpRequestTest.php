<?php

declare(strict_types=1);

namespace Flawe\FlareBundle\Tests\Integration;

use Flawe\FlareBundle\Tests\Fixtures\HelloController;
use Flawe\FlareBundle\Tests\Support\BundleTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Spatie\FlareClient\Enums\FlareEntityType;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 *
 * @phpstan-type Span array{name: string, attributes: list<array{key: string, value: bool|float|int|string|null}>}
 */
final class HttpRequestTest extends BundleTestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMainRequestSendsTraceWithRequestAndRoutingDetails(): void
    {
        ['bundle' => $bundle, 'container' => $container, 'sender' => $sender] = $this->createBundle([
            'key'               => 'test-key',
            'use_defaults'      => false,
            'collect'           => ['requests' => true],
            'sampling'          => ['strategy' => 'always'],
            'subtasks'          => 'never',
            'disable_api_queue' => true,
        ]);

        $bundle->setContainer($container);
        $bundle->boot();

        $dispatcher = $container->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcher::class, $dispatcher);

        $dispatcher->addListener(
            KernelEvents::REQUEST,
            static function (RequestEvent $event): void {
                if (!$event->isMainRequest()) {
                    return;
                }

                $event->getRequest()->attributes->set('_route', 'app_hello');
                $event->getRequest()->attributes->set('_controller', new HelloController());
            },
            32,
        );

        $kernel   = new HttpKernel($dispatcher, new ControllerResolver());
        $request  = Request::create('/hello', 'GET');
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Hello', $response->getContent());
        self::assertSame([], $sender->requestsFor(FlareEntityType::Errors));
        self::assertSame([], $sender->requestsFor(FlareEntityType::Logs));

        $traceRequests = $sender->requestsFor(FlareEntityType::Traces);
        self::assertCount(1, $traceRequests);

        $traceRequest = array_shift($traceRequests);
        self::assertNotNull($traceRequest);
        self::assertStringEndsWith('/v1/traces', $traceRequest['endpoint']);

        $spans = self::spans($traceRequest['payload']);
        $names = array_column($spans, 'name');
        self::assertContains('Routing', $names);
        self::assertContains('Request - app_hello', $names);

        $attributes = self::attributes(self::spanNamed($spans, 'Request - app_hello'));
        self::assertSame('GET', $attributes['http.request.method'] ?? null);
        self::assertSame('/hello', $attributes['url.path'] ?? null);
        self::assertSame('app_hello', $attributes['http.route'] ?? null);
        self::assertSame(200, $attributes['http.response.status_code'] ?? null);
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @return list<Span>
     */
    private static function spans(array $payload): array
    {
        $resourceSpans = self::readArray($payload, 'resourceSpans');
        $resourceSpan  = self::readArray($resourceSpans, 0);
        $scopeSpans    = self::readArray($resourceSpan, 'scopeSpans');
        $scopeSpan     = self::readArray($scopeSpans, 0);
        $spanValues    = self::readArray($scopeSpan, 'spans');

        $spans = [];

        foreach ($spanValues as $spanValue) {
            $attributeValues = self::readArray($spanValue, 'attributes');
            $attributes      = [];

            foreach ($attributeValues as $attributeValue) {
                $attributes[] = [
                    'key'   => self::readString($attributeValue, 'key'),
                    'value' => self::attributeValue(self::readArray($attributeValue, 'value')),
                ];
            }

            $spans[] = [
                'name'       => self::readString($spanValue, 'name'),
                'attributes' => $attributes,
            ];
        }

        return $spans;
    }

    /**
     * @param list<Span> $spans
     *
     * @return Span
     */
    private static function spanNamed(array $spans, string $name): array
    {
        $matchingSpan = null;

        foreach ($spans as $span) {
            if ($span['name'] === $name) {
                $matchingSpan = $span;

                break;
            }
        }

        self::assertNotNull($matchingSpan, \sprintf('Span "%s" was not found.', $name));

        return $matchingSpan;
    }

    /**
     * @param Span $span
     *
     * @return array<string, null|bool|float|int|string>
     */
    private static function attributes(array $span): array
    {
        $attributes = [];

        foreach ($span['attributes'] as $attribute) {
            $attributes[$attribute['key']] = $attribute['value'];
        }

        return $attributes;
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private static function attributeValue(array $value): bool|float|int|string|null
    {
        foreach (['stringValue', 'intValue', 'boolValue', 'doubleValue'] as $key) {
            if (!\array_key_exists($key, $value)) {
                continue;
            }

            $attribute = $value[$key];

            if (!\is_string($attribute) && !\is_int($attribute) && !\is_bool($attribute) && !\is_float($attribute)) {
                throw new \UnexpectedValueException('Invalid OpenTelemetry attribute value.');
            }

            return $attribute;
        }

        return null;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function readArray(mixed $value, int|string $key): array
    {
        if (!\is_array($value) || !\array_key_exists($key, $value) || !\is_array($value[$key])) {
            throw new \UnexpectedValueException('Invalid trace payload structure.');
        }

        return $value[$key];
    }

    private static function readString(mixed $value, int|string $key): string
    {
        if (!\is_array($value) || !\array_key_exists($key, $value) || !\is_string($value[$key])) {
            throw new \UnexpectedValueException('Invalid trace payload structure.');
        }

        return $value[$key];
    }
}
