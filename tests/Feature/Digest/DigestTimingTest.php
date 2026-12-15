<?php

namespace RSE\Delivra\Tests\Feature\Digest;

use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use RSE\Delivra\Exceptions\Digest\DigestConfigurationException;
use RSE\Delivra\Facades\Digest;
use RSE\Delivra\Facades\InApp;

class DigestTimingTest extends DigestTestCase
{
    public static function times(): array
    {
        return [
            'hourly'                         => ['comments', '2026-12-15 10:20:00', '2026-12-15 11:00:00'],
            'hourly on the hour'             => ['comments', '2026-12-15 10:00:00', '2026-12-15 11:00:00'],
            'daily, time passed'             => ['expiry', '2026-12-15 10:20:00', '2026-12-16 08:00:00'],
            'daily, time to come'            => ['expiry', '2026-12-15 06:00:00', '2026-12-15 08:00:00'],
            'daily, right now'               => ['expiry', '2026-12-15 08:00:00', '2026-12-16 08:00:00'],
            'weekly'                         => ['reports', '2026-12-15 10:20:00', '2026-12-20 08:00:00'],
            'weekly, today before the time'  => ['reports', '2026-12-20 07:00:00', '2026-12-20 08:00:00'],
            'weekly, today after the time'   => ['reports', '2026-12-20 09:00:00', '2026-12-27 08:00:00'],
            'minutes'                        => ['mentions', '2026-12-15 10:20:00', '2026-12-15 10:35:00'],
            'unlisted category is daily'     => ['unlisted', '2026-12-15 10:20:00', '2026-12-16 08:00:00'],
            'no category is daily'           => [null, '2026-12-15 10:20:00', '2026-12-16 08:00:00'],
        ];
    }

    #[DataProvider('times')]
    public function test_the_category_sets_the_send_time(?string $category, string $now, string $expected): void
    {
        Carbon::setTestNow($now);

        $this->user()->notify(new LineNotification($this->line(category: $category)));

        $this->assertSame($expected, $this->items()->sole()->send_at->toDateTimeString());
    }

    public static function zones(): array
    {
        return [
            // 10:20 UTC is 15:50 in Kolkata, the next full hour there is 10:30 UTC
            'half-hour zone, hourly' => ['comments', 'Asia/Kolkata', '2026-12-15 10:20:00', '2026-12-15 10:30:00'],
            'Riyadh, daily'          => ['expiry', 'Asia/Riyadh', '2026-12-15 10:20:00', '2026-12-16 05:00:00'],
            // clocks go forward on 29 March 2026: 08:00 is 06:00 UTC, not 07:00
            'clock change, daily'    => ['expiry', 'Europe/Amsterdam', '2026-03-28 12:00:00', '2026-03-29 06:00:00'],
            // already Sunday in Auckland
            'other weekday, weekly'  => ['reports', 'Pacific/Auckland', '2026-12-19 12:00:00', '2026-12-19 19:00:00'],
        ];
    }

    #[DataProvider('zones')]
    public function test_times_follow_the_receivers_timezone(string $category, string $timezone, string $now, string $expected): void
    {
        Carbon::setTestNow($now);
        InApp::timezoneUsing(fn (DigestUser $user) => $user->timezone);

        $this->user(attributes: ['timezone' => $timezone])->notify(new LineNotification($this->line(category: $category)));

        $this->assertSame($expected, $this->items()->sole()->send_at->toDateTimeString());
    }

    public function test_send_times_are_stored_in_the_app_timezone(): void
    {
        config(['app.timezone' => 'Asia/Riyadh']);
        date_default_timezone_set('Asia/Riyadh');
        Carbon::setTestNow('2026-12-15 10:20:00');

        try {
            $this->user()->notify(new LineNotification($this->line()));

            $this->assertSame('2026-12-16 08:00:00', $this->items()->sole()->getRawOriginal('send_at'));
        } finally {
            date_default_timezone_set('UTC');
        }
    }

    public function test_a_burst_in_minutes_mode_shares_the_first_send_time(): void
    {
        $user = $this->user();

        $user->notify(new LineNotification($this->line('First', 'mentions')));
        Carbon::setTestNow('2026-12-15 10:30:00');
        $user->notify(new LineNotification($this->line('Second', 'mentions')));
        $this->user('Omar')->notify(new LineNotification($this->line('Other user', 'mentions')));

        $this->assertSame(
            ['2026-12-15 10:35:00', '2026-12-15 10:35:00', '2026-12-15 10:45:00'],
            $this->items()->map(fn ($item) => $item->send_at->toDateTimeString())->all(),
        );
    }

    public function test_the_hook_overrides_the_config(): void
    {
        Digest::frequencyUsing(fn (DigestUser $user, ?string $category) => $user->name === 'Sara' && $category === 'expiry' ? 'hourly' : null);

        $this->user()->notify(new LineNotification($this->line()));
        $this->user('Omar')->notify(new LineNotification($this->line()));

        $this->assertSame(
            ['2026-12-15 11:00:00', '2026-12-16 08:00:00'],
            $this->items()->map(fn ($item) => $item->send_at->toDateTimeString())->all(),
        );
    }

    public function test_off_stores_nothing(): void
    {
        Digest::frequencyUsing(fn () => 'off');

        $this->user()->notify(new MailableLineNotification($this->line()));

        $this->assertCount(0, $this->items());
        $this->assertCount(0, $this->mails());
    }

    public function test_minutes_can_be_a_numeric_string(): void
    {
        config(['delivra.digest.categories.expiry.frequency' => '30']);

        $this->user()->notify(new LineNotification($this->line()));

        $this->assertSame('2026-12-15 10:50:00', $this->items()->sole()->send_at->toDateTimeString());
    }

    public static function badFrequencies(): array
    {
        return [['fortnightly'], [0], [-5], ['1.5']];
    }

    #[DataProvider('badFrequencies')]
    public function test_an_unknown_frequency_throws(string|int $frequency): void
    {
        config(['delivra.digest.categories.expiry.frequency' => $frequency]);

        $this->expectException(DigestConfigurationException::class);

        $this->user()->notify(new LineNotification($this->line()));
    }
}
