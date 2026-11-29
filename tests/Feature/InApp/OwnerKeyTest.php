<?php

namespace RSE\Delivra\Tests\Feature\InApp;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RSE\Delivra\Facades\InApp;
use RSE\Delivra\InApp\Concerns\HasInAppNotifications;
use RSE\Delivra\InApp\Messages\InAppMessage;
use RSE\Delivra\InApp\Models\InAppNotification;

class OwnerKeyTest extends InAppTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('delivra.in_app.morph_key', 'uuid');
        $app['config']->set('delivra.in_app.owner_key', 'uuid');
        $app['config']->set('delivra.in_app.routes.enabled', true);
        $app['config']->set('delivra.in_app.routes.middleware', []);
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('synced_users', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name');
        });

        $migration = require __DIR__ . '/../../../stubs/create_in_app_notifications_table.php.stub';
        $migration->up();
    }

    public function test_rows_store_the_owner_key_instead_of_the_primary_key(): void
    {
        $user = SyncedUser::query()->create(['name' => 'Sara']);

        $user->notify(new MessageNotification(InAppMessage::make('notifications.welcome.title', ['name' => 'Sara'])));

        $row = InAppNotification::query()->sole();

        $this->assertSame($user->uuid, $row->notifiable_id);
        $this->assertTrue($row->notifiable->is($user));
        $this->assertTrue($user->inAppNotifications()->sole()->is($row));
        $this->assertSame(1, $user->unreadInAppNotificationsCount());
    }

    public function test_a_row_follows_the_owner_key_when_the_primary_key_differs(): void
    {
        $sara = SyncedUser::query()->create(['name' => 'Sara']);
        $omar = SyncedUser::query()->create(['name' => 'Omar']);

        $sara->notify(new MessageNotification(InAppMessage::make('x')));

        // another copy of the database gave the same people other ids
        SyncedUser::query()->whereKey($sara->id)->update(['id' => 99]);
        SyncedUser::query()->whereKey($omar->id)->update(['id' => $sara->id]);

        $sara = SyncedUser::query()->where('uuid', $sara->uuid)->sole();
        $omar = SyncedUser::query()->where('uuid', $omar->uuid)->sole();

        $this->assertSame(1, $sara->unreadInAppNotificationsCount());
        $this->assertSame(0, $omar->unreadInAppNotificationsCount());
        $this->assertTrue(InAppNotification::query()->sole()->notifiable->is($sara));
    }

    public function test_routes_and_read_all_use_the_owner_key(): void
    {
        $user  = SyncedUser::query()->create(['name' => 'Sara']);
        $other = SyncedUser::query()->create(['name' => 'Omar']);

        $user->notify(new MessageNotification(InAppMessage::make('notifications.welcome.title', ['name' => 'Sara'])));
        $other->notify(new MessageNotification(InAppMessage::make('x')));

        $this->actingAs($user)
            ->getJson('in-app-notifications')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Welcome Sara');

        $this->actingAs($user)->getJson('in-app-notifications/unread-count')->assertJsonPath('count', 1);

        $this->actingAs($user)->postJson('in-app-notifications/read-all')->assertSuccessful();

        $this->assertSame(0, $user->unreadInAppNotificationsCount());
        $this->assertSame(1, $other->unreadInAppNotificationsCount());
    }

    public function test_the_fake_matches_by_the_owner_key(): void
    {
        $user  = SyncedUser::query()->create(['name' => 'Sara']);
        $other = SyncedUser::query()->create(['name' => 'Omar']);

        $fake = InApp::fake();
        $user->notify(new MessageNotification(InAppMessage::make('x')));

        $fake->assertSentTo($user)->assertNotSentTo($other);
    }

    public function test_a_null_owner_key_keeps_the_primary_key(): void
    {
        config(['delivra.in_app.owner_key' => null, 'delivra.in_app.morph_key' => 'int']);

        $this->assertNull(InAppNotification::ownerKeyName());

        $user = SyncedUser::query()->create(['name' => 'Sara']);

        $this->assertSame($user->id, InAppNotification::ownerKeyOf($user));
    }
}

class SyncedUser extends User
{
    use HasInAppNotifications;
    use Notifiable;

    protected $table = 'synced_users';

    protected $guarded = [];

    public $timestamps = false;

    protected static function booted(): void
    {
        static::creating(fn (self $user) => $user->uuid ??= (string) Str::uuid());
    }
}
