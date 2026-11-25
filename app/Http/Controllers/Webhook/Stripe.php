<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Jobs\StripeProcessJob;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;

class Stripe extends Controller
{
    public function events(Request $request)
    {
        try {
            $webhookSecret = config('subscription.stripe_webhook_secret');
            $signature = $request->header('Stripe-Signature');
            $event = Webhook::constructEvent(
                $request->getContent(),
                $signature,
                $webhookSecret
            );

            // Security (replay protection): reject an event id we have already
            // accepted. Cache::add is the cheap first gate for replays within its
            // TTL; the durable unique-index ledger (ProcessedStripeEvent, checked
            // again inside StripeProcessJob) covers everything the cache forgets.
            $eventId = data_get($event, 'id');
            $type = data_get($event, 'type');
            if (! Cache::add('stripe:event:'.$eventId, true, now()->addHours(24))) {
                auditLog('stripe.webhook.duplicate_suppressed', [
                    'event_id' => $eventId,
                    'type' => $type,
                ]);

                return response('Webhook received. Cool cool cool cool cool.', 200);
            }

            StripeProcessJob::dispatch($event);

            return response('Webhook received. Cool cool cool cool cool.', 200);
        } catch (SignatureVerificationException $e) {
            auditLogWebhookFailure('stripe', 'invalid_signature', [
                'error' => $e->getMessage(),
            ]);

            return response($e->getMessage(), 400);
        } catch (Exception $e) {
            return response('Webhook payload rejected.', 400);
        }
    }
}
