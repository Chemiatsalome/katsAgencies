<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Admin Communication Centre — one row per announcement, draft through
     * archive. A draft never notifies anyone and never starts the
     * subscription three-month notice period (see
     * AnnouncementService::publish()) — only a genuine publish does, which
     * is also the only action that stamps published_at.
     *
     * starts_notice_period + notice_period_months exist specifically for the
     * subscription-introduction announcement (Phase 2, item 4): publishing
     * one of these is what SubscriptionService treats as "the official
     * notice clock started." revision_of_id links a later, materially
     * different re-publish back to the original it supersedes — editing an
     * already-published notice's pricing/restrictions terms creates a new
     * row via this link rather than mutating history, so the notice period
     * can be correctly reset/extended from the revision's own publish date.
     */
    public function up(): void
    {
        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->longText('body');
            $table->string('type', 30)->default('general'); // feature | maintenance | policy | pricing | general
            $table->string('status', 20)->default('draft'); // draft | scheduled | published | archived
            $table->string('target_type', 20)->default('all'); // all | selected | segment
            $table->string('target_segment', 50)->nullable(); // e.g. 'notice_period_affected'
            $table->json('channels'); // subset of ['in_app','email']
            $table->boolean('requires_acknowledgement')->default(false);
            $table->boolean('is_dashboard_banner')->default(false);
            $table->boolean('starts_notice_period')->default(false);
            $table->unsignedInteger('notice_period_months')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('revision_of_id')->nullable()->constrained('announcements')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'scheduled_at']);
            $table->index(['starts_notice_period', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcements');
    }
};
