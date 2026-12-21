<?php

namespace Spatie\FlareClient\Support;

class Ids
{
    const FLARE_TRACE_PARENT = '_flare_trace_parent';

    public function trace(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function span(): string
    {
        return bin2hex(random_bytes(8));
    }

    public function uuid(): string
    {
        // Generate 16 bytes (128 bits) of random data or use the data passed into the function.
        $data = random_bytes(16);

        // Set version to 0100
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        // Set bits 6-7 to 10
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

        // Output the 36 character UUID.
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    public function traceParent(
        string $traceId,
        string $parentSpanId,
        bool $sampling,
    ): string {
        $traceState = $sampling ? '01' : '00';

        return "00-{$traceId}-{$parentSpanId}-{$traceState}";
    }

    /**
     * @return ?array{traceId: string, parentSpanId: string, sampling: bool}
     */
    public function parseTraceparent(
        string $traceParent
    ): ?array {
        if (preg_match('/^00-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/D', $traceParent, $matches) !== 1) {
            return null;
        }

        [, $traceId, $parentSpanId, $flags] = $matches;

        if ($traceId === str_repeat('0', 32)) {
            return null;
        }

        if ($parentSpanId === str_repeat('0', 16)) {
            return null;
        }

        return [
            'traceId' => $traceId,
            'parentSpanId' => $parentSpanId,
            'sampling' => (hexdec($flags) & 1) === 1,
        ];
    }

    public function setTraceparentSampling(
        string $traceParent,
        bool $sampling,
    ): ?string {
        $parsed = $this->parseTraceparent($traceParent);

        if ($parsed === null) {
            return null;
        }

        ['traceId' => $traceId, 'parentSpanId' => $parentSpanId] = $parsed;

        return $this->traceParent(
            traceId: $traceId,
            parentSpanId: $parentSpanId,
            sampling: $sampling,
        );
    }
}
