<?php

namespace RSE\Delivra\Tests\Feature\Digest;

use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use RSE\Delivra\Digest\DigestManager;
use RSE\Delivra\Digest\Messages\DigestMessage;
use RSE\Delivra\Digest\Models\DigestItem;
use RSE\Delivra\InApp\Concerns\HasInAppNotifications;
use RSE\Delivra\InApp\InAppManager;
use RSE\Delivra\InApp\Messages\InAppMessage;
use RSE\Delivra\Tests\TestCase;

abstract class DigestTestCase extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.default', 'testing');
        $app['config']->set('app.timezone', 'UTC');
        $app['config']->set('app.name', 'Acme');
        $app['config']->set('mail.default', 'array');
        $app['config']->set('mail.from', ['address' => 'app@example.com', 'name' => 'Acme']);
        $app['config']->set('delivra.digest.categories', [
            'expiry'   => ['label' => 'categories.expiry', 'frequency' => 'daily'],
            'comments' => ['label' => 'categories.comments', 'frequency' => 'hourly'],
            'reports'  => ['frequency' => 'weekly'],
            'mentions' => ['frequency' => 15],
            'billing'  => ['frequency' => 'now'],
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('timezone')->nullable();
            $table->string('locale')->nullable();
            $table->softDeletes();
        });

        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->softDeletes();
        });

        // the published stubs, so they are tested too
        foreach (['create_in_app_notifications_table', 'create_notification_digest_items_table'] as $stub) {
            $migration = require __DIR__ . "/../../../stubs/{$stub}.php.stub";
            $migration->up();
        }
    }

    protected function defineRoutes($router): void
    {
        $router->get('documents/{document}', fn () => 'document')->name('documents.show');
        $router->get('inbox', fn () => 'inbox')->name('inbox');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->flushHooks();

        // a Tuesday
        Carbon::setTestNow('2026-12-15 10:20:00');

        $this->app['translator']->addLines([
            'notifications.expiring'      => ':document expires soon',
            'notifications.expiring_body' => 'Due :date',
            'categories.expiry'           => 'Expiring documents',
            'categories.comments'         => 'Comments',
        ], 'en');

        $this->app['translator']->addLines([
            'notifications.expiring'      => 'ينتهي المستند :document قريبًا',
            'notifications.expiring_body' => 'تاريخ الانتهاء :date',
            'categories.expiry'           => 'مستندات قاربت على الانتهاء',
            'categories.comments'         => 'التعليقات',
        ], 'ar');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->flushHooks();

        parent::tearDown();
    }

    protected function flushHooks(): void
    {
        DigestManager::flushHooks();
        InAppManager::flushHooks();
    }

    protected function user(string $name = 'Sara', array $attributes = []): DigestUser
    {
        return DigestUser::query()->create($attributes + ['name' => $name, 'email' => strtolower($name) . '@example.com']);
    }

    protected function document(string $title = 'Lease'): Document
    {
        return Document::query()->create(['title' => $title]);
    }

    protected function line(string $title = 'Lease', ?string $category = 'expiry'): DigestMessage
    {
        return DigestMessage::make('notifications.expiring', ['document' => $title])->category($category);
    }

    protected function items(): Collection
    {
        return DigestItem::query()->orderBy('id')->get();
    }

    protected function sendDigests(): void
    {
        $this->artisan('delivra:digest-send')->assertSuccessful();
    }

    /**
     * @return Collection<int, \Symfony\Component\Mime\Email>
     */
    protected function mails(): Collection
    {
        return $this->app['mailer']->getSymfonyTransport()->messages()->map(fn ($sent) => $sent->getOriginalMessage());
    }
}

class DigestUser extends \Illuminate\Foundation\Auth\User implements HasLocalePreference
{
    use HasInAppNotifications;
    use Notifiable;
    use SoftDeletes;

    protected $table = 'users';

    protected $guarded = [];

    public $timestamps = false;

    public function preferredLocale(): ?string
    {
        return $this->locale;
    }
}

class PlainUser extends Model
{
    use Notifiable;

    protected $table = 'users';

    protected $guarded = [];

    public $timestamps = false;
}

/**
 * Like an app whose global scope follows the signed-in user: a command sees nobody.
 */
class ScopedUser extends PlainUser
{
    protected static function booted(): void
    {
        static::addGlobalScope('company', fn (Builder $query) => $query->whereRaw('1 = 0'));
    }
}

class Document extends Model
{
    use SoftDeletes;

    protected $guarded = [];

    public $timestamps = false;
}

class ScopedDocument extends Document
{
    protected $table = 'documents';

    protected static function booted(): void
    {
        static::addGlobalScope('company', fn (Builder $query) => $query->whereRaw('1 = 0'));
    }
}

class LineNotification extends Notification
{
    public function __construct(public ?DigestMessage $message, public bool $bell = false) {}

    public function via(object $notifiable): array
    {
        return $this->bell ? ['digest', 'in_app'] : ['digest'];
    }

    public function toDigest(object $notifiable): ?DigestMessage
    {
        return $this->message;
    }

    public function toInApp(object $notifiable): InAppMessage
    {
        return InAppMessage::make('notifications.expiring', ['document' => 'Lease']);
    }
}

class MailableLineNotification extends LineNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('The normal email');
    }
}
