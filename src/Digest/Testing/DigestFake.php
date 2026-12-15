<?php

namespace RSE\Delivra\Digest\Testing;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Assert as PHPUnit;
use RSE\Delivra\Digest\DigestManager;
use RSE\Delivra\Digest\Messages\DigestMessage;
use RSE\Delivra\Digest\Models\DigestItem;

/**
 * Records digest lines instead of writing them. Needs no table.
 * A "now" line still goes to mail, as it does without the fake.
 */
class DigestFake extends DigestManager
{
    /** @var list<array{item: DigestItem, message: DigestMessage}> */
    protected array $held = [];

    public function store(DigestItem $item, DigestMessage $message): DigestItem
    {
        $this->held[] = ['item' => $item, 'message' => $message];

        return $item;
    }

    /**
     * @param  (Closure(DigestMessage, DigestItem): bool)|null  $callback
     * @return Collection<int, DigestMessage>
     */
    public function held(?Closure $callback = null): Collection
    {
        return collect($this->held)
            ->filter(fn (array $held) => $callback === null || $callback($held['message'], $held['item']))
            ->pluck('message')
            ->values();
    }

    /**
     * @param  (Closure(DigestMessage, DigestItem): bool)|null  $callback
     */
    public function assertHeld(?Closure $callback = null): static
    {
        PHPUnit::assertTrue($this->held($callback)->isNotEmpty(), 'The expected digest line was not stored.');

        return $this;
    }

    /**
     * @param  (Closure(DigestMessage, DigestItem): bool)|null  $callback
     */
    public function assertHeldFor(Model $notifiable, ?Closure $callback = null): static
    {
        PHPUnit::assertTrue(
            $this->heldFor($notifiable, $callback)->isNotEmpty(),
            'No matching digest line was stored for [' . $notifiable->getMorphClass() . ':' . $notifiable->getKey() . '].'
        );

        return $this;
    }

    /**
     * @param  (Closure(DigestMessage, DigestItem): bool)|null  $callback
     */
    public function assertNotHeldFor(Model $notifiable, ?Closure $callback = null): static
    {
        PHPUnit::assertTrue(
            $this->heldFor($notifiable, $callback)->isEmpty(),
            'An unexpected digest line was stored for [' . $notifiable->getMorphClass() . ':' . $notifiable->getKey() . '].'
        );

        return $this;
    }

    public function assertNothingHeld(): static
    {
        PHPUnit::assertEmpty($this->held, count($this->held) . ' unexpected digest lines were stored.');

        return $this;
    }

    public function assertHeldCount(int $count): static
    {
        PHPUnit::assertCount($count, $this->held, 'Unexpected number of digest lines stored.');

        return $this;
    }

    /**
     * @return Collection<int, DigestMessage>
     */
    protected function heldFor(Model $notifiable, ?Closure $callback): Collection
    {
        return $this->held(fn (DigestMessage $message, DigestItem $item) => $item->notifiable_type === $notifiable->getMorphClass()
            && $item->notifiable_id === (string) $notifiable->getKey()
            && ($callback === null || $callback($message, $item)));
    }

    // nothing is stored, so there is no earlier line to follow
    protected function firstWaiting(Model $notifiable, ?string $category): ?Carbon
    {
        return null;
    }
}
