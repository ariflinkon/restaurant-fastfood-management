<?php

namespace App\Services\Acts;

use App\Exceptions\Refused;
use App\Models\Good;
use App\Models\Member;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\Record;
use App\Services\Cookbook;
use App\Services\Desk;
use App\Services\Doors;
use App\Services\Stockroom;
use App\Support\Audits;
use App\Support\Calc;
use App\Support\Counter;
use App\Support\In;
use App\Support\Menu;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Orders from the first dish to the last plate, and the big pots. Goods leave the store room when a dish goes to the kitchen. */
class Kitchen
{
    private const LINE = ['items' => 'nullable|array|max:120', 'items.*.uuid' => 'required|uuid', 'items.*.item' => 'required|uuid', 'items.*.variant' => 'nullable|string|max:40', 'items.*.addons' => 'nullable|array|max:20', 'items.*.addons.*' => 'string|max:40',
        'items.*.qty' => 'required|numeric|between:0.01,5000', 'items.*.price' => 'required|integer|between:0,100000000', 'items.*.note' => 'nullable|string|max:200'];

    private const HEAD = ['party' => 'nullable|uuid', 'guests' => 'nullable|integer|between:1,2000', 'name' => 'nullable|string|max:120', 'phone' => 'nullable|string|max:20', 'note' => 'nullable|string|max:300', 'due_at' => 'nullable|date', 'tables' => 'nullable|array|max:30', 'tables.*' => 'uuid',
        'data' => 'nullable|array:address,area,fee,platform_no,slot,prepaid,photo', 'data.address' => 'nullable|string|max:300', 'data.area' => 'nullable|string|max:80', 'data.fee' => 'nullable|integer|between:0,10000000', 'data.platform_no' => 'nullable|string|max:60', 'data.slot' => 'nullable|string|max:20', 'data.prepaid' => 'nullable|string|max:60', 'data.photo' => 'nullable|uuid'];

    private ?Cookbook $book = null;

    private function book(): Cookbook
    {
        return $this->book ??= new Cookbook;
    }

    /** A new order, or more dishes for one that is open. "hold" keeps the dishes back from the kitchen. */
    public function send(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['uuid' => 'required|uuid', 'no' => 'nullable|string|max:12', 'type' => 'required|in:dine,parcel,delivery,platform,pre', 'platform' => 'nullable|uuid|required_if:type,platform', 'hold' => 'nullable|boolean'] + self::HEAD + self::LINE);
        $order = Order::byUuid($d['uuid']);
        if ($order === null && $d['type'] === 'dine' && $d['tables']) {
            // Two waiters at one table, each with a phone: the second one adds to the order of the first.
            $order = self::at($d['tables']);
        }
        if ($order === null) {
            $platform = $d['platform'] ? Party::where('kind', 'platform')->where('uuid', $d['platform'])->firstOrFail() : null;
            if ($platform && ($number = $d['data']['platform_no'] ?? null) && Order::where('platform_id', $platform->id)->where('data->platform_no', $number)->where('state', '!=', 'cancelled')->exists()) {
                throw new Refused('TWICE', "এই অর্ডার নম্বর আগেই লেখা হয়েছে: $number", "This order number is there already: $number");
            }
            $order = Order::create(['uuid' => $d['uuid'], 'branch_id' => Tenant::branch()->id, 'no' => $d['no'] ?? self::number(), 'day' => $at->format('Y-m-d'), 'type' => $d['type'], 'state' => 'open', 'platform_id' => $platform?->id, 'member_id' => Tenant::member()?->id, 'token' => Str::random(24), 'at' => $at] + self::head($d));
            foreach ($d['tables'] ?? [] as $table) {
                self::table($table, ['dirty' => false, 'seated_at' => null]);
            }
        } elseif ($order->state !== 'open') {
            throw new Refused('CLOSED', "অর্ডার {$order->no} বন্ধ হয়ে গেছে। নতুন অর্ডার খুলুন।", "Order {$order->no} is closed. Open a new one.");
        }
        $this->add($order, $d['items'] ?? [], $d['hold'] ? 'held' : 'new', $at);

        return ['order' => $order->uuid, 'no' => $order->no];
    }

    public static function number(): string
    {
        return 'Q'.Counter::next('token:'.now()->format('Ymd'));
    }

    /** @param list<string> $tables */
    public static function at(array $tables): ?Order
    {
        return Order::where('state', 'open')->where('type', 'dine')->where('branch_id', Tenant::branch()->id)->orderBy('id')->get()->first(fn (Order $o): bool => array_intersect($o->tables ?? [], $tables) !== []);
    }

    /** @return array<string, mixed> */
    private static function head(array $d): array
    {
        return ['tables' => $d['tables'], 'party_id' => $d['party'] ? Party::need($d['party'])->id : null, 'guests' => $d['guests'], 'name' => $d['name'], 'phone' => In::phone($d['phone']), 'note' => $d['note'], 'due_at' => $d['due_at'] ? CarbonImmutable::parse($d['due_at'])->setTimezone(config('app.timezone')) : null, 'data' => $d['data']];
    }

    /** Writes the dishes down. A combo is one line with a price, and its dishes are lines without one, so every counter of the kitchen gets its own. @param list<array<string, mixed>> $lines */
    public function add(Order $order, array $lines, string $state, CarbonImmutable $at, bool $trusted = false): void
    {
        $items = Record::where('kind', 'item')->whereIn('uuid', array_column($lines, 'item'))->get()->keyBy('uuid');
        $platform = $order->platform_id ? Party::find($order->platform_id)->uuid : null;
        $made = collect();
        foreach ($lines as $l) {
            if (OrderItem::byUuid($l['uuid'])) {
                continue;
            }
            $item = $items[$l['item']] ?? throw new Refused('MENU', 'একটি আইটেম মেনুতে নেই।', 'One dish is not on the menu.');
            $v = Menu::variant($item->data, $l['variant'] ?? null);
            $addons = Menu::addons($item->data, $l['addons'] ?? []);
            $right = Menu::price($item->data, $v['id'], $order->type, $platform) + array_sum(array_column($addons, 'price'));
            if ($right !== $l['price'] && ! $trusted && ! Tenant::member()?->can('menu')) {
                Desk::$offline || throw new Refused('PRICE', "\"{$item->data['name']}\" এর দাম বদলেছে। আবার দেখে নিন।", "The price of {$item->data['name']} has changed. Look again.");
                Audits::note('price.differs', $item->data['name'], ['order' => $order->no, 'menu' => $right, 'taken' => $l['price']]);
            }
            $combo = $item->data['combo'] ?? [];
            $name = $item->data['name'].(filled($v['name'] ?? null) ? " ({$v['name']})" : '');
            $row = OrderItem::create(['uuid' => $l['uuid'], 'order_id' => $order->id, 'member_id' => Tenant::member()?->id, 'item' => $item->uuid, 'variant' => $v['id'], 'name' => $name, 'addons' => $addons ?: null, 'is_combo' => $combo !== [], 'qty' => $l['qty'], 'price' => $l['price'], 'note' => $l['note'] ?? null,
                'station' => $item->data['station'] ?? 'main', 'minutes' => $item->data['minutes'] ?? 0, 'state' => $state === 'new' ? 'held' : $state]);
            $made->push($row);
            foreach ($combo as $n => $part) {
                $dish = Record::where('kind', 'item')->where('uuid', $part['item'])->first();
                if ($dish) {
                    $size = Menu::variant($dish->data, $part['variant'] ?? null);
                    // The same uuid on every device and here, so what a phone shows before the answer is not doubled.
                    $made->push(OrderItem::create(['uuid' => self::child($l['uuid'], $n), 'order_id' => $order->id, 'member_id' => Tenant::member()?->id, 'item' => $dish->uuid, 'variant' => $size['id'], 'name' => $dish->data['name'].(filled($size['name'] ?? null) ? " ({$size['name']})" : ''), 'parent' => $row->uuid,
                        'qty' => $l['qty'] * $part['qty'], 'price' => 0, 'note' => $l['note'] ?? null, 'station' => $dish->data['station'] ?? 'main', 'minutes' => $dish->data['minutes'] ?? 0, 'state' => $row->state]));
                }
            }
        }
        $state === 'new' && $this->fire($order, $made, $at);
    }

    public static function child(string $uuid, int $n): string
    {
        return substr($uuid, 0, 24).substr(hash('sha256', "$uuid/$n"), 0, 12);
    }

    /** To the kitchen: one ticket, and the goods leave the store room. @param Collection<int, OrderItem> $rows */
    private function fire(Order $order, Collection $rows, CarbonImmutable $at): void
    {
        $rows = $rows->filter(fn (OrderItem $i): bool => in_array($i->state, ['held', 'asked'], true));
        if ($rows->isEmpty()) {
            return;
        }
        $kot = 1 + (int) OrderItem::where('order_id', $order->id)->max('kot');
        $dishes = Record::where('kind', 'item')->whereIn('uuid', $rows->pluck('item'))->get()->keyBy('uuid');
        $pots = Record::where('kind', 'pot')->where('is_active', true)->where('branch_id', $order->branch_id)->get()->filter(fn (Record $p): bool => $p->data['state'] === 'open');
        $needs = [];
        foreach ($rows as $row) {
            $dish = $dishes[$row->item]->data ?? null;
            [$uses, $cost, $from] = [[], 0, null];
            if ($dish && ! $row->is_combo) {
                $plates = $row->qty * (float) (Menu::variant($dish, $row->variant)['portion'] ?? 1);
                $pot = $pots->first(fn (Record $p): bool => in_array($row->item, $p->data['items'], true));
                $addons = array_column($row->addons ?? [], 'id');
                if ($pot) {
                    $from = $pot->uuid;
                    $pot->update(['data' => ['sold' => round($pot->data['sold'] + $plates, 3)] + $pot->data]);
                    $cost = Calc::round($plates * $pot->data['plate_cost']);
                    $one = $addons === [] ? [] : array_filter(array_map(fn (string $a): array => $this->book()->dish($a, ['variants' => [['id' => '']]], ''), $addons));
                    $one = $one === [] ? [] : array_reduce($one, function (array $sum, array $part): array {
                        foreach ($part as $good => $qty) {
                            $sum[$good] = ($sum[$good] ?? 0) + $qty;
                        }

                        return $sum;
                    }, []);
                } else {
                    $one = $this->book()->dish($row->item, $dish, $row->variant, $addons);
                }
                foreach ($one as $good => $qty) {
                    $all = $qty * $row->qty;
                    $needs[$good] = ($needs[$good] ?? 0) + $all;
                    $uses[] = ['good' => $good, 'qty' => round($all, 4), 'cost' => $c = Calc::round($all * $this->book()->unitCost($this->book()->good($good)))];
                    $cost += $c;
                }
            }
            $row->update(['state' => 'new', 'kot' => $kot, 'sent_at' => $at, 'uses' => $uses ?: null, 'cost' => $cost, 'pot' => $from]);
        }
        Stockroom::take($this->book(), $needs, 'use', $at, ['branch_id' => $order->branch_id, 'ref' => $order->uuid]);
    }

    /** What was held goes to the kitchen now. */
    public function release(array $data, CarbonImmutable $at): array
    {
        $order = $this->open($data);
        $this->fire($order, OrderItem::where('order_id', $order->id)->where('state', 'held')->get(), $at);

        return ['order' => $order->uuid];
    }

    private function open(array $data, array $states = ['open']): Order
    {
        $order = Order::need(In::read($data, ['order' => 'required|uuid'])['order']);
        in_array($order->state, $states, true) || throw new Refused('CLOSED', "অর্ডার {$order->no} আর খোলা নেই।", "Order {$order->no} is not open any more.");

        return $order;
    }

    /** New, cooking, ready, served. The kitchen can go back one step by mistake, never on something cancelled. */
    public function step(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['items' => 'required|array|min:1|max:200', 'items.*' => 'uuid', 'state' => 'required|in:new,cooking,ready,served']);
        $rank = ['new' => 0, 'cooking' => 1, 'ready' => 2, 'served' => 3];
        foreach (OrderItem::whereIn('uuid', $d['items'])->get() as $row) {
            if (! isset($rank[$row->state]) || $row->state === $d['state']) {
                continue;
            }
            $set = ['state' => $d['state']];
            foreach (['cooking' => 'cooking_at', 'ready' => 'ready_at', 'served' => 'served_at'] as $state => $column) {
                $set[$column] = $rank[$state] > $rank[$d['state']] ? null : ($row->$column ?? $at);
            }
            $row->update($set);
        }

        return [];
    }

    /** A dish the kitchen has can only be cancelled with a reason and by somebody who may. It stays in the order and the kitchen gets a ticket. */
    public function cancel(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['item' => 'required|uuid', 'qty' => 'nullable|numeric|min:0.01', 'uuid' => 'nullable|uuid', 'reason' => 'nullable|string|max:200', 'approve' => 'nullable|array']);
        $row = OrderItem::need($d['item']);
        $order = Order::find($row->order_id);
        in_array($order->state, ['open', 'closed'], true) && $row->state !== 'cancelled' || throw new Refused('CLOSED', 'এই আইটেম আর বাতিল করা যায় না।', 'This dish cannot be cancelled any more.');
        $row->billed > 0 && throw new Refused('BILLED', 'বিল হয়ে গেছে। রিফান্ড করুন।', 'It is on a bill already. Give the money back instead.');
        $row->parent && throw new Refused('COMBO', 'কম্বোর ভেতরের আইটেম আলাদা বাতিল করা যায় না।', 'A part of a combo cannot be cancelled alone.');
        if ($row->state !== 'held') {
            filled($d['reason']) || throw new Refused('REASON', 'বাতিলের কারণ লিখুন।', 'Write why it is cancelled.');
            $by = Doors::approve($d['approve'], 'void');
        }
        $rows = collect([$row]);
        if ($d['qty'] !== null && $d['qty'] < $row->qty && ! $row->is_combo) {
            $share = $d['qty'] / $row->qty;
            $gone = $row->replicate(['id', 'uuid', 'rev']);
            $part = fn (float $s): ?array => $row->uses === null ? null : array_map(fn (array $u): array => ['good' => $u['good'], 'qty' => round($u['qty'] * $s, 4), 'cost' => Calc::round($u['cost'] * $s)], $row->uses);
            $gone->fill(['uuid' => $d['uuid'] ?? (string) Str::uuid(), 'qty' => $d['qty'], 'uses' => $part($share), 'cost' => Calc::round($row->cost * $share)])->save();
            $row->update(['qty' => round($row->qty - $d['qty'], 3), 'uses' => $part(1 - $share), 'cost' => $row->cost - $gone->cost]);
            $rows = collect([$gone]);
        } elseif ($row->is_combo) {
            $rows = $rows->merge(OrderItem::where('order_id', $order->id)->where('parent', $row->uuid)->get());
        }
        $rows->each(fn (OrderItem $i) => $this->drop($i, $order, (string) $d['reason'], $at));
        isset($by) && Audits::note('item.cancel', $row->name, ['order' => $order->no, 'qty' => $d['qty'] ?? $row->qty, 'reason' => $d['reason'], 'amount' => Calc::round($row->price * ($d['qty'] ?? $row->qty)), 'allowed' => $by->name]);

        return ['order' => $order->uuid];
    }

    /** Nothing was cooked yet: the goods go back. After that they are waste. */
    private function drop(OrderItem $row, Order $order, string $reason, CarbonImmutable $at): void
    {
        if (in_array($row->state, ['new', 'cooking', 'ready', 'served'], true)) {
            $more = ['branch_id' => $order->branch_id, 'ref' => $order->uuid, 'text' => Str::limit("$row->name: $reason", 190, '')];
            Stockroom::giveBack($row->uses ?? [], 1, 'back', $at, $more);
            if ($row->state !== 'new') {
                foreach ($row->uses ?? [] as $use) {
                    Stockroom::move(Good::need($use['good']), -$use['qty'], 'waste', $at, ['cost' => -$use['cost'], 'text' => Str::limit("বাতিল: $row->name", 190, '')] + $more);
                }
            } elseif ($row->pot && ($pot = Record::byUuid($row->pot)) && $pot->data['state'] === 'open') {
                $dish = Record::byUuid($row->item);
                $pot->update(['data' => ['sold' => max(0, round($pot->data['sold'] - $row->qty * (float) (Menu::variant($dish->data, $row->variant)['portion'] ?? 1), 3))] + $pot->data]);
            }
        }
        $row->update(['state' => 'cancelled', 'reason' => $reason ?: null]);
    }

    public function cancelOrder(array $data, CarbonImmutable $at): array
    {
        $order = $this->open($data);
        $d = In::read($data, ['reason' => 'nullable|string|max:200', 'approve' => 'nullable|array']);
        $rows = OrderItem::where('order_id', $order->id)->where('state', '!=', 'cancelled')->get();
        $rows->contains(fn (OrderItem $i): bool => $i->billed > 0) && throw new Refused('BILLED', 'এই অর্ডারের কিছু বিল হয়ে গেছে।', 'A part of this order is on a bill already.');
        if ($rows->contains(fn (OrderItem $i): bool => $i->state !== 'held')) {
            filled($d['reason']) || throw new Refused('REASON', 'বাতিলের কারণ লিখুন।', 'Write why it is cancelled.');
            $by = Doors::approve($d['approve'], 'void');
            Audits::note('order.cancel', $order->no, ['reason' => $d['reason'], 'amount' => (int) $rows->sum(fn (OrderItem $i): int => Calc::round($i->price * $i->qty)), 'cooked' => $rows->contains(fn (OrderItem $i): bool => in_array($i->state, ['cooking', 'ready', 'served'], true)), 'allowed' => $by->name]);
        }
        $rows->each(fn (OrderItem $i) => $this->drop($i, $order, (string) $d['reason'], $at));
        $order->update(['state' => 'cancelled', 'closed_at' => $at, 'note' => $d['reason'] ?? $order->note]);

        return [];
    }

    /** Guests, notes, another table, the rider, the times of a delivery. Only what is sent is changed. */
    public function edit(array $data, CarbonImmutable $at): array
    {
        $order = $this->open($data, ['open', 'closed']);
        $d = In::read($data, self::HEAD + ['rider' => 'nullable|uuid', 'bill_asked' => 'nullable|boolean', 'stage' => 'nullable|in:out,done', 'type' => 'nullable|in:dine,parcel,delivery,pre']);
        $head = self::head($d);
        $set = [];
        foreach (['party' => 'party_id', 'guests' => 'guests', 'name' => 'name', 'phone' => 'phone', 'note' => 'note', 'due_at' => 'due_at', 'tables' => 'tables'] as $sent => $column) {
            array_key_exists($sent, $data) && $set[$column] = $head[$column];
        }
        if (isset($set['tables']) && $set['tables'] && ($there = self::at($set['tables'])) && $there->id !== $order->id) {
            throw new Refused('TAKEN', 'এই টেবিলে আরেকটি অর্ডার চলছে। জোড়া দিতে চাইলে "জোড়া দিন" চাপুন।', 'Another order is open at this table. Join them instead.');
        }
        $extra = $order->data ?? [];
        isset($d['data']) && $extra = array_replace($extra, $d['data']);
        $d['stage'] && $extra["{$d['stage']}_at"] = $at->toIso8601String();
        $set['data'] = $extra ?: null;
        array_key_exists('rider', $data) && $set['rider_id'] = $d['rider'] ? Member::need($d['rider'])->id : null;
        array_key_exists('bill_asked', $data) && $set['billed_at'] = $d['bill_asked'] ? $at : null;
        $d['type'] && $order->state === 'open' && $set['type'] = $d['type'];
        foreach (array_diff($order->tables ?? [], $set['tables'] ?? $order->tables ?? []) as $left) {
            self::table($left, ['dirty' => true, 'seated_at' => null]);
        }
        $order->update($set);

        return ['order' => $order->uuid];
    }

    /** Several tables become one order. */
    public function join(array $data, CarbonImmutable $at): array
    {
        $order = $this->open($data);
        foreach (In::read($data, ['with' => 'required|array|min:1|max:10', 'with.*' => 'uuid'])['with'] as $uuid) {
            $other = Order::need($uuid);
            $other->state === 'open' && $other->id !== $order->id || throw new Refused('CLOSED', "অর্ডার {$other->no} খোলা নেই।", "Order {$other->no} is not open.");
            $kot = (int) OrderItem::where('order_id', $order->id)->max('kot');
            OrderItem::where('order_id', $other->id)->get()->each(fn (OrderItem $i) => $i->update(['order_id' => $order->id, 'kot' => $i->kot + $kot]));
            $order->update(['tables' => array_values(array_unique([...($order->tables ?? []), ...($other->tables ?? [])])), 'guests' => ($order->guests ?? 0) + ($other->guests ?? 0) ?: null]);
            $other->update(['state' => 'merged', 'closed_at' => $at, 'note' => "→ $order->no"]);
        }

        return ['order' => $order->uuid];
    }

    /** Some dishes go to an order of their own, at another table. */
    public function part(array $data, CarbonImmutable $at): array
    {
        $order = $this->open($data);
        $d = In::read($data, ['uuid' => 'required|uuid', 'no' => 'nullable|string|max:12', 'items' => 'required|array|min:1|max:100', 'items.*' => 'uuid', 'tables' => 'nullable|array|max:10', 'tables.*' => 'uuid']);
        $rows = OrderItem::where('order_id', $order->id)->whereIn('uuid', $d['items'])->where('billed', 0)->get();
        $rows->isEmpty() && throw new Refused('EMPTY', 'আইটেম বাছুন।', 'Choose the dishes.');
        $d['tables'] && self::at(array_diff($d['tables'], $order->tables ?? [])) && throw new Refused('TAKEN', 'টেবিলটি খালি নেই।', 'The table is not free.');
        $new = Order::create(['uuid' => $d['uuid'], 'branch_id' => $order->branch_id, 'no' => $d['no'] ?? self::number(), 'day' => $order->day->format('Y-m-d'), 'type' => $order->type, 'state' => 'open', 'member_id' => $order->member_id, 'tables' => $d['tables'], 'token' => Str::random(24), 'at' => $order->at]);
        OrderItem::where('order_id', $order->id)->where(fn ($q) => $q->whereIn('uuid', $rows->pluck('uuid'))->orWhereIn('parent', $rows->pluck('uuid')))->get()->each(fn (OrderItem $i) => $i->update(['order_id' => $new->id]));
        $d['tables'] && $order->update(['tables' => array_values(array_diff($order->tables ?? [], $d['tables']))]);

        return ['order' => $new->uuid];
    }

    /** What guests sent from the QR code of a table or from the order page. Until somebody here says yes the kitchen hears nothing of it. */
    public function accept(array $data, CarbonImmutable $at): array
    {
        $order = $this->open($data, ['asked']);
        $rows = OrderItem::where('order_id', $order->id)->where('state', 'asked')->get();
        $there = $order->type === 'dine' ? self::at($order->tables ?? []) : null;
        if ($there) {
            $rows->each(fn (OrderItem $i) => $i->update(['order_id' => $there->id]));
            $order->update(['state' => 'merged', 'closed_at' => $at, 'note' => "→ $there->no", 'data' => ['into' => $there->token] + ($order->data ?? [])]);
            $this->fire($there, $rows, $at);

            return ['order' => $there->uuid];
        }
        $order->update(['state' => 'open', 'member_id' => Tenant::member()?->id, 'at' => $at]);
        $this->fire($order, $rows, $at);

        return ['order' => $order->uuid];
    }

    public function refuse(array $data, CarbonImmutable $at): array
    {
        $order = $this->open($data, ['asked']);
        $order->update(['state' => 'refused', 'closed_at' => $at, 'note' => In::read($data, ['reason' => 'required|string|max:200'])['reason']]);
        OrderItem::where('order_id', $order->id)->get()->each(fn (OrderItem $i) => $i->update(['state' => 'cancelled']));

        return [];
    }

    /** @param array<string, mixed> $set */
    public static function table(string $uuid, array $set): void
    {
        $table = Record::where('kind', 'table')->where('uuid', $uuid)->first();
        $table && array_diff_assoc(array_map('json_encode', $set), array_map('json_encode', $table->data)) !== [] && $table->update(['data' => $set + $table->data]);
    }

    // ------------------------------------------------------------------ pots

    /** A pot is put on the fire: everything it needs leaves the store room at once, and every plate from it costs the same. */
    public function pot(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['uuid' => 'required|uuid', 'name' => 'required|string|max:80', 'items' => 'required|array|min:1|max:10', 'items.*' => 'uuid', 'plates' => 'required|numeric|between:1,5000']);
        foreach (Record::where('kind', 'pot')->where('branch_id', Tenant::branch()->id)->where('is_active', true)->get() as $other) {
            $other->data['state'] === 'open' && array_intersect($other->data['items'], $d['items']) && throw new Refused('POT', "\"{$other->data['name']}\" হাঁড়ি আগে শেষ করুন।", "Finish the pot \"{$other->data['name']}\" first.");
        }
        $dish = Record::where('kind', 'item')->where('uuid', $d['items'][0])->firstOrFail();
        // The first size with one whole portion is what a plate is.
        $plate = collect($dish->data['variants'])->first(fn (array $v): bool => (float) ($v['portion'] ?? 1) === 1.0) ?? $dish->data['variants'][0];
        $needs = array_map(fn (float $qty): float => $qty * $d['plates'], $this->book()->dish($dish->uuid, $dish->data, $plate['id']));
        $uses = Stockroom::take($this->book(), $needs, 'use', $at, ['ref' => $d['uuid'], 'text' => $d['name']]);
        $cost = array_sum(array_column($uses, 'cost'));
        $pot = Record::create(['uuid' => $d['uuid'], 'kind' => 'pot', 'branch_id' => Tenant::branch()->id, 'member_id' => Tenant::member()?->id, 'day' => $at->format('Y-m-d'), 'data' => ['name' => $d['name'], 'items' => $d['items'], 'plates' => (float) $d['plates'], 'sold' => 0, 'left' => null, 'short' => null, 'state' => 'open', 'cost' => $cost, 'plate_cost' => $cost / $d['plates'], 'at' => $at->toIso8601String()]]);

        return ['pot' => $pot->uuid];
    }

    /** The pot is empty or the day is over. What should be there and is not, is written down. */
    public function potEnd(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['pot' => 'required|uuid', 'left' => 'required|numeric|between:0,5000', 'note' => 'nullable|string|max:200']);
        $pot = Record::where('kind', 'pot')->where('uuid', $d['pot'])->firstOrFail();
        $pot->data['state'] === 'open' || throw new Refused('CLOSED', 'এই হাঁড়ি আগেই শেষ হয়েছে।', 'This pot is finished already.');
        $pot->update(['data' => ['state' => 'done', 'left' => (float) $d['left'], 'short' => round($pot->data['plates'] - $pot->data['sold'] - $d['left'], 3), 'note' => $d['note'], 'ended_at' => $at->toIso8601String()] + $pot->data]);

        return ['short' => $pot->data['short']];
    }
}
