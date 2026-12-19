<?php

namespace Spatie\FlareClient\FlareMiddleware;

use Closure;
use Spatie\FlareClient\EntryPoint\EntryPoint;
use Spatie\FlareClient\Recorders\ContextRecorder\ContextRecorder;
use Spatie\FlareClient\Recorders\SpanEventsRecorder;
use Spatie\FlareClient\Recorders\SpansRecorder;
use Spatie\FlareClient\ReportFactory;
use Spatie\FlareClient\Spans\Span;
use Spatie\FlareClient\Spans\SpanEvent;
use Spatie\FlareClient\Support\Recorders;

class AddJobInformation implements FlareMiddleware
{
    public static ?string $usedTrackingUuid = null;

    public static ?Span $latestJob = null;

    public static ?EntryPoint $entryPoint = null;

    /** @var array<int, Span|SpanEvent> */
    public static array $events = [];

    /** @var array<string, array<int|string, mixed>> */
    public static array $context = [];

    public function handle(ReportFactory $report, Closure $next): ReportFactory
    {
        if ($entryPoint = static::$entryPoint) {
            $report->addAttributes($entryPoint->toAttributes());

            static::$entryPoint = null;
        }

        foreach (static::$events as $event) {
            // The job itself is added below, also when jobs are not collected with errors.
            if ($event !== static::$latestJob) {
                $event instanceof Span ? $report->span($event) : $report->spanEvent($event);
            }
        }

        static::$events = [];

        if ($latestJob = static::$latestJob) {
            $report->span($latestJob);

            static::$latestJob = null;
        }

        foreach (static::$context as $group => $context) {
            // Context added since the job failed is already on the report and replaces the value of the job for the same key.
            $report->addAttribute($group, array_replace($context, $report->attributes[$group] ?? []));
        }

        static::$context = [];

        if (static::$usedTrackingUuid) {
            $report->trackingUuid(static::$usedTrackingUuid);

            static::$usedTrackingUuid = null;
        }

        return $next($report);
    }

    public static function clearLatestJobInfo(): void
    {
        self::$latestJob = null;
        self::$usedTrackingUuid = null;
        self::$entryPoint = null;
        self::$events = [];
        self::$context = [];
    }

    public static function keepRecorded(Recorders $recorders): void
    {
        self::$events = [];
        self::$context = [];

        foreach ($recorders->all() as $recorder) {
            if ($recorder instanceof SpanEventsRecorder) {
                array_push(self::$events, ...$recorder->getSpanEvents());
            }

            if ($recorder instanceof SpansRecorder) {
                array_push(self::$events, ...$recorder->getSpans());
            }

            if ($recorder instanceof ContextRecorder) {
                self::$context = $recorder->toArray();
            }
        }
    }

    public static function setLatestJob(
        Span $job,
    ): void {
        self::$latestJob = $job;
    }

    public static function setUsedTrackingUuid(
        string $uuid,
    ): void {
        self::$usedTrackingUuid = $uuid;
    }

    public static function setEntryPoint(
        EntryPoint $entryPoint,
    ): void {
        self::$entryPoint = $entryPoint;
    }
}
