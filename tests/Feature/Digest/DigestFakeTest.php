<?php

namespace RSE\Delivra\Tests\Feature\Digest;

use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\AssertionFailedError;
use RSE\Delivra\Digest\Messages\DigestMessage;
use RSE\Delivra\Digest\Models\DigestItem;
use RSE\Delivra\Facades\Digest;

class DigestFakeTest extends DigestTestCase
{
    public function test_it_records_lines_without_the_table(): void
    {
        Schema::drop('notification_digest_items');

        $fake = Digest::fake();
        $fake->assertNothingHeld();

        $user = $this->user();
        $user->notify(new LineNotification($this->line(category: 'mentions')->subject($this->document())->replaces()));

        $fake->assertHeldCount(1)
            ->assertHeld(fn (DigestMessage $line) => $line->getCategory() === 'mentions')
            ->assertHeldFor($user, fn (DigestMessage $line, DigestItem $item) => $item->send_at->toDateTimeString() === '2026-12-15 10:35:00')
            ->assertNotHeldFor($this->user('Omar'));
    }

    public function test_hooks_stay_in_place(): void
    {
        Digest::frequencyUsing(fn () => 'off');

        $fake = Digest::fake();
        $this->user()->notify(new LineNotification($this->line()));

        $fake->assertNothingHeld();
    }

    public function test_assertions_fail_when_they_should(): void
    {
        $fake = Digest::fake();
        $user = $this->user();
        $user->notify(new LineNotification($this->line()));

        foreach ([
            fn () => $fake->assertNothingHeld(),
            fn () => $fake->assertHeldCount(2),
            fn () => $fake->assertHeld(fn () => false),
            fn () => $fake->assertHeldFor($this->user('Omar')),
            fn () => $fake->assertNotHeldFor($user),
        ] as $assertion) {
            $failed = false;

            try {
                $assertion();
            } catch (AssertionFailedError) {
                $failed = true;
            }

            $this->assertTrue($failed);
        }
    }
}
