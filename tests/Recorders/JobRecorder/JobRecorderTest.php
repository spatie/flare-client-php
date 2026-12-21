<?php

use Spatie\FlareClient\Enums\EntryPointType;
use Spatie\FlareClient\Enums\SpanEventType;
use Spatie\FlareClient\Enums\SpanStatusCode;
use Spatie\FlareClient\Enums\SpanType;
use Spatie\FlareClient\FlareConfig;
use Spatie\FlareClient\FlareMiddleware\AddJobInformation;
use Spatie\FlareClient\Memory\SystemMemory;
use Spatie\FlareClient\Sampling\SamplingRule;
use Spatie\FlareClient\Tests\Shared\FakeIds;
use Spatie\FlareClient\Tests\Shared\FakeMemory;

beforeEach(function () {
    AddJobInformation::clearLatestJobInfo();
});

it('records a job span with the expected attributes', function () {
    $flare = setupFlare(fn (FlareConfig $config) => $config->collectJobs(), alwaysSampleTraces: true);

    $flare->tracer->startTrace();

    $span = $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\Send');

    expect($span)->not()->toBeNull();
    expect($span->name)->toBe('Job - App\\Jobs\\Send');
    expect($span->attributes)
        ->toHaveKey('flare.span_type', SpanType::Job)
        ->toHaveKey('flare.entry_point.type', EntryPointType::Queue->value)
        ->toHaveKey('flare.entry_point.value', 'App\\Jobs\\Send')
        ->toHaveKey('flare.entry_point.handler.identifier', 'App\\Jobs\\Send')
        ->toHaveKey('flare.entry_point.handler.name', 'App\\Jobs\\Send')
        ->toHaveKey('flare.entry_point.handler.type', 'php_job');
});

it('falls back to the job name for the entry point value when no class is provided', function () {
    $flare = setupFlare(fn (FlareConfig $config) => $config->collectJobs(), alwaysSampleTraces: true);

    $flare->tracer->startTrace();

    $span = $flare->job()->recordStartFromJob('legacy-handler');

    expect($span->attributes)
        ->toHaveKey('flare.entry_point.value', 'legacy-handler')
        ->toHaveKey('flare.entry_point.handler.identifier', 'legacy-handler')
        ->toHaveKey('flare.entry_point.handler.name', null);
});

it('merges additional attributes into the started span', function () {
    $flare = setupFlare(fn (FlareConfig $config) => $config->collectJobs(), alwaysSampleTraces: true);

    $flare->tracer->startTrace();

    $span = $flare->job()->recordStartFromJob(
        'App\\Jobs\\Send',
        'App\\Jobs\\Send',
        attributes: ['custom.key' => 'custom-value'],
    );

    expect($span->attributes)->toHaveKey('custom.key', 'custom-value');
});

it('uses a custom entry point handler type when provided', function () {
    $flare = setupFlare(fn (FlareConfig $config) => $config->collectJobs(), alwaysSampleTraces: true);

    $flare->tracer->startTrace();

    $provider = new class('App\\Jobs\\Send', 'App\\Jobs\\Send') extends \Spatie\FlareClient\AttributesProviders\PhpJobAttributesProvider implements \Spatie\FlareClient\Contracts\EntryPointHandlerProvider {
        public function entryPointHandlerName(): ?string
        {
            return null;
        }

        public function entryPointHandlerType(): ?string
        {
            return 'custom_handler';
        }

        public function entryPointHandlerIdentifier(): ?string
        {
            return null;
        }
    };

    $span = $flare->job()->recordStart($provider);

    expect($span->attributes)->toHaveKey('flare.entry_point.handler.type', 'custom_handler');
});

it('records the end of a job and includes peak memory usage', function () {
    FakeMemory::setup()->nextMemoryUsage(8 * 1024 * 1024);

    $flare = setupFlare(fn (FlareConfig $config) => $config->collectJobs(), alwaysSampleTraces: true);

    $flare->tracer->startTrace();
    $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\Send');
    $span = $flare->job()->recordEnd(['custom.key' => 'value']);

    expect($span)->not()->toBeNull();
    expect($span->end)->not()->toBeNull();
    expect($span->attributes)
        ->toHaveKey('flare.peak_memory_usage', 8 * 1024 * 1024)
        ->toHaveKey('custom.key', 'value');
})->skip(! SystemMemory::phpVersionCanTrackMemory(), 'Peak memory usage cannot be tracked before PHP 8.2');

it('pauses sampling for an ignored job by name and resumes after recordEnd in non-subtask mode', function () {
    $flare = setupFlare(
        fn (FlareConfig $config) => $config->collectJobs(ignoredClasses: ['ignore-me']),
        alwaysSampleTraces: true,
    );

    $flare->tracer->startTrace();

    $span = $flare->job()->recordStartFromJob('ignore-me');

    expect($span)->toBeNull();
    expect($flare->tracer->isSampling())->toBeFalse();
    expect($flare->tracer->isSamplingPaused())->toBeTrue();

    $flare->job()->recordEnd();

    expect($flare->tracer->isSampling())->toBeTrue();
    expect($flare->tracer->isSamplingPaused())->toBeFalse();
});

it('pauses sampling for an ignored job by class and resumes after recordFailed in non-subtask mode', function () {
    $flare = setupFlare(
        fn (FlareConfig $config) => $config->collectJobs(ignoredClasses: ['App\\Jobs\\IgnoreMe']),
        alwaysSampleTraces: true,
    );

    $flare->tracer->startTrace();

    $span = $flare->job()->recordStartFromJob('something', 'App\\Jobs\\IgnoreMe');

    expect($span)->toBeNull();
    expect($flare->tracer->isSampling())->toBeFalse();
    expect($flare->tracer->isSamplingPaused())->toBeTrue();

    $flare->job()->recordFailed(new Exception('Failed'));

    expect($flare->tracer->isSampling())->toBeTrue();
    expect($flare->tracer->isSamplingPaused())->toBeFalse();
});

it('pauses sampling for an ignored job matched by wildcard in non-subtask mode', function () {
    $flare = setupFlare(
        fn (FlareConfig $config) => $config->collectJobs(ignoredClasses: ['App\\Jobs\\Internal\\*']),
        alwaysSampleTraces: true,
    );

    $flare->tracer->startTrace();

    $span = $flare->job()->recordStartFromJob('App\\Jobs\\Internal\\Cleanup', 'App\\Jobs\\Internal\\Cleanup');

    expect($span)->toBeNull();
    expect($flare->tracer->isSamplingPaused())->toBeTrue();

    $flare->job()->recordEnd();

    expect($flare->tracer->isSamplingPaused())->toBeFalse();
});

it('drops nested spans created while sampling is paused for an ignored job', function () {
    $flare = setupFlare(
        fn (FlareConfig $config) => $config->collectJobs(ignoredClasses: ['App\\Jobs\\Ignored']),
        alwaysSampleTraces: true,
    );

    $flare->tracer->startTrace();
    $flare->tracer->startSpan('Parent');

    $countBefore = count($flare->tracer->currentTrace());

    $flare->job()->recordStartFromJob('App\\Jobs\\Ignored', 'App\\Jobs\\Ignored');

    $flare->tracer->startSpan('Inside paused');

    $flare->job()->recordEnd();

    $countAfter = count($flare->tracer->currentTrace());

    expect($countAfter)->toBe($countBefore);
});

it('clears stale AddJobInformation state when starting a new job', function () {
    $flare = setupFlare(fn (FlareConfig $config) => $config->collectJobs(), alwaysSampleTraces: true);

    AddJobInformation::setUsedTrackingUuid('previous-uuid');

    $flare->tracer->startTrace();
    $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\Send');

    expect(AddJobInformation::$usedTrackingUuid)->toBeNull();
    expect(AddJobInformation::$latestJob)->toBeNull();
    expect(AddJobInformation::$entryPoint)->toBeNull();
});

it('records a failed job span with status, exception event, and exception id in non-subtask mode', function () {
    FakeIds::setup()->nextUuid('fake-uuid');

    $flare = setupFlare(fn (FlareConfig $config) => $config->collectJobs(), alwaysSampleTraces: true);

    $flare->tracer->startTrace();
    $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\Send');
    $span = $flare->job()->recordFailed(new Exception('Failed'));

    expect($span->end)->not()->toBeNull();
    expect($span->status?->code)->toBe(SpanStatusCode::Error);
    expect($span->status?->message)->toBe('Failed');

    expect($span->events)->toHaveCount(1);
    expect($span->events[0]->name)->toBe('Exception - '.Exception::class);
    expect($span->events[0]->attributes)
        ->toHaveKey('exception.id', 'fake-uuid')
        ->toHaveKey('flare.span_event_type', SpanEventType::Exception)
        ->toHaveKey('exception.message', 'Failed')
        ->toHaveKey('exception.type', Exception::class);
});

it('does not write to AddJobInformation when recordFailed runs in non-subtask mode', function () {
    $flare = setupFlare(fn (FlareConfig $config) => $config->collectJobs(), alwaysSampleTraces: true);

    $flare->tracer->startTrace();
    $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\Send');
    $flare->job()->recordFailed(new Exception('Failed'));

    expect(AddJobInformation::$usedTrackingUuid)->toBeNull();
    expect(AddJobInformation::$latestJob)->toBeNull();
    expect(AddJobInformation::$entryPoint)->toBeNull();
});

it('merges additional attributes when recording a failed job', function () {
    $flare = setupFlare(fn (FlareConfig $config) => $config->collectJobs(), alwaysSampleTraces: true);

    $flare->tracer->startTrace();
    $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\Send');
    $span = $flare->job()->recordFailed(new Exception('Failed'), ['custom.key' => 'value']);

    expect($span->attributes)->toHaveKey('custom.key', 'value');
});

it('starts a subtask trace from a traceparent in subtask mode', function () {
    $traceparent = '00-1234567890abcdef1234567890abcdef-fedcba9876543210-01';

    $flare = setupFlare(
        fn (FlareConfig $config) => $config->collectJobs(),
        alwaysSampleTraces: true,
        isUsingSubtasks: true,
    );

    $span = $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\Send', traceparent: $traceparent);

    expect($span)->not()->toBeNull();
    expect($span->traceId)->toBe('1234567890abcdef1234567890abcdef');
});

it('follows the upstream sampling of a job even when configured not to trust it', function () {
    $traceparent = '00-1234567890abcdef1234567890abcdef-fedcba9876543210-01';

    $flare = setupFlare(
        fn (FlareConfig $config) => $config->collectJobs()->sampleRate(0)->trustUpstreamSampling(false),
        isUsingSubtasks: true,
    );

    $span = $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\Send', traceparent: $traceparent);

    expect($span)->not()->toBeNull();
    expect($span->traceId)->toBe('1234567890abcdef1234567890abcdef');
});

it('unsamples the subtask trace when an ignored job is started in subtask mode', function () {
    $traceparent = '00-1234567890abcdef1234567890abcdef-fedcba9876543210-01';

    $flare = setupFlare(
        fn (FlareConfig $config) => $config->collectJobs(ignoredClasses: ['App\\Jobs\\Ignored']),
        alwaysSampleTraces: true,
        isUsingSubtasks: true,
    );

    $span = $flare->job()->recordStartFromJob('App\\Jobs\\Ignored', 'App\\Jobs\\Ignored', traceparent: $traceparent);

    expect($span)->toBeNull();
    expect($flare->tracer->isSampling())->toBeFalse();
});

it('writes the failed span, tracking uuid, and entry point onto AddJobInformation in subtask mode', function () {
    FakeIds::setup()->nextUuid('fake-uuid');

    $flare = setupFlare(
        fn (FlareConfig $config) => $config->collectJobs(),
        alwaysSampleTraces: true,
        isUsingSubtasks: true,
    );

    $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\Send');
    $span = $flare->job()->recordFailed(new Exception('Failed'));

    expect(AddJobInformation::$usedTrackingUuid)->toBe('fake-uuid');
    expect(AddJobInformation::$latestJob)->toBe($span);
    expect(AddJobInformation::$entryPoint)->not()->toBeNull();
    expect(AddJobInformation::$entryPoint->handlerIdentifier)->toBe('App\\Jobs\\Send');
});


it('handles a retry loop cleanly in subtask mode', function () {
    FakeIds::setup()->nextUuid('uuid-1')->nextUuid('uuid-2');

    $flare = setupFlare(
        fn (FlareConfig $config) => $config->collectJobs(),
        alwaysSampleTraces: true,
        isUsingSubtasks: true,
    );

    $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\Send');
    $span1 = $flare->job()->recordFailed(new Exception('first attempt'));

    expect(AddJobInformation::$usedTrackingUuid)->toBe('uuid-1');
    expect(AddJobInformation::$latestJob)->toBe($span1);

    $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\Send');

    expect(AddJobInformation::$usedTrackingUuid)->toBeNull();
    expect(AddJobInformation::$latestJob)->toBeNull();
    expect(AddJobInformation::$entryPoint)->toBeNull();

    $span2 = $flare->job()->recordFailed(new Exception('second attempt'));

    expect(AddJobInformation::$usedTrackingUuid)->toBe('uuid-2');
    expect(AddJobInformation::$latestJob)->toBe($span2);
});

it('lets a job sampling rule override an inherited sampled parent decision', function () {
    $traceparent = '00-1234567890abcdef1234567890abcdef-fedcba9876543210-01';

    $flare = setupFlare(
        fn (FlareConfig $config) => $config
            ->collectJobs()
            ->sampleTracesDynamic(baseRate: 1.0, rules: [SamplingRule::forJob('App\\Jobs\\Send', 0)]),
        isUsingSubtasks: true,
    );

    $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\Send', traceparent: $traceparent);

    expect($flare->tracer->isSampling())->toBeFalse();
    expect($flare->tracer->currentTrace())->toBeEmpty();
});

it('keeps the parent trace when a job sampling rule agrees with a sampled parent', function () {
    $traceparent = '00-1234567890abcdef1234567890abcdef-fedcba9876543210-01';

    $flare = setupFlare(
        fn (FlareConfig $config) => $config
            ->collectJobs()
            ->sampleTracesDynamic(baseRate: 0, rules: [SamplingRule::forJob('App\\Jobs\\Send', 1.0)]),
        isUsingSubtasks: true,
    );

    $span = $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\Send', traceparent: $traceparent);

    expect($span)->not()->toBeNull();
    expect($span->traceId)->toBe('1234567890abcdef1234567890abcdef');
});

it('starts a new trace when a job sampling rule overrides an unsampled parent', function () {
    FakeIds::setup()->nextTraceId('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');

    $traceparent = '00-1234567890abcdef1234567890abcdef-fedcba9876543210-00';

    $flare = setupFlare(
        fn (FlareConfig $config) => $config
            ->collectJobs()
            ->sampleTracesDynamic(baseRate: 0, rules: [SamplingRule::forJob('App\\Jobs\\Send', 1.0)]),
        isUsingSubtasks: true,
    );

    $span = $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\Send', traceparent: $traceparent);

    expect($span)->not()->toBeNull();
    expect($span->traceId)->toBe('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
    expect($span->parentSpanId)->toBeNull();
});

it('keeps inheriting an unsampled parent when no job sampling rule matches', function () {
    $traceparent = '00-1234567890abcdef1234567890abcdef-fedcba9876543210-00';

    $flare = setupFlare(
        fn (FlareConfig $config) => $config
            ->collectJobs()
            ->sampleTracesDynamic(baseRate: 1.0, rules: [SamplingRule::forJob('App\\Jobs\\Other', 1.0)]),
        isUsingSubtasks: true,
    );

    $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\Send', traceparent: $traceparent);

    expect($flare->tracer->isSampling())->toBeFalse();
    expect($flare->tracer->currentTrace())->toBeEmpty();
});

it('applies a job sampling rule to a job dispatched without a traceparent', function () {
    $flare = setupFlare(
        fn (FlareConfig $config) => $config
            ->collectJobs()
            ->sampleTracesDynamic(baseRate: 0, rules: [SamplingRule::forJob('App\\Jobs\\Send', 1.0)]),
        isUsingSubtasks: true,
    );

    $span = $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\Send');

    expect($span)->not()->toBeNull();
});
