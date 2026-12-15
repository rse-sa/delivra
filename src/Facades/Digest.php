<?php

namespace RSE\Delivra\Facades;

use Illuminate\Support\Facades\Facade;
use RSE\Delivra\Digest\DigestManager;
use RSE\Delivra\Digest\Testing\DigestFake;

/**
 * @method static \RSE\Delivra\Digest\Models\DigestItem|null hold(\Illuminate\Database\Eloquent\Model $notifiable, \RSE\Delivra\Digest\Messages\DigestMessage $message, ?\Illuminate\Notifications\Notification $notification = null)
 * @method static string|int frequencyFor(object $notifiable, ?string $category)
 *
 * @see DigestManager
 */
class Digest extends Facade
{
    public static function fake(): DigestFake
    {
        $fake = new DigestFake(static::getFacadeApplication()['config']->get('delivra.digest') ?? []);

        static::swap($fake);

        return $fake;
    }

    /**
     * Static on the manager, so the facade passes them through without resolving one.
     */
    public static function frequencyUsing(?callable $resolver): void
    {
        DigestManager::frequencyUsing($resolver);
    }

    public static function mailUsing(?callable $resolver): void
    {
        DigestManager::mailUsing($resolver);
    }

    protected static function getFacadeAccessor(): string
    {
        return 'delivra-digest';
    }
}
