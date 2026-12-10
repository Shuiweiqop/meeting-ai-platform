<?php

use App\Jobs\ProcessMeetingJob;
use App\Models\Meeting;
use App\Models\User;
use App\Support\Recordings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Production setup: recordings on S3, temporary files on the local disk. */
function useS3Recordings(): void
{
    Storage::fake('local');
    Storage::fake('s3');
    Storage::disk('s3')->buildTemporaryUrlsUsing(
        fn (string $path, $expiration) => "https://bucket.example.test/{$path}?expires={$expiration->timestamp}"
    );
    config(['filesystems.recordings' => 's3']);
}

it('keeps recordings on the local disk by default', function () {
    Storage::fake('local');
    Storage::disk('local')->put('meetings/a.mp3', 'audio');

    Recordings::storeFromLocal('meetings/a.mp3');

    expect(Recordings::isLocal())->toBeTrue();
    Storage::disk('local')->assertExists('meetings/a.mp3');
});

it('moves a finished local file to S3 and removes the local copy', function () {
    useS3Recordings();
    Storage::disk('local')->put('meetings/a.mp3', 'audio');

    Recordings::storeFromLocal('meetings/a.mp3');

    Storage::disk('s3')->assertExists('meetings/a.mp3');
    expect(Storage::disk('s3')->get('meetings/a.mp3'))->toBe('audio');
    Storage::disk('local')->assertMissing('meetings/a.mp3');
});

it('downloads a recording from S3 to a local path', function () {
    useS3Recordings();
    Storage::disk('s3')->put('meetings/a.mp3', 'audio');

    $local = Recordings::downloadToLocal('meetings/a.mp3', 'meetings/src_1.mp3');

    expect($local)->toBe('meetings/src_1.mp3')
        ->and(Storage::disk('local')->get('meetings/src_1.mp3'))->toBe('audio');
});

it('fails clearly when the recording is missing from S3', function () {
    useS3Recordings();

    Recordings::downloadToLocal('meetings/gone.mp3', 'meetings/src_1.mp3');
})->throws(RuntimeException::class, 'not found on the s3 disk');

it('stores a chunked upload on S3 after merging it locally', function () {
    useS3Recordings();
    Queue::fake();
    $user = User::factory()->create();
    $uploadId = (string) Str::uuid();

    foreach (['first-', 'second'] as $index => $bytes) {
        $this->actingAs($user)->post(route('upload.chunk'), [
            'upload_id' => $uploadId,
            'chunk_index' => $index,
            'total_chunks' => 2,
            'chunk' => UploadedFile::fake()->createWithContent("chunk_{$index}", $bytes),
        ])->assertOk();
    }

    $this->actingAs($user)->post(route('upload.merge'), [
        'upload_id' => $uploadId,
        'filename' => 'standup.mp3',
        'total_chunks' => 2,
        'title' => 'Standup',
    ])->assertOk();

    $meeting = Meeting::firstOrFail();

    Storage::disk('s3')->assertExists($meeting->audio_path);
    expect(Storage::disk('s3')->get($meeting->audio_path))->toBe('first-second');
    Storage::disk('local')->assertMissing($meeting->audio_path);
    expect(Storage::disk('local')->allFiles('chunks'))->toBe([]);
    Queue::assertPushed(ProcessMeetingJob::class);
});

it('redirects the audio player to a temporary S3 URL', function () {
    useS3Recordings();
    Storage::disk('s3')->put('meetings/a.mp3', 'audio');
    $user = User::factory()->create();
    $meeting = Meeting::factory()->create(['user_id' => $user->id, 'audio_path' => 'meetings/a.mp3']);

    $response = $this->actingAs($user)->get(route('meetings.audio', $meeting));

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toStartWith('https://bucket.example.test/meetings/a.mp3');
});

it('does not give other users a temporary S3 URL', function () {
    useS3Recordings();
    Storage::disk('s3')->put('meetings/a.mp3', 'audio');
    $meeting = Meeting::factory()->create(['audio_path' => 'meetings/a.mp3']);

    $this->actingAs(User::factory()->create())
        ->get(route('meetings.audio', $meeting))
        ->assertForbidden();
});

it('deletes the recording from S3 when the meeting is deleted', function () {
    useS3Recordings();
    Storage::disk('s3')->put('meetings/a.mp3', 'audio');
    $user = User::factory()->create();
    $meeting = Meeting::factory()->create(['user_id' => $user->id, 'audio_path' => 'meetings/a.mp3']);

    $this->actingAs($user)->delete(route('meetings.destroy', $meeting));

    Storage::disk('s3')->assertMissing('meetings/a.mp3');
});

it('gives the job a local copy of an S3 recording and cleans it up afterwards', function () {
    useS3Recordings();
    Storage::disk('s3')->put('meetings/a.wav', 'audio');
    $meeting = Meeting::factory()->create(['audio_path' => 'meetings/a.wav']);
    $job = new ProcessMeetingJob($meeting);

    $path = (new ReflectionMethod($job, 'localSourcePath'))->invoke($job);

    expect($path)->toEndWith("meetings/src_{$meeting->id}.wav")
        ->and(file_get_contents($path))->toBe('audio');

    (new ReflectionMethod($job, 'cleanupExtractedAudio'))->invoke($job);

    Storage::disk('local')->assertMissing("meetings/src_{$meeting->id}.wav");
    Storage::disk('s3')->assertExists('meetings/a.wav');
});
