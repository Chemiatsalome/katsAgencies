    <div>
        <x-slot name="header">
            <h2 class="font-semibold text-xl text-charcoal leading-tight">Subscription Management</h2>
        </x-slot>

        <div class="p-6 space-y-6">
            @if (session('status'))
                <div class="bg-green-50 border border-green-200 text-green-800 text-sm rounded-md px-4 py-2">{{ session('status') }}</div>
            @endif
            @if (session('error'))
                <div class="bg-red-50 border border-red-200 text-red-800 text-sm rounded-md px-4 py-2">{{ session('error') }}</div>
            @endif

            <div class="flex items-center gap-2">
                <span class="text-xs text-brand-slate">Current platform mode:</span>
                <x-status-badge :status="$mode" />
            </div>

            <div class="flex gap-2 border-b border-brand-border flex-wrap">
                @foreach (['overview' => 'Overview', 'plans' => 'Plans', 'payments' => 'Payments & Verification', 'restrictions' => 'Feature Restrictions', 'configuration' => 'Configuration'] as $value => $label)
                    <button wire:click="$set('tab', '{{ $value }}')" class="px-3 py-2 text-sm border-b-2 {{ $tab === $value ? 'border-navy text-navy font-medium' : 'border-transparent text-brand-slate hover:text-charcoal' }}">
                        {{ $label }}
                    </button>
                @endforeach
            </div>

            @if ($tab === 'overview')
                @if ($isInvalidNoticeState)
                    <div class="rounded-md bg-danger/10 border border-danger/30 text-charcoal text-sm px-4 py-3 space-y-2">
                        <p class="font-semibold text-danger">Inconsistent state detected</p>
                        <p>The platform is marked NOTICE_PERIOD but no official subscription-introduction notice has ever been published. This cannot happen going forward — it's a leftover from before this was fixed. Choose how to resolve it:</p>
                        <div class="flex gap-3">
                            <button wire:click="recoverToFreeAccess" wire:confirm="Return to FREE_ACCESS? Nothing is fabricated — this just corrects the mode." class="text-sm font-semibold text-danger hover:underline">Return to FREE_ACCESS</button>
                            <button wire:click="startNoticeWizard" class="text-sm font-semibold text-navy hover:underline">Complete the Official Notice Workflow</button>
                        </div>
                    </div>
                @endif

                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-4 max-w-2xl">
                    <h3 class="text-sm font-semibold text-charcoal">Subscription Mode</h3>

                    @if ($mode === 'FREE_ACCESS')
                        <p class="text-xs text-brand-slate">
                            Nobody is restricted and nothing has been announced. Starting the notice period publishes the official
                            subscription-introduction announcement immediately — it cannot be scheduled for later without first
                            being published, since the three-month clock only starts from a genuine publish.
                        </p>
                        <x-primary-button wire:click="startNoticeWizard">Start Subscription Notice Period</x-primary-button>
                    @elseif ($mode === 'NOTICE_PERIOD')
                        <p class="text-xs text-brand-slate">Landlords keep full access while this notice period runs.</p>

                        @if ($noticeAnnouncement)
                            <p class="text-xs text-brand-slate">
                                Official notice: <strong>{{ $noticeAnnouncement->title }}</strong>, published {{ $noticePublishedAt?->format('d M Y') }}.
                                <a href="{{ route('admin.announcements.show', $noticeAnnouncement) }}" wire:navigate class="text-teal hover:underline">View Official Announcement &amp; Delivery Status →</a>
                            </p>
                            <p class="text-xs">
                                Notice delivery:
                                @if ($noticeDeliveryConfirmed)
                                    <span class="text-success font-medium">Confirmed</span>
                                @else
                                    <span class="text-danger font-medium">Not confirmed — resolve delivery failures in Communication Centre, or confirm manually below, before enforcement can activate.</span>
                                    <button wire:click="confirmNoticeDelivery" wire:confirm="Confirm notice delivery manually? Only do this once you've verified landlords actually received it some other way." class="ml-2 text-teal hover:underline">Confirm Manually</button>
                                @endif
                            </p>

                            <div class="text-xs text-brand-slate">
                                Enforcement date: <strong>{{ $scheduledEnforcementDate?->format('d M Y') ?? 'not yet set' }}</strong>
                                @if ($remainingNoticeDays !== null)
                                    ({{ $remainingNoticeDays }} day{{ $remainingNoticeDays === 1 ? '' : 's' }} remaining)
                                @endif
                            </div>

                            <form wire:submit="postponeEnforcement" class="flex items-end gap-2 pt-1">
                                <div>
                                    <x-input-label for="enforcementDate" value="Enforcement Date" />
                                    <input type="date" id="enforcementDate" wire:model="enforcementDate" min="{{ $earliestEnforcementDate?->toDateString() }}" class="mt-1 block rounded-md border-brand-border text-sm">
                                    <x-input-error :messages="$errors->get('enforcementDate')" class="mt-1" />
                                </div>
                                <x-primary-button type="submit">Postpone Enforcement</x-primary-button>
                            </form>

                            @if ($canActivateEnforcementNow)
                                <button wire:click="activateEnforcementNow" wire:confirm="Activate enforcement now? The scheduled date has arrived and delivery is confirmed." class="text-sm font-semibold text-warning hover:underline">Activate Enforcement Now</button>
                            @endif

                            <div class="border-t border-brand-border pt-3">
                                <button wire:click="cancelNoticeTransition" wire:confirm="Cancel this notice-period transition and return to FREE_ACCESS? The published announcement stays in Communication Centre history." class="text-sm font-semibold text-danger hover:underline">Cancel Transition</button>
                            </div>
                        @endif
                    @elseif ($mode === 'ENFORCED')
                        <p class="text-xs text-brand-slate">Configured restrictions apply to non-exempt, non-subscribed landlords.</p>
                        <div class="flex gap-3">
                            <a href="#" wire:click.prevent="$set('tab', 'restrictions')" class="text-sm font-semibold text-teal hover:underline">Manage Subscription Restrictions</a>
                            <button wire:click="startReturnToFreeAccessWizard" class="text-sm font-semibold text-danger hover:underline">Return to Free Access</button>
                        </div>
                    @endif

                    <div class="border-t border-brand-border pt-4">
                        <x-stat-tile label="Verified Subscription Revenue (all time)" value="KSh {{ number_format($verifiedRevenue, 2) }}" tone="good" />
                    </div>
                </div>

                <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-3 mt-4">
                    <x-stat-tile label="Landlords" :value="(string) $overviewCounts['total']" />
                    <x-stat-tile label="Active" :value="(string) $overviewCounts['active']" tone="good" />
                    <x-stat-tile label="Advance paid" :value="(string) $overviewCounts['advance']" />
                    <x-stat-tile label="Unsubscribed" :value="(string) $overviewCounts['unsubscribed']" />
                    <x-stat-tile label="Pending payments" :value="(string) $overviewCounts['pending_payments']" />
                    <x-stat-tile label="Exemptions" :value="(string) $overviewCounts['exemptions']" />
                    <x-stat-tile label="Renewing within 7 days" :value="(string) $overviewCounts['upcoming_renewals']" />
                </div>

                <div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden mt-4">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50 text-brand-slate">
                            <tr>
                                <th class="text-left px-5 py-2 font-medium">Landlord</th>
                                <th class="text-left px-5 py-2 font-medium">Plan</th>
                                <th class="text-left px-5 py-2 font-medium">Subscription Status</th>
                                <th class="text-left px-5 py-2 font-medium">Platform Access</th>
                                <th class="text-left px-5 py-2 font-medium">Paid Until / Next Requirement</th>
                                <th class="text-left px-5 py-2 font-medium">Grace Ends</th>
                                <th class="text-right px-5 py-2 font-medium">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-brand-border">
                            @foreach ($landlords as $row)
                                <tr>
                                    <td class="px-5 py-3">{{ $row['user']->name }}</td>
                                    <td class="px-5 py-3 text-brand-slate">{{ $row['status']['subscription']?->plan?->name ?? '—' }}</td>
                                    <td class="px-5 py-3">
                                        <span class="font-medium">{{ $row['status']['administrative_status'] }}</span>
                                        <p class="text-[11px] text-brand-slate mt-0.5">{{ $row['status']['admin_reason'] }}</p>
                                    </td>
                                    <td class="px-5 py-3">
                                        <span class="{{ $row['status']['restrictions_apply'] ? 'text-danger font-medium' : 'text-success font-medium' }}">{{ $row['status']['effective_label'] }}</span>
                                    </td>
                                    <td class="px-5 py-3">
                                        {{ $row['status']['subscription']?->current_period_end?->format('d M Y') ?? ($row['status']['entitlement_reason'] === 'none' && $mode === 'ENFORCED' ? 'Due now' : '—') }}
                                    </td>
                                    <td class="px-5 py-3">{{ $row['status']['subscription']?->grace_period_ends_at?->format('d M Y') ?? '—' }}</td>
                                    <td class="px-5 py-3 text-right space-x-2 whitespace-nowrap">
                                        <button wire:click="startExtendWizard({{ $row['user']->id }})" class="text-navy hover:underline">Extend</button>
                                        @if ($row['status']['subscription']?->is_exempt)
                                            <button wire:click="startExemptionWizard({{ $row['user']->id }}, 'modify')" class="text-teal hover:underline">Modify Exemption</button>
                                            <button wire:click="revokeExemption({{ $row['user']->id }})" wire:confirm="Revoke this landlord's exemption? Their status will be recalculated from any real paid period on file." class="text-danger hover:underline">Revoke</button>
                                        @else
                                            <button wire:click="startExemptionWizard({{ $row['user']->id }}, 'grant')" class="text-teal hover:underline">Grant Exemption</button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($showExemptionWizard)
                <div class="fixed inset-0 bg-black/40 flex items-center justify-center z-50 p-4">
                    <div class="bg-white rounded-lg shadow-lg max-w-xl w-full p-6 space-y-4 max-h-[90vh] overflow-y-auto">
                        <div class="flex items-center justify-between">
                            <h3 class="text-sm font-semibold text-charcoal">{{ $exemptionMode === 'modify' ? 'Modify Exemption' : 'Grant Exemption' }}</h3>
                            <button wire:click="cancelExemptionWizard" class="text-brand-slate hover:text-charcoal">&times;</button>
                        </div>

                        @if (! empty($exemptionOverlapWarnings))
                            <div class="rounded-md bg-warning/10 border border-warning/30 text-charcoal text-xs p-3 space-y-1">
                                @foreach ($exemptionOverlapWarnings as $warning)
                                    <p>⚠ {{ $warning }}</p>
                                @endforeach
                            </div>
                        @endif

                        <div>
                            <x-input-label value="Reason Category" />
                            <select wire:model="exemptionReasonCategory" class="mt-1 block w-full rounded-md border-brand-border text-sm">
                                @foreach ($exemptionReasonCategories as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div>
                            <x-input-label value="Explanation (shown to the landlord)" />
                            <textarea wire:model="exemptionReason" rows="2" class="mt-1 block w-full rounded-md border-brand-border text-sm"></textarea>
                            <x-input-error :messages="$errors->get('exemptionReason')" class="mt-1" />
                        </div>

                        <div class="flex gap-4">
                            <label class="flex items-center gap-2 text-sm"><input type="radio" wire:model.live="exemptionType" value="fixed" class="border-brand-border"> Fixed period</label>
                            <label class="flex items-center gap-2 text-sm"><input type="radio" wire:model.live="exemptionType" value="indefinite" class="border-brand-border"> Indefinite (requires authorization + documented reason above)</label>
                        </div>

                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <x-input-label value="Start Date" />
                                <input type="date" wire:model.live="exemptionStartsAt" class="mt-1 block w-full rounded-md border-brand-border text-sm">
                                <x-input-error :messages="$errors->get('exemptionStartsAt')" class="mt-1" />
                            </div>
                            <div>
                                <x-input-label value="End Date" />
                                <input type="date" wire:model.live="exemptionEndsAt" :disabled="$exemptionType === 'indefinite'" class="mt-1 block w-full rounded-md border-brand-border text-sm disabled:bg-gray-100">
                                <x-input-error :messages="$errors->get('exemptionEndsAt')" class="mt-1" />
                            </div>
                        </div>

                        <div class="rounded-md bg-navy-light/40 border border-navy/10 p-3 text-xs">
                            <p class="font-semibold text-charcoal">Landlord will be notified:</p>
                            <p class="mt-1 text-brand-slate">
                                "Your account has been granted complimentary access
                                @if ($exemptionType === 'indefinite')
                                    effective {{ $exemptionStartsAt ? \Illuminate\Support\Carbon::parse($exemptionStartsAt)->format('d M Y') : 'immediately' }}, with no end date set.
                                @else
                                    {{ $exemptionStartsAt && $exemptionEndsAt ? 'covering '.\Illuminate\Support\Carbon::parse($exemptionStartsAt)->format('d M Y').' to '.\Illuminate\Support\Carbon::parse($exemptionEndsAt)->format('d M Y') : '' }}.
                                @endif
                                No subscription payment is required while this is in effect."
                            </p>
                        </div>

                        <div class="flex justify-end gap-2 pt-2 border-t border-brand-border">
                            <button wire:click="cancelExemptionWizard" class="text-sm text-brand-slate hover:underline">Cancel</button>
                            <x-primary-button wire:click="confirmExemption" wire:confirm="Confirm this exemption? The landlord will be notified.">Confirm</x-primary-button>
                        </div>
                    </div>
                </div>
            @endif

            @if ($showExtendWizard)
                <div class="fixed inset-0 bg-black/40 flex items-center justify-center z-50 p-4">
                    <div class="bg-white rounded-lg shadow-lg max-w-md w-full p-6 space-y-4">
                        <div class="flex items-center justify-between">
                            <h3 class="text-sm font-semibold text-charcoal">Manually Extend Subscription</h3>
                            <button wire:click="cancelExtendWizard" class="text-brand-slate hover:text-charcoal">&times;</button>
                        </div>

                        <div>
                            <x-input-label value="Plan" />
                            <select wire:model="extendPlanId" class="mt-1 block w-full rounded-md border-brand-border text-sm">
                                <option value="">Select a plan…</option>
                                @foreach ($plans->where('is_active', true) as $plan)
                                    <option value="{{ $plan->id }}">{{ $plan->name }} ({{ $plan->billing_period }})</option>
                                @endforeach
                            </select>
                            <x-input-error :messages="$errors->get('extendPlanId')" class="mt-1" />
                        </div>

                        <div>
                            <x-input-label value="New Paid-Until Date" />
                            <input type="date" wire:model="extendEndDate" class="mt-1 block w-full rounded-md border-brand-border text-sm">
                            <x-input-error :messages="$errors->get('extendEndDate')" class="mt-1" />
                        </div>

                        <div>
                            <x-input-label value="Reason (required, shown to the landlord)" />
                            <textarea wire:model="extendReason" rows="2" class="mt-1 block w-full rounded-md border-brand-border text-sm"></textarea>
                            <x-input-error :messages="$errors->get('extendReason')" class="mt-1" />
                        </div>

                        <div class="flex justify-end gap-2 pt-2 border-t border-brand-border">
                            <button wire:click="cancelExtendWizard" class="text-sm text-brand-slate hover:underline">Cancel</button>
                            <x-primary-button wire:click="confirmExtend" wire:confirm="Confirm this manual extension? The landlord will be notified.">Confirm</x-primary-button>
                        </div>
                    </div>
                </div>
            @endif

            @if ($showNoticeWizard)
                <div class="fixed inset-0 bg-black/40 flex items-center justify-center z-50 p-4">
                    <div class="bg-white rounded-lg shadow-lg max-w-2xl w-full p-6 space-y-4 max-h-[90vh] overflow-y-auto">
                        {{-- wire:key changes with every step, so Livewire always removes and
                             re-inserts this whole block rather than patching it in place — that
                             "freshly added node" is what the global scroll-to-top-of-step
                             observer (resources/js/app.js) detects, on both Next and Back.
                             scrollIntoView() scrolls whichever ancestor actually scrolls, so
                             this correctly scrolls the modal's own overflow-y-auto body, not
                             the page behind it. --}}
                        <div wire:key="notice-wizard-step-{{ $wizardStep }}" data-wizard-step-top>
                        <div class="flex items-center justify-between">
                            <h3 class="text-sm font-semibold text-charcoal">Start Subscription Notice Period — Step {{ $wizardStep }} of 3</h3>
                            <button wire:click="cancelNoticeWizard" class="text-brand-slate hover:text-charcoal">&times;</button>
                        </div>

                        @if ($wizardStep === 1)
                            <div class="space-y-3">
                                <div>
                                    <x-input-label for="wizardTitle" value="Announcement Title" />
                                    <x-text-input id="wizardTitle" type="text" wire:model="wizardTitle" class="mt-1 block w-full" />
                                    <x-input-error :messages="$errors->get('wizardTitle')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label for="wizardBody" value="Announcement Message (HTML)" />
                                    <textarea id="wizardBody" wire:model.live="wizardBody" rows="5" class="mt-1 block w-full rounded-md border-brand-border text-sm font-mono"></textarea>
                                    <x-input-error :messages="$errors->get('wizardBody')" class="mt-1" />
                                </div>
                                <div>
                                    <p class="text-xs text-brand-slate">Preview:</p>
                                    <div class="mt-1 border border-brand-border rounded-md p-3 text-sm text-charcoal">{!! $wizardBody !!}</div>
                                </div>
                                <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="wizardRequiresAcknowledgement" class="rounded border-brand-border"> Require landlords to acknowledge this announcement</label>
                                <p class="text-xs text-brand-slate">Delivered to all {{ $wizardRecipientCount }} landlord(s) via in-app and email — both are required for the official notice.</p>
                            </div>
                        @elseif ($wizardStep === 2)
                            <div class="space-y-3">
                                <div>
                                    <x-input-label for="wizardEnforcementDate" value="Enforcement Date" />
                                    <input type="date" id="wizardEnforcementDate" wire:model="wizardEnforcementDate" min="{{ now()->addMonths(3)->toDateString() }}" class="mt-1 block rounded-md border-brand-border text-sm">
                                    <x-input-error :messages="$errors->get('wizardEnforcementDate')" class="mt-1" />
                                    <p class="text-[11px] text-brand-slate mt-1">Must be at least three calendar months after today, since publishing happens the moment you confirm below.</p>
                                </div>

                                <div class="rounded-md bg-navy-light/40 border border-navy/10 p-3 text-xs space-y-1">
                                    <p class="font-semibold text-charcoal">Configured plans</p>
                                    @foreach ($plans->where('is_active', true) as $plan)
                                        <p>{{ $plan->name }} — KSh {{ number_format($plan->price, 2) }} / {{ $plan->billing_period }}</p>
                                    @endforeach
                                    <p class="font-semibold text-charcoal pt-1">Payment instructions</p>
                                    <p>{{ $paybillConfigured ? 'Paybill configured.' : 'Not yet configured.' }}</p>
                                    <p class="font-semibold text-charcoal pt-1">Feature restrictions that will apply once enforced</p>
                                    @forelse ($activeRestrictions as $key)
                                        <p>{{ $restrictableFeatures[$key] ?? $key }}</p>
                                    @empty
                                        <p>None configured yet.</p>
                                    @endforelse
                                </div>
                            </div>
                        @elseif ($wizardStep === 3)
                            <div class="space-y-3">
                                <p class="text-xs text-brand-slate">Preview — exactly what will be published and sent:</p>
                                <div class="border border-brand-border rounded-md p-4">
                                    <p class="font-semibold text-charcoal">{{ $wizardTitle }}</p>
                                    <div class="text-sm text-charcoal mt-1">{!! $wizardBody !!}</div>
                                </div>
                                <p class="text-xs text-brand-slate">
                                    Will publish immediately, notify all {{ $wizardRecipientCount }} landlord(s) by in-app and email, and schedule enforcement for
                                    <strong>{{ \Illuminate\Support\Carbon::parse($wizardEnforcementDate)->format('d M Y') }}</strong>.
                                </p>
                                <p class="text-xs text-danger font-medium">This cannot be undone by editing — only a revised notice (via Communication Centre) can change published terms.</p>
                            </div>
                        @endif
                        </div>

                        <div class="flex justify-between pt-2 border-t border-brand-border">
                            <button wire:click="cancelNoticeWizard" class="text-sm text-brand-slate hover:underline">Cancel</button>
                            <div class="flex gap-2">
                                @if ($wizardStep > 1)
                                    <button wire:click="wizardBack" class="text-sm text-brand-slate hover:underline">Back</button>
                                @endif
                                @if ($wizardStep < 3)
                                    <x-primary-button wire:click="wizardNext">Next</x-primary-button>
                                @else
                                    <x-primary-button wire:click="confirmPublishNotice" wire:confirm="Publish this official notice now? This cannot be cancelled by editing afterward.">Publish &amp; Start Notice Period</x-primary-button>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            @endif

            @if ($showReturnToFreeAccessWizard)
                <div class="fixed inset-0 bg-black/40 flex items-center justify-center z-50 p-4">
                    <div class="bg-white rounded-lg shadow-lg max-w-2xl w-full p-6 space-y-4 max-h-[90vh] overflow-y-auto">
                        <div class="flex items-center justify-between">
                            <h3 class="text-sm font-semibold text-charcoal">Return to Free Access — Step {{ $returnWizardStep }} of 2</h3>
                            <button wire:click="cancelReturnToFreeAccessWizard" class="text-brand-slate hover:text-charcoal">&times;</button>
                        </div>

                        @if ($returnWizardStep === 1)
                            <div class="space-y-3">
                                <div class="rounded-md bg-danger/10 border border-danger/30 text-charcoal text-xs p-3 space-y-1">
                                    <p class="font-semibold">This immediately:</p>
                                    <ul class="list-disc pl-4 space-y-0.5">
                                        <li>Lifts every subscription-based feature restriction for every landlord.</li>
                                        <li>Stops requiring any new subscription payment or renewal.</li>
                                        <li>Does not touch existing payment records, receipts, or SMS wallet balances — SMS usage charges keep applying as normal.</li>
                                    </ul>
                                </div>

                                @if ($pendingAdvancePayments->isNotEmpty())
                                    <div class="rounded-md bg-warning/10 border border-warning/30 text-charcoal text-xs p-3 space-y-1">
                                        <p class="font-semibold">Review before proceeding — {{ $pendingAdvancePayments->count() }} unresolved advance-paid subscription(s):</p>
                                        <ul class="list-disc pl-4 space-y-0.5">
                                            @foreach ($pendingAdvancePayments as $advance)
                                                <li>{{ $advance->user->name }} — {{ $advance->plan->name }}, period starts {{ $advance->period_start->format('d M Y') }}.</li>
                                            @endforeach
                                        </ul>
                                        <p>No refund, credit, or compensation is applied automatically — these are flagged for your manual review only.</p>
                                    </div>
                                @endif

                                <div>
                                    <x-input-label for="returnAnnouncementTitle" value="Announcement Title" />
                                    <x-text-input id="returnAnnouncementTitle" type="text" wire:model="returnAnnouncementTitle" class="mt-1 block w-full" />
                                    <x-input-error :messages="$errors->get('returnAnnouncementTitle')" class="mt-1" />
                                </div>
                                <div>
                                    <x-input-label for="returnAnnouncementBody" value="Announcement Message" />
                                    <textarea id="returnAnnouncementBody" wire:model="returnAnnouncementBody" rows="8" class="mt-1 block w-full rounded-md border-brand-border text-sm"></textarea>
                                    <x-input-error :messages="$errors->get('returnAnnouncementBody')" class="mt-1" />
                                </div>
                                <p class="text-xs text-brand-slate">Delivered to all {{ $wizardRecipientCount }} landlord(s) via in-app and email.</p>
                            </div>
                        @elseif ($returnWizardStep === 2)
                            <div class="space-y-3">
                                <p class="text-xs text-brand-slate">Preview — exactly what will be published and sent:</p>
                                <div class="border border-brand-border rounded-md p-4">
                                    <p class="font-semibold text-charcoal">{{ $returnAnnouncementTitle }}</p>
                                    <div class="text-sm text-charcoal mt-1">{!! $returnAnnouncementBody !!}</div>
                                </div>
                                <p class="text-xs text-brand-slate">
                                    Access is restored the moment you confirm below, regardless of how the announcement delivery goes — a delivery failure never delays or blocks it, and failed deliveries can be retried from Communication Centre afterward.
                                </p>
                            </div>
                        @endif

                        <div class="flex justify-between pt-2 border-t border-brand-border">
                            <button wire:click="cancelReturnToFreeAccessWizard" class="text-sm text-brand-slate hover:underline">Cancel</button>
                            <div class="flex gap-2">
                                @if ($returnWizardStep > 1)
                                    <button wire:click="returnWizardBack" class="text-sm text-brand-slate hover:underline">Back</button>
                                @endif
                                @if ($returnWizardStep < 2)
                                    <x-primary-button wire:click="returnWizardNext">Next</x-primary-button>
                                @else
                                    <x-primary-button wire:click="confirmReturnToFreeAccess" wire:confirm="Return to FREE_ACCESS and publish this announcement now?">Confirm &amp; Return to Free Access</x-primary-button>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            @endif

            @if ($tab === 'plans')
                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-4 max-w-xl">
                    <h3 class="text-sm font-semibold text-charcoal">{{ $editingPlanId ? 'Edit Plan' : 'New Plan' }}</h3>

                    @if (! $editingPlanId && $planTemplate === '')
                        <p class="text-xs text-brand-slate">Start from a template, or build a custom plan from scratch. Price is never prefilled — you set it below either way.</p>
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                            @foreach (\App\Livewire\Admin\Subscriptions\Index::planTemplates() as $key => $template)
                                <button type="button" wire:click="selectPlanTemplate('{{ $key }}')" class="border border-brand-border rounded-md p-3 text-left hover:border-navy hover:bg-navy-light/30">
                                    <p class="text-sm font-semibold text-charcoal">{{ $template['name'] }}</p>
                                    <p class="text-xs text-brand-slate capitalize">{{ $template['billing_period'] }}</p>
                                </button>
                            @endforeach
                            <button type="button" wire:click="selectPlanTemplate('other')" class="border border-dashed border-brand-border rounded-md p-3 text-left hover:border-navy hover:bg-navy-light/30">
                                <p class="text-sm font-semibold text-charcoal">Other / Custom</p>
                                <p class="text-xs text-brand-slate">Blank form</p>
                            </button>
                        </div>
                    @else
                    @if (! $editingPlanId)
                        <button type="button" wire:click="startPlan" class="text-xs text-teal hover:underline">&larr; Choose a different template</button>
                    @endif
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <x-input-label for="planName" value="Name" />
                            <x-text-input id="planName" type="text" wire:model="planName" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('planName')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label for="planBillingPeriod" value="Billing Period" />
                            <select id="planBillingPeriod" wire:model="planBillingPeriod" class="mt-1 block w-full rounded-md border-brand-border text-sm">
                                <option value="monthly">Monthly</option>
                                <option value="quarterly">Quarterly</option>
                                <option value="annual">Annual</option>
                            </select>
                        </div>
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <x-input-label for="planPrice" value="Price (KES)" />
                            <x-text-input id="planPrice" type="number" step="0.01" wire:model="planPrice" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('planPrice')" class="mt-1" />
                        </div>
                        <label class="flex items-center gap-2 pt-6 text-sm"><input type="checkbox" wire:model="planIsActive" class="rounded border-brand-border"> Active (selectable by landlords)</label>
                    </div>
                    <div>
                        <x-input-label for="planDescription" value="Description (optional)" />
                        <textarea id="planDescription" wire:model="planDescription" rows="2" class="mt-1 block w-full rounded-md border-brand-border text-sm"></textarea>
                    </div>
                    <div class="flex gap-2">
                        <x-primary-button wire:click="savePlan">Save Plan</x-primary-button>
                        @if ($editingPlanId)
                            <button wire:click="startPlan" type="button" class="text-sm text-brand-slate hover:underline">Cancel</button>
                        @endif
                    </div>
                    @endif
                </div>

                <div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden mt-4">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50 text-brand-slate">
                            <tr>
                                <th class="text-left px-5 py-2 font-medium">Name</th>
                                <th class="text-left px-5 py-2 font-medium">Billing</th>
                                <th class="text-left px-5 py-2 font-medium">Price</th>
                                <th class="text-left px-5 py-2 font-medium">Status</th>
                                <th class="text-right px-5 py-2 font-medium">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-brand-border">
                            @foreach ($plans as $plan)
                                <tr>
                                    <td class="px-5 py-3">{{ $plan->name }}</td>
                                    <td class="px-5 py-3 capitalize">{{ $plan->billing_period }}</td>
                                    <td class="px-5 py-3">KSh {{ number_format($plan->price, 2) }}</td>
                                    <td class="px-5 py-3"><x-status-badge :status="$plan->is_active ? 'active' : 'inactive'" /></td>
                                    <td class="px-5 py-3 text-right"><button wire:click="editPlan({{ $plan->id }})" class="text-teal hover:underline">Edit</button></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($tab === 'payments')
                <div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50 text-brand-slate">
                            <tr>
                                <th class="text-left px-5 py-2 font-medium">Landlord</th>
                                <th class="text-left px-5 py-2 font-medium">Plan</th>
                                <th class="text-left px-5 py-2 font-medium">Amount</th>
                                <th class="text-left px-5 py-2 font-medium">M-Pesa Code</th>
                                <th class="text-left px-5 py-2 font-medium">Submitted</th>
                                <th class="text-right px-5 py-2 font-medium">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-brand-border">
                            @forelse ($pendingPayments as $payment)
                                <tr>
                                    <td class="px-5 py-3">{{ $payment->user->name }}</td>
                                    <td class="px-5 py-3">{{ $payment->plan->name }}</td>
                                    <td class="px-5 py-3">KSh {{ number_format($payment->amount, 2) }}</td>
                                    <td class="px-5 py-3 font-mono">{{ $payment->mpesa_receipt }}</td>
                                    <td class="px-5 py-3 text-xs text-brand-slate">{{ $payment->submitted_at?->format('d M Y H:i') }}</td>
                                    <td class="px-5 py-3 text-right space-x-2">
                                        <button wire:click="verifyPayment({{ $payment->id }})" wire:confirm="Verify this payment and activate/renew the subscription?" class="text-success hover:underline">Verify</button>
                                        <button wire:click="startReject({{ $payment->id }})" class="text-danger hover:underline">Reject</button>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="6" class="px-5 py-6 text-center text-brand-slate">No payments awaiting verification.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $pendingPayments->links() }}

                @if ($rejectingPaymentId)
                    <div class="bg-white shadow-sm rounded-lg border border-danger/30 p-4 max-w-md space-y-2">
                        <x-input-label for="rejectionReason" value="Reason for rejection" />
                        <x-text-input id="rejectionReason" type="text" wire:model="rejectionReason" class="mt-1 block w-full" />
                        <x-input-error :messages="$errors->get('rejectionReason')" class="mt-1" />
                        <div class="flex gap-2">
                            <button wire:click="confirmReject" class="text-sm font-semibold text-danger hover:underline">Confirm Reject</button>
                            <button wire:click="$set('rejectingPaymentId', null)" class="text-sm text-brand-slate hover:underline">Cancel</button>
                        </div>
                    </div>
                @endif

                <div class="bg-white shadow-sm rounded-lg border border-brand-border overflow-hidden mt-4">
                    <div class="px-5 py-3 border-b border-brand-border">
                        <h3 class="text-sm font-semibold text-charcoal">Recently Verified</h3>
                    </div>
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50 text-brand-slate">
                            <tr>
                                <th class="text-left px-5 py-2 font-medium">Landlord</th>
                                <th class="text-left px-5 py-2 font-medium">Plan</th>
                                <th class="text-left px-5 py-2 font-medium">Amount</th>
                                <th class="text-left px-5 py-2 font-medium">M-Pesa Code</th>
                                <th class="text-left px-5 py-2 font-medium">Verified</th>
                                <th class="text-left px-5 py-2 font-medium">How</th>
                                <th class="text-right px-5 py-2 font-medium">Receipt</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-brand-border">
                            @forelse ($recentlyVerifiedPayments as $payment)
                                <tr>
                                    <td class="px-5 py-3">{{ $payment->user->name }}</td>
                                    <td class="px-5 py-3">{{ $payment->plan->name }}</td>
                                    <td class="px-5 py-3">KSh {{ number_format($payment->amount, 2) }}</td>
                                    <td class="px-5 py-3 font-mono">{{ $payment->mpesa_receipt }}</td>
                                    <td class="px-5 py-3 text-xs text-brand-slate">{{ $payment->verified_at?->format('d M Y H:i') }}</td>
                                    <td class="px-5 py-3">
                                        @if ($payment->verifiedAutomatically())
                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-teal/10 text-teal">Verified automatically via M-Pesa</span>
                                        @else
                                            <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-navy-light text-navy">Verified by {{ $payment->verifiedBy?->name ?? 'admin' }}</span>
                                        @endif
                                    </td>
                                    <td class="px-5 py-3 text-right">
                                        <button wire:click="downloadReceipt({{ $payment->id }})" class="text-teal hover:underline">Download</button>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="px-5 py-6 text-center text-brand-slate">No verified payments yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($tab === 'restrictions')
                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-3 max-w-xl">
                    <h3 class="text-sm font-semibold text-charcoal">Which features are restricted when a landlord has no active entitlement</h3>
                    <p class="text-xs text-brand-slate">These restrictions only apply while the platform is in ENFORCED mode and the landlord has no active entitlement. Essential account access, historical records, existing receipts, essential exports, announcements, subscription renewal and support are never restricted. Legitimate financial transactions already received or initiated will continue to be processed to preserve financial integrity.</p>
                    @foreach ($restrictableFeatures as $key => $label)
                        <label class="flex items-center gap-2 text-sm">
                            <input type="checkbox" wire:model="activeRestrictions" value="{{ $key }}" class="rounded border-brand-border">
                            {{ $label }}
                        </label>
                    @endforeach
                    <x-primary-button wire:click="saveRestrictions">Save Restrictions</x-primary-button>
                </div>
            @endif

            @if ($tab === 'configuration')
                <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-3 max-w-xl">
                    <h3 class="text-sm font-semibold text-charcoal">Payment Gateway (shared with SMS wallet top-ups)</h3>
                    <p class="text-xs text-brand-slate">
                        Subscriptions settle into Kats' one shared M-Pesa gateway — the same one SMS top-ups use. Shortcode, passkey and
                        callback configuration are managed in one place, not here.
                    </p>
                    <div class="rounded-md bg-gray-50 border border-brand-border p-3 text-sm space-y-1">
                        <p>Gateway: <span class="font-semibold">{{ $gatewayEnabled ? 'Enabled' : 'Disabled' }}</span></p>
                        <p>{{ ucfirst($gatewayShortcodeType) }} Number: <span class="font-mono font-semibold">{{ $gatewayShortcode ?? 'Not configured' }}</span></p>
                        <p>Readiness: <span class="font-semibold">{{ $gatewayReadiness['label'] }}</span></p>
                    </div>
                    <a href="{{ route('admin.settings.index', ['tab' => 'payments']) }}" class="text-sm text-teal hover:underline">Manage gateway configuration →</a>

                    <div class="border-t border-brand-border pt-4 space-y-2">
                        <h3 class="text-sm font-semibold text-charcoal">Payment Acceptance</h3>
                        <label class="flex items-center gap-2 text-sm">
                            <input type="checkbox" wire:model="paymentsEnabled" class="rounded border-brand-border">
                            Accept subscription payments (required/renewal payments while ENFORCED)
                        </label>
                        <label class="flex items-center gap-2 text-sm">
                            <input type="checkbox" wire:model="advancePaymentsEnabled" class="rounded border-brand-border">
                            Accept advance payments during the notice period (paid period is scheduled to start on the enforcement date, never consuming the free-access period)
                        </label>
                        <x-primary-button wire:click="savePaymentToggles">Save Payment Acceptance</x-primary-button>
                    </div>

                    <div class="border-t border-brand-border pt-4 grid grid-cols-2 gap-4">
                        <div>
                            <x-input-label for="graceDays" value="Grace Period (days)" />
                            <x-text-input id="graceDays" type="number" wire:model="graceDays" class="mt-1 block w-full" />
                            <x-input-error :messages="$errors->get('graceDays')" class="mt-1" />
                        </div>
                        <div>
                            <x-input-label for="reminderDaysBefore" value="Enforcement Reminder Days (comma-separated)" />
                            <x-text-input id="reminderDaysBefore" type="text" wire:model="reminderDaysBefore" class="mt-1 block w-full" placeholder="e.g. 30,14,7,1" />
                        </div>
                    </div>

                    <x-primary-button wire:click="saveConfiguration">Save Configuration</x-primary-button>
                </div>

                @if ($pendingAdvancePayments->isNotEmpty())
                    <div class="bg-white shadow-sm rounded-lg border border-brand-border p-6 space-y-3 max-w-xl">
                        <h3 class="text-sm font-semibold text-charcoal">Advance Payments Not Yet Started</h3>
                        <p class="text-xs text-brand-slate">Verified, paid in advance, scheduled to begin on a future date. Never auto-consumed or auto-refunded — review if enforcement is postponed or cancelled.</p>
                        <ul class="text-sm divide-y divide-brand-border">
                            @foreach ($pendingAdvancePayments as $advance)
                                <li class="py-2 flex justify-between">
                                    <span>{{ $advance->user->name }} — {{ $advance->plan->name }} (KSh {{ number_format($advance->amount, 2) }})</span>
                                    <span class="text-brand-slate">starts {{ $advance->period_start->format('d M Y') }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($activationHeldPayments->isNotEmpty())
                    <div class="bg-white shadow-sm rounded-lg border border-amber-300 p-6 space-y-3 max-w-xl">
                        <h3 class="text-sm font-semibold text-charcoal">Activation Held Payments</h3>
                        <p class="text-xs text-brand-slate">Genuinely confirmed and verified — the payment itself is not in question — but not yet applied to the subscription. Nothing here was rejected or lost; retry once the condition below has cleared.</p>
                        <ul class="text-sm divide-y divide-brand-border">
                            @foreach ($activationHeldPayments as $held)
                                <li class="py-2 flex items-center justify-between gap-3">
                                    <span>
                                        {{ $held->user->name }} — {{ $held->plan->name }} (KSh {{ number_format($held->amount, 2) }})
                                        <span class="block text-xs text-amber-700">{{ $held->activation_hold_reason === 'quotation_expired' ? 'Quotation expired before activation' : 'Portfolio no longer fits the quoted plan' }}</span>
                                    </span>
                                    <button type="button" wire:click="retryActivation({{ $held->id }})" wire:confirm="Retry activating this payment now?" class="shrink-0 text-xs font-medium text-teal hover:underline">Retry</button>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            @endif
        </div>
    </div>
