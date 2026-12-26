<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\Branch;
use App\Models\File;
use App\Models\Member;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\Record;
use App\Models\Shop;
use App\Services\Acts\Kitchen;
use App\Services\Messenger;
use App\Support\Calc;
use App\Support\In;
use App\Support\Look;
use App\Support\Menu;
use App\Support\Money;
use App\Support\Picture;
use App\Support\Platform;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** What guests see without signing in: the menu, their order, their bill, and the screen with the tokens. Nothing here tells a cost, a recipe or another guest. */
class PublicController extends Controller
{
    /** Orders that wait for a yes: this many at one table, and from one phone. More are a joke or a mistake. */
    private const WAIT_TABLE = 3;

    private const WAIT_PHONE = 2;

    private const WAIT_ALL = 40;

    // ------------------------------------------------------------------ the menu

    public function shop(string $slug): JsonResponse
    {
        $shop = Shop::where('slug', $slug)->first() ?? abort(404);
        Tenant::use($shop);
        $online = $shop->setting('online');

        return response()->json($this->face($shop) + ['menu' => $this->menu('delivery'), 'open' => $this->open($shop, $online), 'online' => array_diff_key($online, ['qr' => 1]), 'areas' => $shop->setting('areas'), 'pay' => $shop->setting('pay'), 'branches' => Branch::where('is_active', true)->where('is_kitchen', false)->get()->map(fn (Branch $b): array => ['id' => $b->uuid, 'name' => $b->name, 'address' => $b->address])->all()]);
    }

    public function table(string $token): JsonResponse
    {
        $table = $this->at($token);
        $shop = Tenant::shop();

        return response()->json($this->face($shop) + ['menu' => $this->menu('dine'), 'table' => $table->data['name'], 'order' => $shop->setting('online')['qr'] && $shop->isRunning(), 'mine' => $this->running($table)]);
    }

    private function at(string $token): Record
    {
        $table = Record::withoutGlobalScopes()->where('kind', 'table')->where('ref', $token)->where('is_active', true)->first() ?? abort(404);
        Tenant::use(Shop::findOrFail($table->shop_id));
        $table->branch_id && Tenant::at(Branch::findOrFail($table->branch_id));

        return $table;
    }

    /** @return array<string, mixed> */
    private function face(Shop $shop): array
    {
        $prefs = Member::where('role', 'owner')->first()->prefs ?? [];
        $brand = Platform::brand();

        return ['shop' => ['id' => $shop->uuid, 'name' => $shop->name, 'phone' => $shop->phone, 'address' => $shop->address, 'logo' => $shop->logoUrl(), 'slug' => $shop->slug], 'look' => ['body' => $prefs['body'] ?? $brand['letters']['body'], 'heading' => $prefs['heading'] ?? $brand['letters']['heading'], 'size' => $prefs['size'] ?? 'normal', 'language' => $shop->setting('language')],
            'brand' => ['name' => $brand['name'], 'colours' => $brand['colours']], 'fonts' => count(Look::fonts()), 'rev' => $shop->rev, 'vat' => array_intersect_key($shop->setting('vat'), ['on' => 1, 'rate' => 1, 'inclusive' => 1])];
    }

    /** @return array<string, mixed> only what can be ordered now */
    private function menu(string $type): array
    {
        $now = CarbonImmutable::now();
        $all = Record::whereIn('kind', ['category', 'item', 'addons'])->where('is_active', true)->get()->groupBy('kind');
        $items = ($all['item'] ?? collect())->filter(fn (Record $r): bool => ($r->data['online'] ?? true) && Menu::open(['out' => null] + $r->data, $now));

        return ['categories' => ($all['category'] ?? collect())->sortBy(fn (Record $r): int => $r->data['sort'] ?? 0)->map(fn (Record $r): array => ['id' => $r->uuid] + $r->data)->values()->all(),
            'items' => $items->sortBy(fn (Record $r): int => $r->data['sort'] ?? 0)->map(fn (Record $r): array => ['id' => $r->uuid, 'out' => ($r->data['out'] ?? null) === $now->format('Y-m-d'), 'variants' => array_map(fn (array $v): array => ['id' => $v['id'], 'name' => $v['name'] ?? null, 'name_en' => $v['name_en'] ?? null, 'price' => Menu::price($r->data, $v['id'], $type, null)], $r->data['variants'])] + array_intersect_key($r->data, array_flip(['name', 'name_en', 'category', 'icon', 'photo', 'about', 'addons', 'popular'])))->values()->all(),
            'addons' => ($all['addons'] ?? collect())->map(fn (Record $r): array => ['id' => $r->uuid] + $r->data)->values()->all()];
    }

    /** @param array<string, mixed> $online */
    private function open(Shop $shop, array $online): bool
    {
        $now = now();
        $time = $now->format('H:i');
        [$from, $to] = [$online['open'] ?? '00:00', $online['close'] ?? '23:59'];
        // Open until two at night: the closing time is before the opening time.
        $in = $from <= $to ? $time >= $from && $time <= $to : $time >= $from || $time <= $to;

        return $online['on'] && $shop->isRunning() && $in && ! in_array($now->dayOfWeek, $online['closed'] ?? [], false);
    }

    // ------------------------------------------------------------------ an order from outside

    public function order(Request $request, Kitchen $kitchen): JsonResponse
    {
        $d = $request->validate(['uuid' => 'required|uuid', 'table' => 'nullable|string|size:28', 'shop' => 'required_without:table|string|max:60', 'branch' => 'nullable|uuid', 'type' => 'required_without:table|in:parcel,delivery', 'name' => 'required_without:table|nullable|string|max:80', 'phone' => 'required_without:table|nullable|string|max:20', 'address' => 'required_if:type,delivery|nullable|string|max:300', 'area' => 'nullable|string|max:80', 'note' => 'nullable|string|max:300', 'due_at' => 'nullable|date|after:now|before:+30 days',
            'pay' => 'nullable|in:cash,qr', 'trx' => 'nullable|string|max:60', 'coupon' => 'nullable|string|max:20', 'items' => 'required|array|min:1|max:30', 'items.*.uuid' => 'required|uuid', 'items.*.item' => 'required|uuid', 'items.*.variant' => 'nullable|string|max:40', 'items.*.addons' => 'nullable|array|max:20', 'items.*.addons.*' => 'string|max:40', 'items.*.qty' => 'required|integer|between:1,50', 'items.*.note' => 'nullable|string|max:120']);
        $table = isset($d['table']) ? $this->at($d['table']) : null;
        if ($table === null) {
            Tenant::use(Shop::where('slug', $d['shop'])->first() ?? abort(404));
            $branch = isset($d['branch']) ? Branch::where('is_active', true)->where('uuid', $d['branch'])->firstOrFail() : null;
            $branch && Tenant::at($branch);
        }
        $shop = Tenant::shop();
        $online = $shop->setting('online');
        $may = $table ? $online['qr'] && $shop->isRunning() : $this->open($shop, $online) || (isset($d['due_at']) && $online['on'] && $shop->isRunning());
        $may || throw new Refused('SHUT', 'এখন অর্ডার নেওয়া হচ্ছে না। রেস্টুরেন্টে ফোন করুন।', 'No orders are taken now. Please call the restaurant.');
        $phone = In::phone($d['phone'] ?? null);
        $type = $table ? 'dine' : $d['type'];

        $order = Tenant::change(function () use ($d, $table, $type, $phone, $online, $kitchen, $shop): Order {
            if ($there = Order::byUuid($d['uuid'])) {
                return $there;
            }
            $waits = Order::where('state', 'asked');
            $many = $table ? (clone $waits)->get()->filter(fn (Order $o): bool => in_array($table->uuid, $o->tables ?? [], true))->count() >= self::WAIT_TABLE : (clone $waits)->where('phone', $phone)->count() >= self::WAIT_PHONE;
            ($many || $waits->count() >= self::WAIT_ALL) && throw new Refused('WAIT', 'আগের অর্ডারটি এখনো দেখা হচ্ছে। একটু অপেক্ষা করুন।', 'The order before is still being looked at. Please wait a moment.', 429);
            $area = $type === 'delivery' ? collect($shop->setting('areas'))->firstWhere('name', $d['area'] ?? null) : null;
            $type === 'delivery' && $shop->setting('areas') !== [] && $area === null && throw new Refused('AREA', 'আপনার এলাকা বাছুন।', 'Choose your area.');
            $now = CarbonImmutable::now();
            $items = Record::where('kind', 'item')->where('is_active', true)->whereIn('uuid', array_column($d['items'], 'item'))->get()->keyBy('uuid');
            // Prices come from here and never from the phone of a guest.
            $lines = array_map(function (array $l) use ($items, $type, $now): array {
                $dish = $items[$l['item']]->data ?? null;
                $dish !== null && ($dish['online'] ?? true) && Menu::open($dish, $now) || throw new Refused('OUT', 'একটি আইটেম এখন নেই। মেনু আবার দেখুন।', 'One dish is not there now. Look at the menu again.');
                $v = Menu::variant($dish, $l['variant'] ?? null);

                return ['variant' => $v['id'], 'price' => Menu::price($dish, $v['id'], $type, null) + array_sum(array_column(Menu::addons($dish, $l['addons'] ?? []), 'price'))] + $l;
            }, $d['items']);
            $sum = (int) array_sum(array_map(fn (array $l): int => Calc::round($l['price'] * $l['qty']), $lines));
            $least = $table ? 0 : max((int) $online['min'], (int) ($area['min'] ?? 0));
            $sum < $least && throw new Refused('MIN', 'কমপক্ষে '.Money::taka($least).' এর অর্ডার লাগবে।', 'The order has to be at least '.($least / 100).' taka.');
            $party = $phone ? Party::where('phone', $phone)->whereIn('kind', ['customer', 'office'])->first() ?? Party::create(['kind' => 'customer', 'name' => $d['name'], 'phone' => $phone, 'address' => $d['address'] ?? null]) : null;
            $order = Order::create(['uuid' => $d['uuid'], 'branch_id' => Tenant::branch()->id, 'no' => Kitchen::number(), 'day' => $now->format('Y-m-d'), 'type' => $type, 'source' => $table ? 'qr' : 'web', 'state' => 'asked', 'party_id' => $party?->id, 'tables' => $table ? [$table->uuid] : null, 'name' => $d['name'] ?? null, 'phone' => $phone, 'note' => $d['note'] ?? null, 'due_at' => isset($d['due_at']) ? CarbonImmutable::parse($d['due_at'])->setTimezone(config('app.timezone')) : null, 'token' => Str::random(24), 'at' => $now,
                'data' => array_filter(['address' => $d['address'] ?? null, 'area' => $area['name'] ?? null, 'fee' => (int) ($area['fee'] ?? 0), 'pay' => $d['pay'] ?? 'cash', 'prepaid' => $d['trx'] ?? null, 'coupon' => $d['coupon'] ?? null]) ?: null]);
            $kitchen->add($order, $lines, 'asked', $now, true);

            return $order;
        });
        $phone && app(Messenger::class)->auto('track', $phone, ['no' => $order->no, 'link' => url("track/$order->token")], "track:$order->uuid");

        return response()->json(['token' => $order->token, 'no' => $order->no]);
    }

    public function track(Request $request, string $token): JsonResponse
    {
        $order = Order::withoutGlobalScopes()->where('token', $token)->first() ?? abort(404);
        $shop = Shop::findOrFail($order->shop_id);
        Tenant::use($shop);
        if ((int) $request->query('v') === $shop->rev) {
            return response()->json(['rev' => $shop->rev, 'same' => true]);
        }

        return response()->json($this->face($shop) + ['order' => $this->told($order->state === 'merged' && isset($order->data['into']) ? Order::where('token', $order->data['into'])->first() ?? $order : $order), 'pay' => $shop->setting('pay')]);
    }

    /** @return array<string, mixed> */
    private function told(Order $o): array
    {
        $items = OrderItem::where('order_id', $o->id)->whereNull('parent')->get();
        $bill = Bill::where('order_id', $o->id)->whereNull('refund_of_id')->latest('id')->first();
        $active = $items->where('state', '!=', 'cancelled');

        return ['no' => $o->no, 'type' => $o->type, 'state' => $o->state, 'token' => $o->token, 'at' => $o->at->toIso8601String(), 'due_at' => $o->due_at?->toIso8601String(), 'reason' => $o->state === 'refused' ? $o->note : null, 'fee' => (int) ($o->data['fee'] ?? 0), 'pay' => $o->data['pay'] ?? null, 'prepaid' => isset($o->data['prepaid']), 'ready' => $active->isNotEmpty() && $active->every(fn (OrderItem $i): bool => in_array($i->state, ['ready', 'served'], true)), 'cooking' => $active->contains(fn (OrderItem $i): bool => $i->state !== 'new' && $i->state !== 'asked' && $i->state !== 'held'), 'out' => $o->data['out_at'] ?? null, 'done' => $o->data['done_at'] ?? null, 'rider' => $o->rider_id && isset($o->data['out_at']) ? Member::find($o->rider_id)?->only('name', 'phone') : null, 'bill' => $bill?->token,
            'items' => $items->map(fn (OrderItem $i): array => $i->only('name', 'qty', 'price', 'state') + ['addons' => array_column($i->addons ?? [], 'name')])->values()->all()];
    }

    /** What is on the table of the guest at this moment. @return list<array<string, mixed>> */
    private function running(Record $table): array
    {
        return Order::whereIn('state', ['asked', 'open'])->where('type', 'dine')->get()->filter(fn (Order $o): bool => in_array($table->uuid, $o->tables ?? [], true))->map($this->told(...))->values()->all();
    }

    /** The guest wants somebody, water or the bill. */
    public function call(Request $request): JsonResponse
    {
        $d = $request->validate(['table' => 'required|string|size:28', 'what' => 'required|in:waiter,bill,water']);
        $table = $this->at($d['table']);
        Tenant::shop()->isRunning() || abort(404);
        Tenant::change(function () use ($table, $d): void {
            $there = Record::where(['kind' => 'call', 'ref' => $table->uuid])->where('created_at', '>=', now()->subMinutes(10))->get()->first(fn (Record $r): bool => ! ($r->data['done'] ?? false) && $r->data['what'] === $d['what']);
            $there || Record::create(['kind' => 'call', 'branch_id' => $table->branch_id, 'ref' => $table->uuid, 'day' => today()->format('Y-m-d'), 'data' => ['what' => $d['what'], 'table' => $table->uuid, 'done' => false]]);
            $d['what'] === 'bill' && Kitchen::at([$table->uuid])?->update(['billed_at' => now()]);
        });

        return response()->json(['ok' => true]);
    }

    // ------------------------------------------------------------------ the bill, and what the guest thinks

    public function bill(string $token): JsonResponse
    {
        $b = Bill::withoutGlobalScopes()->where('token', $token)->first() ?? abort(404);
        Tenant::use($shop = Shop::findOrFail($b->shop_id));
        $names = Record::where('kind', 'table')->whereIn('uuid', $b->tables ?? [])->get()->map(fn (Record $r): string => $r->data['name'])->all();

        return response()->json($this->face($shop) + ['receipt' => $shop->setting('receipt'), 'seller' => array_intersect_key($shop->setting('vat'), ['bin' => 1, 'name' => 1, 'address' => 1, 'on' => 1]), 'said' => Record::where(['kind' => 'feedback', 'ref' => $b->uuid])->exists(),
            'bill' => $b->only('no', 'type', 'sub', 'discount', 'service', 'packing', 'fee', 'tips', 'vat_rate', 'vat_in', 'vat', 'rounding', 'total', 'paid', 'due', 'buyer', 'efd', 'token', 'reason') + ['at' => $b->at->toIso8601String(), 'refund' => $b->refund_of_id !== null, 'tables' => $names, 'payments' => array_map(fn (array $p): array => array_intersect_key($p, ['account' => 1, 'amount' => 1]), $b->payments ?? []), 'lines' => array_map(fn (array $l): array => array_intersect_key($l, array_flip(['name', 'addons', 'qty', 'price'])), $b->lines)]]);
    }

    public function feedback(Request $request, string $token): JsonResponse
    {
        $d = $request->validate(['stars' => 'required|integer|between:1,5', 'text' => 'nullable|string|max:1000', 'about' => 'nullable|array|max:5', 'about.*' => Rule::in(['food', 'service', 'clean', 'time', 'price'])]);
        $b = Bill::withoutGlobalScopes()->where('token', $token)->whereNull('refund_of_id')->where('at', '>=', now()->subDays(14))->first() ?? abort(404);
        Tenant::use(Shop::findOrFail($b->shop_id));
        Tenant::change(function () use ($b, $d): void {
            Record::where(['kind' => 'feedback', 'ref' => $b->uuid])->exists() && throw new Refused('TWICE', 'আপনার মতামত আগেই পেয়েছি। ধন্যবাদ।', 'We have your opinion already. Thank you.');
            $party = $b->party_id ? Party::find($b->party_id) : null;
            Record::create(['kind' => 'feedback', 'branch_id' => $b->branch_id, 'ref' => $b->uuid, 'day' => today()->format('Y-m-d'), 'data' => $d + ['no' => $b->no, 'name' => $party?->name, 'phone' => $party?->phone]]);
        });

        return response()->json(['ok' => true]);
    }

    // ------------------------------------------------------------------ the screen with the tokens

    public function tv(Request $request, string $token): JsonResponse
    {
        $shop = Shop::where('tv_token', $token)->first() ?? abort(404);
        if ((int) $request->query('v') === $shop->rev && ! $request->boolean('whole')) {
            return response()->json(['rev' => $shop->rev, 'same' => true]);
        }
        Tenant::use($shop);
        $branch = Branch::where('uuid', (string) $request->query('branch'))->first() ?? Tenant::branch();
        $orders = Order::where('branch_id', $branch->id)->whereIn('state', ['open', 'closed'])->where('type', '!=', 'platform')->where('at', '>=', now()->subHours(6))->orderBy('at')->get()->filter(fn (Order $o): bool => ($o->tables ?? []) === []);
        $items = OrderItem::whereIn('order_id', $orders->pluck('id'))->whereIn('state', ['new', 'cooking', 'ready'])->where('is_combo', false)->get()->groupBy('order_id');
        [$making, $ready] = [[], []];
        foreach ($orders as $o) {
            $mine = $items[$o->id] ?? collect();
            if ($mine->isEmpty()) {
                continue;
            }
            $done = $mine->every(fn (OrderItem $i): bool => $i->state === 'ready');
            $last = $mine->max('ready_at');
            $done ? ($last?->gt(now()->subMinutes(30)) && $ready[] = ['no' => $o->no, 'at' => $last->timestamp]) : $making[] = ['no' => $o->no];
        }
        usort($ready, fn (array $a, array $b): int => $b['at'] <=> $a['at']);

        return response()->json($this->face($shop) + ['branch' => $branch->name, 'making' => array_slice($making, 0, 24), 'ready' => array_slice($ready, 0, 12)]);
    }

    /** Pictures of dishes and the payment code. */
    public function photo(string $shop, string $uuid): Response
    {
        $file = File::withoutGlobalScopes()->where('uuid', $uuid)->whereIn('subject', FileController::OPEN)->first();
        $file !== null && Shop::whereKey($file->shop_id)->value('uuid') === $shop || abort(404);

        return response(Picture::unlock($file->path()), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'public, max-age=31536000, immutable', 'X-Content-Type-Options' => 'nosniff']);
    }
}
