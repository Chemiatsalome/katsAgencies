<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per (announcement, landlord) — this, not AppNotification
     * directly, is what Communication Centre reads for delivery-failure
     * monitoring, read/acknowledgement tracking and idempotent retries.
     * AppNotification stays the generic, channel-agnostic delivery log (one
     * row per channel actually attempted); this table is the announcement-
     * specific fan-out ledger that points at the exact rows it created, so
     * "retry failed deliveries" can act on precisely the channels that
     * failed without ever creating a duplicate for a channel that already
     * succeeded (see AnnouncementService::retryFailedDeliveries()).
     */
    public function up(): void
    {
        Schema::create('announcement_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcement_id')->constrained('announcements')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('in_app_notification_id')->nullable()->constrained('app_notifications')->nullOnDelete();
            $table->foreignId('email_notification_id')->nullable()->constrained('app_notifications')->nullOnDelete();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamps();

            $table->unique(['announcement_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_recipients');
    }
};
