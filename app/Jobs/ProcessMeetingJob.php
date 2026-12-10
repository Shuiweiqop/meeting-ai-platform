<?php

namespace App\Jobs;

use App\Enums\ProcessingStage;
use App\Mail\MeetingProcessedMail;
use App\Mail\TodoAssignedMail;
use App\Models\AiSummary;
use App\Models\Meeting;
use App\Models\TodoItem;
use App\Models\Transcript;
use App\Models\User;
use App\Rules\SlackWebhookUrl;
use App\Support\GeminiJson;
use App\Support\Recordings;
use FFMpeg\FFMpeg;
use FFMpeg\Format\Audio\Mp3 as Mp3Format;
use Gemini\Client;
use Gemini\Data\Blob;
use Gemini\Data\UploadedFile;
use Gemini\Enums\FileState;
use Gemini\Enums\MimeType;
use Gemini\Responses\GenerativeModel\GenerateContentResponse;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class ProcessMeetingJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 900;

    public int $uniqueFor = 3600;

    // Keep safely under the ~20 MB Gemini inline-request cap (prompt included).
    private const INLINE_AUDIO_LIMIT_BYTES = 15 * 1024 * 1024;

    private ?string $extractedAudioPath = null;

    private ?string $downloadedSourcePath = null;

    public function __construct(public readonly Meeting $meeting) {}

    public function uniqueId(): string
    {
        return (string) $this->meeting->id;
    }

    public function handle(): void
    {
        $this->meeting->transitionTo('processing');
        Log::info("ProcessMeetingJob [{$this->meeting->id}]: started.");

        $participantNames = $this->resolveParticipantNames();

        // Stage 0: Normalize audio via FFmpeg (handles video→audio too)
        $this->updateStage(ProcessingStage::ExtractingAudio);
        $audioStoragePath = $this->extractAudio();

        // Stage 1: Transcribe audio → timestamped segments
        $this->updateStage(ProcessingStage::Transcribing);
        $segments = $this->transcribe($audioStoragePath);

        // Stage 2: Map generic "Speaker A" labels to real names, using evidence in the
        // conversation (self-introductions, being addressed by name). Runs even when
        // the meeting has no known participants, because names are often spoken aloud.
        $this->updateStage(ProcessingStage::MappingSpeakers);
        $segments = $this->mapSpeakers($segments, $participantNames);

        // Plain-text content is derived from segments (single definition on the model).
        $content = Transcript::contentFromSegments($segments);

        // Idempotent on retry: a previous attempt may have saved these rows before
        // failing later, and transcripts.meeting_id is unique.
        Transcript::where('meeting_id', $this->meeting->id)->delete();
        Transcript::create([
            'meeting_id' => $this->meeting->id,
            'content' => $content,
            'segments' => $segments,
            'language' => null,
        ]);

        Log::info("ProcessMeetingJob [{$this->meeting->id}]: transcript saved ({$this->countSegments($segments)} segments).");

        // Stage 3: Summary + todos generation
        $this->updateStage(ProcessingStage::Summarizing);
        $this->summarize($content);

        Log::info("ProcessMeetingJob [{$this->meeting->id}]: summary + todos saved.");

        $this->meeting->transitionTo('completed');
        Log::info("ProcessMeetingJob [{$this->meeting->id}]: done.");

        $this->cleanupExtractedAudio();

        try {
            $this->sendNotifications();
        } catch (\Throwable $e) {
            // The meeting is already completed — letting this bubble would retry
            // the whole job and end with failed() marking a processed meeting as
            // failed. Recoverable by design, unlike a stage failure (pipeline.md).
            Log::warning("ProcessMeetingJob [{$this->meeting->id}]: notifications failed after completion — {$e->getMessage()}");
        }
    }

    private function updateStage(ProcessingStage $stage): void
    {
        $this->meeting->transitionTo('processing', $stage);
    }

    // ─── Audio extraction ─────────────────────────────────────────────────────

    private function extractAudio(): string
    {
        $sourcePath = $this->localSourcePath();
        $relativePath = 'meetings/tmp_'.$this->meeting->id.'.mp3';
        $outputPath = Storage::disk('local')->path($relativePath);

        $format = new Mp3Format;
        $lastPct = -1;

        $format->on('progress', function ($media, $format, $percentage) use (&$lastPct) {
            $pct = (int) $percentage;
            if ($pct - $lastPct >= 5) {
                $lastPct = $pct;
                $this->meeting->broadcastStatus($pct);
            }
        });

        FFMpeg::create()->open($sourcePath)->save($format, $outputPath);

        $this->extractedAudioPath = $relativePath;
        Log::info("ProcessMeetingJob [{$this->meeting->id}]: audio extracted → {$relativePath}");

        return $relativePath;
    }

    /**
     * FFmpeg needs a file on disk. With local recordings that is the original;
     * with S3 the recording is downloaded to a temporary local copy first.
     */
    private function localSourcePath(): string
    {
        if (Recordings::isLocal()) {
            return Storage::disk('local')->path($this->meeting->audio_path);
        }

        $extension = pathinfo($this->meeting->audio_path, PATHINFO_EXTENSION);
        $this->downloadedSourcePath = Recordings::downloadToLocal(
            $this->meeting->audio_path,
            'meetings/src_'.$this->meeting->id.'.'.$extension,
        );
        Log::info("ProcessMeetingJob [{$this->meeting->id}]: recording downloaded from ".Recordings::diskName().'.');

        return Storage::disk('local')->path($this->downloadedSourcePath);
    }

    /**
     * Removes the job's temporary local files: the extracted MP3 and, when
     * recordings live on S3, the downloaded copy. The original recording is kept.
     */
    private function cleanupExtractedAudio(): void
    {
        foreach (['extractedAudioPath', 'downloadedSourcePath'] as $property) {
            if ($this->{$property}) {
                Storage::disk('local')->delete($this->{$property});
                $this->{$property} = null;
            }
        }
    }

    private function countSegments(array $segments): int
    {
        return count($segments);
    }

    // ─── Transcription ───────────────────────────────────────────────────────

    /**
     * Calls Gemini to transcribe audio and returns an array of timestamped segments.
     * Each segment: ['start' => float, 'speaker' => string, 'text' => string]
     */
    private function transcribe(?string $audioStoragePath = null): array
    {
        $storagePath = $audioStoragePath ?? $this->meeting->audio_path;
        $audioPath = Storage::disk('local')->path($storagePath);
        $mimeType = $this->resolveMimeType($storagePath);

        $prompt = <<<'PROMPT'
Transcribe this audio recording with timestamps.

Speakers: tell speakers apart by their voice only. Label them "Speaker A", "Speaker B",
"Speaker C", and so on, in the order they first speak, and keep the same label for the
same voice for the whole recording. Do NOT use real names here, even if someone says
their name; names are matched in a later step.

Return ONLY a valid JSON array — no markdown, no code fences, no commentary.
Each element must follow this exact structure:
{"start": <start time in seconds as a float>, "speaker": "<Speaker A, Speaker B, ...>", "text": "<spoken text>"}

"start" is the total number of seconds from the beginning of the recording, written as a
plain number. For example, 1 minute 15.3 seconds is 75.3, never 1:15.3 or 1.15.3.

Example:
[{"start": 0.0, "speaker": "Speaker A", "text": "Good morning everyone."}, {"start": 4.2, "speaker": "Speaker B", "text": "Morning! Let's get started."}]
PROMPT;

        $client = \Gemini::client(config('services.gemini.key'));
        $raw = $this->responseText($client->generativeModel(model: config('services.gemini.model'))
            ->generateContent([$this->audioPartFor($client, $audioPath, $mimeType), $prompt]));

        return $this->parseSegments($raw);
    }

    /**
     * Inline base64 audio is capped by the Gemini API (~20 MB per request) and
     * by PHP memory (base64 inflates ~33%), so long meetings hard-fail if sent
     * inline. Larger files go through the Files API: upload once, poll until
     * ACTIVE, reference by URI. Uploaded files auto-expire after 48 h.
     */
    private function audioPartFor(Client $client, string $audioPath, MimeType $mimeType): Blob|UploadedFile
    {
        if (filesize($audioPath) <= self::INLINE_AUDIO_LIMIT_BYTES) {
            return new Blob(mimeType: $mimeType, data: base64_encode(file_get_contents($audioPath)));
        }

        $file = $client->files()->upload(
            filename: $audioPath,
            mimeType: $mimeType,
            displayName: "meeting_{$this->meeting->id}",
        );
        Log::info("ProcessMeetingJob [{$this->meeting->id}]: audio uploaded to Files API → {$file->uri}");

        $deadline = time() + 300;
        while (! $file->state->complete()) {
            if (time() >= $deadline) {
                throw new \RuntimeException('Gemini Files API file processing timed out after 300s.');
            }
            sleep(5);
            $file = $client->files()->metadataGet($file->uri);
        }

        if ($file->state !== FileState::Active) {
            throw new \RuntimeException("Gemini Files API file ended in state [{$file->state->value}].");
        }

        return new UploadedFile(fileUri: $file->uri, mimeType: $mimeType);
    }

    private function parseSegments(string $raw): array
    {
        // Past the one-minute mark Gemini sometimes writes "start": 1.00.734
        // (minutes.seconds.fraction). That is not a valid JSON number, so the whole
        // reply failed to decode and the raw JSON was shown as one segment.
        $raw = preg_replace_callback(
            '/("start"\s*:\s*)(\d+)\.(\d{1,2})\.(\d+)/',
            fn ($m) => $m[1].((int) $m[2] * 60 + (int) $m[3]).'.'.$m[4],
            $raw,
        );

        $segments = GeminiJson::decode($raw);

        if (! is_array($segments) || empty($segments)) {
            Log::warning("ProcessMeetingJob [{$this->meeting->id}]: transcribe returned invalid JSON — wrapping as single segment.");

            return [['start' => 0.0, 'speaker' => '', 'text' => trim($raw)]];
        }

        // Normalise keys
        return array_map(fn ($s) => [
            'start' => $this->toSeconds($s['start'] ?? 0.0),
            'speaker' => (string) ($s['speaker'] ?? ''),
            'text' => (string) ($s['text'] ?? ''),
        ], $segments);
    }

    /**
     * Accepts seconds (75.3 or "75.3") and clock strings ("1:15", "1:15.3", "0:01:15").
     */
    private function toSeconds(mixed $value): float
    {
        if (is_string($value) && str_contains($value, ':')) {
            return collect(explode(':', $value))
                ->reduce(fn ($total, $part) => $total * 60 + (float) $part, 0.0);
        }

        return is_numeric($value) ? (float) $value : 0.0;
    }

    // ─── Speaker mapping ─────────────────────────────────────────────────────

    /**
     * Runs a second Gemini pass to replace generic labels with real participant names.
     * Operates on the segments array (not raw text) for clean data.
     */
    private function mapSpeakers(array $segments, array $participantNames): array
    {
        $genericLabels = collect($segments)
            ->pluck('speaker')
            ->unique()
            ->filter(fn ($s) => preg_match('/^Speaker [A-Z]$/i', $s))
            ->values()
            ->toArray();

        if (empty($genericLabels)) {
            Log::info("ProcessMeetingJob [{$this->meeting->id}]: no generic speaker labels — skipping mapSpeakers.");

            return $segments;
        }

        $labelList = implode(', ', $genericLabels);
        $knownLine = count($participantNames) > 0
            ? 'People who might be in this meeting (they may or may not speak): '.implode(', ', $participantNames).'.'
            : 'There is no list of expected participants.';

        $prompt = <<<PROMPT
A meeting transcript uses these generic speaker labels: {$labelList}
{$knownLine}

Decide each label's real name ONLY from evidence in the transcript, for example:
- a self-introduction ("I'm Alex", "This is Sarah from design")
- being addressed by name and answering ("Sarah, any update?" followed by that speaker replying)
- someone else describing what a named person said or will do, matching what this speaker said

Rules:
- A name may come from the transcript itself; it does not have to be on the list above.
- Never guess. If the evidence is weak, map the label to "Unknown".
- Each name can be used for at most one label.
- Do not assign a listed person just because they are the only name you were given.

Respond with ONLY a valid JSON object, no markdown, no code fences.
Example: {"Speaker A": "Alex", "Speaker B": "Sarah", "Speaker C": "Unknown"}
PROMPT;

        $raw = $this->responseText(\Gemini::client(config('services.gemini.key'))
            ->generativeModel(model: config('services.gemini.model'))
            ->generateContent([$prompt."\n\nFULL TRANSCRIPT:\n".$this->segmentsToText($segments)]));

        $map = GeminiJson::decode($raw);

        if (! is_array($map)) {
            Log::warning("ProcessMeetingJob [{$this->meeting->id}]: mapSpeakers returned invalid JSON.");

            return $segments;
        }

        Log::info("ProcessMeetingJob [{$this->meeting->id}]: speaker map", $map);

        return $this->applySpeakerMap($segments, $map);
    }

    private function segmentsToText(array $segments): string
    {
        return collect($segments)
            ->map(fn ($s) => "[{$s['start']}s] {$s['speaker']}: {$s['text']}")
            ->implode("\n");
    }

    // ─── Summarisation ───────────────────────────────────────────

    private function summarize(string $transcript): void
    {
        $apiKey = config('services.gemini.key');

        // Sequential on purpose: Concurrency::run() serializes each closure — and
        // with it this whole job via $this — which exhausted worker memory and
        // killed the process without ever reaching failed().
        $summaryRaw = $this->callGeminiForSummary($transcript, $apiKey);
        $todosRaw = $this->callGeminiForTodos($transcript, $apiKey);

        $summaryData = GeminiJson::decode($summaryRaw) ?? [];

        AiSummary::where('meeting_id', $this->meeting->id)->delete();
        AiSummary::create([
            'meeting_id' => $this->meeting->id,
            'summary' => $summaryData['summary'] ?? 'No summary generated.',
            'key_points' => $summaryData['key_points'] ?? [],
            'raw_response' => $summaryRaw,
        ]);

        $todos = GeminiJson::decode($todosRaw) ?? [];

        // Delete-then-insert: the number of todos can differ between attempts.
        TodoItem::where('meeting_id', $this->meeting->id)->delete();

        foreach ($todos as $todo) {
            $assignee = null;
            if (! empty($todo['assignee_name'])) {
                $assignee = User::where('name', 'like', '%'.$todo['assignee_name'].'%')->first();
            }
            TodoItem::create([
                'meeting_id' => $this->meeting->id,
                'assigned_to' => $assignee?->id,
                'title' => $todo['title'] ?? 'Untitled task',
                'description' => $todo['description'] ?? null,
                'due_date' => $this->parseDueDate($todo['due_date'] ?? null),
                'status' => 'pending',
            ]);
        }
    }

    /**
     * Turn Gemini's free-text due date into a safe Y-m-d string or null. The
     * model can return null, a valid date, or garbage — a malformed value must
     * degrade to "no due date" (like the pre-AI behaviour), never throw.
     */
    private function parseDueDate(mixed $value): ?string
    {
        if (empty($value) || ! is_string($value)) {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            Log::warning("ProcessMeetingJob [{$this->meeting->id}]: unparseable AI due_date [{$value}] — leaving blank.");

            return null;
        }
    }

    private function callGeminiForSummary(string $transcript, string $apiKey): string
    {
        $prompt = <<<PROMPT
You are an expert meeting analyst. Analyse the following meeting transcript.
Respond with ONLY a valid JSON object — no markdown, no code fences, no commentary.

Required structure:
{"summary": "2-4 sentence overview", "key_points": ["point 1", "point 2", "point 3"]}

TRANSCRIPT:
{$transcript}
PROMPT;

        return $this->responseText(\Gemini::client($apiKey)->generativeModel(model: config('services.gemini.model'))
            ->generateContent([$prompt]));
    }

    private function callGeminiForTodos(string $transcript, string $apiKey): string
    {
        // Give Gemini the meeting date so it can resolve relative deadlines
        // ("by next Friday", "in two weeks") into absolute calendar dates.
        $meetingDate = $this->meeting->occurredAt()->toDateString();

        $prompt = <<<PROMPT
You are an expert meeting analyst. Extract all action items from the following meeting transcript.
Respond with ONLY a valid JSON array — no markdown, no code fences, no commentary.

The meeting took place on {$meetingDate}. When an action item mentions a deadline
(e.g. "by Friday", "end of month", "in two weeks"), resolve it to an absolute date
in YYYY-MM-DD format relative to the meeting date. If no deadline is mentioned, use null.

Required structure:
[{"title": "...", "description": "...", "assignee_name": "... or empty string", "due_date": "YYYY-MM-DD or null"}]

TRANSCRIPT:
{$transcript}
PROMPT;

        return $this->responseText(\Gemini::client($apiKey)->generativeModel(model: config('services.gemini.model'))
            ->generateContent([$prompt]));
    }

    /**
     * Gemini 2.5 can return several parts (e.g. a thought part plus the answer);
     * the SDK's text() accessor throws on anything but a single part. Join the
     * non-thought text parts instead.
     */
    private function responseText(GenerateContentResponse $response): string
    {
        return collect($response->parts())
            ->reject(fn ($part) => $part->thought === true)
            ->pluck('text')
            ->filter()
            ->implode('');
    }

    // ─── Notifications ────────────────────────────────────────────────────────

    private function sendNotifications(): void
    {
        $meeting = $this->meeting->load(['uploader', 'todoItems.assignee']);
        Mail::to($meeting->uploader)->queue(new MeetingProcessedMail($meeting));
        $meeting->todoItems
            ->filter(fn ($t) => $t->assignee && $t->assignee->id !== $meeting->user_id)
            ->groupBy('assigned_to')
            ->each(fn ($todos) => Mail::to($todos->first()->assignee)->queue(new TodoAssignedMail($todos->first())));
        $this->notifySlack($meeting);
    }

    private function notifySlack($meeting): void
    {
        $webhookUrl = $meeting->uploader->slack_webhook_url;
        if (! $webhookUrl) {
            return;
        }

        // Defense in depth: input validation blocks non-Slack hosts at save
        // time, but a row that predates that rule could still be POSTed to here.
        // Re-check the host so the worker never sends to an arbitrary URL (SSRF).
        if (parse_url($webhookUrl, PHP_URL_HOST) !== SlackWebhookUrl::ALLOWED_HOST) {
            Log::warning("ProcessMeetingJob [{$this->meeting->id}]: skipped Slack notify — non-Slack webhook host.");

            return;
        }

        $summary = $meeting->aiSummary?->summary ?? 'No summary generated.';
        $todoLines = $meeting->todoItems->map(fn ($t) => "• {$t->title}".($t->assignee ? " → {$t->assignee->name}" : ''))->implode("\n");
        $text = "*Meeting Ready: {$meeting->title}*\n\n{$summary}";
        if ($todoLines) {
            $text .= "\n\n*Action Items:*\n{$todoLines}";
        }
        Http::post($webhookUrl, ['text' => $text]);
    }

    /**
     * Applies a {"Speaker A": "Alex", ...} map defensively: only generic labels are
     * renamed, "Unknown" or empty values keep the generic label, and a name claimed
     * by more than one label is dropped for all of them (Gemini must not merge
     * different voices into one person).
     */
    private function applySpeakerMap(array $segments, array $map): array
    {
        $clean = collect($map)
            ->filter(fn ($name, $label) => is_string($label) && preg_match('/^Speaker [A-Z]$/i', $label))
            ->filter(fn ($name) => is_string($name))
            ->map(fn ($name) => trim($name))
            ->filter(fn ($name) => $name !== '' && strcasecmp($name, 'Unknown') !== 0 && mb_strlen($name) <= 60);

        $duplicates = $clean->countBy(fn ($name) => mb_strtolower($name))->filter(fn ($count) => $count > 1)->keys();
        $clean = $clean->reject(fn ($name) => $duplicates->contains(mb_strtolower($name)));

        return array_map(function ($seg) use ($clean) {
            if ($clean->has($seg['speaker'])) {
                $seg['speaker'] = $clean->get($seg['speaker']);
            }

            return $seg;
        }, $segments);
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function resolveParticipantNames(): array
    {
        $this->meeting->loadMissing(['uploader', 'team.members']);
        $names = collect([$this->meeting->uploader->name]);
        if ($this->meeting->team) {
            $names = $names->merge($this->meeting->team->members->pluck('name'));
        }

        return $names->unique()->values()->toArray();
    }

    private function resolveMimeType(string $path): MimeType
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'wav' => MimeType::AUDIO_WAV,
            'm4a' => MimeType::AUDIO_AAC,
            'ogg' => MimeType::AUDIO_OGG,
            'flac' => MimeType::AUDIO_FLAC,
            default => MimeType::AUDIO_MP3,
        };
    }

    public function failed(\Throwable $e): void
    {
        $this->cleanupExtractedAudio();
        $this->meeting->transitionTo('failed');
        Log::error("ProcessMeetingJob [{$this->meeting->id}]: failed — {$e->getMessage()}");
    }
}
