<?php

use App\Enums\ProcessingStage;
use App\Jobs\ProcessMeetingJob;
use App\Models\Meeting;
use Gemini\Data\Candidate;
use Gemini\Data\UsageMetadata;
use Gemini\Responses\GenerativeModel\GenerateContentResponse;
use Illuminate\Contracts\Broadcasting\Factory;

// parseSegments is private by design (only transcribe() may call it); reflection
// lets the suite pin its fallback behaviour without widening the API.
function invokeParseSegments(Meeting $meeting, string $raw): array
{
    $job = new ProcessMeetingJob($meeting);

    return (new ReflectionMethod($job, 'parseSegments'))->invoke($job, $raw);
}

it('wraps an unparseable transcription reply as a single segment', function () {
    $meeting = Meeting::factory()->create();

    $segments = invokeParseSegments($meeting, 'Sure! Here is the transcript.');

    expect($segments)->toHaveCount(1)
        ->and($segments[0])->toBe(['start' => 0.0, 'speaker' => '', 'text' => 'Sure! Here is the transcript.']);
});

it('parses fenced JSON segments and normalises missing keys', function () {
    $meeting = Meeting::factory()->create();

    $raw = "```json\n[{\"start\": \"1.5\", \"text\": \"hello\"}, {\"speaker\": \"Nigel\", \"text\": \"hi\"}]\n```";

    expect(invokeParseSegments($meeting, $raw))->toBe([
        ['start' => 1.5, 'speaker' => '', 'text' => 'hello'],
        ['start' => 0.0, 'speaker' => 'Nigel', 'text' => 'hi'],
    ]);
});

it('clears processing_stage when transitioning to completed', function () {
    $meeting = Meeting::factory()->create(['status' => 'processing', 'processing_stage' => 'summarizing']);

    $meeting->transitionTo('completed');

    expect($meeting->fresh())
        ->status->toBe('completed')
        ->processing_stage->toBeNull();
});

it('refuses a processing_stage on a non-processing status', function () {
    Meeting::factory()->create()->transitionTo('completed', ProcessingStage::Transcribing);
})->throws(LogicException::class);

it('refuses an unknown status', function () {
    Meeting::factory()->create()->transitionTo('done');
})->throws(LogicException::class);

// ─── AI due-date parsing ─────────────────────────────────────────────────────

function invokeParseDueDate(Meeting $meeting, mixed $value): ?string
{
    $job = new ProcessMeetingJob($meeting);

    return (new ReflectionMethod($job, 'parseDueDate'))->invoke($job, $value);
}

it('parses a valid AI due date to Y-m-d', function () {
    $meeting = Meeting::factory()->create();

    expect(invokeParseDueDate($meeting, '2026-08-20'))->toBe('2026-08-20');
});

it('returns null for a null, empty, or non-string due date', function () {
    $meeting = Meeting::factory()->create();

    expect(invokeParseDueDate($meeting, null))->toBeNull()
        ->and(invokeParseDueDate($meeting, ''))->toBeNull()
        ->and(invokeParseDueDate($meeting, ['nope']))->toBeNull();
});

it('returns null for a garbage due date instead of throwing', function () {
    $meeting = Meeting::factory()->create();

    expect(invokeParseDueDate($meeting, 'sometime next quarter maybe'))->toBeNull();
});

// ─── Gemini multi-part responses ─────────────────────────────────────────────

it('joins the text parts of a multi-part Gemini reply and skips thoughts', function () {
    $response = new GenerateContentResponse(
        candidates: [Candidate::from(['content' => ['role' => 'model', 'parts' => [
            ['text' => 'Let me think about the speakers…', 'thought' => true],
            ['text' => '[{"start": 0.0, '],
            ['text' => '"speaker": "Nigel", "text": "hi"}]'],
        ]]])],
        usageMetadata: UsageMetadata::from(['promptTokenCount' => 1, 'totalTokenCount' => 1]),
    );

    $job = new ProcessMeetingJob(Meeting::factory()->create());

    expect((new ReflectionMethod($job, 'responseText'))->invoke($job, $response))
        ->toBe('[{"start": 0.0, "speaker": "Nigel", "text": "hi"}]');
});

// ─── Broadcast failures ──────────────────────────────────────────────────────

it('still saves the status when the broadcast fails', function () {
    $meeting = Meeting::factory()->create(['status' => 'pending']);

    $this->mock(Factory::class)
        ->shouldReceive('event')->andThrow(new RuntimeException('Reverb unreachable'));

    $meeting->transitionTo('processing', ProcessingStage::Transcribing);

    expect($meeting->fresh())
        ->status->toBe('processing')
        ->processing_stage->toBe('transcribing');
});

// ─── Speaker mapping ─────────────────────────────────────────────────────────

function invokeApplySpeakerMap(Meeting $meeting, array $segments, array $map): array
{
    $job = new ProcessMeetingJob($meeting);

    return (new ReflectionMethod($job, 'applySpeakerMap'))->invoke($job, $segments, $map);
}

it('renames generic speaker labels from the map', function () {
    $segments = [
        ['start' => 0.0, 'speaker' => 'Speaker A', 'text' => "I'm Alex."],
        ['start' => 2.0, 'speaker' => 'Speaker B', 'text' => 'Hi Alex.'],
    ];

    $result = invokeApplySpeakerMap(Meeting::factory()->create(), $segments, [
        'Speaker A' => 'Alex',
        'Speaker B' => 'Sarah',
    ]);

    expect(array_column($result, 'speaker'))->toBe(['Alex', 'Sarah']);
});

it('keeps the generic label for Unknown, empty or non-string names', function () {
    $segments = [
        ['start' => 0.0, 'speaker' => 'Speaker A', 'text' => 'a'],
        ['start' => 1.0, 'speaker' => 'Speaker B', 'text' => 'b'],
        ['start' => 2.0, 'speaker' => 'Speaker C', 'text' => 'c'],
    ];

    $result = invokeApplySpeakerMap(Meeting::factory()->create(), $segments, [
        'Speaker A' => 'Unknown',
        'Speaker B' => '  ',
        'Speaker C' => ['Alex'],
    ]);

    expect(array_column($result, 'speaker'))->toBe(['Speaker A', 'Speaker B', 'Speaker C']);
});

it('does not merge two voices into one person', function () {
    $segments = [
        ['start' => 0.0, 'speaker' => 'Speaker A', 'text' => 'a'],
        ['start' => 1.0, 'speaker' => 'Speaker B', 'text' => 'b'],
        ['start' => 2.0, 'speaker' => 'Speaker C', 'text' => 'c'],
    ];

    $result = invokeApplySpeakerMap(Meeting::factory()->create(), $segments, [
        'Speaker A' => 'ngyongngng',
        'Speaker B' => 'NGYONGNGNG',
        'Speaker C' => 'David',
    ]);

    expect(array_column($result, 'speaker'))->toBe(['Speaker A', 'Speaker B', 'David']);
});

it('only renames generic labels, never a name already in the transcript', function () {
    $segments = [['start' => 0.0, 'speaker' => 'Nigel', 'text' => 'hi']];

    $result = invokeApplySpeakerMap(Meeting::factory()->create(), $segments, ['Nigel' => 'Jefry']);

    expect($result[0]['speaker'])->toBe('Nigel');
});

it('repairs minutes.seconds timestamps that break the JSON', function () {
    $raw = '[{"start": 59.5, "speaker": "Speaker A", "text": "a"}, {"start": 1.00.734, "speaker": "Speaker B", "text": "b"}, {"start": 2.05.5, "speaker": "Speaker A", "text": "c"}]';

    $segments = invokeParseSegments(Meeting::factory()->create(), $raw);

    expect($segments)->toHaveCount(3)
        ->and(array_column($segments, 'start'))->toBe([59.5, 60.734, 125.5])
        ->and(array_column($segments, 'speaker'))->toBe(['Speaker A', 'Speaker B', 'Speaker A']);
});

it('converts clock-style start strings to seconds', function () {
    $raw = '[{"start": "1:15.3", "text": "a"}, {"start": "0:01:05", "text": "b"}, {"start": "12.5", "text": "c"}]';

    expect(array_column(invokeParseSegments(Meeting::factory()->create(), $raw), 'start'))
        ->toBe([75.3, 65.0, 12.5]);
});
