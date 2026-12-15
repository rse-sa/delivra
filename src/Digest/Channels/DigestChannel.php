<?php

namespace RSE\Delivra\Digest\Channels;

use Illuminate\Notifications\Notification;
use RSE\Delivra\Digest\Models\DigestItem;

/**
 * Takes the place of "mail" in via(). Waits for the digest, or sends the normal email when the timing is "now".
 */
class DigestChannel
{
    public function send(object $notifiable, Notification $notification): DigestItem|array
    {
        // resolve on each send so Digest::fake() is picked up
        return app('delivra-digest')->deliver($notifiable, $notification);
    }
}
