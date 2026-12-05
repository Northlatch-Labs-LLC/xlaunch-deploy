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
 * closes that gap: on Livewire update requests it reuses the exact gate from
 * the middleware (isSubscriptionActive / isSubscriptionOnGracePeriod) and
 * answers with the same UX — a redirect to the subscription page — from the
 * component's boot phase, before any write action runs.
 *
 * Scoped to update requests only. The shared layout (navbar, global search)
 * embeds these write components on every page, including the profile pages
 * unsubscribed accounts are explicitly allowed to open, so gating the initial
 * server-side mount would abort whole page loads instead of just the write
 * the account attempted.
 */
trait EnsuresActiveSubscription
{
    public function bootEnsuresActiveSubscription(): void
    {
        if (! isCloud()) {
            return;
        }

        // Initial mounts render inside regular page GETs, which the middleware
        // already scopes; only the action traffic the exemption lets through
        // (livewire/update) needs this second gate.
        if (! request()->routeIs('*livewire.update')) {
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
