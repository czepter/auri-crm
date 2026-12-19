<?php

namespace App\Automation\Jobs;

use App\Automation\Actions\DeliverWorkflowEvent;
use App\Models\WorkflowEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Delivers every pending outbox event, oldest first. Queued after each
 * commit that recorded one and scheduled every minute for whatever a lost
 * job left behind. Delivery is idempotent, so two of these overlapping
 * only repeat work.
 */
class DispatchWorkflowEvents implements ShouldQueue
{
    use Queueable;

    /** Deliveries that threw before an event is left for someone to look at. */
    public const MAX_ATTEMPTS = 5;

    public function handle(DeliverWorkflowEvent $deliver): void
    {
        WorkflowEvent::query()
            ->whereNull('dispatched_at')
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->lazyById()
            ->each(function (WorkflowEvent $event) use ($deliver) {
                try {
                    $deliver($event);
                } catch (Throwable $e) {
                    report($e);
                    $event->increment('attempts');
                }
            });
    }
}
