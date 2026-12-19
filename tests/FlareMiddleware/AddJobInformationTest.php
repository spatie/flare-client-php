<?php

use Spatie\FlareClient\Enums\SpanEventType;
use Spatie\FlareClient\Enums\SpanType;
use Spatie\FlareClient\FlareConfig;
use Spatie\FlareClient\FlareMiddleware\AddJobInformation;
use Spatie\FlareClient\Tests\Shared\FakeApi;
use Spatie\FlareClient\Tests\Shared\FakeIds;

beforeEach(function () {
    AddJobInformation::clearLatestJobInfo();
});

it('switches the entry point, attaches the failed job span, and propagates the tracking uuid onto the next report', function () {
    FakeIds::setup()->nextUuid('job-tracking-uuid');

    $flare = setupFlare(
        fn (FlareConfig $config) => $config->collectJobs(withErrors: false),
        alwaysSampleTraces: true,
        isUsingSubtasks: true,
    );

    $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\SendJob');
    $flare->job()->recordFailed(new Exception('Job failed'));

    $flare->report(new Exception('Boom'));

    $report = FakeApi::lastReport()
        ->expectTrackingUuid('job-tracking-uuid')
        ->expectAttribute('flare.entry_point.type', 'queue')
        ->expectAttribute('flare.entry_point.value', 'App\\Jobs\\SendJob')
        ->expectAttribute('flare.entry_point.handler.identifier', 'App\\Jobs\\Send')
        ->expectAttribute('flare.entry_point.handler.name', 'App\\Jobs\\SendJob')
        ->expectAttribute('flare.entry_point.handler.type', 'php_job')
        ->expectEventCount(1, SpanType::Job);

    $report->expectEvent(SpanType::Job)
        ->expectType(SpanType::Job)
        ->expectAttribute('flare.entry_point.handler.identifier', 'App\\Jobs\\Send')
        ->expectAttribute('flare.entry_point.handler.name', 'App\\Jobs\\SendJob')
        ->expectAttribute('flare.entry_point.value', 'App\\Jobs\\SendJob');

    $jobSpan = FakeApi::lastTrace()
        ->expectSpanCount(1, SpanType::Job)
        ->expectSpan(SpanType::Job)
        ->expectName('Job - App\\Jobs\\Send')
        ->expectType(SpanType::Job)
        ->expectAttribute('flare.entry_point.type', 'queue')
        ->expectAttribute('flare.entry_point.value', 'App\\Jobs\\SendJob')
        ->expectAttribute('flare.entry_point.handler.identifier', 'App\\Jobs\\Send')
        ->expectAttribute('flare.entry_point.handler.name', 'App\\Jobs\\SendJob')
        ->expectAttribute('flare.entry_point.handler.type', 'php_job')
        ->expectSpanEventCount(1, SpanEventType::Exception);

    $jobSpan->expectSpanEvent(SpanEventType::Exception)
        ->expectName('Exception - '.Exception::class)
        ->expectType(SpanEventType::Exception)
        ->expectAttribute('exception.id', 'job-tracking-uuid')
        ->expectAttribute('exception.message', 'Job failed')
        ->expectAttribute('exception.type', Exception::class);

    expect(AddJobInformation::$usedTrackingUuid)->toBeNull();
    expect(AddJobInformation::$latestJob)->toBeNull();
});

it('keeps what was recorded during a failed job for the next report', function (bool $jobsWithErrors) {
    $flare = setupFlare(
        fn (FlareConfig $config) => $config
            ->collectJobs(withErrors: $jobsWithErrors)
            ->collectQueries()
            ->collectGlows()
            ->collectContext(),
        alwaysSampleTraces: true,
        isUsingSubtasks: true,
    );

    $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\SendJob');
    $flare->context('order_id', 123);
    $flare->query()->record('select * from orders', duration: 100);
    $flare->glow()->record('Fetched the order');
    $flare->job()->recordFailed(new Exception('Job failed'));

    $flare->report(new Exception('Job failed'));

    FakeApi::lastReport()
        ->expectAttribute('context.custom', ['order_id' => 123])
        ->expectEventCount(1, SpanType::Query)
        ->expectEventCount(1, SpanEventType::Glow)
        ->expectEventCount(1, SpanType::Job);
})->with(['jobs with errors' => true, 'jobs without errors' => false]);

it('keeps the context of a failed job that is ignored', function () {
    $flare = setupFlare(
        fn (FlareConfig $config) => $config->collectJobs(ignoredClasses: ['App\\Jobs\\SendJob'])->collectContext(),
        alwaysSampleTraces: true,
        isUsingSubtasks: true,
    );

    $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\SendJob');
    $flare->context('order_id', 123);
    $flare->job()->recordFailed(new Exception('Job failed'));

    $flare->report(new Exception('Job failed'));

    FakeApi::lastReport()
        ->expectAttribute('context.custom', ['order_id' => 123])
        ->expectEventCount(0, SpanType::Job);
});

it('merges context added after the job failed into the context of the job', function () {
    $flare = setupFlare(fn (FlareConfig $config) => $config->collectJobs()->collectContext(), alwaysSampleTraces: true, isUsingSubtasks: true);

    $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\SendJob');
    $flare->context(['order_id' => 123, 'step' => 'charge']);
    $flare->job()->recordFailed(new Exception('Job failed'));

    $flare->context('step', 'handle exception');
    $flare->report(new Exception('Job failed'));

    FakeApi::lastReport()->expectAttribute('context.custom', ['order_id' => 123, 'step' => 'handle exception']);
});

it('replaces a value of the job with the one added after the job failed', function (array $handlerValue) {
    $flare = setupFlare(fn (FlareConfig $config) => $config->collectJobs()->collectContext(), alwaysSampleTraces: true, isUsingSubtasks: true);

    $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\SendJob');
    $flare->context(['order_id' => 123, 'pending_ids' => ['first', 'second']]);
    $flare->job()->recordFailed(new Exception('Job failed'));

    $flare->context('pending_ids', $handlerValue);
    $flare->report(new Exception('Job failed'));

    FakeApi::lastReport()->expectAttribute('context.custom', ['order_id' => 123, 'pending_ids' => $handlerValue]);
})->with(['cleared' => [[]], 'replaced' => [['replacement']]]);

it('does not add what was recorded during a failed job to later reports', function () {
    $flare = setupFlare(fn (FlareConfig $config) => $config->collectJobs()->collectQueries()->collectContext(), alwaysSampleTraces: true, isUsingSubtasks: true);

    $flare->job()->recordStartFromJob('App\\Jobs\\Send', 'App\\Jobs\\SendJob');
    $flare->context('order_id', 123);
    $flare->query()->record('select * from orders', duration: 100);
    $flare->job()->recordFailed(new Exception('Job failed'));

    // An exception that is never reported, followed by the next job on the same worker.
    $flare->job()->recordStartFromJob('App\\Jobs\\Other', 'App\\Jobs\\OtherJob');
    $flare->job()->recordFailed(new Exception('Other job failed'));
    $flare->report(new Exception('Other job failed'));

    FakeApi::lastReport()
        ->expectMissingAttribute('context.custom')
        ->expectEventCount(0, SpanType::Query);

    $flare->report(new Exception('Outside a job'));

    FakeApi::lastReport()
        ->expectMissingAttribute('context.custom')
        ->expectEventCount(0, SpanType::Job);
});

it('is a no-op when no job has run before the report', function () {
    $flare = setupFlare(fn (FlareConfig $config) => $config->collectJobs());

    $flare->report(new Exception('Boom'));

    FakeApi::lastReport()->expectEventCount(0, SpanType::Job);

    expect(AddJobInformation::$usedTrackingUuid)->toBeNull();
    expect(AddJobInformation::$latestJob)->toBeNull();
});
