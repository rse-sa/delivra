<?php

namespace RSE\Delivra\Digest\Console;

use Illuminate\Console\Command;
use RSE\Delivra\Digest\DigestSender;

class SendCommand extends Command
{
    protected $signature = 'delivra:digest-send';

    protected $description = 'Send the digest emails that are due. Schedule it, every five minutes or hourly';

    public function handle(DigestSender $sender): int
    {
        ['sent' => $sent, 'failed' => $failed] = $sender->send();

        $this->components->info("Digest emails sent: $sent. Failed: $failed.");

        return self::SUCCESS;
    }
}
