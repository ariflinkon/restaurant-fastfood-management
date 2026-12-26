<?php

namespace App\Console\Commands;

use App\Models\Login;
use App\Models\Message;
use App\Models\Party;
use App\Models\Record;
use App\Models\Shop;
use App\Services\Messenger;
use App\Support\Money;
use App\Support\Platform;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Once a night: accounts whose owner asked to delete them go for good, old keys go, and shops with automatic messages get their reminders. */
class Night extends Command
{
    protected $signature = 'resto:night';

    protected $description = 'Removes what is due to be removed and writes the reminders of the day';

    public function handle(Messenger $messenger): int
    {
        foreach (Shop::whereNotNull('delete_requested_at')->where('delete_requested_at', '<', now()->subDays(7))->get() as $shop) {
            Forget::shop($shop);
        }
        Login::withoutGlobalScopes()->where('expires_at', '<', now())->delete();
        DB::table('ops')->where('created_at', '<', now()->subDays(120))->delete();
        Message::withoutGlobalScopes()->where('created_at', '<', now()->subMonths(13))->delete();
        if (collect(Platform::channels())->except('share')->contains(fn (array $c): bool => $c['mode'] !== 'off')) {
            foreach (Shop::whereNotNull('hub_user_id')->whereNull('suspended_reason')->get() as $shop) {
                $shop->isRunning() && Tenant::for($shop, fn () => $this->remind($shop, $messenger));
            }
        }

        return self::SUCCESS;
    }

    private function remind(Shop $shop, Messenger $messenger): void
    {
        foreach (Party::whereIn('kind', ['customer', 'office'])->where('due', '>', 0)->whereNotNull('phone')->where('is_active', true)->get() as $p) {
            // Once a week, on the weekday the customer was written down.
            $p->created_at->dayOfWeek === now()->dayOfWeek && $messenger->auto('due', $p->phone, ['name' => $p->name, 'amount' => Money::taka($p->due)], 'due:'.$p->uuid.':'.now()->format('Y-m-d'));
        }
        foreach (Record::where('kind', 'booking')->where('is_active', true)->get() as $r) {
            $at = CarbonImmutable::parse($r->data['at'])->setTimezone(config('app.timezone'));
            $r->data['state'] === 'booked' && $at->isToday() && $messenger->auto('booking', $r->data['phone'] ?? null, ['name' => $r->data['name'], 'when' => Money::digits($at->format('d/m h:i')), 'guests' => Money::digits((string) $r->data['guests'])], "booking:$r->uuid");
        }
        foreach (($off = (float) $shop->setting('loyalty')['birthday']) > 0 ? Party::whereNotNull('birthday')->whereNotNull('phone')->get()->filter(fn (Party $p): bool => $p->birthday->format('m-d') === now()->format('m-d')) : [] as $p) {
            $messenger->auto('birthday', $p->phone, ['name' => $p->name, 'offer' => Money::digits((string) $off).'%'], "birthday:$p->uuid:".now()->year);
        }
    }
}
