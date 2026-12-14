<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StripeWebhookEvent extends Model
{
    public const PENDING = 'pending';

    public const PROCESSED = 'processed';

    public const IGNORED = 'ignored';

    public const STALE = 'stale';

    public const FAILED = 'failed';

    protected $fillable = [
        'stripe_event_id',
        'type',
        'payload',
        'status',
        'attempts',
        'error',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }

    /** True once the event has reached a final outcome and must not run again. */
    public function isFinished(): bool
    {
        return in_array($this->status, [self::PROCESSED, self::IGNORED, self::STALE], true);
    }
}
