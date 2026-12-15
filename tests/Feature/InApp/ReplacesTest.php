<?php

namespace RSE\Delivra\Tests\Feature\InApp;

use RSE\Delivra\Exceptions\InApp\InvalidMessageException;
use RSE\Delivra\Facades\InApp;
use RSE\Delivra\InApp\Messages\InAppMessage;
use RSE\Delivra\InApp\Models\InAppNotification;

class ReplacesTest extends InAppTestCase
{
    public function test_it_takes_the_place_of_earlier_rows(): void
    {
        $user = $this->user();
        $task = Task::query()->create(['title' => 'Roof']);

        $user->notify(new MessageNotification($this->message('7 days')->subject($task)));
        $user->inAppNotifications()->sole()->markAsRead();
        $user->notify(new MessageNotification($this->message('3 days')->subject($task)));
        $user->notify(new MessageNotification($this->message('1 day')->subject($task)->replaces()));

        $row = $user->inAppNotifications()->sole();

        $this->assertSame('Welcome 1 day', $row->render()['title']);
        $this->assertFalse($row->isRead());
    }

    public function test_it_leaves_other_rows_alone(): void
    {
        $user    = $this->user();
        $task    = Task::query()->create(['title' => 'Roof']);
        $company = Company::query()->create(['name' => 'Acme']);

        $user->notify(new MessageNotification($this->message('other category')->subject($task)->category('quantity')));
        $user->notify(new MessageNotification($this->message('other subject')->subject(Task::query()->create(['title' => 'Door']))));
        $user->notify(new MessageNotification($this->message('other scope')->subject($task)->scope($company)));
        $user->notify(new OtherNotification($this->message('other class')->subject($task)));
        InApp::send($user, $this->message('no class')->subject($task));
        $this->user('Omar')->notify(new MessageNotification($this->message('other user')->subject($task)));

        $user->notify(new MessageNotification($this->message('archived')->subject($task)));
        InAppNotification::query()->latest('id')->first()->archive();

        $user->notify(new MessageNotification($this->message('new')->subject($task)->replaces()));

        $this->assertSame(8, InAppNotification::query()->count());
    }

    public function test_messages_without_a_class_replace_each_other(): void
    {
        $user = $this->user();
        $task = Task::query()->create(['title' => 'Roof']);

        InApp::send($user, $this->message('old')->subject($task));
        InApp::send($user, $this->message('new')->subject($task)->replaces());

        $this->assertSame('Welcome new', $user->inAppNotifications()->sole()->render()['title']);
    }

    public function test_the_model_fires_its_delete_events(): void
    {
        $deleted = 0;
        InAppNotification::deleting(function () use (&$deleted) {
            $deleted++;
        });

        $user = $this->user();
        $task = Task::query()->create(['title' => 'Roof']);

        $user->notify(new MessageNotification($this->message('old')->subject($task)));
        $user->notify(new MessageNotification($this->message('new')->subject($task)->replaces()));

        $this->assertSame(1, $deleted);

        InAppNotification::flushEventListeners();
    }

    public function test_it_needs_a_subject(): void
    {
        $this->expectException(InvalidMessageException::class);

        $this->message('x')->replaces()->toArray();
    }

    public function test_the_flag_stays_out_of_the_payload(): void
    {
        $message = $this->message('x')->subject(Task::query()->create(['title' => 'Roof']));

        $this->assertEquals($message->toArray(), (clone $message)->replaces()->toArray());
    }

    protected function message(string $name): InAppMessage
    {
        return InAppMessage::make('notifications.welcome.title', ['name' => $name])->category('tasks');
    }
}

class OtherNotification extends MessageNotification {}
