<?php

namespace App\Jobs;

use App\Models\MeetRoom;
use App\Services\Meet\MeetWebhooks;

/**
 * One webhook event for a meeting (App\Services\Meet\MeetWebhooks). Run
 * after the response (Illuminate\Support\defer), in the same PHP process
 * once the guest has their page: no queue worker needed.
 */
class SendMeetWebhook
{
    public function __construct(public int $roomId, public string $event, public array $data) {}

    public function handle(): void
    {
        $room = MeetRoom::find($this->roomId);
        if ($room && MeetWebhooks::active($room)) {
            MeetWebhooks::deliver($room, $this->event, $this->data);
        }
    }
}
