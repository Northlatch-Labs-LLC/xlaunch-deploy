<?php

use App\Jobs\StripeProcessJob;
use App\Models\ProcessedStripeEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

const STRIPE_WEBHOOK_SECRET = 'whsec_test_secret';

function signedStripeRequest(string $payload, string $secret): array
{
    $timestamp = time();
    $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
    $sigHeader = "t={$timestamp},v1={$signature}";

    return [$payload, ['Stripe-Signature' => $sigHeader]];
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

    // Send the exact raw body the signature covers (postJson would re-encode it).
    $response = $this->call(
        'POST',
        '/payments/stripe/events',
        [],
        [],
        [],
        $this->transformHeadersToServerVars($headers),
        $body
    );

    expect($response->status())->toBe(200);
    Queue::assertPushed(StripeProcessJob::class, 1);
});

it('suppresses a replayed validly signed webhook', function () {
    $payload = json_encode([
        'id' => 'evt_test_replay',
        'type' => 'invoice.paid',
        'data' => ['object' => ['id' => 'in_123']],
    ]);

    [$body, $headers] = signedStripeRequest($payload, STRIPE_WEBHOOK_SECRET);

    $send = fn () => $this->call(
        'POST',
        '/payments/stripe/events',
        [],
        [],
        [],
        $this->transformHeadersToServerVars($headers),
        $body
    );

    expect($send()->status())->toBe(200);
    expect($send()->status())->toBe(200); // Replay: still 200, but not dispatched again.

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

it('does not mark an event processed when its branch throws', function () {
    // 'customer.subscription.deleted' with no matching team throws inside the branch.
    $job = new StripeProcessJob([
        'id' => 'evt_throws',
        'type' => 'customer.subscription.deleted',
        'data' => ['object' => ['id' => 'sub_missing']],
    ]);

    try {
        $job->handle();
        $this->fail('Expected the unhandled-branch exception');
    } catch (\RuntimeException $e) {
        // expected
    }

    // No ledger row: a retry (or a redelivery after the cache gate expired) will
    // re-run the branch instead of being skipped as already-processed.
    expect(ProcessedStripeEvent::where('event_id', 'evt_throws')->count())->toBe(0);
});
