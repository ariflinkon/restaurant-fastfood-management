<?php

namespace App\Services\Acts;

use App\Exceptions\Refused;
use App\Models\Branch;
use App\Models\Good;
use App\Models\Move;
use App\Models\Party;
use App\Models\Record;
use App\Models\Stock;
use App\Services\Book;
use App\Services\Cookbook;
use App\Services\Stockroom;
use App\Support\Audits;
use App\Support\Calc;
use App\Support\In;
use App\Support\Tenant;
use App\Support\Units;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** The store room: buying, wasting, counting, cooking half-ready goods, meals of the staff, and sending goods to another branch. */
class Store
{
    private const LINE = ['lines' => 'required|array|min:1|max:300', 'lines.*.good' => 'required|uuid', 'lines.*.qty' => 'required|numeric|min:0|max:100000000', 'lines.*.unit' => 'required|string|max:30'];

    public function good(array $data): array
    {
        $d = In::read($data, ['uuid' => 'required|uuid', 'name' => 'required|string|max:120', 'kind' => 'required|in:raw,semi,pack', 'category' => 'nullable|string|max:60', 'base' => 'required|in:g,ml,pcs', 'units' => 'nullable|array|max:10', 'units.*.name' => 'required|string|max:30', 'units.*.factor' => 'required|numeric|min:0.001|max:100000000',
            'low' => 'nullable|numeric|min:0', 'trim' => 'nullable|numeric|between:0,95', 'shelf_days' => 'nullable|integer|between:1,3650', 'is_active' => 'nullable|boolean', 'cost' => 'nullable|numeric|min:0']);
        $good = Good::byUuid($d['uuid']);
        $set = ['name' => $d['name'], 'kind' => $d['kind'], 'category' => $d['category'], 'units' => $d['units'] ?: null, 'low' => $d['low'] ?? 0, 'trim' => $d['trim'] ?? 0, 'shelf_days' => $d['shelf_days'], 'is_active' => $d['is_active'] ?? true];
        if ($good) {
            $good->base !== $d['base'] && Move::where('good_id', $good->id)->exists() && throw new Refused('BASE', 'হিসাব শুরু হয়ে গেছে, মাপের ধরন আর বদলানো যায় না।', 'It has been used already, so what it is measured in stays.');
            $good->update($set + ['base' => $d['base']]);
        } else {
            // A first price, so the cost of a dish is there before the first purchase.
            $good = Good::create(['uuid' => $d['uuid'], 'base' => $d['base'], 'avg_cost' => $d['cost'] ?? 0, 'last_cost' => $d['cost'] ?? 0] + $set);
        }

        return ['good' => $good->uuid];
    }

    /** A purchase: goods in, money out, and the rest is owed to the supplier. */
    public function buy(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['uuid' => 'required|uuid', 'supplier' => 'nullable|uuid', 'text' => 'nullable|string|max:200', 'photo' => 'nullable|uuid', 'bazar' => 'nullable|uuid', 'returned' => 'nullable|integer|min:0', 'transport' => 'nullable|integer|min:0', 'lines.*.price' => 'required|integer|between:0,10000000000', 'lines.*.expires_on' => 'nullable|date_format:Y-m-d'] + self::LINE + In::payments());
        if (Record::byUuid($d['uuid'])) {
            return ['purchase' => $d['uuid']];
        }
        $supplier = $d['supplier'] ? Party::where('kind', 'supplier')->where('uuid', $d['supplier'])->firstOrFail() : null;
        [$sum, $lines] = [0, []];
        foreach ($d['lines'] as $l) {
            if ($l['qty'] <= 0) {
                continue;
            }
            $good = Good::need($l['good']);
            $before = $good->last_cost;
            $qty = $l['qty'] * Units::factor($good, $l['unit']);
            Stockroom::move($good, $qty, 'buy', $at, ['party_id' => $supplier?->id, 'cost' => $l['price'], 'ref' => $d['uuid'], 'expires_on' => $l['expires_on'] ?? null]);
            $sum += $l['price'];
            $lines[] = ['good' => $good->uuid, 'name' => $good->name, 'qty' => (float) $l['qty'], 'unit' => $l['unit'], 'price' => $l['price'], 'base' => $qty, 'before' => $before];
        }
        $transport = (int) $d['transport'];
        $paid = In::sum($d['payments']);
        $paid > $sum + $transport && throw new Refused('TOO_MUCH', 'কেনা দামের চেয়ে বেশি টাকা লেখা হয়েছে।', 'More money than the goods cost.');
        $due = $sum + $transport - $paid;
        $due > 0 && $supplier === null && throw new Refused('WHO', 'বাকি থাকলে সাপ্লায়ার বাছুন।', 'Choose the supplier to leave a part unpaid.');
        // Every payment is split into what the goods cost and the way home, so the transport is a cost of the day.
        $batch = (string) Str::uuid();
        foreach ($d['payments'] ?? [] as $p) {
            $way = min($transport, $p['amount']);
            $transport -= $way;
            $way > 0 && Book::write('expense', ['batch' => $batch, 'account' => $p['account'], 'money' => -$way, 'category' => 'যাতায়াত', 'ref' => $d['uuid']], $at);
            $p['amount'] > $way && Book::write('purchase', ['batch' => $batch, 'account' => $p['account'], 'money' => $way - $p['amount'], 'ref' => $d['uuid'], 'text' => $d['text']], $at);
        }
        $due > 0 && Book::write('purchase', ['batch' => $batch, 'party' => $supplier, 'owed' => -$due, 'ref' => $d['uuid'], 'text' => $d['text']], $at);
        Record::create(['uuid' => $d['uuid'], 'kind' => 'purchase', 'branch_id' => Tenant::branch()->id, 'member_id' => Tenant::member()?->id, 'day' => $at->format('Y-m-d'), 'ref' => $supplier?->uuid, 'data' => ['lines' => $lines, 'total' => $sum, 'transport' => (int) $d['transport'], 'paid' => $paid, 'due' => $due, 'text' => $d['text'], 'photo' => $d['photo'], 'bazar' => $d['bazar'], 'at' => $at->toIso8601String()]]);
        if ($d['bazar'] && ($bazar = Record::where('kind', 'bazar')->where('uuid', $d['bazar'])->first())) {
            $bazar->update(['data' => ['state' => 'done', 'spent' => $sum + (int) $d['transport'], 'returned' => $d['returned'], 'purchase' => $d['uuid']] + $bazar->data]);
        }

        return ['purchase' => $d['uuid']];
    }

    public function waste(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, self::LINE + ['why' => 'required|in:spoiled,burnt,returned,dropped,expired', 'text' => 'nullable|string|max:150']);
        foreach ($d['lines'] as $l) {
            $good = Good::need($l['good']);
            Stockroom::move($good, -$l['qty'] * Units::factor($good, $l['unit']), 'waste', $at, ['text' => trim("{$d['why']} {$d['text']}")]);
        }

        return [];
    }

    /** What staff and the owner eat is neither sold nor stolen: a page of its own, by dish or by goods. */
    public function meal(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['who' => 'required|in:staff,owner', 'text' => 'nullable|string|max:150', 'dishes' => 'nullable|array|max:50', 'dishes.*.item' => 'required|uuid', 'dishes.*.variant' => 'nullable|string|max:40', 'dishes.*.qty' => 'required|numeric|between:0.1,1000', 'lines' => 'nullable|array|max:100', 'lines.*.good' => 'required|uuid', 'lines.*.qty' => 'required|numeric|min:0', 'lines.*.unit' => 'required|string|max:30']);
        $book = new Cookbook;
        foreach ($d['dishes'] ?? [] as $dish) {
            $item = Record::where('kind', 'item')->where('uuid', $dish['item'])->firstOrFail();
            Stockroom::take($book, array_map(fn (float $q): float => $q * $dish['qty'], $book->dish($item->uuid, $item->data, $dish['variant'] ?? null)), $d['who'], $at, ['text' => trim("{$item->data['name']} × {$dish['qty']} {$d['text']}")]);
        }
        foreach ($d['lines'] ?? [] as $l) {
            $good = Good::need($l['good']);
            Stockroom::take($book, [$good->uuid => $l['qty'] * Units::factor($good, $l['unit'])], $d['who'], $at, ['text' => $d['text']]);
        }

        return [];
    }

    /** What the book says and what is there. The difference is a line of its own, with its price. */
    public function count(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, self::LINE + ['uuid' => 'required|uuid', 'text' => 'nullable|string|max:200']);
        [$lines, $lost] = [[], 0];
        foreach ($d['lines'] as $l) {
            $good = Good::need($l['good']);
            $real = $l['qty'] * Units::factor($good, $l['unit']);
            $paper = (float) (Stock::where(['branch_id' => Tenant::branch()->id, 'good_id' => $good->id])->value('qty') ?? 0);
            $diff = round($real - $paper, 4);
            $cost = Calc::round($diff * $good->avg_cost);
            abs($diff) > 0.0001 && Stockroom::move($good, $diff, 'count', $at, ['cost' => $cost, 'ref' => $d['uuid']]);
            $lost += min(0, $cost);
            $lines[] = ['good' => $good->uuid, 'name' => $good->name, 'base' => $good->base, 'paper' => $paper, 'real' => $real, 'diff' => $diff, 'cost' => $cost];
        }
        Record::create(['uuid' => $d['uuid'], 'kind' => 'count', 'branch_id' => Tenant::branch()->id, 'member_id' => Tenant::member()?->id, 'day' => $at->format('Y-m-d'), 'data' => ['lines' => $lines, 'lost' => -$lost, 'text' => $d['text'], 'at' => $at->toIso8601String()]]);
        $lost < 0 && Audits::note('stock.count', null, ['lost' => -$lost]);

        return ['count' => $d['uuid'], 'lost' => -$lost];
    }

    /** Spice mix, sauce, dough, minced meat: the parts go out, the ready thing comes in with what they cost. */
    public function make(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['good' => 'required|uuid', 'qty' => 'required|numeric|min:0.001', 'unit' => 'required|string|max:30']);
        $good = Good::need($d['good']);
        $book = new Cookbook;
        $qty = $d['qty'] * Units::factor($good, $d['unit']);
        $needs = $book->making($good, $qty) ?? throw new Refused('RECIPE', "\"$good->name\" এর রেসিপি আগে লিখুন।", "Write the recipe of $good->name first.");
        $uses = Stockroom::take($book, $needs, 'make', $at, ['text' => $good->name]);
        Stockroom::move($good->refresh(), $qty, 'make', $at, ['cost' => array_sum(array_column($uses, 'cost'))]);

        return ['cost' => array_sum(array_column($uses, 'cost'))];
    }

    // ------------------------------------------------------------------ between branches

    public function send(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, self::LINE + ['uuid' => 'required|uuid', 'to' => 'required|uuid', 'text' => 'nullable|string|max:200']);
        $to = Branch::need($d['to']);
        $to->id === Tenant::branch()->id && throw new Refused('SAME', 'অন্য শাখা বাছুন।', 'Choose another branch.');
        $lines = [];
        foreach ($d['lines'] as $l) {
            $good = Good::need($l['good']);
            $qty = $l['qty'] * Units::factor($good, $l['unit']);
            $cost = Calc::round($qty * $good->avg_cost);
            Stockroom::move($good, -$qty, 'send', $at, ['cost' => -$cost, 'ref' => $d['uuid'], 'text' => $to->name]);
            $lines[] = ['good' => $good->uuid, 'name' => $good->name, 'qty' => (float) $l['qty'], 'unit' => $l['unit'], 'base' => $qty, 'cost' => $cost, 'got' => null];
        }
        Record::create(['uuid' => $d['uuid'], 'kind' => 'transfer', 'branch_id' => Tenant::branch()->id, 'member_id' => Tenant::member()?->id, 'ref' => $to->uuid, 'day' => $at->format('Y-m-d'), 'data' => ['from' => Tenant::branch()->uuid, 'to' => $to->uuid, 'state' => 'sent', 'lines' => $lines, 'text' => $d['text'], 'at' => $at->toIso8601String()]]);

        return ['transfer' => $d['uuid']];
    }

    /** What did not arrive is waste of the way, seen by both sides. */
    public function receive(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['transfer' => 'required|uuid', 'lines' => 'required|array', 'lines.*' => 'required|numeric|min:0']);
        $r = Record::where('kind', 'transfer')->where('uuid', $d['transfer'])->firstOrFail();
        $to = Branch::need($r->data['to']);
        $r->data['state'] === 'sent' || throw new Refused('CLOSED', 'এই মাল আগেই বুঝে নেওয়া হয়েছে।', 'These goods were taken already.');
        Tenant::member() && Tenant::member()->role !== 'owner' && $to->id !== Tenant::branch()->id && throw new Refused('NOT_ALLOWED', 'মাল যে শাখায় গেছে সেখান থেকে বুঝে নিন।', 'Only the branch the goods went to can take them.', 403);
        $lines = $r->data['lines'];
        foreach ($lines as $n => $l) {
            $got = min((float) ($d['lines'][$n] ?? $l['qty']), $l['qty']);
            $share = $l['qty'] > 0 ? $got / $l['qty'] : 0;
            $good = Good::need($l['good']);
            $more = ['branch_id' => $to->id, 'ref' => $r->uuid];
            Stockroom::move($good, $l['base'], 'receive', $at, ['cost' => $l['cost']] + $more);
            $share < 1 && Stockroom::move($good, -$l['base'] * (1 - $share), 'waste', $at, ['cost' => -Calc::round($l['cost'] * (1 - $share)), 'text' => 'dropped পথে কম'] + $more);
            $lines[$n]['got'] = $got;
        }
        $r->update(['data' => ['state' => 'received', 'lines' => $lines, 'received_at' => $at->toIso8601String()] + $r->data]);

        return [];
    }

    /** What a party or catering used, by its dishes and the number of guests. */
    public function event(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['event' => 'required|uuid']);
        $event = Record::where('kind', 'event')->where('uuid', $d['event'])->firstOrFail();
        ($event->data['used'] ?? null) !== null && throw new Refused('TWICE', 'এই অনুষ্ঠানের মাল আগেই স্টক থেকে কমানো হয়েছে।', 'The goods of this event were taken already.');
        $uses = Stockroom::take($book = new Cookbook, self::eventNeeds($book, $event->data), 'event', $at, ['ref' => $event->uuid, 'text' => $event->data['title']]);
        $event->update(['data' => ['used' => array_sum(array_column($uses, 'cost'))] + $event->data]);

        return ['cost' => $event->data['used']];
    }

    /** @param array<string, mixed> $e @return array<string, float> */
    public static function eventNeeds(Cookbook $book, array $e): array
    {
        $needs = [];
        $dishes = Record::where('kind', 'item')->whereIn('uuid', array_column($e['items'] ?? [], 'item'))->get()->keyBy('uuid');
        foreach ($e['items'] ?? [] as $line) {
            if ($dish = $dishes[$line['item']] ?? null) {
                foreach ($book->dish($dish->uuid, $dish->data, $line['variant'] ?? null) as $good => $qty) {
                    $needs[$good] = ($needs[$good] ?? 0) + $qty * $line['qty'] * $e['guests'];
                }
            }
        }

        return $needs;
    }
}
