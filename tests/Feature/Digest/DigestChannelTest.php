<?php

namespace RSE\Delivra\Tests\Feature\Digest;

use Error;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use RSE\Delivra\Digest\Models\DigestItem;
use RSE\Delivra\Events\DelivraMessageSending;
use RSE\Delivra\Events\DelivraMessageSent;
use RSE\Delivra\Exceptions\Digest\DigestNotRunningException;
use RSE\Delivra\Facades\Digest;

class DigestChannelTest extends DigestTestCase
{
    public function test_it_stores_a_line(): void
    {
        Event::fake([DelivraMessageSent::class]);

        $user         = $this->user();
        $document     = $this->document();
        $notification = new LineNotification($this->line()->subject($document));

        $user->notify($notification);

        $item = $this->items()->sole();

        $this->assertSame($user->getMorphClass(), $item->notifiable_type);
        $this->assertSame((string) $user->id, $item->notifiable_id);
        $this->assertSame(LineNotification::class, $item->type);
        $this->assertNotNull($item->notification_id);
        $this->assertSame('expiry', $item->category);
        $this->assertTrue($item->subject->is($document));
        $this->assertTrue($item->notifiable->is($user));
        $this->assertNull($item->claim_id);
        $this->assertCount(0, $this->mails());
        Event::assertNotDispatched(DelivraMessageSent::class);
    }

    public function test_the_channel_returns_the_line(): void
    {
        $responses = $this->responses();

        $this->user()->notify(new LineNotification($this->line()));

        $this->assertInstanceOf(DigestItem::class, $responses->get('digest'));
    }

    public function test_a_null_message_stores_nothing(): void
    {
        $responses = $this->responses();

        $this->user()->notify(new LineNotification(null));

        $this->assertCount(0, $this->items());
        $this->assertSame([], $responses->get('digest'));
    }

    public function test_now_sends_the_normal_email(): void
    {
        $responses = $this->responses();

        $this->user()->notify(new MailableLineNotification($this->line(category: 'billing')));

        $this->assertSame('The normal email', $this->mails()->sole()->getSubject());
        $this->assertCount(0, $this->items());
        $this->assertSame([], $responses->get('digest'));
        $this->assertTrue($responses->has('mail'));
    }

    public function test_now_still_asks_the_listeners_about_mail(): void
    {
        Event::listen(fn (NotificationSending $event) => $event->channel === 'mail' ? false : null);

        $this->user()->notify(new MailableLineNotification($this->line(category: 'billing')));

        $this->assertCount(0, $this->mails());
    }

    public function test_now_without_an_email_waits_for_the_next_run(): void
    {
        $this->user()->notify(new LineNotification($this->line(category: 'billing')));

        $this->assertSame('2026-12-15 10:20:00', $this->items()->sole()->send_at->toDateTimeString());
    }

    public function test_a_sending_listener_can_cancel(): void
    {
        $events = [];
        Event::listen(function (DelivraMessageSending $event) use (&$events) {
            $events[] = [$event->channel, $event->recipient, $event->body];

            return false;
        });

        $user = $this->user();
        $user->notify(new MailableLineNotification($this->line(category: 'billing')));

        $this->assertSame([['digest', $user->getMorphClass() . ':' . $user->id, 'notifications.expiring']], $events);
        $this->assertCount(0, $this->items());
        $this->assertCount(0, $this->mails());
    }

    public function test_an_on_demand_receiver_gets_the_normal_email(): void
    {
        Notification::route('mail', 'guest@example.com')->notify(new MailableLineNotification($this->line()));

        $this->assertSame('guest@example.com', $this->mails()->sole()->getTo()[0]->getAddress());
        $this->assertCount(0, $this->items());
    }

    public function test_an_on_demand_receiver_without_an_email_fails_loudly(): void
    {
        $this->expectException(Error::class);

        Notification::route('mail', 'guest@example.com')->notify(new LineNotification($this->line()));
    }

    public function test_hold_stores_a_line_without_a_notification_class(): void
    {
        $item = Digest::hold($this->user(), $this->line());

        $this->assertNull($item->type);
        $this->assertNull($item->notification_id);

        $this->assertSame('2026-12-15 10:20:00', Digest::hold($this->user('Omar'), $this->line(category: 'billing'))->send_at->toDateTimeString());
    }

    public function test_replaces_takes_the_place_of_the_waiting_line(): void
    {
        $user     = $this->user();
        $document = $this->document();

        $user->notify(new LineNotification($this->line('7 days', 'mentions')->subject($document)->replaces()));
        Carbon::setTestNow('2026-12-15 10:30:00');
        $user->notify(new LineNotification($this->line('3 days', 'mentions')->subject($document)->replaces()));

        $item = $this->items()->sole();

        $this->assertSame('3 days', $item->payload['title']['p']['document']);
        // not 10:45: reminders that repeat cannot postpone the email
        $this->assertSame('2026-12-15 10:35:00', $item->send_at->toDateTimeString());
    }

    public function test_replaces_leaves_other_lines_alone(): void
    {
        $user     = $this->user();
        $document = $this->document();

        $user->notify(new LineNotification($this->line('other category', 'reports')->subject($document)));
        $user->notify(new LineNotification($this->line('other subject')->subject($this->document('Other'))));
        $user->notify(new MailableLineNotification($this->line('other class')->subject($document)));
        $this->user('Omar')->notify(new LineNotification($this->line('other user')->subject($document)));
        DigestItem::query()->create([...$this->items()->first()->only(['notifiable_type', 'notifiable_id', 'type', 'subject_type', 'subject_id', 'payload', 'send_at']), 'category' => 'expiry', 'claim_id' => 'x', 'claimed_at' => now()]);

        $user->notify(new LineNotification($this->line('new')->subject($document)->replaces()));

        $this->assertCount(6, $this->items());
    }

    public function test_a_rolled_back_transaction_takes_the_line_with_it(): void
    {
        $user = $this->user();

        DB::beginTransaction();
        $user->notify(new LineNotification($this->line()));
        DB::rollBack();

        $this->assertCount(0, $this->items());
    }

    public function test_it_reports_a_command_that_never_runs(): void
    {
        Exceptions::fake();

        $user = $this->user();
        $user->notify(new LineNotification($this->line()));

        // due on the 16th at 08:00, so a day late on the 17th at 08:00
        Carbon::setTestNow('2026-12-17 07:00:00');
        $user->notify(new LineNotification($this->line()));
        Exceptions::assertNothingReported();

        Carbon::setTestNow('2026-12-17 09:00:00');
        $user->notify(new LineNotification($this->line()));
        $user->notify(new LineNotification($this->line()));

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(DigestNotRunningException::class);
        $this->assertCount(4, $this->items());
    }

    public function test_uuid_and_ulid_receivers_need_no_setting(): void
    {
        Schema::create('keyed_users', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('email');
        });

        foreach ([UuidUser::class, UlidUser::class] as $class) {
            $user = $class::query()->create(['email' => 'a@example.com']);
            $user->notify(new LineNotification($this->line()));

            $this->assertTrue($this->items()->last()->notifiable->is($user));
        }
    }

    public function test_the_table_is_not_touched_without_the_channel(): void
    {
        Schema::drop('notification_digest_items');

        $this->user()->notify(new BellOnlyNotification(null));

        $this->assertDatabaseCount('in_app_notifications', 1);
    }

    protected function responses(): \Illuminate\Support\Collection
    {
        $responses = collect();

        Event::listen(function (NotificationSent $event) use ($responses) {
            $responses->put($event->channel, $event->response);
        });

        return $responses;
    }
}

class BellOnlyNotification extends LineNotification
{
    public function via(object $notifiable): array
    {
        return ['in_app'];
    }
}

class UuidUser extends PlainUser
{
    use HasUuids;

    protected $table = 'keyed_users';
}

class UlidUser extends PlainUser
{
    use HasUlids;

    protected $table = 'keyed_users';
}
