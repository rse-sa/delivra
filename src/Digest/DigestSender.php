<?php

namespace RSE\Delivra\Digest;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RSE\Delivra\Digest\Events\DigestFailed;
use RSE\Delivra\Digest\Models\DigestItem;
use RSE\Delivra\Digest\Notifications\DigestNotification;
use RSE\Delivra\InApp\Concerns\HasInAppNotifications;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Sends one email per receiver with every due line.
 * Lines are deleted after the email is accepted: a crash in between sends it twice, the other order would lose it.
 */
class DigestSender
{
    // the mail server is down, the next run tries again
    public const MAX_FAILURES_IN_A_ROW = 5;

    protected int $sent = 0;

    protected int $failed = 0;

    /** @var array<string, int> reason => lines */
    protected array $dropped = [];

    public function __construct(
        protected DigestManager $digest,
        protected ChannelManager $channels,
    ) {}

    /**
     * @return array{sent: int, failed: int}
     */
    public function send(): array
    {
        $this->sent    = $this->failed = 0;
        $this->dropped = [];
        $mailFailures  = 0;

        foreach ($this->receivers() as $receiver) {
            $claim = $this->claim($receiver->notifiable_type, $receiver->notifiable_id);

            if ($claim === null) {
                continue;
            }

            $exception = $this->process($claim, $receiver->notifiable_type, $receiver->notifiable_id);

            // only the mail server's own errors: a line that cannot be rendered says nothing about the next receiver
            $mailFailures = $exception instanceof TransportExceptionInterface ? $mailFailures + 1 : 0;

            if ($mailFailures >= static::MAX_FAILURES_IN_A_ROW) {
                break;
            }
        }

        if ($this->dropped !== []) {
            Log::info('Delivra deleted digest lines without sending them.', $this->dropped);
        }

        return ['sent' => $this->sent, 'failed' => $this->failed];
    }

    /**
     * Returns what went wrong, or null.
     */
    protected function process(string $claim, string $type, string $id): ?Throwable
    {
        $lines    = $this->claimed($claim)->latest()->orderByDesc('id')->get();
        $receiver = null;

        try {
            $receiver = $this->findReceiver($type, $id);

            if ($receiver === null) {
                $this->drop('receiver deleted', $lines->count());
            } elseif (($wanted = $this->wanted($receiver, $lines))->isNotEmpty()) {
                $this->sendTo($receiver, $this->notification($wanted));
            }
        } catch (Throwable $exception) {
            $this->failed++;
            $this->retryLater($claim, $lines, $receiver, $exception);

            return $exception;
        }

        $this->claimed($claim)->delete();

        return null;
    }

    protected function sendTo(Model $receiver, DigestNotification $notification): void
    {
        // Laravel skips a missing address without a word, and the lines are deleted after this
        if ($notification->via($receiver) === ['mail'] && blank($receiver->routeNotificationFor('mail', $notification))) {
            $this->drop('no email address', $notification->items->count());

            return;
        }

        $this->channels->sendNow([$receiver], $notification);
        $this->sent++;
    }

    /**
     * Receivers that failed before come last, so a few bad addresses cannot end every run early.
     *
     * @return \Illuminate\Support\Collection<int, object{notifiable_type: string, notifiable_id: string}>
     */
    protected function receivers(): \Illuminate\Support\Collection
    {
        return $this->query()->due()->unclaimed()->toBase()
            ->select(['notifiable_type', 'notifiable_id'])
            ->selectRaw('max(failing_since) as failed_at')
            ->groupBy('notifiable_type', 'notifiable_id')
            ->get()
            ->sortBy(fn (object $receiver) => (string) $receiver->failed_at);
    }

    /**
     * One UPDATE takes the lines, so two servers never hold the same one.
     */
    protected function claim(string $type, string $id): ?string
    {
        $claim = (string) Str::ulid();

        $count = $this->query()
            ->where('notifiable_type', $type)
            ->where('notifiable_id', $id)
            ->due()
            ->unclaimed()
            ->update(['claim_id' => $claim, 'claimed_at' => now()]);

        return $count > 0 ? $claim : null;
    }

    /**
     * No global scopes: one that follows the signed-in user would hide everybody in a command.
     */
    protected function findReceiver(string $type, string $id): ?Model
    {
        $class = Relation::getMorphedModel($type) ?? $type;

        return $this->existing(new $class)->whereKey($id)->first();
    }

    protected function existing(Model $model): Builder
    {
        $query = $model->newQueryWithoutScopes();

        return method_exists($model, 'getQualifiedDeletedAtColumn')
            ? $query->whereNull($model->getQualifiedDeletedAtColumn())
            : $query;
    }

    /**
     * @param  Collection<int, DigestItem>  $lines
     * @return Collection<int, DigestItem>
     */
    protected function wanted(Model $receiver, Collection $lines): Collection
    {
        foreach ([
            'turned off'      => fn (Collection $lines) => $this->withoutTurnedOff($receiver, $lines),
            'already read'    => fn (Collection $lines) => $this->withoutRead($receiver, $lines),
            'subject deleted' => fn (Collection $lines) => $this->withoutDeletedSubjects($lines),
        ] as $reason => $filter) {
            $kept = $filter($lines);
            $this->drop($reason, $lines->count() - $kept->count());
            $lines = $kept;
        }

        return $lines->values();
    }

    /**
     * The user can turn a category off while its lines wait.
     */
    protected function withoutTurnedOff(Model $receiver, Collection $lines): Collection
    {
        $off = $lines->pluck('category')->unique()
            ->filter(fn (?string $category) => $this->digest->frequencyFor($receiver, $category) === 'off')
            ->all();

        return $lines->reject(fn (DigestItem $line) => in_array($line->category, $off, true));
    }

    /**
     * Only receivers with the bell trait have rows to look at. Other apps may not have the table.
     */
    protected function withoutRead(Model $receiver, Collection $lines): Collection
    {
        if (! config('delivra.digest.skip_read', true) || ! in_array(HasInAppNotifications::class, class_uses_recursive($receiver), true)) {
            return $lines;
        }

        $read = $receiver->inAppNotifications()
            ->reorder()
            ->whereIn('notification_id', $lines->pluck('notification_id')->filter()->all())
            ->where(fn (Builder $query) => $query->whereNotNull('read_at')->orWhereNotNull('archived_at'))
            ->pluck('notification_id')
            ->all();

        return $lines->reject(fn (DigestItem $line) => in_array($line->notification_id, $read, true));
    }

    protected function withoutDeletedSubjects(Collection $lines): Collection
    {
        $existing = $lines->whereNotNull('subject_type')
            ->groupBy('subject_type')
            ->map(function (Collection $lines, string $type) {
                $class = Relation::getMorphedModel($type) ?? $type;

                // a renamed class says nothing about the record, keep the line
                if (! class_exists($class)) {
                    return null;
                }

                $model = new $class;

                return $this->existing($model)
                    ->whereKey($lines->pluck('subject_id')->unique()->all())
                    ->pluck($model->getQualifiedKeyName())
                    ->map(fn ($key) => (string) $key)
                    ->all();
            });

        return $lines->filter(fn (DigestItem $line) => $line->subject_type === null
            || $existing[$line->subject_type] === null
            || in_array($line->subject_id, $existing[$line->subject_type], true));
    }

    protected function notification(Collection $lines): DigestNotification
    {
        $class = config('delivra.digest.notification') ?: DigestNotification::class;

        return new $class($lines);
    }

    /**
     * Free the lines for a later run. Lines that failed for too long are deleted, newer ones in the same email stay.
     *
     * @param  Collection<int, DigestItem>  $lines
     */
    protected function retryLater(string $claim, Collection $lines, ?Model $receiver, Throwable $exception): void
    {
        $giveUpAt = now()->subHours((int) config('delivra.digest.give_up_after_hours', 24));
        $tooOld   = $lines->filter(fn (DigestItem $line) => $line->failing_since?->lte($giveUpAt));

        // not on every retry, a mail server that is down for hours would fill the log
        if ($tooOld->isNotEmpty() || $lines->every(fn (DigestItem $line) => $line->failing_since === null)) {
            report($exception);
        }

        $this->claimed($claim)->whereNull('failing_since')->update(['failing_since' => now()]);
        $this->claimed($claim)->whereKey($tooOld->modelKeys())->delete();
        $this->claimed($claim)->update([
            'claim_id'   => null,
            'claimed_at' => null,
            'send_at'    => now()->addMinutes((int) config('delivra.digest.retry_minutes', 10)),
        ]);

        if ($tooOld->isNotEmpty()) {
            $this->drop('gave up', $tooOld->count());

            event(new DigestFailed($receiver, $tooOld->values(), $exception));
        }
    }

    protected function claimed(string $claim): Builder
    {
        return $this->query()->where('claim_id', $claim);
    }

    protected function query(): Builder
    {
        return $this->digest->model()::query();
    }

    protected function drop(string $reason, int $count): void
    {
        if ($count > 0) {
            $this->dropped[$reason] = ($this->dropped[$reason] ?? 0) + $count;
        }
    }
}
