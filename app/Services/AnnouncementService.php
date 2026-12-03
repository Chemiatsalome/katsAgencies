<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\AnnouncementRecipient;
use App\Models\User;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use RuntimeException;

/**
 * Admin Communication Centre (Phase 2, item 2) — create/edit/preview,
 * publish immediately or on a schedule, targeted delivery via the existing
 * NotificationService (in_app/email only — SMS is deliberately never an
 * option here, see createDraft()'s validation), delivery monitoring,
 * idempotent retry, acknowledgement, archive, and the one additional
 * responsibility a subscription-introduction announcement carries: telling
 * SubscriptionService the notice clock has started the moment it's
 * genuinely published (never on save-as-draft, never on schedule alone).
 */
class AnnouncementService
{
    public const CHANNELS = ['in_app', 'email'];

    public function createDraft(array $data, User $admin): Announcement
    {
        $this->validateChannels($data['channels'] ?? []);

        return Announcement::create([
            ...$data,
            'status' => 'draft',
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);
    }

    /** Editing a draft/scheduled announcement in place — never allowed once published (see reviseAndRepublish() for that case). */
    public function updateDraft(Announcement $announcement, array $data, User $admin): Announcement
    {
        if (! in_array($announcement->status, ['draft', 'scheduled'], true)) {
            throw new RuntimeException('Only a draft or still-scheduled announcement can be edited directly — publish a revision instead.');
        }

        if (array_key_exists('channels', $data)) {
            $this->validateChannels($data['channels']);
        }

        $announcement->update([...$data, 'updated_by' => $admin->id]);

        return $announcement->refresh();
    }

    public function schedule(Announcement $announcement, \DateTimeInterface $at, User $admin): Announcement
    {
        if (! in_array($announcement->status, ['draft', 'scheduled'], true)) {
            throw new RuntimeException('Only a draft can be scheduled.');
        }

        $announcement->update(['status' => 'scheduled', 'scheduled_at' => $at, 'updated_by' => $admin->id]);

        return $announcement->refresh();
    }

    /** Called directly (immediate publish) or by the scheduled command once scheduled_at arrives. */
    public function publish(Announcement $announcement, ?User $admin = null): Announcement
    {
        if (! in_array($announcement->status, ['draft', 'scheduled'], true)) {
            throw new RuntimeException('This announcement has already been published or archived.');
        }

        $announcement->update([
            'status' => 'published',
            'published_at' => now(),
            'updated_by' => $admin?->id ?? $announcement->updated_by,
        ]);

        $this->deliverToRecipients($announcement);

        if ($announcement->starts_notice_period) {
            app(SubscriptionService::class)->recordNoticePublished($announcement);
        }

        return $announcement->refresh();
    }

    /**
     * Material changes to already-published pricing/restriction terms must
     * reset/extend the notice period, not silently apply (item 4) — this is
     * the only sanctioned way to change a published subscription-
     * introduction notice. It creates a brand-new announcement linked back
     * via revision_of_id, leaves the original published row completely
     * untouched (same immutable-published-row principle as
     * LegalDocumentSeeder), and publishing the revision re-runs
     * recordNoticePublished() with the new announcement — which resets the
     * 3-month floor from the revision's own publish date.
     */
    public function reviseAndRepublish(Announcement $original, array $data, User $admin): Announcement
    {
        if ($original->status !== 'published') {
            throw new RuntimeException('Only a published announcement can be revised — edit the draft directly instead.');
        }

        $this->validateChannels($data['channels'] ?? $original->channels);

        $revision = Announcement::create([
            ...$data,
            'channels' => $data['channels'] ?? $original->channels,
            'type' => $data['type'] ?? $original->type,
            'target_type' => $data['target_type'] ?? $original->target_type,
            'target_segment' => $data['target_segment'] ?? $original->target_segment,
            'target_landlord_ids' => $data['target_landlord_ids'] ?? $original->target_landlord_ids,
            'requires_acknowledgement' => $data['requires_acknowledgement'] ?? $original->requires_acknowledgement,
            'is_dashboard_banner' => $data['is_dashboard_banner'] ?? $original->is_dashboard_banner,
            'starts_notice_period' => $original->starts_notice_period,
            'notice_period_months' => $original->notice_period_months,
            'revision_of_id' => $original->id,
            'status' => 'draft',
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);

        return $this->publish($revision, $admin);
    }

    public function archive(Announcement $announcement, User $admin): Announcement
    {
        $announcement->update(['status' => 'archived', 'archived_at' => now(), 'updated_by' => $admin->id]);

        return $announcement->refresh();
    }

    /**
     * Idempotent fan-out: one AnnouncementRecipient row per targeted
     * landlord (unique on announcement_id+user_id), each driving its own
     * in_app/email AppNotification rows via the existing NotificationService
     * — no parallel delivery mechanism, no duplicate row if called twice
     * for the same recipient (see retryFailedDeliveries(), which reuses
     * this same per-channel logic rather than re-fanning-out from scratch).
     */
    private function deliverToRecipients(Announcement $announcement): void
    {
        $notifications = app(NotificationService::class);

        foreach ($this->resolveRecipients($announcement) as $landlord) {
            $recipient = AnnouncementRecipient::firstOrCreate([
                'announcement_id' => $announcement->id,
                'user_id' => $landlord->id,
            ]);

            $this->deliverChannelsFor($announcement, $recipient, $landlord, $notifications);
        }
    }

    private function deliverChannelsFor(Announcement $announcement, AnnouncementRecipient $recipient, User $landlord, NotificationService $notifications): void
    {
        foreach ($announcement->channels as $channel) {
            $column = $channel === 'email' ? 'email_notification_id' : 'in_app_notification_id';

            // Never redeliver a channel that already has a row — this is
            // what makes a retry safe to call repeatedly without
            // duplicating a notification that already sent (or is still a
            // live, unresolved attempt).
            if ($recipient->{$column}) {
                continue;
            }

            $notifications->notify($landlord, 'announcement_published', $announcement->title, strip_tags($announcement->body), [$channel], $announcement);

            // notify() creates exactly one new AppNotification row per call
            // (one channel passed in) — the most recent matching row for
            // this landlord/announcement/channel is unambiguously the one
            // just created.
            $created = \App\Models\AppNotification::where('notifiable_type', $landlord->getMorphClass())
                ->where('notifiable_id', $landlord->id)
                ->where('event_type', 'announcement_published')
                ->where('related_type', $announcement->getMorphClass())
                ->where('related_id', $announcement->id)
                ->where('channel', $channel)
                ->latest('id')
                ->first();

            if ($created) {
                $recipient->update([$column => $created->id]);
            }
        }
    }

    /**
     * Admin-triggered retry (item 2: "retry failed deliveries without
     * duplicates") — only touches recipients whose relevant channel
     * actually failed; a channel already sent, or still pending/
     * submitting, is left alone. Reuses NotificationService::resume() for
     * email exactly like the existing sms reconciliation flow does, rather
     * than re-creating a notification row.
     */
    public function retryFailedDeliveries(Announcement $announcement): int
    {
        $retried = 0;

        foreach ($announcement->recipients()->with(['emailNotification', 'inAppNotification', 'user'])->get() as $recipient) {
            if ($recipient->emailNotification && $recipient->emailNotification->delivery_status === 'failed') {
                $recipient->emailNotification->update(['delivery_status' => 'pending', 'status' => 'pending']);
                app(NotificationService::class)->resume($recipient->emailNotification);
                $retried++;
            }
        }

        return $retried;
    }

    public function acknowledge(Announcement $announcement, User $landlord): void
    {
        if (! $announcement->requires_acknowledgement) {
            return;
        }

        AnnouncementRecipient::where('announcement_id', $announcement->id)
            ->where('user_id', $landlord->id)
            ->update(['acknowledged_at' => now()]);
    }

    /** @return Collection<int, User> */
    public function resolveRecipients(Announcement $announcement): Collection
    {
        return match ($announcement->target_type) {
            'selected' => User::role('landlord')->whereIn('id', $announcement->target_landlord_ids ?? [])->get(),
            'segment' => $this->resolveSegment($announcement->target_segment),
            default => User::role('landlord')->get(),
        };
    }

    /** @return Collection<int, User> */
    private function resolveSegment(?string $segment): Collection
    {
        return match ($segment) {
            // Every landlord not currently exempt from subscription
            // enforcement — the practical meaning of "affected by the
            // upcoming subscription introduction."
            'notice_period_affected' => User::role('landlord')
                ->whereDoesntHave('landlordSubscription', fn ($q) => $q->where('is_exempt', true))
                ->get(),
            default => collect(),
        };
    }

    private function validateChannels(array $channels): void
    {
        if (empty($channels)) {
            throw new InvalidArgumentException('At least one delivery channel is required.');
        }

        foreach ($channels as $channel) {
            if (! in_array($channel, self::CHANNELS, true)) {
                throw new InvalidArgumentException("Unsupported channel \"{$channel}\" — announcements only deliver via in_app or email. SMS is never a dependency for Communication Centre delivery.");
            }
        }
    }
}
