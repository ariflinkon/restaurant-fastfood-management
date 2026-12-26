<?php

namespace App\Services\Acts;

use App\Exceptions\Refused;
use App\Models\Bill;
use App\Models\Order;
use App\Models\Party;
use App\Models\Record;
use App\Services\Book;
use App\Support\Audits;
use App\Support\Calc;
use App\Support\Defaults;
use App\Support\In;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** Delivery platforms: their statement laid beside our own orders, and what was lost with them. */
class Platforms
{
    /** Less than one taka is rounding, not a mistake. */
    private const CLOSE = 100;

    /** Reads a statement and says for every order: right, missing, taken too much, or taken without a reason. Nothing is written into the book yet. */
    public function statement(array $data): array
    {
        $money = 'nullable|integer|between:-10000000000,10000000000';
        $d = In::read($data, ['uuid' => 'required|uuid', 'platform' => 'required|uuid', 'from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from', 'file' => 'nullable|string|max:160', 'rows' => 'required|array|min:1|max:5000', 'rows.*.no' => 'required|string|max:60', 'rows.*.gross' => $money, 'rows.*.commission' => $money, 'rows.*.vat' => $money, 'rows.*.fee' => $money, 'rows.*.other' => $money, 'rows.*.net' => $money, 'rows.*.why' => 'nullable|string|max:200']);
        $platform = Party::where('kind', 'platform')->where('uuid', $d['platform'])->firstOrFail();
        $old = Record::where('kind', 'statement')->where('uuid', $d['uuid'])->first();
        ($old->data['state'] ?? null) === 'settled' && throw new Refused('CLOSED', 'এই স্টেটমেন্টের টাকা আগেই বুঝে নেওয়া হয়েছে।', 'This statement is settled already.');
        $found = self::compare($platform, $d['rows'], $d['from'], $d['to']);
        $set = ['kind' => 'statement', 'ref' => $platform->uuid, 'day' => $d['to'], 'data' => ['from' => $d['from'], 'to' => $d['to'], 'file' => $d['file'], 'state' => 'open'] + $found];
        $old ? $old->update($set) : Record::create(['uuid' => $d['uuid'], 'branch_id' => Tenant::branch()->id, 'member_id' => Tenant::member()?->id] + $set);

        return ['statement' => $d['uuid'], 'counts' => $found['counts']];
    }

    /** @param list<array<string, mixed>> $rows @return array<string, mixed> */
    public static function compare(Party $platform, array $rows, string $from, string $to): array
    {
        $contract = $platform->data['contract'] ?? [];
        $clean = fn (?string $no): string => strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $no));
        $orders = Order::where('platform_id', $platform->id)->whereNotIn('state', ['refused', 'merged'])->where('day', '>=', CarbonImmutable::parse($from)->subDays(45)->format('Y-m-d'))->where('day', '<=', "$to 23:59:59")->get();
        $bills = Bill::whereIn('order_id', $orders->pluck('id'))->get()->groupBy('order_id');
        $ours = $orders->filter(fn (Order $o): bool => filled($o->data['platform_no'] ?? null))->keyBy(fn (Order $o): string => $clean($o->data['platform_no']));
        // An order that another statement paid is not missing here.
        $paid = Record::where(['kind' => 'statement', 'ref' => $platform->uuid])->get()->filter(fn (Record $r): bool => $r->data['state'] === 'settled')->flatMap(fn (Record $r): array => array_map(fn (array $row): string => $clean($row['no']), array_filter($r->data['rows'], fn (array $row): bool => $row['is'] !== 'missing')))->flip();
        [$out, $seen] = [[], []];
        foreach ($rows as $row) {
            $key = $clean($row['no']);
            $twice = isset($seen[$key]);
            $seen[$key] = true;
            $order = $ours[$key] ?? null;
            $gross = $order ? (int) ($bills[$order->id] ?? collect())->sum(fn (Bill $b): int => $b->total < 0 ? $b->total : $b->sub - $b->discount) : 0;
            $taken = abs((int) ($row['commission'] ?? 0)) + abs((int) ($row['vat'] ?? 0)) + abs((int) ($row['fee'] ?? 0));
            $other = abs((int) ($row['other'] ?? 0));
            $theirs = (int) ($row['gross'] ?? 0);
            $net = (int) ($row['net'] ?? $theirs - $taken - $other);
            // A statement that only tells the sum paid: the rest of the gross was taken.
            $all = $taken + $other > 0 || $theirs === 0 ? $taken + $other : max(0, $theirs - $net);
            $right = Calc::cut($gross ?: $theirs, $contract);
            $more = $all - $right;
            $less = $order && $theirs > 0 ? $gross - $theirs : 0;
            $is = match (true) {
                $twice => 'twice',
                $order === null => 'unknown',
                $order->state === 'cancelled' => 'cancelled',
                $less > self::CLOSE => 'low',                        // they count a smaller sale than ours
                $other > self::CLOSE && blank($row['why'] ?? null) => 'unexplained',
                $more > self::CLOSE => 'over',
                default => 'ok',
            };
            $out[] = ['no' => $row['no'], 'order' => $order?->uuid, 'day' => $order?->day->format('Y-m-d'), 'ours' => $gross, 'gross' => $theirs, 'taken' => $all, 'right' => $right, 'other' => $other, 'net' => $net, 'diff' => $is === 'ok' ? 0 : max(0, $more) + max(0, $less), 'why' => $row['why'] ?? null, 'is' => $is];
        }
        foreach ($ours as $key => $order) {
            if (! isset($seen[$key]) && ! isset($paid[$key]) && $order->state === 'closed' && $order->day->format('Y-m-d') >= $from && $order->day->format('Y-m-d') <= $to) {
                $gross = (int) ($bills[$order->id] ?? collect())->sum(fn (Bill $b): int => $b->total < 0 ? $b->total : $b->sub - $b->discount);
                $out[] = ['no' => $order->data['platform_no'], 'order' => $order->uuid, 'day' => $order->day->format('Y-m-d'), 'ours' => $gross, 'gross' => 0, 'taken' => 0, 'right' => $right = Calc::cut($gross, $contract), 'other' => 0, 'net' => 0, 'diff' => $gross - $right, 'why' => null, 'is' => 'missing'];
            }
        }
        $all = collect($out);

        return ['rows' => $out, 'counts' => $all->countBy('is')->all(), 'net' => (int) $all->sum('net'), 'taken' => (int) $all->sum('taken'), 'claim' => (int) $all->whereIn('is', ['missing', 'over', 'low', 'unexplained'])->sum('diff')];
    }

    /** The money of a statement has come: what they kept goes off their account, and what they paid lies in ours. */
    public function settle(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['statement' => 'required|uuid', 'account' => 'required|in:'.implode(',', Defaults::ACCOUNTS), 'amount' => 'required|integer|min:0', 'text' => 'nullable|string|max:200']);
        $r = Record::where('kind', 'statement')->where('uuid', $d['statement'])->firstOrFail();
        $r->data['state'] === 'settled' && throw new Refused('CLOSED', 'এই স্টেটমেন্টের টাকা আগেই বুঝে নেওয়া হয়েছে।', 'This statement is settled already.');
        $platform = Party::need($r->ref);
        $line = ['batch' => (string) Str::uuid(), 'party' => $platform, 'ref' => $r->uuid, 'text' => "{$r->data['from']} - {$r->data['to']}"];
        $r->data['taken'] !== 0 && Book::write('platform_cut', ['owed' => -$r->data['taken']] + $line, $at);
        $d['amount'] > 0 && Book::write('platform_paid', ['account' => $d['account'], 'money' => $d['amount'], 'owed' => -$d['amount']] + $line, $at);
        $r->update(['data' => ['state' => 'settled', 'paid' => $d['amount'], 'settled_at' => $at->toIso8601String()] + $r->data]);
        Audits::note('platform.settled', $platform->name, ['paid' => $d['amount'], 'net' => $r->data['net']]);

        return [];
    }

    /** A cancelled order, a fine or a refund at a platform: a line on its account that is never changed, with the picture of the packed food as proof. */
    public function loss(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['uuid' => 'required|uuid', 'platform' => 'required|uuid', 'order' => 'nullable|uuid', 'type' => 'required|in:cancelled,fine,refund', 'amount' => 'required|integer|min:1', 'text' => 'required|string|max:300', 'photo' => 'nullable|uuid']);
        $platform = Party::where('kind', 'platform')->where('uuid', $d['platform'])->firstOrFail();
        if (Record::byUuid($d['uuid'])) {
            return [];
        }
        Record::create(['uuid' => $d['uuid'], 'kind' => 'loss', 'branch_id' => Tenant::branch()->id, 'member_id' => Tenant::member()?->id, 'ref' => $platform->uuid, 'day' => $at->format('Y-m-d'), 'data' => array_diff_key($d, ['uuid' => 1])]);
        Book::write('platform_loss', ['party' => $platform, 'owed' => -$d['amount'], 'ref' => $d['order'] ?? $d['uuid'], 'text' => $d['text']], $at);

        return [];
    }
}
