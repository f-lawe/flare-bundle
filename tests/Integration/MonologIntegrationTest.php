<?php

declare(strict_types=1);

namespace Flawe\FlareBundle\Tests\Integration;

use Flawe\FlareBundle\FlareConfig;
use Flawe\FlareBundle\Logger as BundleLogger;
use Flawe\FlareBundle\Support\FlareLogHandler;
use Flawe\FlareBundle\Tests\Support\BundleTestCase;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger as MonologLogger;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psr\Log\LogLevel;
use Spatie\FlareClient\Enums\FlareEntityType;

/**
 * @internal
 */
final class MonologIntegrationTest extends BundleTestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMonologHandlerPreservesExistingHandlersAndFiltersLevels(): void
    {
        ['container' => $container, 'sender' => $sender] = $this->createBundle([
            'key'               => 'test-key',
            'use_defaults'      => false,
            'disable_api_queue' => true,
            'log'               => [
                'enable'        => true,
                'auto_register' => true,
                'level'         => LogLevel::WARNING,
            ],
        ], withMonolog: true);

        $logger = $container->get('logger');
        self::assertInstanceOf(MonologLogger::class, $logger);
        self::assertInstanceOf(FlareLogHandler::class, $container->get('monolog.handler.flare'));

        $testHandler = $container->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $testHandler);
        self::assertFalse($container->hasDefinition(BundleLogger::class));

        foreach (self::levels() as [$level]) {
            $logger->log($level, 'Hello {name}', ['name' => 'World']);
        }

        $records = $testHandler->getRecords();
        self::assertCount(8, $records);

        foreach (self::levels() as $index => [, $level]) {
            self::assertSame($level, $records[$index]->level);
        }

        $flare = $this->getFlare($container);
        $logs  = $flare->log()->logs();

        self::assertCount(5, $logs);
        self::assertSame(
            ['warning', 'error', 'critical', 'alert', 'emergency'],
            array_column($logs, 'severityText'),
        );

        foreach ($logs as $log) {
            self::assertSame('Hello World', $log['body']);
            self::assertSame(['name' => 'World'], $log['attributes']['log.context'] ?? null);
        }

        $flare->log()->flush();

        $requests = $sender->requestsFor(FlareEntityType::Logs);
        self::assertCount(1, $requests);
        self::assertStringEndsWith('/v1/logs', $requests[0]['endpoint']);
        self::assertCount(5, self::sentLogRecords($requests[0]['payload']));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMonologHandlerIsRegisteredWhenLogsAreDisabled(): void
    {
        ['container' => $container, 'sender' => $sender] = $this->createBundle([
            'key'          => 'test-key',
            'use_defaults' => false,
            'log'          => [
                'enable'        => false,
                'auto_register' => true,
            ],
        ], withMonolog: true);

        $logger = $container->get('logger');
        self::assertInstanceOf(MonologLogger::class, $logger);
        self::assertInstanceOf(FlareLogHandler::class, $container->get('monolog.handler.flare'));

        $testHandler = $container->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $testHandler);

        $logger->error('Disabled');

        self::assertCount(1, $testHandler->getRecords());

        $flare = $this->getFlare($container);
        self::assertSame([], $flare->log()->logs());

        $flare->log()->flush();

        self::assertSame([], $sender->requests());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAutoRegisterFalseDisablesMonologIntegration(): void
    {
        ['container' => $container, 'sender' => $sender] = $this->createBundle([
            'key'          => 'test-key',
            'use_defaults' => false,
            'log'          => [
                'enable'        => true,
                'auto_register' => false,
            ],
        ], withMonolog: true);

        self::assertFalse($container->hasAlias('monolog.handler.flare'));
        self::assertFalse($container->hasDefinition(FlareLogHandler::class));
        self::assertFalse($container->hasDefinition(BundleLogger::class));

        $logger = $container->get('logger');
        self::assertInstanceOf(MonologLogger::class, $logger);

        $testHandler = $container->get('monolog.handler.test');
        self::assertInstanceOf(TestHandler::class, $testHandler);

        $logger->error('Only Monolog');

        self::assertCount(1, $testHandler->getRecords());

        $flare = $this->getFlare($container);
        self::assertSame([], $flare->log()->logs());

        $flare->log()->flush();

        self::assertSame([], $sender->requests());
    }

    /** @return list<array{value-of<FlareConfig::LOG_LEVELS>, Level}> */
    private static function levels(): array
    {
        return [
            [LogLevel::DEBUG, Level::Debug],
            [LogLevel::INFO, Level::Info],
            [LogLevel::NOTICE, Level::Notice],
            [LogLevel::WARNING, Level::Warning],
            [LogLevel::ERROR, Level::Error],
            [LogLevel::CRITICAL, Level::Critical],
            [LogLevel::ALERT, Level::Alert],
            [LogLevel::EMERGENCY, Level::Emergency],
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @return array<array-key, mixed>
     */
    private static function sentLogRecords(array $payload): array
    {
        $resourceLogs = $payload['resourceLogs'] ?? null;
        self::assertIsArray($resourceLogs);
        $resourceLog = $resourceLogs[0] ?? null;
        self::assertIsArray($resourceLog);
        $scopeLogs = $resourceLog['scopeLogs'] ?? null;
        self::assertIsArray($scopeLogs);
        $scopeLog = $scopeLogs[0] ?? null;
        self::assertIsArray($scopeLog);
        $records = $scopeLog['logRecords'] ?? null;
        self::assertIsArray($records);

        return $records;
    }
}
