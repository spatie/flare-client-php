<?php

namespace Spatie\FlareClient\AttributesProviders;

use Spatie\FlareClient\Contracts\ResponseAttributesProvider;
use Spatie\FlareClient\Support\Redactor;

class PhpResponseAttributesProvider implements ResponseAttributesProvider
{
    /** @param array<string, string|array<int, string>>|null $headers */
    public function __construct(
        protected Redactor $redactor,
        protected ?int $statusCode = null,
        protected ?int $bodySize = null,
        protected ?array $headers = null,
    ) {
        $this->statusCode ??= $this->resolveStatusCode();
        $this->headers ??= $this->resolveHeaders();
    }

    public function toArray(): array
    {
        $payload = [];

        if ($this->statusCode !== null) {
            $payload['http.response.status_code'] = $this->statusCode;
        }

        if ($this->bodySize !== null) {
            $payload['http.response.body.size'] = $this->bodySize;
        }

        foreach ($this->redactor->censorHeaders($this->headers ?? []) as $name => $values) {
            $payload['http.response.header.'.strtolower($name)] = (array) $values;
        }

        return $payload;
    }

    public function statusCode(): ?int
    {
        return $this->statusCode;
    }

    protected function resolveStatusCode(): ?int
    {
        $statusCode = http_response_code();

        return is_int($statusCode) ? $statusCode : null;
    }

    /** @return array<string, array<int, string>> */
    protected function resolveHeaders(): array
    {
        $headers = [];

        foreach (headers_list() as $line) {
            $parts = explode(':', $line, 2);
            $name = trim($parts[0]);
            $value = trim($parts[1] ?? '');

            $headers[strtolower($name)][] = $value;
        }

        return $headers;
    }
}
