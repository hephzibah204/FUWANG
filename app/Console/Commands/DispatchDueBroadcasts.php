<?php

namespace App\Console\Commands;

use App\Services\BroadcastDispatcher;
use Illuminate\Console\Command;

class DispatchDueBroadcasts extends Command
{
    protected $signature = 'broadcasts:dispatch-due';

    protected $description = 'Dispatch scheduled broadcasts whose scheduled time has arrived';

    public function handle(BroadcastDispatcher $dispatcher): int
    {
        $dispatched = $dispatcher->dispatchDue();
        $this->info("Dispatched {$dispatched} due broadcast(s).");

        return self::SUCCESS;
    }
}
