<?php

namespace App\Events;

use App\Models\Meeting;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

// Now, not queued: a single worker busy running ProcessMeetingJob would hold
// every queued progress event until the job finished. Failures are absorbed in
// Meeting::broadcastStatus().
class MeetingStatusUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly Meeting $meeting,
        public readonly ?int $extractionProgress = null,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel("meetings.{$this->meeting->id}")];
    }

    public function broadcastWith(): array
    {
        return [
            'status' => $this->meeting->status,
            'processing_stage' => $this->meeting->processing_stage,
            'extraction_progress' => $this->extractionProgress,
        ];
    }

    // Only broadcast the event name, not the full class path
    public function broadcastAs(): string
    {
        return 'MeetingStatusUpdated';
    }
}
