<?php

namespace RSE\Delivra\Digest\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use RSE\Delivra\Digest\DigestRenderer;

/**
 * A line that waits for its digest email. Deleted once the email is handed over.
 *
 * @property string $id
 * @property string $notifiable_type
 * @property string $notifiable_id
 * @property string|null $type
 * @property string|null $notification_id
 * @property string|null $category
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property array $payload
 * @property \Illuminate\Support\Carbon $send_at
 * @property string|null $claim_id
 * @property \Illuminate\Support\Carbon|null $claimed_at
 * @property \Illuminate\Support\Carbon|null $failing_since
 * @property \Illuminate\Support\Carbon $created_at
 */
class DigestItem extends Model
{
    use HasUlids;

    // a run that holds a line longer than this is dead
    public const CLAIM_MINUTES = 15;

    protected $guarded = [];

    protected $casts = [
        'payload'       => 'array',
        'send_at'       => 'datetime',
        'claimed_at'    => 'datetime',
        'failing_since' => 'datetime',
    ];

    public function getTable(): string
    {
        return config('delivra.digest.table') ?: 'notification_digest_items';
    }

    public function getConnectionName(): ?string
    {
        return config('delivra.digest.connection') ?: parent::getConnectionName();
    }

    public function notifiable(): MorphTo
    {
        return $this->morphTo();
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function scopeForNotifiable(Builder $query, Model $notifiable): void
    {
        $query->where('notifiable_type', $notifiable->getMorphClass())->where('notifiable_id', (string) $notifiable->getKey());
    }

    public function scopeForSubject(Builder $query, Model $subject): void
    {
        $query->where('subject_type', $subject->getMorphClass())->where('subject_id', (string) $subject->getKey());
    }

    public function scopeDue(Builder $query): void
    {
        $query->where('send_at', '<=', now());
    }

    /**
     * Not held by a running command, or held by one that died.
     */
    public function scopeUnclaimed(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereNull('claimed_at')
            ->orWhere('claimed_at', '<', now()->subMinutes(static::CLAIM_MINUTES)));
    }

    /**
     * @return array{title: ?string, body: ?string, url: ?string, data: array, category: ?string, created_at: \Illuminate\Support\Carbon}
     */
    public function render(?string $locale = null, ?string $timezone = null): array
    {
        return app(DigestRenderer::class)->renderLine($this, $locale, $timezone);
    }
}
