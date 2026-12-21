<?php

namespace Spatie\FlareClient\Support;

use Closure;
use Spatie\FlareClient\Api;
use Spatie\FlareClient\EntryPoint\EntryPointResolver;
use Spatie\FlareClient\Enums\AddSpanResult;
use Spatie\FlareClient\Enums\LifecycleStage;
use Spatie\FlareClient\Enums\SpanType;
use Spatie\FlareClient\Logger;
use Spatie\FlareClient\Memory\Memory;
use Spatie\FlareClient\Recorders\SpansRecorder;
use Spatie\FlareClient\Resources\Resource;
use Spatie\FlareClient\Spans\Span;
use Spatie\FlareClient\Time\Time;
use Spatie\FlareClient\Time\TimeHelper;
use Spatie\FlareClient\Tracer;

class Lifecycle
{
    public readonly bool $usesSubtasks;

    protected Span|AddSpanResult|null $applicationSpan = null;

    protected Span|AddSpanResult|null $registeringSpan = null;

    protected Span|AddSpanResult|null $bootingSpan = null;

    protected Span|AddSpanResult|null $terminatingSpan = null;

    protected bool $resetRecordersOnNextSubtask = false;

    /**
     * @param Closure():bool|null $isUsingSubtasksClosure
     */
    public function __construct(
        protected Api $api,
        protected Time $time,
        protected Memory $memory,
        protected Logger $logger,
        protected Tracer $tracer,
        protected Recorders $recorders,
        protected SentReports $sentReports,
        protected Resource $resource,
        protected EntryPointResolver $entryPointResolver,
        protected LifecycleStage $stage = LifecycleStage::Idle,
        protected ?Closure $isUsingSubtasksClosure = null,
    ) {
        $this->usesSubtasks = $this->isUsingSubtasks();

        register_shutdown_function([$this, 'shutdown']);
    }

    protected function isUsingSubtasks(): bool
    {
        if ($this->isUsingSubtasksClosure) {
            return ($this->isUsingSubtasksClosure)();
        }

        return false;
    }

    public function start(
        ?int $timeUnixNano = null,
        array $attributes = [],
        ?string $traceparent = null,
    ): void {
        if ($this->usesSubtasks || $this->stage === LifecycleStage::Started) {
            return;
        }

        if ($this->stage !== LifecycleStage::Idle) {
            $this->trash();

            return;
        }

        $this->stage = LifecycleStage::Started;

        $this->tracer->startTrace(traceParent: $traceparent);

        if ($this->tracer->sampling === false) {
            return;
        }

        $serviceName = $this->resource->serviceName;

        $timeUnixNano ??= match (true) {
            array_key_exists('REQUEST_TIME_FLOAT', $_SERVER) => TimeHelper::phpMicroTime($_SERVER['REQUEST_TIME_FLOAT']),
            default => $this->time->getCurrentTime(),
        };

        $this->applicationSpan = $this->tracer->startSpan(
            $serviceName ? "App - {$serviceName}" : 'App',
            time: $timeUnixNano,
            attributes: [
                'flare.span_type' => SpanType::Application,
                ...$attributes,
            ],
        );
    }

    public function register(
        ?int $timeUnixNano = null,
        array $attributes = [],
    ): void {
        if ($this->usesSubtasks || $this->stage === LifecycleStage::Registering) {
            return;
        }

        if ($this->stage !== LifecycleStage::Started) {
            $this->trash();

            return;
        }

        $this->stage = LifecycleStage::Registering;

        if ($this->tracer->sampling === false) {
            return;
        }

        $this->registeringSpan = $this->tracer->startSpan(
            name: "Registering App",
            time: $timeUnixNano,
            attributes: [
                'flare.span_type' => SpanType::ApplicationRegistration,
                ...$attributes,
            ],
        );
    }

    public function registered(
        ?int $timeUnixNano = null,
        array $additionalAttributes = [],
    ): void {
        if ($this->usesSubtasks || $this->stage === LifecycleStage::Registered) {
            return;
        }

        if ($this->stage !== LifecycleStage::Registering) {
            $this->trash();

            return;
        }

        $this->stage = LifecycleStage::Registered;

        if ($this->tracer->sampling === false) {
            return;
        }

        if (! $this->registeringSpan instanceof Span) {
            return;
        }

        $this->tracer->endSpan(
            span: $this->registeringSpan,
            time: $timeUnixNano ?? $this->time->getCurrentTime(),
            additionalAttributes: $additionalAttributes,
        );
    }

    public function boot(
        ?int $timeUnixNano = null,
        array $attributes = [],
    ): void {
        if ($this->usesSubtasks || $this->stage === LifecycleStage::Booting) {
            return;
        }

        if ($this->stage === LifecycleStage::Registering) {
            $this->registered();
        }

        if ($this->stage !== LifecycleStage::Registered && $this->stage !== LifecycleStage::Started) {
            $this->trash();

            return;
        }

        $this->stage = LifecycleStage::Booting;

        if ($this->tracer->sampling === false) {
            return;
        }

        $this->bootingSpan = $this->tracer->startSpan(
            name: "Booting App",
            time: $timeUnixNano ?? $this->time->getCurrentTime(),
            attributes: [
                'flare.span_type' => SpanType::ApplicationBoot,
                ...$attributes,
            ],
        );
    }

    public function booted(
        ?int $timeUnixNano = null,
        array $additionalAttributes = [],
    ): void {
        if ($this->usesSubtasks || $this->stage === LifecycleStage::Booted) {
            return;
        }

        if ($this->stage !== LifecycleStage::Booting) {
            $this->trash();

            return;
        }

        $this->stage = LifecycleStage::Booted;

        if ($this->tracer->sampling === false) {
            return;
        }

        if (! $this->bootingSpan instanceof Span) {
            return;
        }

        $this->tracer->endSpan(
            span: $this->bootingSpan,
            time: $timeUnixNano ?? $this->time->getCurrentTime(),
            additionalAttributes: $additionalAttributes,
        );
    }

    public function startSubtask(
        ?string $traceparent = null,
        ?bool $trustUpstreamSampling = null,
    ): void {
        if ($this->usesSubtasks === false || $this->stage === LifecycleStage::Subtask) {
            return;
        }

        if ($this->stage !== LifecycleStage::Idle) {
            $this->trash();

            return;
        }

        $this->stage = LifecycleStage::Subtask;

        if ($this->resetRecordersOnNextSubtask) {
            $this->recorders->reset();

            $this->resetRecordersOnNextSubtask = false;
        }

        $this->tracer->startTrace(
            traceParent: $traceparent,
            trustUpstreamSampling: $trustUpstreamSampling,
        );
    }

    public function endSubtask(bool $keepRecordersUntilNextSubtask = false): void
    {
        if ($this->usesSubtasks === false || $this->stage === LifecycleStage::Idle) {
            return;
        }

        if ($this->stage !== LifecycleStage::Subtask) {
            $this->trash();

            return;
        }

        $this->stage = LifecycleStage::Idle;

        $this->tracer->endTrace();

        $this->entryPointResolver->clear();

        $this->flush(keepRecordersUntilNextSubtask: $keepRecordersUntilNextSubtask);
        $this->memory->resetPeakMemoryUsage();
    }

    public function terminating(
        ?int $timeUnixNano = null,
        array $attributes = [],
    ): void {
        if ($this->usesSubtasks || $this->stage === LifecycleStage::Terminating) {
            return;
        }

        if ($this->stage !== LifecycleStage::Booted
            && $this->stage !== LifecycleStage::Registered
            && $this->stage !== LifecycleStage::Started
        ) {
            $this->trash();

            return;
        }

        $this->stage = LifecycleStage::Terminating;

        if ($this->tracer->sampling === false) {
            return;
        }

        $this->terminatingSpan = $this->tracer->startSpan(
            name: "Terminating App",
            time: $timeUnixNano ?? $this->time->getCurrentTime(),
            attributes: [
                'flare.span_type' => SpanType::ApplicationTerminating,
                ...$attributes,
            ],
        );
    }

    public function terminated(
        ?int $timeUnixNano = null,
        array $additionalTerminationAttributes = [],
        array $additionalApplicationAttributes = [],
    ): void {
        if ($this->usesSubtasks || $this->stage === LifecycleStage::Terminated) {
            return;
        }

        $shouldEndTerminatingSpan = $this->stage === LifecycleStage::Terminating;

        if ($this->stage !== LifecycleStage::Terminating
            && $this->stage !== LifecycleStage::Booted
            && $this->stage !== LifecycleStage::Registered
            && $this->stage !== LifecycleStage::Started
        ) {
            $this->trash();

            return;
        }

        $this->stage = LifecycleStage::Terminated;

        if ($this->tracer->sampling === false) {
            $this->tracer->endTrace();

            return;
        }

        if ($shouldEndTerminatingSpan && $this->terminatingSpan instanceof Span) {
            $this->tracer->endSpan(
                span: $this->terminatingSpan,
                time: $timeUnixNano ?? $this->time->getCurrentTime(),
                additionalAttributes: $additionalTerminationAttributes,
            );
        }

        if ($this->applicationSpan instanceof Span) {
            $this->tracer->endSpan(
                span: $this->applicationSpan,
                time: $timeUnixNano ?? $this->time->getCurrentTime(),
                additionalAttributes: $additionalApplicationAttributes,
            );
        }

        $this->tracer->endTrace();

        $this->flush();
    }

    protected function shutdown(): void
    {
        if (! $this->tracer->sampling) {
            $this->flush();

            return;
        }

        $this->tracer->gracefullyEndSpans(force: true);

        $canEndTrace = true;

        foreach ($this->tracer->currentTrace() as $span) {
            if ($span->end === null) {
                $canEndTrace = false;

                break;
            }
        }

        if ($canEndTrace) {
            $this->tracer->endTrace();
        }

        $this->flush();
    }

    public function trash(): void
    {
        $this->tracer->unsample();
        $this->stage = LifecycleStage::Idle;

        $this->flush();
    }

    public function flush(bool $keepRecordersUntilNextSubtask = false): void
    {
        $this->logger->flush();
        $this->api->sendQueue();

        $this->entryPointResolver->clear();
        $this->sentReports->clear();

        $this->resetRecordersOnNextSubtask = $keepRecordersUntilNextSubtask;

        if (! $keepRecordersUntilNextSubtask) {
            $this->recorders->reset();
        }

        SpansRecorder::resetPauseState();

        $this->applicationSpan = null;
        $this->registeringSpan = null;
        $this->bootingSpan = null;
        $this->terminatingSpan = null;
    }

    public function getStage(): LifecycleStage
    {
        return $this->stage;
    }
}
