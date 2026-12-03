<?php

namespace App\Console\Commands\Announcements;

use App\Models\Announcement;
use App\Services\AnnouncementService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('announcements:publish-scheduled')]
#[Description('Publish any announcement whose scheduled time has arrived.')]
class PublishScheduled extends Command
{
    public function handle(AnnouncementService $announcements): int
    {
        $due = Announcement::dueToPublish()->get();

        foreach ($due as $announcement) {
            $announcements->publish($announcement);
        }

        $this->info("Published {$due->count()} scheduled announcement(s).");

        return self::SUCCESS;
    }
}
