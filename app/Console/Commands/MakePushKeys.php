<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

class MakePushKeys extends Command
{
    protected $signature = 'pilot:push-keys';

    protected $description = 'Make a VAPID key pair for push notifications and print it. Nothing is saved';

    public function handle(): int
    {
        $keys = VAPID::createVapidKeys();

        $this->line('VAPID_PUBLIC_KEY='.$keys['publicKey']);
        $this->line('VAPID_PRIVATE_KEY='.$keys['privateKey']);
        $this->newLine();
        $this->warn('Store the private key as a secret and don\'t commit it. Replacing a pair that is in use cuts off every registered device until its owner next opens Pilot.');

        return self::SUCCESS;
    }
}
