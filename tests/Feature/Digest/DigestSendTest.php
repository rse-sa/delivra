<?php

namespace RSE\Delivra\Tests\Feature\Digest;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RSE\Delivra\Digest\Events\DigestFailed;
use RSE\Delivra\Digest\Models\DigestItem;
use RSE\Delivra\Facades\Digest;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;

class DigestSendTest extends DigestTestCase
{
    public function test_each_receiver_gets_one_email_with_the_due_lines(): void
    {
        $sara = $this->user();
        $omar = $this->user('Omar');

        foreach (['One', 'Two', 'Three'] as $title) {
            $sara->notify(new LineNotification($this->line($title)));
        }

        $omar->notify(new LineNotification($this->line('Four')));
        $sara->notify(new LineNotification($this->line('Weekly', 'reports')));

        $this->sendDigests();
        $this->assertCount(0, $this->mails());

        Carbon::setTestNow('2026-12-16 08:00:00');
        $this->sendDigests();

        $this->assertSame(['sara@example.com', 'omar@example.com'], $this->mails()->map(fn ($mail) => $mail->getTo()[0]->getAddress())->all());

        foreach (['One', 'Two', 'Three'] as $title) {
            $this->assertStringContainsString("$title expires soon", $this->mails()[0]->getHtmlBody());
        }

        $this->assertStringNotContainsString('Weekly', $this->mails()[0]->getHtmlBody());
        $this->assertSame(['reports'], $this->items()->pluck('category')->all());

        $this->sendDigests();
        $this->assertCount(2, $this->mails());
    }

    public function test_lines_read_or_archived_in_the_bell_are_dropped(): void
    {
        $user = $this->user();

        foreach (['Read', 'Archived', 'Unread'] as $title) {
            $user->notify(new LineNotification($this->line($title), bell: true));
        }

        [$read, $archived] = $this->items()->pluck('notification_id')->all();
        $user->inAppNotifications()->where('notification_id', $read)->sole()->markAsRead();
        $user->inAppNotifications()->where('notification_id', $archived)->sole()->archive();

        $this->sendNextMorning();

        $html = $this->mails()->sole()->getHtmlBody();
        $this->assertStringContainsString('Unread expires soon', $html);
        $this->assertStringNotContainsString('Archived', $html);
        $this->assertStringNotContainsString('>Read expires soon', $html);
        $this->assertCount(0, $this->items());
    }

    public function test_no_email_when_every_line_was_read(): void
    {
        $user = $this->user();
        $user->notify(new LineNotification($this->line(), bell: true));
        $user->markInAppNotificationsAsRead();

        $this->sendNextMorning();

        $this->assertCount(0, $this->mails());
        $this->assertCount(0, $this->items());
    }

    public function test_skip_read_can_be_turned_off(): void
    {
        config(['delivra.digest.skip_read' => false]);

        $user = $this->user();
        $user->notify(new LineNotification($this->line(), bell: true));
        $user->markInAppNotificationsAsRead();

        $this->sendNextMorning();

        $this->assertCount(1, $this->mails());
    }

    public function test_the_bell_table_is_not_needed_without_the_trait(): void
    {
        Schema::drop('in_app_notifications');

        PlainUser::query()->create(['name' => 'Sara', 'email' => 'sara@example.com'])->notify(new LineNotification($this->line()));

        $this->sendNextMorning();

        $this->assertCount(1, $this->mails());
    }

    public function test_lines_of_a_deleted_receiver_are_deleted(): void
    {
        $gone = $this->user();
        $gone->notify(new LineNotification($this->line()));
        $gone->forceDelete();

        $trashed = $this->user('Omar');
        $trashed->notify(new LineNotification($this->line()));
        $trashed->delete();

        $this->sendNextMorning();

        $this->assertCount(0, $this->mails());
        $this->assertCount(0, $this->items());
    }

    public function test_lines_of_a_deleted_subject_are_dropped_and_logged(): void
    {
        Log::spy();

        $user    = $this->user();
        $gone    = $this->document('Gone');
        $trashed = $this->document('Trashed');
        $kept    = $this->document('Kept');

        foreach ([$gone, $trashed, $kept] as $document) {
            $user->notify(new LineNotification($this->line($document->title)->subject($document)));
        }

        $gone->forceDelete();
        $trashed->delete();

        $this->sendNextMorning();

        $html = $this->mails()->sole()->getHtmlBody();
        $this->assertStringContainsString('Kept', $html);
        $this->assertStringNotContainsString('Gone', $html);
        $this->assertStringNotContainsString('Trashed', $html);

        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []) => $context === ['subject deleted' => 2])->once();
    }

    public function test_global_scopes_do_not_hide_receivers_and_subjects(): void
    {
        $user = new ScopedUser(['name' => 'Sara', 'email' => 'sara@example.com']);
        $user->save();
        $document = new ScopedDocument(['title' => 'Lease']);
        $document->save();

        $user->notify(new LineNotification($this->line()->subject($document)));

        $this->sendNextMorning();

        $this->assertCount(1, $this->mails());
    }

    public function test_a_line_stays_when_its_subject_class_no_longer_exists(): void
    {
        $this->user()->notify(new LineNotification($this->line()->subject($this->document())));
        DigestItem::query()->update(['subject_type' => 'App\\Models\\Renamed']);

        $this->sendNextMorning();

        $this->assertCount(1, $this->mails());
    }

    public function test_the_app_can_delete_waiting_lines_of_a_subject(): void
    {
        $document = $this->document();
        $this->user()->notify(new LineNotification($this->line()->subject($document)));
        $this->user('Omar')->notify(new LineNotification($this->line()->subject($this->document('Other'))));

        DigestItem::query()->forSubject($document)->delete();

        $this->assertSame('Other', $this->items()->sole()->subject->title);
    }

    public function test_a_user_who_turned_a_category_off_meanwhile_does_not_get_it(): void
    {
        $user = $this->user();
        $user->notify(new LineNotification($this->line('Expiry')));
        $user->notify(new LineNotification($this->line('No category', null)));

        Digest::frequencyUsing(fn (DigestUser $user, ?string $category) => $category === 'expiry' ? 'off' : null);

        $this->sendNextMorning();

        $html = $this->mails()->sole()->getHtmlBody();
        $this->assertStringContainsString('No category', $html);
        $this->assertStringNotContainsString('Expiry expires', $html);
        $this->assertCount(0, $this->items());
    }

    public function test_a_cancelled_digest_is_not_tried_again(): void
    {
        Event::listen(fn (NotificationSending $event) => $event->channel === 'mail' ? false : null);

        $this->user()->notify(new LineNotification($this->line()));
        $this->sendNextMorning();

        $this->assertCount(0, $this->mails());
        $this->assertCount(0, $this->items());
    }

    public function test_a_receiver_without_an_address_is_logged_and_not_tried_again(): void
    {
        Log::spy();

        $this->user(attributes: ['email' => null])->notify(new LineNotification($this->line()));
        $this->sendNextMorning();

        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []) => $context === ['no email address' => 1])->once();

        $this->assertCount(0, $this->mails());
        $this->assertCount(0, $this->items());
    }

    public function test_a_claimed_line_waits_until_the_claim_is_stale(): void
    {
        $this->user()->notify(new LineNotification($this->line()));
        Carbon::setTestNow('2026-12-16 08:00:00');
        DigestItem::query()->update(['claim_id' => 'other-run', 'claimed_at' => now()]);

        $this->sendDigests();
        $this->assertCount(0, $this->mails());

        Carbon::setTestNow('2026-12-16 08:16:00');
        $this->sendDigests();
        $this->assertCount(1, $this->mails());
        $this->assertCount(0, $this->items());
    }

    public function test_a_failed_email_waits_and_the_others_still_go_out(): void
    {
        Exceptions::fake();
        $this->failMailTo('sara@example.com');

        $this->user()->notify(new LineNotification($this->line()));
        $this->user('Omar')->notify(new LineNotification($this->line()));

        $this->sendNextMorning();

        $this->assertSame('omar@example.com', $this->mails()->sole()->getTo()[0]->getAddress());

        $item = $this->items()->sole();
        $this->assertNull($item->claim_id);
        $this->assertNull($item->claimed_at);
        $this->assertSame('2026-12-16 08:00:00', $item->failing_since->toDateTimeString());
        $this->assertSame('2026-12-16 08:10:00', $item->send_at->toDateTimeString());

        // a retry that fails again is not reported again
        Carbon::setTestNow('2026-12-16 08:10:00');
        $this->sendDigests();
        Exceptions::assertReportedCount(1);
        $this->assertSame('2026-12-16 08:00:00', $this->items()->sole()->failing_since->toDateTimeString());
    }

    public function test_a_retry_that_works_sends_the_email(): void
    {
        Exceptions::fake();
        $failing = true;
        Event::listen(function (MessageSending $event) use (&$failing) {
            if ($failing) {
                throw new RuntimeException('Mail server down');
            }
        });

        $this->user()->notify(new LineNotification($this->line()));
        $this->sendNextMorning();

        $failing = false;
        Carbon::setTestNow('2026-12-16 08:10:00');
        $this->sendDigests();

        $this->assertCount(1, $this->mails());
        $this->assertCount(0, $this->items());
    }

    public function test_it_gives_up_after_a_day_and_keeps_newer_lines(): void
    {
        Exceptions::fake();
        Event::fake([DigestFailed::class]);
        $this->failMailTo('sara@example.com');

        $user = $this->user();
        $user->notify(new LineNotification($this->line('Old')));
        $this->sendNextMorning();

        $user->notify(new LineNotification($this->line('New')));
        Carbon::setTestNow('2026-12-17 08:00:00');
        $this->sendDigests();

        $this->assertSame('New', $this->items()->sole()->payload['title']['p']['document']);
        $this->assertNotNull($this->items()->sole()->failing_since);

        Event::assertDispatched(DigestFailed::class, fn (DigestFailed $event) => $event->notifiable->is($user)
            && $event->items->count() === 1
            && $event->items->first()->payload['title']['p']['document'] === 'Old'
            && $event->exception instanceof RuntimeException);

        // the first failure, then giving up
        Exceptions::assertReportedCount(2);
    }

    public function test_it_stops_after_five_failures_in_a_row(): void
    {
        Exceptions::fake();
        Event::listen(fn (MessageSending $event) => throw new TransportException('Mail server down'));

        foreach (range(1, 7) as $number) {
            $this->user("User$number")->notify(new LineNotification($this->line()));
        }

        $this->sendNextMorning();

        $this->assertCount(5, $this->items()->whereNotNull('failing_since'));
        $this->assertCount(2, $this->items()->whereNull('claimed_at')->whereNull('failing_since'));
    }

    public function test_lines_that_cannot_be_rendered_do_not_stop_the_others(): void
    {
        Exceptions::fake();

        foreach (range(1, 6) as $number) {
            $this->user("Broken$number")->notify(new LineNotification($this->line()));
        }

        DigestItem::query()->update(['payload' => json_encode(['v' => 99])]);
        $this->user()->notify(new LineNotification($this->line()));

        $this->sendNextMorning();

        $this->assertSame('sara@example.com', $this->mails()->sole()->getTo()[0]->getAddress());
    }

    public function test_addresses_the_mail_server_refuses_do_not_block_the_others_on_every_run(): void
    {
        Exceptions::fake();
        Event::listen(function (MessageSending $event) {
            if (str_starts_with($event->message->getTo()[0]->getAddress(), 'refused')) {
                throw new TransportException('550 No such user');
            }
        });

        foreach (range(1, 5) as $number) {
            $this->user("Refused$number")->notify(new LineNotification($this->line()));
        }

        $this->user()->notify(new LineNotification($this->line()));

        $this->sendNextMorning();
        $this->assertCount(0, $this->mails());

        // an hourly schedule: the refused ones are due again by now
        Carbon::setTestNow('2026-12-16 09:00:00');
        $this->sendDigests();

        $this->assertSame('sara@example.com', $this->mails()->sole()->getTo()[0]->getAddress());
    }

    public function test_it_stops_quietly_when_nothing_is_due(): void
    {
        $this->artisan('delivra:digest-send')->assertSuccessful();

        $this->assertCount(0, $this->mails());
    }

    protected function sendNextMorning(): void
    {
        Carbon::setTestNow('2026-12-16 08:00:00');

        $this->sendDigests();
    }

    protected function failMailTo(string $address): void
    {
        Event::listen(function (MessageSending $event) use ($address) {
            if ($event->message->getTo()[0]->getAddress() === $address) {
                throw new RuntimeException('Mail server down');
            }
        });
    }
}
