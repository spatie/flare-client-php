<?php

namespace Spatie\FlareClient\Truncation;

class TrimStringsStrategy extends AbstractTruncationStrategy
{
    /**
     * @return array<int, int>
     */
    public static function thresholds(): array
    {
        return [1024, 512, 256];
    }

    /**
     * @param array<int|string, mixed> $payload
     *
     * @return array<int|string, mixed>
     */
    public function execute(array $payload): array
    {
        foreach (static::thresholds() as $threshold) {
            if (! $this->reportTrimmer->needsToBeTrimmed($payload)) {
                break;
            }

            $payload = $this->trimPayloadString($payload, $threshold);
        }

        return $payload;
    }

    /**
     * @param array<int|string, mixed> $payload
     * @param int $threshold
     *
     * @return array<int|string, mixed>
     */
    protected function trimPayloadString(array $payload, int $threshold): array
    {
        array_walk_recursive($payload, function (&$value) use ($threshold) {
            if (is_string($value) && strlen($value) > $threshold) {
                $value = $this->cutWithoutSplittingCharacters($value, $threshold);
            }
        });

        return $payload;
    }

    protected function cutWithoutSplittingCharacters(string $value, int $length): string
    {
        $minimumLength = max($length - 3, 0);

        while ($length > $minimumLength && $this->isUtf8ContinuationByte($value[$length])) {
            $length--;
        }

        return substr($value, 0, $length);
    }

    protected function isUtf8ContinuationByte(string $byte): bool
    {
        return (ord($byte) & 0xC0) === 0x80;
    }
}
