<?php

declare(strict_types=1);

namespace Flawe\FlareBundle\Tests\Integration;

use Flawe\FlareBundle\FlareBundle;
use Flawe\FlareBundle\FlareConfig;
use Flawe\FlareBundle\Logger;
use Flawe\FlareBundle\Tests\Support\BundleTestCase;
use Flawe\FlareBundle\Tests\Support\RecordingSender;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger as MonologLogger;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Spatie\FlareClient\Enums\FlareEntityType;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Log\Logger as SymfonyLogger;

/**
 * @internal
 */
final class LoggerTest extends BundleTestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAllPsrLevelsAreForwardedAndRecorded(): void
    {
        ['container' => $container] = $this->createLoggingBundle();
        $flare                      = $this->getFlare($container);

        $handler       = new TestHandler();
        $symfonyLogger = new MonologLogger('app', [$handler]);
        $logger        = new Logger($symfonyLogger, $flare->log());
        $levels        = self::levels();

        foreach ($levels as $index => [$level]) {
            $logger->log($level, 'Hello {name}', [
                'name'  => 'World',
                'index' => $index,
            ]);
        }

        $records = $handler->getRecords();
        $logs    = $flare->log()->logs();

        self::assertCount(8, $records);
        self::assertCount(8, $logs);

        foreach ($levels as $index => [, $monologLevel, $severityText, $severityNumber]) {
            self::assertSame($monologLevel, $records[$index]->level);
            self::assertSame('Hello {name}', $records[$index]->message);
            self::assertSame('Hello World', $logs[$index]['body']);
            self::assertSame($severityText, $logs[$index]['severityText'] ?? null);
            self::assertSame($severityNumber, $logs[$index]['severityNumber'] ?? null);
            self::assertSame([
                'name'  => 'World',
                'index' => $index,
            ], $logs[$index]['attributes']['log.context'] ?? null);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMinimalLogLevelFiltersRecordsAndSentPayload(): void
    {
        ['container' => $container, 'sender' => $sender] = $this->createBundle([
            'key'               => 'test-key',
            'use_defaults'      => false,
            'disable_api_queue' => true,
            'log'               => [
                'enable'        => true,
                'auto_register' => false,
                'level'         => LogLevel::WARNING,
            ],
        ]);
        $flare  = $this->getFlare($container);
        $logger = new Logger(new NullLogger(), $flare->log());

        foreach (self::levels() as [, , $severityText]) {
            $logger->log($severityText, 'Message ' . $severityText);
        }

        $logs = $flare->log()->logs();

        self::assertCount(5, $logs);
        self::assertSame(
            ['warning', 'error', 'critical', 'alert', 'emergency'],
            array_column($logs, 'severityText'),
        );

        $flare->log()->flush();

        $requests = $sender->requestsFor(FlareEntityType::Logs);
        self::assertCount(1, $requests);
        self::assertStringEndsWith('/v1/logs', $requests[0]['endpoint']);

        $records = self::sentLogRecords($requests[0]['payload']);
        self::assertCount(5, $records);
        self::assertSame(
            ['warning', 'error', 'critical', 'alert', 'emergency'],
            array_column($records, 'severityText'),
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testUnknownLevelAndNonDebugLoggerAreHandled(): void
    {
        ['container' => $container] = $this->createLoggingBundle();
        $flare                      = $this->getFlare($container);
        $logger                     = new Logger(new NullLogger(), $flare->log());

        $logger->log('custom', 'Ignored by Flare');

        self::assertSame([], $flare->log()->logs());
        self::assertSame([], $logger->getLogs());
        self::assertSame(0, $logger->countErrors());

        $logger->clear();

        self::assertSame([], $logger->getLogs());
        self::assertSame(0, $logger->countErrors());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDebugLoggerMethodsAreDelegated(): void
    {
        ['container' => $container] = $this->createLoggingBundle();
        $flare                      = $this->getFlare($container);

        $requestStack = new RequestStack();
        $request      = Request::create('/hello');
        $requestStack->push($request);

        $symfonyLogger = new SymfonyLogger(
            minLevel: LogLevel::DEBUG,
            output: 'php://temp',
            requestStack: $requestStack,
            debug: true,
        );
        $logger = new Logger($symfonyLogger, $flare->log());
        $logger->error('Failure');

        self::assertCount(1, $logger->getLogs());
        self::assertCount(1, $logger->getLogs($request));
        self::assertSame(1, $logger->countErrors());
        self::assertSame(1, $logger->countErrors($request));
        self::assertCount(1, $flare->log()->logs());

        $logger->clear();

        self::assertSame([], $logger->getLogs());
        self::assertSame([], $logger->getLogs($request));
        self::assertSame(0, $logger->countErrors());
        self::assertSame(0, $logger->countErrors($request));
    }

    /** @return list<array{value-of<FlareConfig::LOG_LEVELS>, Level, string, int}> */
    private static function levels(): array
    {
        return [
            [LogLevel::DEBUG, Level::Debug, 'debug', 5],
            [LogLevel::INFO, Level::Info, 'info', 9],
            [LogLevel::NOTICE, Level::Notice, 'notice', 10],
            [LogLevel::WARNING, Level::Warning, 'warning', 13],
            [LogLevel::ERROR, Level::Error, 'error', 17],
            [LogLevel::CRITICAL, Level::Critical, 'critical', 18],
            [LogLevel::ALERT, Level::Alert, 'alert', 19],
            [LogLevel::EMERGENCY, Level::Emergency, 'emergency', 21],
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

    /**
     * @return array{bundle: FlareBundle, container: ContainerBuilder, sender: RecordingSender}
     */
    private function createLoggingBundle(): array
    {
        return $this->createBundle([
            'key'               => 'test-key',
            'use_defaults'      => false,
            'disable_api_queue' => true,
            'log'               => [
                'enable'        => true,
                'auto_register' => false,
            ],
        ]);
    }
}
