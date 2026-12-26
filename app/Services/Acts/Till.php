<?php

namespace App\Services\Acts;

use App\Exceptions\Refused;
use App\Models\Bill;
use App\Models\Member;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\Record;
use App\Models\Shift;
use App\Services\Book;
use App\Services\Doors;
use App\Services\Messenger;
use App\Support\Audits;
use App\Support\Calc;
use App\Support\Counter;
use App\Support\Defaults;
use App\Support\In;
use App\Support\Money;
use App\Support\Offers;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Bills, money given back, and the drawer. A bill that is closed is never changed. */
class Till
{
    /** Closes a bill for all dishes of an order, or for some of them when the guests pay apart. */
    public function bill(array $data, CarbonImmutable $at): array
    {
        $money = 'nullable|integer|between:0,10000000000';
        $d = In::read($data, ['uuid' => 'required|uuid', 'order' => 'required|uuid', 'no' => 'nullable|string|max:20', 'lines' => 'required|array|min:1|max:200', 'lines.*.line' => 'required|uuid', 'lines.*.qty' => 'required|numeric|min:0.01', 'discount' => $money, 'offer' => 'nullable|uuid', 'offer_off' => $money, 'points' => 'nullable|integer|min:0', 'birthday' => $money,
            'service_pct' => 'nullable|numeric|between:0,50', 'packing' => $money, 'fee' => $money, 'tips' => $money, 'vat_rate' => 'nullable|numeric|between:0,50', 'vat_in' => 'nullable|boolean', 'total' => $money, 'party' => 'nullable|uuid', 'approve' => 'nullable|array', 'reason' => 'nullable|string|max:200',
            'payments' => 'nullable|array|max:20', 'payments.*.account' => 'required|in:rider,'.implode(',', Defaults::ACCOUNTS), 'payments.*.amount' => 'required|integer|min:1|max:10000000000', 'payments.*.trx' => 'nullable|string|max:60', 'payments.*.who' => 'nullable|integer|between:1,60',
            'split' => 'nullable|array:way,parts', 'split.way' => 'nullable|in:equal,items,amount', 'split.parts' => 'nullable|integer|between:1,60', 'buyer' => 'nullable|array:name,address,bin', 'buyer.*' => 'nullable|string|max:200', 'efd' => 'nullable|string|max:60']);
        if ($there = Bill::byUuid($d['uuid'])) {
            return ['bill' => $there->uuid, 'no' => $there->no];
        }
        $order = Order::need($d['order']);
        $order->state === 'open' || throw new Refused('CLOSED', "অর্ডার {$order->no} এর বিল আগেই হয়েছে।", "Order {$order->no} is closed already.");
        $platform = $order->platform_id ? Party::find($order->platform_id) : null;
        $party = $d['party'] ? Party::need($d['party']) : ($order->party_id ? Party::find($order->party_id) : null);
        [$lines, $cost, $sub] = $this->lines($order, $d['lines']);
        $discount = $this->discount($d, $lines, $sub, $party, $at);
        $sums = Calc::bill(['sub' => $sub, 'discount' => $discount['all'], 'service_pct' => $d['service_pct'] ?? 0, 'packing' => $d['packing'] ?? 0, 'fee' => $d['fee'] ?? 0, 'tips' => $d['tips'] ?? 0, 'vat_rate' => $d['vat_rate'] ?? 0, 'vat_in' => $d['vat_in'] ?? true]);
        if ($d['total'] !== null && $d['total'] !== $sums['total']) {
            throw new Refused('TOTAL', 'বিলের হিসাব মেলেনি। আবার খুলে দেখুন।', 'The sums of the bill do not agree. Open it again.');
        }
        $paid = In::sum($d['payments']);
        $paid > $sums['total'] && throw new Refused('TOO_MUCH', 'বিলের চেয়ে বেশি টাকা নেওয়া হয়েছে।', 'More money than the bill.');
        $due = $sums['total'] - $paid;
        $owes = $platform ?? $party;
        $due > 0 && $owes === null && throw new Refused('WHO', 'বাকি রাখতে কাস্টমারের নাম ও মোবাইল দিন।', 'Name the customer to leave a part unpaid.');
        $no = $this->number($d['no']);
        $bill = Bill::create(['uuid' => $d['uuid'], 'branch_id' => $order->branch_id, 'order_id' => $order->id, 'party_id' => $party?->id, 'platform_id' => $platform?->id, 'member_id' => Tenant::member()?->id, 'waiter_id' => $order->member_id, 'shift_id' => Shift::where('branch_id', $order->branch_id)->whereNull('closed_at')->value('id'), 'no' => $no, 'token' => Str::random(24),
            'type' => $order->type, 'source' => $order->source, 'tables' => $order->tables, 'lines' => $lines, 'why' => array_filter($discount['why']) ?: null, 'vat_rate' => $d['vat_rate'] ?? 0, 'vat_in' => $d['vat_in'] ?? true, 'paid' => $paid, 'due' => $due, 'cost' => $cost, 'cut' => $platform ? Calc::cut($sub - $sums['discount'], $platform->data['contract'] ?? null) : 0,
            'payments' => $d['payments'] ?: null, 'split' => $d['split'], 'buyer' => array_filter($d['buyer'] ?? []) ?: null, 'efd' => $d['efd'], 'minutes' => (int) $order->at->diffInMinutes($at, true), 'at' => $at, 'day' => $at->format('Y-m-d')] + $sums);
        $batch = (string) Str::uuid();
        foreach ($d['payments'] ?? [] as $p) {
            if ($p['account'] === 'rider') {
                // The rider carries it until he hands it over.
                $rider = $order->rider_id ? Member::find($order->rider_id) : throw new Refused('RIDER', 'আগে রাইডার ঠিক করুন।', 'Choose the rider first.');
                Book::write('rider_cash', ['batch' => $batch, 'branch_id' => $order->branch_id, 'party' => Accounts::staff($rider), 'owed' => $p['amount'], 'ref' => $bill->uuid, 'text' => $no], $at);
            } else {
                Book::write('sale', ['batch' => $batch, 'branch_id' => $order->branch_id, 'account' => $p['account'], 'money' => $p['amount'], 'ref' => $bill->uuid, 'text' => trim("$no ".($p['trx'] ?? ''))], $at);
            }
        }
        $due > 0 && Book::write($platform ? 'platform_sale' : 'sale_due', ['batch' => $batch, 'branch_id' => $order->branch_id, 'party' => $owes, 'owed' => $due, 'ref' => $bill->uuid, 'text' => $no], $at);
        $party && ! $platform && $this->customer($party, $bill, (int) $d['points'], $at);
        $this->finish($order, $at);
        $party && $order->type !== 'platform' && app(Messenger::class)->auto('bill', $party->phone, ['no' => $no, 'total' => Money::taka($bill->total), 'link' => url("b/$bill->token")], "bill:$bill->uuid");

        return ['bill' => $bill->uuid, 'no' => $no];
    }

    /** @param list<array{line: string, qty: float}> $asked @return array{0: list<array<string, mixed>>, 1: int, 2: int} */
    private function lines(Order $order, array $asked): array
    {
        $rows = OrderItem::where('order_id', $order->id)->where('state', '!=', 'cancelled')->get();
        $items = Record::where('kind', 'item')->whereIn('uuid', $rows->pluck('item'))->get()->keyBy('uuid');
        [$lines, $cost, $sub] = [[], 0, 0];
        foreach ($asked as $a) {
            $row = $rows->firstWhere('uuid', $a['line']) ?? throw new Refused('LINE', 'একটি আইটেম এই অর্ডারে নেই।', 'One dish is not in this order.');
            in_array($row->state, ['held', 'asked'], true) && throw new Refused('HELD', "\"$row->name\" এখনো রান্নাঘরে পাঠানো হয়নি।", "\"$row->name\" was not sent to the kitchen yet.");
            $a['qty'] > $row->qty - $row->billed + 0.0001 && throw new Refused('BILLED', "\"$row->name\" এর বিল আগেই হয়েছে।", "\"$row->name\" is on a bill already.");
            $all = $row->cost + ($row->is_combo ? (int) $rows->where('parent', $row->uuid)->sum('cost') : 0);
            $part = Calc::round($all * $a['qty'] / $row->qty);
            $lines[] = ['line' => $row->uuid, 'item' => $row->item, 'variant' => $row->variant, 'name' => $row->name, 'addons' => array_column($row->addons ?? [], 'name') ?: null, 'qty' => (float) $a['qty'], 'price' => $row->price, 'cost' => $part, 'category' => $items[$row->item]->data['category'] ?? null, 'by' => $row->member_id];
            $sub += Calc::round($row->price * $a['qty']);
            $cost += $part;
            $row->update(['billed' => round($row->billed + $a['qty'], 3)]);
        }

        return [$lines, $cost, $sub];
    }

    /** What an offer, points and a birthday take off is a rule of the shop. What somebody takes off by hand has a limit. @return array{all: int, why: array<string, mixed>} */
    private function discount(array $d, array $lines, int $sub, ?Party $party, CarbonImmutable $at): array
    {
        $loyalty = Tenant::shop()->setting('loyalty');
        $why = ['reason' => $d['reason']];
        $offered = 0;
        if ($d['offer'] && $d['offer_off']) {
            $offer = Record::where('kind', 'offer')->where('uuid', $d['offer'])->firstOrFail();
            $right = Offers::discount($offer, $lines, $at);
            $d['offer_off'] > $right && throw new Refused('OFFER', "\"{$offer->data['name']}\" অফারটি এই বিলে চলে না।", "The offer {$offer->data['name']} does not count for this bill.");
            $offer->update(['data' => ['used' => ($offer->data['used'] ?? 0) + 1] + $offer->data]);
            $offered += $d['offer_off'];
            $why['offer'] = $offer->data['name'];
        }
        if ($d['points']) {
            $party && $loyalty['on'] && $party->points >= $d['points'] || throw new Refused('POINTS', 'কাস্টমারের এত পয়েন্ট নেই।', 'The customer does not have so many points.');
            $offered += $d['points'] * (int) $loyalty['value'];
            $why['points'] = $d['points'];
        }
        if ($d['birthday']) {
            $party?->birthday && abs($party->birthday->setYear($at->year)->diffInDays($at->startOfDay(), false)) <= 3 && $d['birthday'] <= Calc::round($sub * $loyalty['birthday'] / 100) + 1 || throw new Refused('BIRTHDAY', 'জন্মদিনের ছাড় এখন চলে না।', 'The birthday discount does not count now.');
            $offered += $d['birthday'];
            $why['birthday'] = true;
        }
        $hand = (int) $d['discount'];
        $limit = Tenant::member()?->discountLimit() ?? 0;
        if ($hand > 0 && $hand > Calc::round($sub * $limit / 100) + 100) {
            $by = Doors::approve($d['approve'], null, $sub > 0 ? $hand * 100 / $sub : 0);
            $why['allowed'] = $by->name;
        }
        $hand > 0 && Audits::note('bill.discount', null, ['order' => $d['order'], 'amount' => $hand, 'of' => $sub] + array_filter($why));

        return ['all' => min($sub, $hand + $offered), 'why' => $why + ['hand' => $hand]];
    }

    /** The numbers of one device follow each other without a gap. */
    private function number(?string $sent): string
    {
        if ($sent === null || ! preg_match('/^([A-Z]{1,4})-(\d{1,12})$/', $sent, $m)) {
            return 'Q-'.Counter::next('bill:Q');
        }
        $last = (int) DB::table('counters')->where(['shop_id' => Tenant::id(), 'name' => "bill:$m[1]"])->value('value');
        $n = (int) $m[2];
        $n <= $last && throw new Refused('NUMBER', "বিল নম্বর $sent আগেই ব্যবহার হয়েছে।", "The bill number $sent was used already.", 422, ['next' => $last + 1]);
        $n > $last + 1 && Audits::note('bill.gap', $sent, ['expected' => "$m[1]-".($last + 1)]);
        DB::table('counters')->updateOrInsert(['shop_id' => Tenant::id(), 'name' => "bill:$m[1]"], ['value' => $n]);

        return $sent;
    }

    private function customer(Party $party, Bill $bill, int $used, CarbonImmutable $at): void
    {
        $loyalty = Tenant::shop()->setting('loyalty');
        $party->refresh();
        $data = $party->data ?? [];
        if ($loyalty['stamp_on']) {
            foreach ($bill->lines as $l) {
                if (! $loyalty['stamp_category'] || $l['category'] === $loyalty['stamp_category']) {
                    $data['stamps'] = ($data['stamps'] ?? 0) + (int) $l['qty'];
                }
            }
        }
        foreach ($bill->lines as $l) {
            $data['likes'][$l['item']] = ($data['likes'][$l['item']] ?? 0) + $l['qty'];
        }
        arsort($data['likes']);
        $data['likes'] = array_slice($data['likes'], 0, 12, true);
        $party->update(['points' => $party->points - $used + ($loyalty['on'] && $loyalty['per'] > 0 ? intdiv($bill->total, (int) $loyalty['per']) : 0), 'visits' => $party->visits + 1, 'spent' => $party->spent + $bill->total, 'last_at' => $at, 'data' => $data]);
    }

    /** A card with ten stamps is changed for one free: the stamps go, and the bill has the discount. */
    public function stamps(array $data): array
    {
        $party = Party::need(In::read($data, ['party' => 'required|uuid'])['party']);
        $need = (int) Tenant::shop()->setting('loyalty')['stamp_buy'];
        ($party->data['stamps'] ?? 0) >= $need || throw new Refused('STAMPS', 'কার্ড এখনো পূর্ণ হয়নি।', 'The card is not full yet.');
        $party->update(['data' => ['stamps' => $party->data['stamps'] - $need] + $party->data]);
        Audits::note('stamps.used', $party->name);

        return [];
    }

    /** Everything is on a bill: the order is closed and its tables wait to be cleaned. */
    private function finish(Order $order, CarbonImmutable $at): void
    {
        $left = OrderItem::where('order_id', $order->id)->where('state', '!=', 'cancelled')->whereNull('parent')->get()->contains(fn (OrderItem $i): bool => $i->billed < $i->qty - 0.0001);
        if (! $left) {
            $order->update(['state' => 'closed', 'closed_at' => $at]);
            foreach ($order->tables ?? [] as $table) {
                Kitchen::table($table, ['dirty' => true, 'seated_at' => null]);
            }
        }
    }

    /** Money given back. The bill stays; this one has a number of its own and a minus. */
    public function refund(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['uuid' => 'required|uuid', 'bill' => 'required|uuid', 'no' => 'nullable|string|max:20', 'amount' => 'required|integer|min:1', 'lines' => 'nullable|array|max:200', 'lines.*.i' => 'required|integer|min:0', 'lines.*.qty' => 'required|numeric|min:0.01', 'reason' => 'required|string|max:200', 'approve' => 'nullable|array'] + In::payments());
        if ($there = Bill::byUuid($d['uuid'])) {
            return ['bill' => $there->uuid, 'no' => $there->no];
        }
        $of = Bill::need($d['bill']);
        $of->refund_of_id !== null && throw new Refused('REFUND', 'রিফান্ডের ওপর রিফান্ড হয় না।', 'This is money given back already.');
        $back = -(int) Bill::where('refund_of_id', $of->id)->sum('total');
        $d['amount'] > $of->total - $back && throw new Refused('TOO_MUCH', 'বিলের চেয়ে বেশি ফেরত দেওয়া যায় না।', 'More than was paid.');
        $by = Doors::approve($d['approve'], 'void');
        $owes = $of->platform_id ? Party::find($of->platform_id) : ($of->party_id ? Party::find($of->party_id) : null);
        $out = In::sum($d['payments']);
        $out <= $d['amount'] && ($out === $d['amount'] || ($owes && $of->due > 0)) || throw new Refused('SUM', 'ফেরতের টাকা মেলেনি।', 'The money given back does not agree.');
        $share = $d['amount'] / $of->total;
        $lines = array_map(fn (array $l): array => ['qty' => -(float) $l['qty'], 'cost' => 0] + ($of->lines[$l['i']] ?? throw new Refused('LINE', 'আইটেম পাওয়া যায়নি।', 'The dish was not found.')), $d['lines'] ?? []);
        $bill = Bill::create(['uuid' => $d['uuid'], 'refund_of_id' => $of->id, 'branch_id' => $of->branch_id, 'order_id' => $of->order_id, 'party_id' => $of->party_id, 'platform_id' => $of->platform_id, 'member_id' => Tenant::member()?->id, 'waiter_id' => $of->waiter_id, 'shift_id' => Shift::where('branch_id', $of->branch_id)->whereNull('closed_at')->value('id'), 'no' => $no = $this->number($d['no']), 'token' => Str::random(24),
            'type' => $of->type, 'source' => $of->source, 'tables' => $of->tables, 'lines' => $lines, 'sub' => -$d['amount'], 'vat_rate' => $of->vat_rate, 'vat_in' => $of->vat_in, 'vat' => -Calc::round($of->vat * $share), 'total' => -$d['amount'], 'paid' => -$out, 'due' => $out - $d['amount'], 'cost' => 0, 'cut' => -Calc::round($of->cut * $share), 'payments' => $d['payments'] ?: null, 'reason' => $d['reason'], 'at' => $at, 'day' => $at->format('Y-m-d')]);
        $batch = (string) Str::uuid();
        foreach ($d['payments'] ?? [] as $p) {
            Book::write('refund', ['batch' => $batch, 'branch_id' => $of->branch_id, 'account' => $p['account'], 'money' => -$p['amount'], 'ref' => $bill->uuid, 'text' => "$no ← $of->no"], $at);
        }
        $out < $d['amount'] && Book::write('refund', ['batch' => $batch, 'branch_id' => $of->branch_id, 'party' => $owes, 'owed' => $out - $d['amount'], 'ref' => $bill->uuid, 'text' => "$no ← $of->no"], $at);
        Audits::note('bill.refund', $of->no, ['amount' => $d['amount'], 'reason' => $d['reason'], 'allowed' => $by->name]);

        return ['bill' => $bill->uuid, 'no' => $no];
    }

    // ------------------------------------------------------------------ the drawer

    public function open(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['uuid' => 'required|uuid', 'opening' => 'required|integer|between:0,10000000000', 'notes' => 'nullable|array']);
        Shift::where('branch_id', Tenant::branch()->id)->whereNull('closed_at')->exists() && throw new Refused('OPEN', 'শিফট আগেই খোলা আছে।', 'A shift is open already.');
        $has = Book::balance('cash', Tenant::branch()->id);
        $shift = Shift::create(['uuid' => $d['uuid'], 'branch_id' => Tenant::branch()->id, 'opened_by' => Tenant::member()?->id, 'opened_at' => $at, 'opening' => $d['opening'], 'notes' => ['open' => $d['notes']]]);
        // The book follows the drawer: what is more or less than yesterday is a line of its own.
        $d['opening'] !== $has && Book::write('drawer', ['account' => 'cash', 'money' => $d['opening'] - $has, 'ref' => $shift->uuid, 'text' => 'শিফট খোলার সময় গোনা টাকা'], $at);

        return ['shift' => $shift->uuid];
    }

    public function close(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['shift' => 'required|uuid', 'counted' => 'required|integer|between:0,10000000000', 'notes' => 'nullable|array', 'text' => 'nullable|string|max:300']);
        $shift = Shift::need($d['shift']);
        $shift->closed_at !== null && throw new Refused('CLOSED', 'শিফট আগেই বন্ধ হয়েছে।', 'The shift is closed already.');
        $expected = Book::balance('cash', $shift->branch_id);
        $diff = $d['counted'] - $expected;
        $diff !== 0 && Book::write('drawer', ['branch_id' => $shift->branch_id, 'account' => 'cash', 'money' => $diff, 'ref' => $shift->uuid, 'text' => $diff < 0 ? 'ক্যাশে কম' : 'ক্যাশে বেশি'], $at);
        $shift->update(['closed_by' => Tenant::member()?->id, 'closed_at' => $at, 'counted' => $d['counted'], 'expected' => $expected, 'diff' => $diff, 'notes' => ['close' => $d['notes']] + ($shift->notes ?? []), 'text' => $d['text']]);
        $diff !== 0 && Audits::note('shift.diff', null, ['diff' => $diff, 'expected' => $expected, 'counted' => $d['counted']]);

        return ['expected' => $expected, 'diff' => $diff];
    }
}
