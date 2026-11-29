<?php

namespace RSE\Delivra\Tests\Feature\WebPush;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RSE\Delivra\Facades\WebPush;
use RSE\Delivra\WebPush\Concerns\HasPushSubscriptions;
use RSE\Delivra\WebPush\Models\PushSubscription;

class OwnerKeyTest extends WebPushTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('delivra.webpush.subscriptions.morph_key', 'uuid');
        $app['config']->set('delivra.webpush.subscriptions.owner_key', 'uuid');
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('synced_push_users', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name');
        });

        $migration = require __DIR__ . '/../../../stubs/create_push_subscriptions_table.php.stub';
        $migration->up();
    }

    public function test_subscriptions_store_the_owner_key(): void
    {
        $fake = WebPush::fake();
        $user = SyncedPushUser::query()->create(['name' => 'Sara']);

        $subscription = $user->updatePushSubscription('https://push.example.com/send/a', 'key', 'token');

        $this->assertSame($user->uuid, $subscription->subscribable_id);
        $this->assertTrue($subscription->subscribable->is($user));
        $this->assertTrue($user->ownsPushSubscription($subscription));

        $user->notify(new RequestWaiting);

        $fake->assertSentTo('https://push.example.com/send/a');
    }

    public function test_a_subscription_follows_the_owner_key_when_the_primary_key_differs(): void
    {
        $sara = SyncedPushUser::query()->create(['name' => 'Sara']);
        $omar = SyncedPushUser::query()->create(['name' => 'Omar']);
        $sara->updatePushSubscription('https://push.example.com/send/a', 'key', 'token');

        // another copy of the database gave the same people other ids
        SyncedPushUser::query()->whereKey($sara->id)->update(['id' => 99]);
        SyncedPushUser::query()->whereKey($omar->id)->update(['id' => $sara->id]);

        $sara = SyncedPushUser::query()->where('uuid', $sara->uuid)->sole();
        $omar = SyncedPushUser::query()->where('uuid', $omar->uuid)->sole();

        $this->assertCount(1, $sara->routeNotificationForWebPush());
        $this->assertCount(0, $omar->routeNotificationForWebPush());
        $this->assertFalse($omar->ownsPushSubscription(PushSubscription::query()->sole()));
    }

    public function test_a_device_moves_to_the_new_owner(): void
    {
        $sara = SyncedPushUser::query()->create(['name' => 'Sara']);
        $omar = SyncedPushUser::query()->create(['name' => 'Omar']);

        $sara->updatePushSubscription('https://push.example.com/send/a', 'key', 'token');
        $omar->updatePushSubscription('https://push.example.com/send/a', 'key', 'token');

        $this->assertSame($omar->uuid, PushSubscription::query()->sole()->subscribable_id);
        $this->assertCount(0, $sara->routeNotificationForWebPush());
    }

    public function test_a_null_owner_key_keeps_the_primary_key(): void
    {
        config(['delivra.webpush.subscriptions.owner_key' => null]);

        $user = SyncedPushUser::query()->create(['name' => 'Sara']);

        $this->assertNull(PushSubscription::ownerKeyName());
        $this->assertSame($user->id, PushSubscription::ownerKeyOf($user));
    }
}

class SyncedPushUser extends Model
{
    use HasPushSubscriptions;
    use Notifiable;

    protected $table = 'synced_push_users';

    protected $guarded = [];

    public $timestamps = false;

    protected static function booted(): void
    {
        static::creating(fn (self $user) => $user->uuid ??= (string) Str::uuid());
    }
}
