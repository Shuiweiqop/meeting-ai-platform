# Pipeline — ProcessMeetingJob, Gemini, FFmpeg, real-time progress

Partially sunk into code: stage/status writes go through `Meeting::transitionTo()` (throws on inconsistent pairs) and Gemini JSON parsing goes through `App\Support\GeminiJson` (unit-tested). The no-try/catch rule below is still prose-only — read [../AGENTS.md](../AGENTS.md) "Status of enforcement".

## Flow
`MeetingController::store` / `ChunkUploadController::merge` save the upload, create a `Meeting` (`status: pending`), dispatch `ProcessMeetingJob`. The job runs four sequential stages (`App\Enums\ProcessingStage` cases), each calling `updateStage()` → `Meeting::transitionTo()` (persists `processing_stage` + broadcasts `MeetingStatusUpdated` on `PrivateChannel('meetings.{id}')`):
`extracting_audio` → `transcribing` → `mapping_speakers` → `summarizing`. On success: `status: completed`, `processing_stage: null`, cleanup temp audio, then email + Slack. On any uncaught exception: `failed()` hook sets `status: failed`, clears stage, logs, and cleans up temp audio. Audio files live on the private `local` disk (see [http-layer.md](http-layer.md)).

If a job is *lost* (dead worker) rather than failed, the meeting would sit in `processing` forever and retry would be silently swallowed by the `ShouldBeUnique` lock — `meetings:fail-stuck` (scheduled every 10 min in `routes/console.php`) marks stale-`processing` meetings failed and releases the lock so the owner's retry button works. The scheduler runs inside `composer dev` locally (`schedule:work`); on the Docker server it is the `scheduler` service in `docker-compose.server.yml` — any other production setup needs a system cron hitting `schedule:run`.

## Retries must be idempotent
A retry (`$tries = 3`) re-runs `handle()` from the top, so an attempt that saved the transcript and then failed in summarizing has already written rows. Each write is therefore delete-then-insert for this meeting: `Transcript` (unique on `meeting_id` — a plain `create()` fails every retry with a 1062), `AiSummary`, and `TodoItem` (count can change between attempts). Any new per-meeting row the job writes needs the same treatment.

## Summary + todos run sequentially — don't reintroduce `Concurrency::run()`
The `process` driver serializes each closure; closures using `$this` serialize the whole job (meeting + relations). That exhausted the worker's 128M `memory_limit` with a fatal error, which kills the process without reaching `failed()` — the meeting stayed `processing` until `meetings:fail-stuck`. Parallelism saved only a few seconds.

## Progress broadcasts are synchronous (`ShouldBroadcastNow`)
Queued broadcasts sat behind the running `ProcessMeetingJob` on a single worker and all arrived at the end. Broadcasting now happens inline, so a Reverb outage would throw out of a stage; `Meeting::broadcastStatus()` catches it and logs a `warning` (the row is already saved; the Show page's 15 s poll recovers). Broadcast via that method, never a bare `broadcast(new MeetingStatusUpdated(...))`.

## Gemini multi-part responses
Gemini 2.5 can return several parts (thought + answer); the SDK's `->text()` throws `ValueError` on that. Read every response through `ProcessMeetingJob::responseText()`, which joins non-thought text parts.

## Transcription audio transport: inline vs Files API
`audioPartFor()` sends audio ≤ 15 MB (`INLINE_AUDIO_LIMIT_BYTES`) inline as base64 `Blob`; anything larger is uploaded via the Gemini **Files API** (`$client->files()->upload()`), polled until `ACTIVE` (300 s deadline), and referenced by URI (`UploadedFile`). Don't raise the inline limit — the API caps inline requests around 20 MB and base64 inflates by ~33% in PHP memory. Files API uploads auto-expire server-side after 48 h; we don't delete them explicitly. A `FAILED` file state or poll timeout throws, which correctly bubbles to retry/`failed()`.

## Why there's no try/catch inside `handle()`
Laravel's retry mechanism (`$tries = 3`) and the `failed()` hook *are* the error handling. If you wrap a stage in `try { ... } catch (\Throwable $e) { Log::error(...); return; }`, the job returns normally — Laravel considers it a successful run, the retry never fires, and `failed()` never runs. The meeting is left stuck in `processing` forever with no transcript, no summary, and no user-visible failure state. This has no test guarding it (see enforcement note above) — think it through by hand before adding any catch inside a stage.

Two deliberate exceptions exist: `parseSegments()`/`mapSpeakers()` swallow JSON decode errors from Gemini's own response text (a malformed AI reply is expected and recoverable — falls back to a single wrapped segment / unmapped labels), and the post-completion `sendNotifications()` call is wrapped in `handle()` (see the bullet below). The line: "the AI said something we can't parse" or "a side effect after completion failed" is safe to catch; "a stage's AI/FFmpeg call itself failed" must bubble.

## Things that will silently break if changed without checking call sites
- `$timeout` (900 s) must stay below the queue's `retry_after` (`DB_QUEUE_RETRY_AFTER`, 960 in `.env.example`; Laravel's default is 90) — otherwise a still-running job is re-released and started a second time.
- `$tries`, `$timeout`, `$uniqueFor` on `ProcessMeetingJob`, plus `ShouldBeUnique` + `uniqueId() = meeting.id`: a second dispatch for the same meeting within `$uniqueFor` seconds is a silent no-op. Lowering `$uniqueFor` without understanding this means duplicate transcriptions on retry-heavy meetings; raising it means a legitimately stuck meeting can't be re-dispatched until it expires.
- The Gemini model is `config('services.gemini.model')` (default in `config/services.php`, overridable via `GEMINI_MODEL`). Never hardcode a model string at a call site — `tests/Unit/AgentsDocGuardTest.php` fails on any `'gemini-…'` literal under `app/`.
- `Meeting::transitionTo()` must be the only way `status`/`processing_stage` change — a bare `$meeting->update(['processing_stage' => ...])` skips both the consistency check and the broadcast, and the frontend `StageTracker` (see [frontend.md](frontend.md)) will show a stuck progress bar even though the backend moved on.
- `sendNotifications()` runs *after* `transitionTo('completed')`, so `handle()` wraps that one call in try/catch (log `warning`, no rethrow). This is the deliberate exception to the no-try/catch rule below: letting a Slack/mail failure bubble would retry the whole job and end with `failed()` marking a fully processed meeting as failed (and a retried run would replace the transcript/summary, discarding any user edits). Keep new post-completion side effects inside that guarded block.
- `resolveMimeType()`'s match arms must stay in sync with `ChunkUploadController::ALLOWED_EXT` — adding an extension to one without the other means either an upload that's accepted but transcribed with the wrong MIME type, or a MIME case that can never be reached.

## Gemini response parsing
All prompt call sites decode through `App\Support\GeminiJson::decode()`, which strips the markdown fences Gemini sometimes adds despite being told not to (unit-tested in `tests/Unit/GeminiJsonTest.php`). Any new Gemini call expecting structured output must decode through it too — a raw `json_decode` silently returns `null` on a fenced reply and downstream `?? []` fallbacks produce empty/default records with no error surfaced.

## Speaker labels

- `transcribe()` separates speakers by voice only and always returns generic labels (`Speaker A`, `Speaker B`, ...). It is deliberately **not** given participant names: with a name list (often just the uploader), Gemini labelled every line with that one name.
- `mapSpeakers()` then names labels only from evidence in the transcript (self-introductions, being addressed by name). Names may come from the conversation itself, not just team members, and weak evidence maps to `Unknown`.
- `applySpeakerMap()` enforces the result: only generic labels are renamed, `Unknown`/empty values keep the label, and a name claimed by two labels is dropped for both so different voices are never merged into one person.

## Recording storage

- Recordings live on the disk named by `config('filesystems.recordings')` (`RECORDINGS_DISK`): `local` in development, `s3` in production. Always go through `App\Support\Recordings`, never `Storage::disk('local')` directly, for the original recording.
- Uploads (chunk merge, video extraction) and FFmpeg always work on local files. `Recordings::storeFromLocal()` moves a finished file to S3; the job's `localSourcePath()` downloads a temporary copy, and `cleanupExtractedAudio()` deletes it on success and in `failed()`.
- `MeetingController::audio()` redirects to a 30-minute presigned URL on S3. The bucket blocks all public access; the ownership check before the redirect is the only way in.

