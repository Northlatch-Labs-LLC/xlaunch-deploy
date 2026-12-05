<?php

namespace App\Livewire\Concerns;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;

/**
 * Per-component subscription enforcement for write actions.
 *
 * DecideWhatToDoWithUser exempts livewire/update from the subscription
 * redirect (the page navigation itself must stay reachable), which left write
 * components mounted in modals usable by unsubscribed accounts. This trait
 * closes that gap: it reuses the exact gate from the middleware
 * (isSubscriptionActive / isSubscriptionOnGracePeriod) and answers with the
 * same UX — a redirect to the subscription page — from the component's boot
 * phase, before any write action runs.
 */
trait EnsuresActiveSubscription
{
    public function bootEnsuresActiveSubscription(): void
    {
        if (! isCloud()) {
            return;
        }

        if (isSubscriptionActive() || isSubscriptionOnGracePeriod()) {
            return;
        }

        // Thrown from boot, i.e. outside the action's own try/catch, so the
        // redirect cannot be swallowed by generic error handling. A plain HTTP
        // redirect is used (not the Livewire redirector) because this halts the
        // whole update request, exactly like the middleware does.
        throw new HttpResponseException(new RedirectResponse(route('subscription.index')));
    }
}
