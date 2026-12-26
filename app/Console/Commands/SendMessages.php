<?php

namespace App\Console\Commands;

use App\Models\Message;
use App\Services\Messenger;
use App\Support\Platform;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/** Every minute. Does nothing while no automatic channel is on. */
class SendMessages extends Command
{
    protected $signature = 'resto:messages';

    protected $description = 'Sends the messages that wait';

    public function handle(Messenger $messenger): int
    {
        Cache::put('schedule:seen', time(), 86400);                 // resto:check looks at it
        if (collect(Platform::channels())->except('share')->contains(fn (array $channel): bool => $channel['mode'] !== 'off')) {
            $messenger->deliver(Message::withoutGlobalScopes()->where('state', 'queued')->orderBy('created_at')->limit(50)->get());
        }

        return self::SUCCESS;
    }
}
