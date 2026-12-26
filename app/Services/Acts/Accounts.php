<?php

namespace App\Services\Acts;

use App\Exceptions\Refused;
use App\Models\Entry;
use App\Models\Member;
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

/** People with an account, money in and out, wages. */
class Accounts
{
    public function party(array $data): array
    {
        $d = In::read($data, ['uuid' => 'required|uuid', 'kind' => 'required|in:customer,office,supplier,platform', 'name' => 'required|string|max:120', 'phone' => 'nullable|string|max:20', 'address' => 'nullable|string|max:300', 'birthday' => 'nullable|date_format:Y-m-d', 'is_active' => 'nullable|boolean', 'note' => 'nullable|string|max:500',
            'contract' => 'nullable|array:commission,vat,pay,tab,other,pay_days', 'contract.*' => 'nullable|numeric|between:0,100000000']);
        $me = Tenant::member();
        $need = ['supplier' => 'stock', 'platform' => 'platforms'][$d['kind']] ?? null;
        $me && $need && ! $me->can($need) && throw new Refused('NOT_ALLOWED', 'এই কাজের অনুমতি আপনার নেই।', 'You are not allowed to do that.', 403);
        $party = Party::byUuid($d['uuid']);
        $phone = $d['kind'] === 'platform' ? $d['phone'] : In::phone($d['phone']);
        // The same number written down on two phones is one customer.
        $party ??= $phone && in_array($d['kind'], ['customer', 'office'], true) ? Party::where('phone', $phone)->whereIn('kind', ['customer', 'office'])->first() : null;
        $extra = $party->data ?? [];
        array_key_exists('contract', $data) && $extra['contract'] = $d['contract'];
        array_key_exists('note', $data) && $extra['note'] = $d['note'];
        $set = ['name' => $d['name'], 'phone' => $phone ?? $party?->phone, 'address' => $d['address'] ?? $party?->address, 'birthday' => $d['birthday'] ?? $party?->birthday, 'is_active' => $d['is_active'] ?? true, 'data' => $extra ?: null];
        if ($party) {
            $party->kind === 'staff' && throw new Refused('NOT_ALLOWED', 'এটি এখানে বদলানো যায় না।', 'This cannot be changed here.');
            isset($extra['contract']) && ($party->data['contract'] ?? null) != $extra['contract'] && Audits::note('platform.contract', $party->name, ['before' => $party->data['contract'] ?? null, 'after' => $extra['contract']]);
            $party->update($set + ['kind' => $d['kind']]);
        } else {
            $party = Party::create(['uuid' => $d['uuid'], 'kind' => $d['kind']] + $set);
        }

        return ['party' => $party->uuid];
    }

    /** The account of one of the staff: wages, advances, and money a rider carries. */
    public static function staff(Member $m): Party
    {
        return Party::where('kind', 'staff')->where('data->member', $m->uuid)->first() ?? Party::create(['kind' => 'staff', 'name' => $m->name, 'phone' => $m->phone, 'data' => ['member' => $m->uuid]]);
    }

    /** A customer, a platform or a rider gives money. */
    public function collect(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['party' => 'required|uuid', 'text' => 'nullable|string|max:300', 'ref' => 'nullable|string|max:60', 'kind' => 'nullable|in:collect,deposit,rider_paid'] + In::payments());
        $party = Party::need($d['party']);
        In::sum($d['payments']) > 0 || throw new Refused('SUM', 'টাকার পরিমাণ লিখুন।', 'Write the amount.');
        Book::pay($d['kind'] ?? 'collect', $d['payments'], 1, ['batch' => $batch = (string) Str::uuid(), 'party' => $party, 'text' => $d['text'], 'ref' => $d['ref']], $at);

        return ['batch' => $batch];
    }

    public function pay(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['party' => 'required|uuid', 'text' => 'nullable|string|max:300', 'ref' => 'nullable|string|max:60'] + In::payments());
        In::sum($d['payments']) > 0 || throw new Refused('SUM', 'টাকার পরিমাণ লিখুন।', 'Write the amount.');
        Book::pay('pay', $d['payments'], -1, ['batch' => $batch = (string) Str::uuid(), 'party' => Party::need($d['party']), 'text' => $d['text'], 'ref' => $d['ref']], $at);

        return ['batch' => $batch];
    }

    /** What somebody owed before, a deposit that is kept because the guests never came, or any line that puts an account right. */
    public function opening(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['party' => 'nullable|uuid', 'account' => 'nullable|in:'.implode(',', Defaults::ACCOUNTS), 'amount' => 'required|integer|not_in:0', 'text' => 'required|string|max:300', 'kind' => 'nullable|in:opening,forfeit,meal_bill,event_bill', 'ref' => 'nullable|string|max:60']);
        $d['party'] || $d['account'] || throw new Refused('WHO', 'কার হিসাব তা বাছুন।', 'Choose whose account.');
        $e = $d['party'] ? Book::write($d['kind'] ?? 'opening', ['party' => Party::need($d['party']), 'owed' => $d['amount'], 'text' => $d['text'], 'ref' => $d['ref']], $at) : Book::write('opening', ['account' => $d['account'], 'money' => $d['amount'], 'text' => $d['text']], $at);

        return ['batch' => $e->batch];
    }

    public function expense(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['category' => 'required|string|max:40', 'text' => 'nullable|string|max:300', 'ref' => 'nullable|string|max:60', 'day' => 'nullable|date_format:Y-m-d|before_or_equal:'.now()->format('Y-m-d')] + In::payments());
        In::sum($d['payments']) > 0 || throw new Refused('SUM', 'টাকার পরিমাণ লিখুন।', 'Write the amount.');
        $at = $d['day'] ? CarbonImmutable::parse($d['day'])->setTimeFrom($at) : $at;
        Book::pay('expense', $d['payments'], -1, ['batch' => $batch = (string) Str::uuid(), 'category' => $d['category'], 'text' => $d['text'], 'ref' => $d['ref']], $at);

        return ['batch' => $batch];
    }

    public function move(array $data, CarbonImmutable $at): array
    {
        $in = 'required|in:'.implode(',', Defaults::ACCOUNTS);
        $d = In::read($data, ['from' => $in, 'to' => "$in|different:from", 'amount' => 'required|integer|min:1', 'text' => 'nullable|string|max:300']);
        $batch = (string) Str::uuid();
        Book::write('move', ['batch' => $batch, 'account' => $d['from'], 'money' => -$d['amount'], 'text' => $d['text']], $at);
        Book::write('move', ['batch' => $batch, 'account' => $d['to'], 'money' => $d['amount'], 'text' => $d['text']], $at);

        return ['batch' => $batch];
    }

    /** The owner puts money in or takes it out. */
    public function owner(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['account' => 'required|in:'.implode(',', Defaults::ACCOUNTS), 'amount' => 'required|integer|not_in:0', 'text' => 'nullable|string|max:300']);

        return ['batch' => Book::write('owner', ['account' => $d['account'], 'money' => $d['amount'], 'text' => $d['text']], $at)->batch];
    }

    /** Wages are written as earned, less what was cut; advances and food money are given out. The account of the person is the sum. */
    public function wage(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['member' => 'required|uuid', 'kind' => 'required|in:wage,advance_pay,cut,food,wage_pay', 'amount' => 'required|integer|min:1|max:10000000000', 'account' => 'nullable|required_unless:kind,wage,cut|in:'.implode(',', Defaults::ACCOUNTS), 'text' => 'nullable|string|max:300', 'month' => 'nullable|date_format:Y-m']);
        $party = self::staff(Member::need($d['member']));
        if ($d['kind'] === 'wage' && $d['month'] && ($old = Entry::where(['party_id' => $party->id, 'kind' => 'wage', 'ref' => "wage:{$d['month']}"])->whereNull('undoes_id')->first()) && ! Entry::where('undoes_id', $old->id)->exists()) {
            throw new Refused('TWICE', "{$d['month']} মাসের বেতন আগেই লেখা হয়েছে।", 'The wage of this month is written already.');
        }
        $line = ['party' => $party, 'text' => $d['text'], 'ref' => $d['month'] ? "wage:{$d['month']}" : null];
        $e = Book::write($d['kind'], $line + match ($d['kind']) {
            'wage' => ['owed' => -$d['amount']],
            'cut' => ['owed' => $d['amount']],
            // Food money is given besides the wage and not taken off it.
            'food' => ['account' => $d['account'], 'money' => -$d['amount'], 'category' => 'খোরাকি'],
            default => ['account' => $d['account'], 'money' => -$d['amount'], 'owed' => $d['amount']],
        }, $at);

        return ['batch' => $e->batch];
    }

    public function undo(array $data, CarbonImmutable $at): array
    {
        $batch = In::read($data, ['batch' => 'required|uuid'])['batch'];
        Book::undo($batch, $at);
        Audits::note('money.undo', null, ['batch' => $batch]);

        return [];
    }

    /** The meals of one day for an office or a monthly customer, given or not. */
    public function meal(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['uuid' => 'required|uuid', 'plan' => 'required|uuid', 'day' => 'required|date_format:Y-m-d', 'count' => 'required|integer|between:0,5000']);
        $plan = Record::where('kind', 'mealplan')->where('uuid', $d['plan'])->firstOrFail();
        $there = Record::where(['kind' => 'mealday', 'ref' => $plan->uuid])->where('day', '>=', $d['day'])->where('day', '<=', $d['day'].' 23:59:59')->first();
        $before = $there->data['count'] ?? 0;
        $there ? $there->update(['data' => ['count' => $d['count']] + $there->data]) : Record::create(['uuid' => $d['uuid'], 'kind' => 'mealday', 'branch_id' => Tenant::branch()->id, 'member_id' => Tenant::member()?->id, 'ref' => $plan->uuid, 'day' => $d['day'], 'data' => ['count' => $d['count'], 'price' => $plan->data['price']]]);
        $more = ($d['count'] - $before) * $plan->data['price'];
        $more !== 0 && Book::write('meal_bill', ['party' => Party::need($plan->data['party']), 'owed' => $more, 'ref' => $plan->uuid, 'text' => "{$plan->data['name']} {$d['day']}: {$d['count']}"], $at);

        return [];
    }

    /** Party or catering is booked: the whole price goes on the account of the customer; deposits come off it. A change writes only the difference. */
    public static function event(Record $event, CarbonImmutable $at): void
    {
        $e = $event->data;
        if (! ($e['party'] ?? null)) {
            return;
        }
        $party = Party::need($e['party']);
        $written = (int) Entry::where(['kind' => 'event_bill', 'ref' => $event->uuid])->sum('owed');
        $right = in_array($e['state'], ['booked', 'done'], true) ? self::eventTotal($e) : 0;
        $right !== $written && Book::write('event_bill', ['party' => $party, 'owed' => $right - $written, 'ref' => $event->uuid, 'text' => $e['title']], $at);
    }

    /** @param array<string, mixed> $e */
    public static function eventTotal(array $e): int
    {
        $sum = $e['guests'] * $e['per_head'] + array_sum(array_column($e['extras'] ?? [], 'price')) - ($e['discount'] ?? 0);

        return $sum + Calc::round($sum * ($e['vat'] ?? 0) / 100);
    }
}
