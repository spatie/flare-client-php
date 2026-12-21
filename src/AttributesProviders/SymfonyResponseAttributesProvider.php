<?php

namespace Spatie\FlareClient\AttributesProviders;

use Spatie\FlareClient\Contracts\ResponseAttributesProvider;
use Spatie\FlareClient\Support\Redactor;
use Symfony\Component\HttpFoundation\Response;

class SymfonyResponseAttributesProvider implements ResponseAttributesProvider
{
    public function __construct(
        protected Redactor $redactor,
        protected Response $response,
    ) {
    }

    public function toArray(): array
    {
        $attributes = [
            'http.response.status_code' => $this->statusCode(),
            'http.response.body.size' => strlen($this->response->getContent() ?: ''),
        ];

        foreach ($this->redactor->censorHeaders($this->response->headers->all()) as $name => $values) {
            $attributes["http.response.header.{$name}"] = $values;
        }

        return $attributes;
    }

    public function statusCode(): ?int
    {
        return $this->response->getStatusCode();
    }
}
