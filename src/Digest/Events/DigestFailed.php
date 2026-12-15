<?php

namespace RSE\Delivra\Digest\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use RSE\Delivra\Digest\Models\DigestItem;
use Throwable;

/**
 * The email kept failing until delivra.digest.give_up_after_hours. The lines are deleted already.
 */
class DigestFailed
{
    /**
     * @param  Collection<int, DigestItem>  $items
     */
    public function __construct(
        public readonly ?Model $notifiable,
        public readonly Collection $items,
        public readonly Throwable $exception,
    ) {}
}
