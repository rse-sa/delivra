<?php

namespace RSE\Delivra\Tests\Feature\Digest;

use Illuminate\Support\Carbon;

/**
 * mergeConfigFrom() is shallow: an app's own "digest" entry replaces the whole default one.
 */
class PartialConfigTest extends DigestTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('delivra.digest', ['categories' => ['expiry' => ['frequency' => 'weekly']]]);
    }

    public function test_settings_left_out_use_their_defaults(): void
    {
        $this->user()->notify(new LineNotification($this->line()));

        $this->assertSame('2026-12-20 08:00:00', $this->items()->sole()->send_at->toDateTimeString());

        Carbon::setTestNow('2026-12-20 08:00:00');
        $this->sendDigests();

        $this->assertSame('Lease expires soon', $this->mails()->sole()->getSubject());
    }
}
