<?php

namespace RSE\Delivra\Digest;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RSE\Delivra\Digest\Messages\DigestMessage;
use RSE\Delivra\Digest\Models\DigestItem;
use RSE\Delivra\Events\DelivraMessageSending;
use RSE\Delivra\Exceptions\Digest\DigestConfigurationException;
use RSE\Delivra\Exceptions\Digest\DigestNotRunningException;
use RSE\Delivra\InApp\InAppManager;

/**
 * Decides when a line goes out, stores it, and holds the app's hooks.
 * Hooks are static so Digest::fake() keeps the ones a service provider set.
 */
class DigestManager
{
    public const FREQUENCIES = ['now', 'hourly', 'daily', 'weekly', 'off'];

    /** @var (callable(object, ?string): (string|int|null))|null */
    protected static $frequencyResolver = null;

    /** @var (callable(object): MailMessage)|null */
    protected static $mailResolver = null;

    public function __construct(protected array $config = []) {}

    /**
     * What the channel does with one notification. Nothing stored is [], as on every delivra channel.
     */
    public function deliver(object $notifiable, Notification $notification): DigestItem|array
    {
        // on-demand receivers cannot own a waiting line
        if (! $notifiable instanceof Model) {
            $this->passToMail($notifiable, $notification);

            return [];
        }

        $message = $notification->toDigest($notifiable);

        return $message === null ? [] : ($this->hold($notifiable, $message, $notification) ?? []);
    }

    /**
     * Store a line for the next digest. Null when nothing was stored.
     */
    public function hold(Model $notifiable, DigestMessage $message, ?Notification $notification = null): ?DigestItem
    {
        $payload   = $message->toArray();
        $recipient = $notifiable->getMorphClass() . ':' . $notifiable->getKey();

        // halt mode: a listener returning false cancels, as on every delivra channel
        if (event(new DelivraMessageSending('digest', $recipient, $message->description(), $payload, null, null, $notifiable, $notification, $message), [], true) === false) {
            return null;
        }

        $frequency = $this->frequencyFor($notifiable, $message->getCategory());

        if ($frequency === 'off') {
            return null;
        }

        if ($frequency === 'now' && $notification !== null && method_exists($notification, 'toMail')) {
            $this->passToMail($notifiable, $notification);

            return null;
        }

        $item = $this->newItem($notifiable, $message, $payload, $notification);

        $item->send_at = $this->sendAt($notifiable, $message->getCategory(), $frequency);

        return $this->store($item, $message);
    }

    /**
     * The only place that writes. The fake overrides it.
     */
    public function store(DigestItem $item, DigestMessage $message): DigestItem
    {
        $item->getConnection()->transaction(function () use ($item, $message) {
            if ($message->isReplacing()) {
                $this->replaceWaiting($item);
            }

            $item->save();
        });

        $this->reportWhenNotRunning($item);

        return $item;
    }

    /**
     * now, hourly, daily, weekly, off, or a number of minutes.
     */
    public function frequencyFor(object $notifiable, ?string $category): string|int
    {
        $frequency = (static::$frequencyResolver ? (static::$frequencyResolver)($notifiable, $category) : null)
            ?? $this->config['categories'][$category ?? '']['frequency']
            ?? $this->config['frequency']
            ?? 'daily';

        if (in_array($frequency, static::FREQUENCIES, true)) {
            return $frequency;
        }

        // .env gives strings
        $minutes = filter_var($frequency, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($minutes === false) {
            throw new DigestConfigurationException('Unknown digest frequency [' . (is_scalar($frequency) ? $frequency : gettype($frequency)) . '] for category [' . ($category ?? 'none') . '].');
        }

        return $minutes;
    }

    /**
     * Hours, days and weeks are worked out in the receiver's timezone.
     */
    public function sendAt(Model $notifiable, ?string $category, string|int $frequency): Carbon
    {
        $now = now()->setTimezone(InAppManager::resolveTimezone($notifiable));

        $sendAt = match ($frequency) {
            'now'    => $now,
            'hourly' => $now->copy()->startOfHour()->addHour(),
            'daily'  => $this->nextDaily($now),
            'weekly' => $this->nextWeekly($now),
            default  => $this->nextBurst($now, $notifiable, $category, $frequency),
        };

        // Eloquent writes the clock time as it is, so it has to be in the app timezone
        return $sendAt->copy()->setTimezone(date_default_timezone_get());
    }

    /**
     * The timing of one user and category. The hook gets ($notifiable, $category).
     * Null means "use the config", 'off' sends nothing.
     */
    public static function frequencyUsing(?callable $resolver): void
    {
        static::$frequencyResolver = $resolver;
    }

    /**
     * The MailMessage every digest starts from, for the app's theme and logo. The hook gets ($notifiable).
     */
    public static function mailUsing(?callable $resolver): void
    {
        static::$mailResolver = $resolver;
    }

    public static function newMailMessage(object $notifiable): MailMessage
    {
        return static::$mailResolver ? (static::$mailResolver)($notifiable) : new MailMessage;
    }

    public static function flushHooks(): void
    {
        static::$frequencyResolver = null;
        static::$mailResolver      = null;
    }

    public function getConfig(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? $this->config : data_get($this->config, $key, $default);
    }

    /**
     * @return class-string<DigestItem>
     */
    public function model(): string
    {
        return $this->config['model'] ?? DigestItem::class;
    }

    protected function newItem(Model $notifiable, DigestMessage $message, array $payload, ?Notification $notification): DigestItem
    {
        $class   = $this->model();
        $subject = $message->getSubject();

        /** @var DigestItem $item */
        $item = new $class;

        return $item->forceFill([
            'notifiable_type' => $notifiable->getMorphClass(),
            'notifiable_id'   => (string) $notifiable->getKey(),
            'type'            => $notification ? $notification::class : null,
            'notification_id' => $notification?->id,
            'category'        => $message->getCategory(),
            'subject_type'    => $subject?->getMorphClass(),
            'subject_id'      => $subject === null ? null : (string) $subject->getKey(),
            'payload'         => $payload,
        ]);
    }

    /**
     * The normal email. Laravel asks shouldSend() and the listeners about "mail" again.
     */
    protected function passToMail(object $notifiable, Notification $notification): void
    {
        app(ChannelManager::class)->sendNow([$notifiable], $notification, ['mail']);
    }

    /**
     * The new line keeps the earlier send time, so repeated reminders cannot postpone the email.
     */
    protected function replaceWaiting(DigestItem $item): void
    {
        $waiting = $item->newQuery()
            ->where($item->only(['notifiable_type', 'notifiable_id', 'type', 'category', 'subject_type', 'subject_id']))
            ->unclaimed()
            ->get();

        if ($waiting->isEmpty()) {
            return;
        }

        $item->send_at = $waiting->pluck('send_at')->push($item->send_at)->min();

        $waiting->each->delete();
    }

    protected function nextDaily(Carbon $now): Carbon
    {
        $time   = $this->config['time'] ?? '08:00';
        $sendAt = $now->copy()->setTimeFromTimeString($time);

        // set the time after adding the day, the clock can change that night
        return $sendAt->gt($now) ? $sendAt : $sendAt->addDay()->setTimeFromTimeString($time);
    }

    protected function nextWeekly(Carbon $now): Carbon
    {
        $time    = $this->config['time'] ?? '08:00';
        $weekday = ucfirst(strtolower($this->config['weekday'] ?? 'sunday'));
        $sendAt  = $now->copy()->setTimeFromTimeString($time);

        return $now->englishDayOfWeek === $weekday && $sendAt->gt($now)
            ? $sendAt
            : $now->copy()->next($weekday)->setTimeFromTimeString($time);
    }

    /**
     * Counted from the first waiting line of the category, so a burst is one email.
     */
    protected function nextBurst(Carbon $now, Model $notifiable, ?string $category, int $minutes): Carbon
    {
        $sendAt = $now->copy()->addMinutes($minutes);
        $first  = $this->firstWaiting($notifiable, $category);

        return $first?->lt($sendAt) ? $first : $sendAt;
    }

    protected function firstWaiting(Model $notifiable, ?string $category): ?Carbon
    {
        return $this->model()::query()
            ->forNotifiable($notifiable)
            ->where('category', $category)
            ->whereNull('claimed_at')
            ->whereNull('failing_since')
            ->where('send_at', '>', now())
            ->orderBy('send_at')
            ->first()
            ?->send_at;
    }

    /**
     * Without the scheduled command the emails would wait forever, and nobody would know.
     */
    protected function reportWhenNotRunning(DigestItem $item): void
    {
        $late = $item->newQuery()
            ->where($item->only(['notifiable_type', 'notifiable_id']))
            ->where('send_at', '<', now()->subDay())
            ->exists();

        if ($late && Cache::add('delivra:digest-not-running', true, now()->addDay())) {
            report(new DigestNotRunningException('Digest emails are waiting for more than a day. Schedule the command delivra:digest-send.'));
        }
    }
}
