<?php

use App\Jobs\StripeProcessJob;
use App\Models\ProcessedStripeEvent;
use App\Models\Subscription;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

const STRIPE_WEBHOOK_SECRET = 'whsec_test_secret';
const STRIPE_WEBHOOK_PATH = '/webhooks/payments/stripe/events';

function signedStripeRequest(string $payload, string $secret): array
{
    $timestamp = time();
    $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
    $sigHeader = "t={$timestamp},v1={$signature}";

    return [$payload, ['Stripe-Signature' => $sigHeader]];
}

function postSignedWebhook(string $body, array $headers)
{
    // Raw body POST: the signature covers the exact bytes, so no JSON re-encoding.
    return test()->call(
        'POST',
        STRIPE_WEBHOOK_PATH,
        [],
        [],
        [],
        test()->transformHeadersToServerVars($headers),
        $body
    );
}

beforeEach(function () {
    config([
        'cache.default' => 'array',
        'session.driver' => 'array',
        'subscription.stripe_webhook_secret' => STRIPE_WEBHOOK_SECRET,
    ]);
    Http::fake();
    Queue::fake();
});

it('accepts a validly signed webhook exactly once', function () {
    $payload = json_encode([
        'id' => 'evt_test_once',
        'type' => 'invoice.paid',
        'data' => ['object' => ['id' => 'in_123']],
    ]);

    [$body, $headers] = signedStripeRequest($payload, STRIPE_WEBHOOK_SECRET);

    // Webhooks register under the /webhooks route prefix (RouteServiceProvider).
    expect(postSignedWebhook($body, $headers)->status())->toBe(200);
    Queue::assertPushed(StripeProcessJob::class, 1);
});

it('suppresses a replayed validly signed webhook', function () {
    $payload = json_encode([
        'id' => 'evt_test_replay',
        'type' => 'invoice.paid',
        'data' => ['object' => ['id' => 'in_123']],
    ]);

    [$body, $headers] = signedStripeRequest($payload, STRIPE_WEBHOOK_SECRET);

    expect(postSignedWebhook($body, $headers)->status())->toBe(200);
    expect(postSignedWebhook($body, $headers)->status())->toBe(200); // Replay: still 200, but not dispatched again.

    Queue::assertPushed(StripeProcessJob::class, 1);
});

it('deduplicates at the durable ledger only after successful processing', function () {
    // Seed a ledger row as if this event was already processed successfully.
    ProcessedStripeEvent::create(['event_id' => 'evt_ledger', 'type' => 'invoice.paid']);

    $job = new StripeProcessJob([
        'id' => 'evt_ledger',
        'type' => 'invoice.paid',
        'data' => ['object' => []],
    ]);

    // Must return early as a no-op (not re-execute handlers, not duplicate the row).
    $job->handle();

    expect(ProcessedStripeEvent::where('event_id', 'evt_ledger')->count())->toBe(1);
});

it('marks read-only no-op branches as processed', function () {
    // payment_intent.payment_failed for an unknown customer hits 'break' (read-only).
    // It must still reach the ledger so the event is dedup-covered.
    $job = new StripeProcessJob([
        'id' => 'evt_noop',
        'type' => 'payment_intent.payment_failed',
        'data' => ['object' => ['customer' => 'cus_unknown']],
    ]);

    $job->handle();

    expect(ProcessedStripeEvent::where('event_id', 'evt_noop')->count())->toBe(1);
});

it('does not mark an event processed when its branch throws', function () {
    // A subscription whose team link is missing makes the branch throw
    // (RuntimeException: no team found), which must leave no ledger row so the
    // retry ($tries) re-runs the work instead of being skipped as a duplicate.
    $subscription = new Subscription;
    $subscription->forceFill([
        'team_id' => Team::factory()->create()->id,
        'stripe_customer_id' => 'cus_throws',
        'stripe_subscription_id' => 'sub_throws',
        'stripe_invoice_paid' => true,
    ]);
    $subscription->save();

    // Break the team link without model events/cascades: repoint team_id at a
    // nonexistent team (subscriptions.team_id has no FK constraint) and refresh.
    \Illuminate\Support\Facades\DB::table('subscriptions')
        ->where('id', $subscription->id)
        ->update(['team_id' => 999999]);
    $subscription->refresh();

    $job = new StripeProcessJob([
        'id' => 'evt_throws',
        'type' => 'customer.subscription.deleted',
        'data' => ['object' => ['customer' => 'cus_throws', 'id' => 'sub_throws']],
    ]);

    try {
        $job->handle();
        $this->fail('Expected the no-team exception');
    } catch (\RuntimeException $e) {
        expect($e->getMessage())->toContain('No team found');
    }

    expect(ProcessedStripeEvent::where('event_id', 'evt_throws')->count())->toBe(0);
});
