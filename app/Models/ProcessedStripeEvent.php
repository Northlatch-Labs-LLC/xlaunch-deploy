<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Ledger of Stripe webhook events already handed to StripeProcessJob.
 *
 * One row per processed event id. The unique index on event_id is the durable
 * idempotency guarantee: a replayed or redelivered event can never execute the
 * billing handlers twice.
 */
class ProcessedStripeEvent extends Model
{
    protected $fillable = [
        'event_id',
        'type',
    ];

    public $timestamps = false;
}
