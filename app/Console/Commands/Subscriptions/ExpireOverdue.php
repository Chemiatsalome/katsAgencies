<?php

namespace App\Console\Commands\Subscriptions;

use App\Services\SubscriptionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('subscriptions:expire-overdue')]
#[Description('Move lapsed subscriptions into their grace window, and expire any subscription whose grace window has also passed.')]
class ExpireOverdue extends Command
{
    public function handle(SubscriptionService $subscriptions): int
    {
        $result = $subscriptions->applyExpiryAndGrace();
        $this->info("Entered grace: {$result['entered_grace']}. Expired: {$result['expired']}.");

        $planChanges = $subscriptions->applyScheduledPlanChanges();
        $this->info("Scheduled plan changes applied: {$planChanges['applied']}. Blocked (capacity no longer fits): {$planChanges['blocked']}.");

        return self::SUCCESS;
    }
}
