<?php

declare(strict_types=1);

namespace Flawe\FlareBundle\Tests\Unit;

use Flawe\FlareBundle\FlareConfig;
use Flawe\FlareBundle\Sampling\Rules\RuleType;
use Flawe\FlareBundle\Senders\SenderType;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Spatie\FlareClient\EntryPoint\EntryPoint;
use Spatie\FlareClient\Enums\CollectType;
use Spatie\FlareClient\Enums\EntryPointType;
use Spatie\FlareClient\Sampling\AlwaysSampler;
use Spatie\FlareClient\Sampling\DynamicSampler;
use Spatie\FlareClient\Sampling\NeverSampler;
use Spatie\FlareClient\Sampling\RateSampler;
use Spatie\FlareClient\Sampling\Rules\CommandSamplingRule;
use Spatie\FlareClient\Sampling\Rules\JobSamplingRule;
use Spatie\FlareClient\Sampling\Rules\PathSamplingRule;
use Spatie\FlareClient\Sampling\Rules\RouteSamplingRule;
use Spatie\FlareClient\Sampling\Rules\UrlSamplingRule;
use Spatie\FlareClient\Sampling\Sampler;
use Spatie\FlareClient\Sampling\SamplingRule;
use Spatie\FlareClient\Senders\CurlSender;
use Spatie\FlareClient\Senders\DaemonSender;
use Spatie\FlareClient\Senders\GuzzleSender;
use Spatie\FlareClient\Senders\NullSender;
use Spatie\FlareClient\Senders\Sender;
use Spatie\FlareClient\Tracer;

/**
 * @internal
 */
final class FlareConfigTest extends TestCase
{
    public function testKeyIsTrimmedAndDefaultsAreApplied(): void
    {
        $config = self::config(['use_defaults' => true]);

        self::assertSame('test-key', $config->apiToken);
        self::assertContains('Authorization', $config->censorHeaders);
        self::assertContains('password', $config->censorBodyFields);
        self::assertArrayHasKey(CollectType::Requests->value, $config->collects);
        self::assertArrayHasKey(CollectType::Jobs->value, $config->collects);
        self::assertArrayNotHasKey('ignored', $config->collects[CollectType::Jobs->value]);
    }

    /**
     * @param value-of<FlareConfig::LOG_LEVELS> $level
     */
    #[DataProvider('provideLogLevelIsConvertedToMonologLevelCases')]
    public function testLogLevelIsConvertedToMonologLevel(string $level, Level $expectedLevel): void
    {
        $config = self::config([
            'log' => [
                'enable' => true,
                'level'  => $level,
            ],
        ]);

        self::assertTrue($config->log);
        self::assertSame($expectedLevel, $config->minimalLogLevel);
    }

    /** @return iterable<string, array{value-of<FlareConfig::LOG_LEVELS>, Level}> */
    public static function provideLogLevelIsConvertedToMonologLevelCases(): iterable
    {
        yield 'debug' => [LogLevel::DEBUG, Level::Debug];

        yield 'info' => [LogLevel::INFO, Level::Info];

        yield 'notice' => [LogLevel::NOTICE, Level::Notice];

        yield 'warning' => [LogLevel::WARNING, Level::Warning];

        yield 'error' => [LogLevel::ERROR, Level::Error];

        yield 'critical' => [LogLevel::CRITICAL, Level::Critical];

        yield 'alert' => [LogLevel::ALERT, Level::Alert];

        yield 'emergency' => [LogLevel::EMERGENCY, Level::Emergency];
    }

    public function testLogDefaultsAndDisabledStateAreApplied(): void
    {
        $defaultConfig = self::config(['log' => []]);

        self::assertFalse($defaultConfig->log);
        self::assertNull($defaultConfig->minimalLogLevel);

        $disabledConfig = self::config([
            'log' => [
                'enable' => false,
                'level'  => LogLevel::ERROR,
            ],
        ]);

        self::assertFalse($disabledConfig->log);
        self::assertSame(Level::Error, $disabledConfig->minimalLogLevel);
    }

    public function testReportConfigurationIsApplied(): void
    {
        $errorLevels = E_ERROR | E_WARNING;
        $config      = self::config([
            'report'              => false,
            'report_error_levels' => $errorLevels,
        ]);

        self::assertFalse($config->report);
        self::assertSame($errorLevels, $config->reportErrorLevels);
    }

    public function testAllTraceLimitsAreApplied(): void
    {
        $traceLimits = [
            'max_spans'                     => 12,
            'max_attributes_per_span'       => 23,
            'max_span_events_per_span'      => 34,
            'max_attributes_per_span_event' => 45,
            'max_attribute_size_in_kb'      => 56,
        ];
        $config = self::config([
            'trace'        => true,
            'trace_limits' => $traceLimits,
        ]);

        self::assertTrue($config->trace);
        self::assertSame($traceLimits, $config->traceLimits);
    }

    public function testMissingTraceLimitsUseFlareDefaults(): void
    {
        $config = self::config([
            'trace_limits' => [
                'max_spans'                => 12,
                'max_attribute_size_in_kb' => 64,
            ],
        ]);

        self::assertSame([
            'max_spans'                     => 12,
            'max_attributes_per_span'       => Tracer::DEFAULT_MAX_ATTRIBUTES_PER_SPAN_LIMIT,
            'max_span_events_per_span'      => Tracer::DEFAULT_MAX_SPAN_EVENTS_PER_SPAN_LIMIT,
            'max_attributes_per_span_event' => Tracer::DEFAULT_MAX_ATTRIBUTES_PER_SPAN_EVENT_LIMIT,
            'max_attribute_size_in_kb'      => 64,
        ], $config->traceLimits);
    }

    /**
     * @param 'always'|'never'      $strategy
     * @param class-string<Sampler> $expectedSampler
     */
    #[DataProvider('provideFixedSamplingStrategyCases')]
    public function testFixedSamplingStrategy(string $strategy, string $expectedSampler): void
    {
        $config = self::config([
            'sampling' => [
                'strategy' => $strategy,
                'rules'    => [],
            ],
        ]);

        self::assertSame($expectedSampler, $config->sampler);
        self::assertSame([], $config->samplerConfig);
    }

    /** @return iterable<string, array{'always'|'never', class-string<Sampler>}> */
    public static function provideFixedSamplingStrategyCases(): iterable
    {
        yield 'always' => ['always', AlwaysSampler::class];

        yield 'never' => ['never', NeverSampler::class];
    }

    public function testRateSamplingWithoutRateOrRulesKeepsDefaults(): void
    {
        $config = self::config([
            'sampling' => [
                'strategy' => 'rate',
                'rules'    => [],
            ],
        ]);

        self::assertSame(RateSampler::class, $config->sampler);
        self::assertSame([], $config->samplerConfig);
    }

    public function testRateSamplingUsesConfiguredRate(): void
    {
        $config = self::config([
            'sampling' => [
                'strategy' => 'rate',
                'rate'     => 0.25,
                'rules'    => [],
            ],
        ]);

        self::assertSame(RateSampler::class, $config->sampler);
        self::assertSame(['rate' => 0.25], $config->samplerConfig);
    }

    /**
     * @param value-of<RuleType>         $type
     * @param class-string<SamplingRule> $expectedClass
     */
    #[DataProvider('provideDynamicSamplingRuleCases')]
    public function testDynamicSamplingRule(
        string $type,
        string $pattern,
        float $rate,
        string $expectedClass,
        EntryPointType $entryPointType,
        string $value,
        ?string $handler,
    ): void {
        $config = self::config([
            'sampling' => [
                'strategy' => 'rate',
                'rate'     => 0.5,
                'rules'    => [
                    [
                        'type'    => $type,
                        'pattern' => $pattern,
                        'rate'    => $rate,
                    ],
                ],
            ],
        ]);

        self::assertSame(DynamicSampler::class, $config->sampler);
        self::assertSame(0.5, $config->samplerConfig['base_rate']);
        self::assertIsArray($config->samplerConfig['rules']);
        self::assertCount(1, $config->samplerConfig['rules']);

        $rule = $config->samplerConfig['rules'][0];
        self::assertInstanceOf(SamplingRule::class, $rule);
        self::assertInstanceOf($expectedClass, $rule);
        self::assertTrue($rule->appliesTo($entryPointType));

        $entryPoint = new EntryPoint($entryPointType, $value);

        if ($handler !== null) {
            $entryPoint->setHandler($handler, null, null);
        }

        self::assertSame($rate, $rule->getMatchedRate($entryPoint));
    }

    /** @return iterable<string, array{value-of<RuleType>, string, float, class-string<SamplingRule>, EntryPointType, string, null|string}> */
    public static function provideDynamicSamplingRuleCases(): iterable
    {
        yield 'url' => [
            RuleType::URL->value,
            'https://example.com/health',
            0.1,
            UrlSamplingRule::class,
            EntryPointType::Web,
            'https://example.com/health',
            null,
        ];

        yield 'path' => [
            RuleType::PATH->value,
            '/health',
            0.2,
            PathSamplingRule::class,
            EntryPointType::Web,
            'https://example.com/health?full=1',
            null,
        ];

        yield 'route' => [
            RuleType::ROUTE->value,
            'app_hello',
            0.3,
            RouteSamplingRule::class,
            EntryPointType::Web,
            '/hello',
            'app_hello',
        ];

        yield 'command' => [
            RuleType::COMMAND->value,
            'app:import',
            0.4,
            CommandSamplingRule::class,
            EntryPointType::Cli,
            'app:import',
            'app:import',
        ];

        yield 'job' => [
            RuleType::JOB->value,
            'App\Message\Import',
            0.5,
            JobSamplingRule::class,
            EntryPointType::Queue,
            'App\Message\Import',
            'App\Message\Import',
        ];
    }

    /**
     * @param value-of<SenderType> $type
     * @param class-string<Sender> $expectedSender
     */
    #[DataProvider('provideSenderAndOptionsAreAppliedCases')]
    public function testSenderAndOptionsAreApplied(string $type, string $expectedSender): void
    {
        $options = ['timeout' => 5];
        $config  = self::config([
            'sender' => [
                'type'    => $type,
                'options' => $options,
            ],
        ]);

        self::assertSame($expectedSender, $config->sender);
        self::assertSame($options, $config->senderConfig);
    }

    /** @return iterable<string, array{value-of<SenderType>, class-string<Sender>}> */
    public static function provideSenderAndOptionsAreAppliedCases(): iterable
    {
        yield 'curl' => [SenderType::CURL->value, CurlSender::class];

        yield 'daemon' => [SenderType::DAEMON->value, DaemonSender::class];

        yield 'guzzle' => [SenderType::GUZZLE->value, GuzzleSender::class];

        yield 'null' => [SenderType::NULL->value, NullSender::class];
    }

    #[DataProvider('provideCollectOptions')]
    public function testCollectOptionCanBeEnabled(string $option, CollectType $collectType): void
    {
        $config = self::config([
            'collect' => [$option => true],
        ]);

        self::assertArrayHasKey($collectType->value, $config->collects);
        self::assertSame($collectType, $config->collects[$collectType->value]['type']);
        self::assertArrayNotHasKey('ignored', $config->collects[$collectType->value]);
    }

    #[DataProvider('provideCollectOptions')]
    public function testCollectOptionCanBeIgnored(string $option, CollectType $collectType): void
    {
        $config = self::config([
            'collect' => [$option => false],
        ]);

        self::assertArrayHasKey($collectType->value, $config->collects);
        self::assertSame($collectType, $config->collects[$collectType->value]['type']);
        self::assertTrue($config->collects[$collectType->value]['ignored']);
    }

    /** @return iterable<string, array{string, CollectType}> */
    public static function provideCollectOptions(): iterable
    {
        yield 'errors with traces' => ['errors_with_traces', CollectType::ErrorsWithTraces];

        yield 'dumps' => ['dumps', CollectType::Dumps];

        yield 'context' => ['context', CollectType::Context];

        yield 'commands' => ['commands', CollectType::Commands];

        yield 'requests' => ['requests', CollectType::Requests];

        yield 'cache events' => ['cache_events', CollectType::Cache];

        yield 'logs with errors' => ['logs_with_errors', CollectType::LogsWithErrors];

        yield 'queries' => ['queries', CollectType::Queries];

        yield 'transactions' => ['transactions', CollectType::Transactions];

        yield 'external http' => ['external_http', CollectType::ExternalHttp];

        yield 'filesystem operations' => ['filesystem_operations', CollectType::Filesystem];

        yield 'git info' => ['git_info', CollectType::GitInfo];

        yield 'views' => ['views', CollectType::Views];

        yield 'glows' => ['glows', CollectType::Glows];

        yield 'stack frame arguments' => ['stack_frame_arguments', CollectType::StackFrameArguments];

        yield 'server info' => ['server_info', CollectType::ServerInfo];
    }

    public function testJobsAreNotCollectedWithoutDefaultsOrExplicitConfiguration(): void
    {
        $config = self::config();

        self::assertArrayNotHasKey(CollectType::Jobs->value, $config->collects);
    }

    /**
     * @param array<string, mixed> $jobConfig
     * @param list<string>         $expectedIgnoredMessages
     */
    #[DataProvider('provideJobConfigurationCases')]
    public function testJobConfiguration(array $jobConfig, bool $expectedIgnored, array $expectedIgnoredMessages): void
    {
        $config = self::config($jobConfig);
        $jobs   = $config->collects[CollectType::Jobs->value];

        self::assertSame($expectedIgnored, $jobs['ignored'] ?? false);
        self::assertSame($expectedIgnoredMessages, $jobs['options']['ignored_classes']);
    }

    /** @return iterable<string, array{array<string, mixed>, bool, list<string>}> */
    public static function provideJobConfigurationCases(): iterable
    {
        yield 'defaults enable jobs' => [
            ['use_defaults' => true],
            false,
            [],
        ];

        yield 'explicitly enabled without defaults' => [
            [
                'collect' => [
                    'jobs' => [
                        'enable'           => true,
                        'ignored_messages' => ['App\Message\Import'],
                    ],
                ],
            ],
            false,
            ['App\Message\Import'],
        ];

        yield 'explicitly disabled without defaults' => [
            [
                'collect' => [
                    'jobs' => [
                        'enable'           => false,
                        'ignored_messages' => ['App\Message\Import'],
                    ],
                ],
            ],
            true,
            ['App\Message\Import'],
        ];

        yield 'disabled with defaults' => [
            [
                'use_defaults' => true,
                'collect'      => [
                    'jobs' => ['enable' => false],
                ],
            ],
            true,
            [],
        ];

        yield 'enabled with defaults' => [
            [
                'use_defaults' => true,
                'collect'      => [
                    'jobs' => ['enable' => true],
                ],
            ],
            false,
            [],
        ];
    }

    public function testCensorConfigurationCanBeEnabled(): void
    {
        $config = self::config([
            'censor' => [
                'client_ips'  => true,
                'cookies'     => true,
                'session'     => true,
                'headers'     => ['Authorization', 'X-Secret'],
                'body_fields' => ['password', 'token'],
            ],
        ]);

        self::assertTrue($config->censorClientIps);
        self::assertTrue($config->censorCookies);
        self::assertTrue($config->censorSession);
        self::assertSame(['Authorization', 'X-Secret'], $config->censorHeaders);
        self::assertSame(['password', 'token'], $config->censorBodyFields);
    }

    public function testCensorConfigurationCanBeDisabled(): void
    {
        $config = self::config([
            'censor' => [
                'client_ips'  => false,
                'cookies'     => false,
                'session'     => false,
                'headers'     => [],
                'body_fields' => [],
            ],
        ]);

        self::assertFalse($config->censorClientIps);
        self::assertFalse($config->censorCookies);
        self::assertFalse($config->censorSession);
        self::assertSame([], $config->censorHeaders);
        self::assertSame([], $config->censorBodyFields);
    }

    public function testApplicationConfigurationIsApplied(): void
    {
        $config = self::config([
            'application' => [
                'name'    => 'Shop',
                'version' => '1.2.3',
                'stage'   => 'production',
                'path'    => '/srv/shop',
            ],
        ]);

        self::assertSame('Shop', $config->applicationName);
        self::assertSame('1.2.3', $config->applicationVersion);
        self::assertSame('production', $config->applicationStage);
        self::assertSame('/srv/shop', $config->applicationPath);
    }

    public function testEmptyOptionalSectionsKeepFlareDefaults(): void
    {
        $config = self::config([
            'log'          => [],
            'trace_limits' => [],
            'collect'      => [],
            'censor'       => [],
            'application'  => [],
        ]);

        self::assertFalse($config->log);
        self::assertNull($config->minimalLogLevel);
        self::assertTrue($config->report);
        self::assertNull($config->reportErrorLevels);
        self::assertTrue($config->trace);
        self::assertNull($config->traceLimits);
        self::assertSame([], $config->collects);
        self::assertSame([], $config->censorHeaders);
        self::assertSame([], $config->censorBodyFields);
        self::assertSame('PHP application', $config->applicationName);
        self::assertNull($config->applicationVersion);
        self::assertNull($config->applicationStage);
        self::assertNull($config->applicationPath);
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function config(array $config = []): FlareConfig
    {
        return FlareConfig::fromSymfonyConfig([
            'key'          => '  test-key  ',
            'use_defaults' => false,
            ...$config,
        ]);
    }
}
