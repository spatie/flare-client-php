<?php

namespace Spatie\FlareClient\Recorders\ExternalHttpRecorder;

use Spatie\FlareClient\Enums\RecorderType;
use Spatie\FlareClient\Enums\SpanStatusCode;
use Spatie\FlareClient\Enums\SpanType;
use Spatie\FlareClient\Recorders\SpansRecorder;
use Spatie\FlareClient\Spans\Span;
use Spatie\FlareClient\Support\BackTracer;
use Spatie\FlareClient\Support\Redactor;
use Spatie\FlareClient\Tracer;

class ExternalHttpRecorder extends SpansRecorder
{
    public function __construct(
        Tracer $tracer,
        BackTracer $backTracer,
        array $config,
        protected Redactor $redactor,
    ) {
        parent::__construct($tracer, $backTracer, $config);
    }

    public static function type(): RecorderType
    {
        return RecorderType::ExternalHttp;
    }

    public function recordSending(
        string $url,
        string $method,
        ?int $bodySize = null,
        array $headers = [],
        array $attributes = [],
    ): ?Span {
        $parsedUrl = parse_url($url);

        return $this->startSpan(
            name: fn () => is_array($parsedUrl) && array_key_exists('host', $parsedUrl)
                ? "Http Request - {$parsedUrl['host']}"
                : 'Http Request',
            attributes: function () use ($url, $method, $parsedUrl, $bodySize, $headers, $attributes) {
                $spanAttributes = [
                    'flare.span_type' => SpanType::HttpRequest,
                    'url.full' => $url,
                    'http.request.method' => $method,
                    'server.address' => $parsedUrl['host'] ?? null,
                    'server.port' => $parsedUrl['port'] ?? null,
                    'url.scheme' => $parsedUrl['scheme'] ?? null,
                    'url.path' => $parsedUrl['path'] ?? null,
                    'url.query' => $parsedUrl['query'] ?? null,
                    'url.fragment' => $parsedUrl['fragment'] ?? null,
                    'http.request.body.size' => $bodySize,
                ];

                foreach ($this->redactor->censorHeaders($headers) as $name => $values) {
                    $spanAttributes['http.request.header.'.strtolower($name)] = (array) $values;
                }

                return [...$spanAttributes, ...$attributes];
            },
        );
    }

    public function recordReceived(
        int $responseCode,
        ?int $responseBodySize = null,
        array $responseHeaders = [],
        ?string $errorType = null,
    ): ?Span {
        $errorType ??= $responseCode >= 400 ? (string) $responseCode : null;

        $attributes = [
            'http.response.status_code' => $responseCode,
            'http.response.body.size' => $responseBodySize,
        ];

        foreach ($this->redactor->censorHeaders($responseHeaders) as $name => $values) {
            $attributes['http.response.header.'.strtolower($name)] = (array) $values;
        }

        if ($errorType !== null) {
            $attributes['error.type'] = $errorType;
        }

        return $this->endSpan(
            additionalAttributes: $attributes,
            spanCallback: $errorType === null
                ? null
                : fn (Span $span) => $span->setStatus(SpanStatusCode::Error, $errorType),
        );
    }

    public function recordConnectionFailed(string $errorType): ?Span
    {
        return $this->endSpan(
            additionalAttributes: [
                'error.type' => $errorType,
            ],
            spanCallback: fn (Span $span) => $span->setStatus(SpanStatusCode::Error, $errorType),
        );
    }
}
