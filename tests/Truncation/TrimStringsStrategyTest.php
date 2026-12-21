<?php


use Spatie\FlareClient\Truncation\ReportTrimmer;
use Spatie\FlareClient\Truncation\TrimStringsStrategy;

it('can trim long strings in payload', function () {
    foreach (TrimStringsStrategy::thresholds() as $threshold) {
        [$payload, $expected] = createLargePayload($threshold);

        $strategy = new TrimStringsStrategy(new ReportTrimmer());
        expect($strategy->execute($payload))->toBe($expected);
    }
});

it('does not cut a multibyte character in half when trimming a string', function () {
    $message = str_repeat('A', 1023).'é'.str_repeat('A', 100);

    $payload = ['data' => ['messages' => []]];

    while (strlen(json_encode($payload)) < ReportTrimmer::getMaxPayloadSize()) {
        $payload['data']['messages'][] = $message;
    }

    $strategy = new TrimStringsStrategy(new ReportTrimmer());

    $trimmedPayload = $strategy->execute($payload);

    expect($trimmedPayload['data']['messages'][0])->toBe(str_repeat('A', 1023));
    expect(json_encode($trimmedPayload))->not->toBeFalse();
});

it('does not trim short payloads', function () {
    $payload = [
        'data' => [
            'body' => 'short',
            'nested' => [
                'message' => 'short',
            ],
        ],
    ];

    $strategy = new TrimStringsStrategy(new ReportTrimmer());

    $trimmedPayload = $strategy->execute($payload);

    expect($trimmedPayload)->toBe($payload);
});

// Helpers
function createLargePayload($threshold)
{
    $payload = $expected = [
        'data' => [
            'messages' => [],
        ],
    ];

    while (strlen(json_encode($payload)) < ReportTrimmer::getMaxPayloadSize()) {
        $payload['data']['messages'][] = str_repeat('A', $threshold + 10);
        $expected['data']['messages'][] = str_repeat('A', $threshold);
    }

    return [$payload, $expected];
}
