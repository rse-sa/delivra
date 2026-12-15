# Digest emails

A digest puts many notifications in one email. The bell still updates at once, and the email waits until the next hour, day or week.

## Setup

Publish and run the migration:

```bash
php artisan vendor:publish --tag=delivra-digest-migrations
php artisan migrate
```

Schedule the command. Delivra schedules nothing itself, and without it no digest leaves the app:

```php
// routes/console.php
Schedule::command('delivra:digest-send')->everyFiveMinutes()->withoutOverlapping();
```

A digest goes out on the first run after its time. Hourly is enough for an app with daily and weekly digests only. Use hourly in an app that runs each scheduled command once per tenant, because every run costs one job per tenant.

Set the timing in `config/delivra.php`:

```php
'digest' => [
    'categories' => [
        'expiry'   => ['label' => 'notifications.categories.expiry', 'frequency' => 'weekly'],
        'comments' => ['label' => 'notifications.categories.comments', 'frequency' => 15],
        'billing'  => ['label' => 'notifications.categories.billing', 'frequency' => 'now'],
    ],
],
```

An app that published its config before this feature adds the `digest` entry by hand. Settings you leave out use their defaults.

## Sending

List `digest` in `via()` in place of `mail`, and return the line from `toDigest()`:

```php
use RSE\Delivra\Digest\Messages\DigestMessage;

class DocumentExpiring extends Notification
{
    public function __construct(public Document $document) {}

    public function via(object $notifiable): array
    {
        return ['digest', 'in_app'];
    }

    public function toDigest(User $user): ?DigestMessage
    {
        return DigestMessage::make('notifications.expiring.title', ['document' => $this->document->title])
            ->body('notifications.expiring.body', ['date' => InApp::date($this->document->expires_at)])
            ->category('expiry')
            ->subject($this->document)
            ->route('documents.show', ['document' => $this->document])
            ->replaces();
    }

    // the normal email, used when the timing is "now"
    public function toMail(User $user): MailMessage
    {
        // ...
    }
}
```

Do not list `digest` and `mail` together. The user would get the same news twice.

A class with a bell message can reuse it:

```php
public function toDigest(User $user): ?DigestMessage
{
    return DigestMessage::fromInApp($this->toInApp($user))->category('expiry');
}
```

`toDigest()` returning `null` stores nothing. Keep the method free of side effects, because a notification log can call it again for its text.

| Method | Use |
| --- | --- |
| `make($title, $params)`, `title()` | Required. A translation key with params, or a value such as `InApp::text()`. |
| `body($text, $params)` | Optional second line. |
| `category($category)` | Picks the timing and the heading. String or backed enum. |
| `url()`, `route()` | Where the line links to. |
| `subject($model)` | The model it is about. The line is dropped when the model is deleted before the email goes out. |
| `replaces()` | Takes the place of the waiting line with the same receiver, class, category and subject. Needs a subject. The new line keeps the old send time. |
| `data($array)` | Extra values for your own email view. |
| `fromInApp($message)` | Copies title, body, category, link, subject, `replaces()` and data from an `InAppMessage`. |

Text follows the same rules as the bell: it is stored as keys and rendered in the reader's language and timezone. See [Values that render when read](in-app.md#values-that-render-when-read).

To store a line without a notification class:

```php
Digest::hold($user, DigestMessage::make('notifications.welcome.title')->category('news'));
```

## Timing

| Frequency | When the line is sent |
| --- | --- |
| `now` | At once, as the normal email from `toMail()`. Without `toMail()`, on the next run. |
| `hourly` | At the next full hour. |
| `daily` | At the next `time`, 08:00 by default. |
| `weekly` | On the next `weekday` at `time`, Sunday by default. |
| a number | That many minutes after the first waiting line of the same category. |
| `off` | Never. For the hook below. |

A category without its own frequency uses `digest.frequency`, which is `daily`. An unknown frequency throws `DigestConfigurationException`.

A number gives "email only if unread". With `15`, the user has 15 minutes to read the bell entry, and then gets one email with what is still unread.

Times use the receiver's timezone from `InApp::timezoneUsing()`, or the app timezone.

### Each user's own choice

```php
// AppServiceProvider::boot()
Digest::frequencyUsing(fn (object $user, ?string $category) => $user->digestChoice($category));
```

`null` from the hook means "use the config". The hook is asked when the line is stored. It is asked again before the email goes out, and lines that are now `off` are deleted.

Connect your email switches here. A mute that checks for the channel `mail` does not see `digest`. With `rse-sa/api-kit`:

```php
Digest::frequencyUsing(fn (object $user, ?string $category) => $category === null
    || app(NotificationPreferences::class)->allows($user, $category, 'email') ? null : 'off');
```

An app that turned on notification preferences in `renewablesys/lm-support` needs no hook. That package registers one with each user's timing. See its `docs/notification-preferences.md`.

## The email

One email has every due line of the receiver, grouped by category and newest first. Lines without a labelled category go under "Other". Its language is the receiver's `preferredLocale()` (`HasLocalePreference`), then the app locale.

These lines are left out:

- lines the user read or archived in the bell. This needs the `HasInAppNotifications` trait on the receiver. Set `skip_read` to `false` to keep them.
- lines whose subject was deleted or soft-deleted.
- lines of a category that is now `off`.
- every line of a receiver that was deleted or has no email address.

The app log gets one entry per run with the number of deleted lines and the reasons.

When the subject still exists but the line is out of date, delete it yourself:

```php
DigestItem::query()->forSubject($task)->delete();
```

The email starts from Laravel's `MailMessage` and uses your app's notification email template. To start from your own class, for a theme or a logo:

```php
Digest::mailUsing(fn (object $user) => (new ExtendedMailMessage)->embedInlineLogo());
```

| Option | Default | Use |
| --- | --- | --- |
| `max_items` | `50` | Lines shown in one email. The rest is counted and deleted. |
| `color` | `#1D4ED8` | Color of the titles that link somewhere. Use your brand color. |
| `inbox_route` | `null` | Route name of your notifications page. Adds a "View all" button. |
| `notification` | `DigestNotification::class` | Extend it and set your class here, for example to change the subject or add a channel. |

Publish the list and the plain-text part with `--tag=delivra-digest-views`.

## When sending fails

- A failed email waits `retry_minutes` (10) and is tried again. Other receivers still get theirs. After 5 errors in a row from the mail server the run stops, and the next run continues.
- After `give_up_after_hours` (24) the lines are deleted and `DigestFailed` fires with the receiver, the lines and the exception.
- The error is reported on the first failure and when Delivra gives up.
- If the process dies after the mail server accepted the email, that receiver gets the digest twice.
- If lines wait for more than a day because the command is not scheduled, Delivra reports `DigestNotRunningException`, at most once a day.

Receivers that are not models, such as `Notification::route('mail', ...)`, get the normal email at once.

## Notification events

The channel fires `DelivraMessageSending` with the channel `digest` before it stores a line. A listener that returns `false` cancels it. `DelivraMessageSent` does not fire, because nothing was sent yet. The digest email itself goes through Laravel's `mail` channel with the usual events.

## Testing

```php
$fake = Digest::fake();

$user->notify(new DocumentExpiring($document));

$fake->assertHeldFor($user, fn (DigestMessage $line) => $line->getCategory() === 'expiry');
$fake->assertNotHeldFor($manager);
$fake->assertHeldCount(1);
Digest::fake()->assertNothingHeld();
```

The fake writes nothing to the database. Hooks stay in place. A line with the timing `now` still goes to `mail`.
