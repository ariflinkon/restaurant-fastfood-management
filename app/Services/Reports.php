<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\Audit;
use App\Models\Bill;
use App\Models\Branch;
use App\Models\Entry;
use App\Models\Good;
use App\Models\Lot;
use App\Models\Member;
use App\Models\Move;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\Record;
use App\Models\Shift;
use App\Models\Stock;
use App\Services\Acts\Accounts;
use App\Support\Calc;
use App\Support\Menu;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Every report comes from here, always from the same lines, so two reports never disagree. Money is in paisa. */
class Reports
{
    /** name => [Bangla, English, right that is needed besides "reports"] */
    public const ALL = [
        'day' => ['দিন ধরে', 'By day', null], 'hour' => ['ঘণ্টা ধরে', 'By hour', null], 'item' => ['আইটেম ধরে', 'By dish', null], 'category' => ['ক্যাটাগরি ধরে', 'By category', null], 'waiter' => ['ওয়েটার ধরে', 'By waiter', null],
        'table' => ['টেবিল ধরে', 'By table', null], 'payment' => ['পেমেন্ট ধরে', 'By payment', null], 'channel' => ['চ্যানেল ধরে', 'By channel', null], 'void' => ['বাতিল, ছাড় ও রিফান্ড', 'Cancelled, discounts and refunds', null], 'vat' => ['ভ্যাটের সারাংশ', 'VAT summary', null],
        'expense' => ['খরচ', 'Costs', 'money'], 'waste' => ['অপচয় ও গরমিল', 'Waste and differences', 'stock'], 'supplier' => ['সাপ্লায়ার', 'Suppliers', 'stock'], 'stock' => ['স্টকের দাম', 'Value of the stock', 'cost'], 'branch' => ['শাখার তুলনা', 'Branches', 'cost'],
    ];

    private string $from;

    private string $to;

    private ?int $branch;

    private bool $cost;

    public function __construct()
    {
        $this->from = $this->to = today()->format('Y-m-d');
        $this->branch = null;
        $this->cost = Tenant::member() === null || Tenant::member()->can('cost');
    }

    public function between(string $from, string $to, ?int $branch): self
    {
        [$this->from, $this->to, $this->branch] = [$from, $to, $branch];

        return $this;
    }

    /** @param class-string $model */
    private function rows(string $model, string $day = 'day'): Builder
    {
        return $model::query()->where($day, '>=', $this->from)->where($day, '<=', "$this->to 23:59:59")->when($this->branch, fn ($q) => $q->where('branch_id', $this->branch));
    }

    /** @return Collection<int, Bill> */
    private function bills(): Collection
    {
        return $this->rows(Bill::class)->orderBy('id')->get();
    }

    /** What the restaurant really sold: without VAT, which is the state's, and tips, which are the waiter's. */
    public static function net(Bill $b): int
    {
        return $b->total - $b->vat - $b->tips;
    }

    // ------------------------------------------------------------------ tables

    /** @return array{name: string, columns: list<array{0: string, 1: string, 2: string}>, rows: list<list<mixed>>, sum: ?list<mixed>} columns: Bangla, English, kind of value */
    public function make(string $name): array
    {
        $rule = self::ALL[$name] ?? throw new Refused('NOT_FOUND', 'রিপোর্ট পাওয়া যায়নি।', 'There is no such report.', 404);
        $me = Tenant::member();
        $me !== null && (! $me->can('reports') || ($rule[2] && ! $me->can($rule[2]))) && throw new Refused('NOT_ALLOWED', 'এই রিপোর্ট দেখার অনুমতি নেই।', 'You may not see this report.', 403);
        [$columns, $rows] = $this->{'by'.ucfirst($name)}();
        $rows = array_values($rows instanceof Collection ? $rows->values()->all() : $rows);
        $sum = $rows === [] ? null : array_map(fn (int $i): mixed => $i === 0 ? null : (in_array($columns[$i][2], ['money', 'number'], true) ? array_sum(array_column($rows, $i)) : null), array_keys($columns));

        return ['name' => $name, 'columns' => $columns, 'rows' => $rows, 'sum' => $sum];
    }

    /** Sales, dishes, cost and profit of a group of bills. @return array{0: list<array<int, string>>, 1: list<list<mixed>>} */
    private function grouped(Collection $groups, array $first): array
    {
        $columns = [$first, ['বিল', 'Bills', 'number'], ['বিক্রি', 'Sales', 'money'], ['ছাড়', 'Discount', 'money'], ['ভ্যাট', 'VAT', 'money'], ['গড় বিল', 'Average', 'mean']];
        $this->cost && array_push($columns, ['খাবারের খরচ', 'Food cost', 'money'], ['প্ল্যাটফর্মের কাটা', 'Platform cut', 'money'], ['লাভ', 'Profit', 'money']);
        $rows = $groups->map(function (Collection $g, string|int $key): array {
            $sales = $g->whereNull('refund_of_id')->count();
            $net = (int) $g->sum(self::net(...));
            $row = [(string) $key, $sales, (int) $g->sum('total'), (int) $g->sum('discount'), (int) $g->sum('vat'), $sales ? intdiv((int) $g->sum('total'), $sales) : 0];
            $this->cost && array_push($row, (int) $g->sum('cost'), (int) $g->sum('cut'), $net - (int) $g->sum('cost') - (int) $g->sum('cut'));

            return $row;
        });

        return [$columns, $rows->values()->all()];
    }

    private function byDay(): array
    {
        return $this->grouped($this->bills()->groupBy(fn (Bill $b): string => $b->day->format('Y-m-d'))->sortKeys(), ['তারিখ', 'Day', 'date']);
    }

    private function byHour(): array
    {
        return $this->grouped($this->bills()->groupBy(fn (Bill $b): string => $b->at->format('H').':00')->sortKeys(), ['ঘণ্টা', 'Hour', 'text']);
    }

    private function byWaiter(): array
    {
        return $this->performance();
    }

    private function byTable(): array
    {
        $names = Record::where('kind', 'table')->get()->mapWithKeys(fn (Record $r): array => [$r->uuid => $r->data['name']]);
        $bills = $this->bills()->filter(fn (Bill $b): bool => ($b->tables ?? []) !== []);
        [$columns, $rows] = $this->grouped($groups = $bills->groupBy(fn (Bill $b): string => implode(' + ', array_map(fn (string $t): string => $names[$t] ?? '?', $b->tables)))->sortKeys(), ['টেবিল', 'Table', 'text']);
        $columns[] = ['গড় মিনিট', 'Minutes', 'mean'];
        foreach ($groups->values() as $n => $g) {
            $rows[$n][] = (int) round($g->whereNull('refund_of_id')->avg('minutes') ?? 0);
        }

        return [$columns, $rows];
    }

    private function byChannel(): array
    {
        $platforms = Party::where('kind', 'platform')->pluck('name', 'id');

        return $this->grouped($this->bills()->groupBy(fn (Bill $b): string => $b->platform_id ? $platforms[$b->platform_id] : ($b->source === 'staff' ? $b->type : "$b->type:$b->source"))->sortByDesc(fn (Collection $g): int => (int) $g->sum('total')), ['চ্যানেল', 'Channel', 'channel']);
    }

    /** @return Collection<string, array{name: string, item: string, category: ?string, qty: float, sale: int, cost: int}> */
    private function sold(callable $key): Collection
    {
        $all = [];
        foreach ($this->bills() as $b) {
            // What was taken off the whole bill is shared by its dishes.
            $keep = $b->sub > 0 ? 1 - $b->discount / $b->sub : 1;
            foreach ($b->lines as $l) {
                $k = $key($l);
                $all[$k] ??= ['name' => $l['name'], 'item' => $l['item'], 'category' => $l['category'] ?? null, 'qty' => 0, 'sale' => 0, 'cost' => 0];
                $all[$k]['qty'] += $l['qty'];
                $all[$k]['sale'] += Calc::round($l['price'] * $l['qty'] * $keep);
                $all[$k]['cost'] += $l['cost'];
            }
        }

        return collect($all)->sortByDesc('sale');
    }

    private function dishes(Collection $sold, array $first): array
    {
        $columns = [$first, ['পরিমাণ', 'Quantity', 'number'], ['বিক্রি', 'Sales', 'money']];
        $this->cost && array_push($columns, ['খরচ', 'Cost', 'money'], ['লাভ', 'Profit', 'money'], ['খরচ %', 'Cost %', 'percent']);

        return [$columns, $sold->map(fn (array $s): array => [$s['name'], round($s['qty'], 2), $s['sale'], ...($this->cost ? [$s['cost'], $s['sale'] - $s['cost'], $s['sale'] > 0 ? round($s['cost'] * 100 / $s['sale'], 1) : 0] : [])])->values()->all()];
    }

    private function byItem(): array
    {
        return $this->dishes($this->sold(fn (array $l): string => $l['item'].'/'.$l['variant']), ['আইটেম', 'Dish', 'text']);
    }

    private function byCategory(): array
    {
        $names = Record::where('kind', 'category')->get()->mapWithKeys(fn (Record $r): array => [$r->uuid => $r->data['name']]);

        return $this->dishes($this->sold(fn (array $l): string => $l['category'] ?? '-')->map(fn (array $s): array => ['name' => $names[$s['category']] ?? '-'] + $s), ['ক্যাটাগরি', 'Category', 'text']);
    }

    private function byPayment(): array
    {
        $in = $this->rows(Entry::class)->whereIn('kind', ['sale', 'collect', 'deposit', 'rider_paid', 'platform_paid', 'refund'])->whereNotNull('account')->get()->groupBy('account');
        $rows = $in->map(fn (Collection $g, string $account): array => [$account, $g->where('kind', 'sale')->count(), (int) $g->where('kind', 'sale')->sum('money'), (int) $g->whereNotIn('kind', ['sale', 'refund'])->sum('money'), (int) $g->where('kind', 'refund')->sum('money'), (int) $g->sum('money')])->sortByDesc(5)->values()->all();
        $due = $this->rows(Entry::class)->where('kind', 'sale_due')->get();
        $due->isNotEmpty() && $rows[] = ['due', $due->count(), (int) $due->sum('owed'), 0, 0, 0];

        return [[['মাধ্যম', 'Way', 'account'], ['বার', 'Times', 'number'], ['বিক্রি', 'Sales', 'money'], ['বাকি আদায় ও অগ্রিম', 'Dues and deposits', 'money'], ['রিফান্ড', 'Refunds', 'money'], ['মোট এসেছে', 'Came in', 'money']], $rows];
    }

    private function byVoid(): array
    {
        $names = Member::pluck('name', 'id');
        $rows = Audit::whereIn('action', ['item.cancel', 'order.cancel', 'bill.discount', 'bill.refund'])->where('created_at', '>=', $this->from)->where('created_at', '<=', "$this->to 23:59:59")->orderBy('id')->get()
            ->map(fn (Audit $a): array => [$a->created_at->format('Y-m-d H:i'), $a->action, $a->subject ?? ($a->details['order'] ?? ''), $names[$a->member_id] ?? '-', $a->details['reason'] ?? '', (int) ($a->details['amount'] ?? 0)]);

        return [[['সময়', 'Time', 'time'], ['কী', 'What', 'action'], ['কোনটি', 'Which', 'text'], ['কে', 'Who', 'text'], ['কারণ', 'Why', 'text'], ['টাকা', 'Amount', 'money']], $rows];
    }

    private function byVat(): array
    {
        $rows = $this->bills()->where('vat_rate', '>', 0)->groupBy(fn (Bill $b): string => $b->day->format('Y-m').'|'.$b->vat_rate)->sortKeys()
            ->map(fn (Collection $g, string $key): array => [explode('|', $key)[0], (float) explode('|', $key)[1], $g->whereNull('refund_of_id')->count(), (int) $g->sum(fn (Bill $b): int => $b->total - $b->vat - $b->tips - $b->fee - $b->rounding), (int) $g->sum('vat')])->values()->all();
        foreach ($this->events() as $e) {
            $vat = (float) ($e->data['vat'] ?? 0);
            $all = Accounts::eventTotal($e->data);
            $vat > 0 && $rows[] = [substr($e->data['at'], 0, 7), $vat, 1, $without = Calc::round($all * 100 / (100 + $vat)), $all - $without];
        }

        return [[['মাস', 'Month', 'text'], ['হার', 'Rate', 'percent'], ['চালান', 'Invoices', 'number'], ['ভ্যাট ছাড়া দাম', 'Without VAT', 'money'], ['ভ্যাট', 'VAT', 'money']], $rows];
    }

    private function byExpense(): array
    {
        return [[['খাত', 'For', 'text'], ['বার', 'Times', 'number'], ['টাকা', 'Amount', 'money']], $this->rows(Entry::class)->whereIn('kind', ['expense', 'food', 'wage'])->get()->groupBy(fn (Entry $e): string => $e->kind === 'wage' ? 'বেতন' : ($e->category ?? '-'))
            ->map(fn (Collection $g, string $c): array => [$c, $g->count(), (int) $g->sum(fn (Entry $e): int => $e->kind === 'wage' ? -$e->owed : -$e->money)])->sortByDesc(2)];
    }

    private function byWaste(): array
    {
        $goods = Good::all()->keyBy('id');

        return [[['উপকরণ', 'Goods', 'text'], ['কী হয়েছে', 'What', 'reason'], ['পরিমাণ', 'Quantity', 'base'], ['একক', 'Unit', 'unit'], ['দাম', 'Cost', 'money']], $this->rows(Move::class)->whereIn('reason', ['waste', 'count', 'staff', 'owner'])->get()
            ->groupBy(fn (Move $m): string => "$m->good_id|$m->reason|".($m->reason === 'waste' ? strtok((string) $m->text, ' ') : ''))->map(fn (Collection $g): array => [$goods[$g[0]->good_id]->name, $g[0]->reason === 'waste' && in_array($why = strtok((string) $g[0]->text, ' '), ['spoiled', 'burnt', 'returned', 'dropped', 'expired'], true) ? $why : $g[0]->reason, round(-$g->sum('qty'), 3), $goods[$g[0]->good_id]->base, (int) -$g->sum('cost')])->sortByDesc(4)];
    }

    private function bySupplier(): array
    {
        $bought = $this->rows(Record::class)->where('kind', 'purchase')->whereNotNull('ref')->get()->groupBy('ref');

        return [[['সাপ্লায়ার', 'Supplier', 'text'], ['কেনা', 'Purchases', 'number'], ['দাম', 'Bought', 'money'], ['পরিশোধ', 'Paid', 'money'], ['এখন বাকি', 'Due now', 'money']], Party::where('kind', 'supplier')->get()
            ->map(fn (Party $p): array => [$p->name, count($bought[$p->uuid] ?? []), (int) collect($bought[$p->uuid] ?? [])->sum(fn (Record $r): int => $r->data['total']), (int) -$this->rows(Entry::class)->where('party_id', $p->id)->where('kind', 'pay')->sum('money') + (int) collect($bought[$p->uuid] ?? [])->sum(fn (Record $r): int => $r->data['paid']), -$p->due])->sortByDesc(2)];
    }

    private function byStock(): array
    {
        $book = new Cookbook;
        $qty = Stock::when($this->branch, fn ($q) => $q->where('branch_id', $this->branch))->get()->groupBy('good_id')->map(fn (Collection $g): float => (float) $g->sum('qty'));

        return [[['উপকরণ', 'Goods', 'text'], ['পরিমাণ', 'Quantity', 'base'], ['একক', 'Unit', 'unit'], ['দাম', 'Value', 'money']], Good::where('is_active', true)->orderBy('name')->get()->filter(fn (Good $g): bool => abs($qty[$g->id] ?? 0) > 0.001)->map(fn (Good $g): array => [$g->name, round($qty[$g->id], 3), $g->base, Calc::round($qty[$g->id] * $book->unitCost($g))])->sortByDesc(3)];
    }

    private function byBranch(): array
    {
        $rows = Branch::where('is_active', true)->get()->map(function (Branch $b): array {
            $p = collect((clone $this)->between($this->from, $this->to, $b->id)->profit());

            return [$b->name, $p->sum('bills'), $p->sum('sales'), $p->sum('food'), $p->sum('waste'), $p->sum('expense') + $p->sum('wages') + $p->sum('fixed'), $p->sum('profit')];
        });

        return [[['শাখা', 'Branch', 'text'], ['বিল', 'Bills', 'number'], ['বিক্রি', 'Sales', 'money'], ['খাবারের খরচ', 'Food cost', 'money'], ['অপচয়', 'Waste', 'money'], ['অন্য খরচ', 'Other costs', 'money'], ['লাভ', 'Profit', 'money']], $rows];
    }

    /** What every waiter sold, with tips and commission. @return array{0: list<list<string>>, 1: list<list<mixed>>} */
    private function performance(): array
    {
        $people = Member::all()->keyBy('id');
        $rows = $this->bills()->groupBy('waiter_id')->map(function (Collection $g, int|string $id) use ($people): array {
            $net = (int) $g->sum(self::net(...));
            $m = $people[$id] ?? null;

            return [$m->name ?? '-', $g->whereNull('refund_of_id')->count(), $net, (int) $g->sum('tips'), Calc::round($net * (float) ($m->pay['commission'] ?? 0) / 100)];
        })->sortByDesc(2)->values()->all();

        return [[['ওয়েটার', 'Waiter', 'text'], ['বিল', 'Bills', 'number'], ['বিক্রি', 'Sales', 'money'], ['টিপস', 'Tips', 'money'], ['কমিশন', 'Commission', 'money']], $rows];
    }

    // ------------------------------------------------------------------ profit of the day

    /** @return Collection<int, Record> parties and catering that took place in the time */
    private function events(): Collection
    {
        return Record::where('kind', 'event')->where('is_active', true)->when($this->branch, fn ($q) => $q->where('branch_id', $this->branch))->get()->filter(fn (Record $r): bool => $r->data['state'] === 'done' && ($d = CarbonImmutable::parse($r->data['at'])->setTimezone(config('app.timezone'))->format('Y-m-d')) >= $this->from && $d <= $this->to);
    }

    /**
     * What really stays of every day: sales less food, what platforms keep, waste, costs, and the share of the day in wages and rent.
     *
     * @return list<array{day: string, bills: int, sales: int, food: int, cut: int, waste: int, meals: int, expense: int, wages: int, fixed: int, profit: int}>
     */
    public function profit(): array
    {
        $on = fn ($row): string => $row->day->format('Y-m-d');
        $bills = $this->bills()->groupBy($on);
        $moves = $this->rows(Move::class)->whereIn('reason', ['waste', 'count', 'staff', 'owner', 'event'])->get()->groupBy($on);
        $names = Record::where('kind', 'fixed')->where('is_active', true)->get()->map(fn (Record $r): string => $r->data['name'])->all();
        $entries = $this->rows(Entry::class)->whereIn('kind', ['expense', 'platform_loss', 'meal_bill', 'drawer', 'forfeit', 'event_bill'])->get()->groupBy($on);
        // What was cooked in a pot and never became a plate.
        $pots = $this->rows(Record::class)->where('kind', 'pot')->get()->filter(fn (Record $r): bool => $r->data['state'] === 'done')->groupBy($on);
        $events = $this->events()->groupBy(fn (Record $r): string => CarbonImmutable::parse($r->data['at'])->setTimezone(config('app.timezone'))->format('Y-m-d'));
        $all = [];
        for ($day = CarbonImmutable::parse($this->from); $day->format('Y-m-d') <= $this->to; $day = $day->addDay()) {
            $d = $day->format('Y-m-d');
            [$b, $m, $e] = [$bills[$d] ?? collect(), $moves[$d] ?? collect(), $entries[$d] ?? collect()];
            $sales = (int) $b->sum(self::net(...)) + (int) $e->where('kind', 'meal_bill')->sum('owed') + (int) $e->where('kind', 'forfeit')->sum('owed')
                + (int) ($events[$d] ?? collect())->sum(fn (Record $r): int => Calc::round(Accounts::eventTotal($r->data) * 100 / (100 + ($r->data['vat'] ?? 0))));
            $standing = $this->standing($day);
            $row = ['day' => $d, 'bills' => $b->whereNull('refund_of_id')->count(), 'sales' => $sales, 'food' => (int) $b->sum('cost') - (int) $m->where('reason', 'event')->sum('cost'), 'cut' => (int) $b->sum('cut') - (int) $e->where('kind', 'platform_loss')->sum('owed'), 'waste' => (int) -$m->whereIn('reason', ['waste', 'count'])->sum('cost') + Calc::round((float) ($pots[$d] ?? collect())->sum(fn (Record $r): float => max(0, $r->data['plates'] - $r->data['sold']) * $r->data['plate_cost'])), 'meals' => (int) -$m->whereIn('reason', ['staff', 'owner'])->sum('cost'),
                // Rent that is written as a cost and as a share of the day would count twice.
                'expense' => (int) -$e->where('kind', 'expense')->whereNotIn('category', $names)->sum('money') - (int) $e->where('kind', 'drawer')->where('text', 'ক্যাশে কম')->sum('money')] + $standing;
            $row['profit'] = $row['sales'] - $row['food'] - $row['cut'] - $row['waste'] - $row['meals'] - $row['expense'] - $row['wages'] - $row['fixed'];
            $all[] = $row;
        }

        return $all;
    }

    /** What a day costs before the first dish is sold. @return array{wages: int, fixed: int} */
    public function standing(CarbonImmutable $day): array
    {
        $days = $day->daysInMonth;
        // One who joined later or left does not count before or after.
        $people = Member::when($this->branch, fn ($q) => $q->where('branch_id', $this->branch))->whereNotNull('pay')->where('created_at', '<', $day->addDay())->where(fn ($q) => $q->where('is_active', true)->orWhere('updated_at', '>', $day))->get();
        $here = Record::where('kind', 'attend')->where('day', '>=', $day->format('Y-m-d'))->where('day', '<=', $day->format('Y-m-d 23:59:59'))->get()->filter(fn (Record $r): bool => filled($r->data['in'] ?? null))->pluck('ref')->all();
        $wages = $people->sum(function (Member $m) use ($days, $here): float {
            $came = in_array($m->uuid, $here, true);

            return (($m->pay['type'] ?? 'monthly') === 'daily' ? ($came ? (int) ($m->pay['amount'] ?? 0) : 0) : (int) ($m->pay['amount'] ?? 0) / $days) + ($came ? (int) ($m->pay['food'] ?? 0) : 0);
        });
        $fixed = Record::where('kind', 'fixed')->where('is_active', true)->get()->sum(fn (Record $r): int => $r->data['amount']);
        $branches = $this->branch ? max(1, Branch::where('is_active', true)->count()) : 1;

        return ['wages' => Calc::round($wages), 'fixed' => Calc::round($fixed / $days / $branches)];
    }

    /** How much has to be sold before the day pays for itself, and how much is missing. @return array{need: int, sold: int, left: int, keeps: float} */
    public function breakEven(): array
    {
        $day = CarbonImmutable::parse($this->to);
        $past = $this->clone($day->subDays(30)->format('Y-m-d'), $day->subDay()->format('Y-m-d'))->bills();
        $sales = (int) $past->sum(self::net(...));
        $keeps = $sales > 0 ? max(0.05, 1 - ($past->sum('cost') + $past->sum('cut')) / $sales) : 0.6;
        $standing = array_sum($this->standing($day));
        $sold = (int) $this->clone($this->to, $this->to)->bills()->sum(self::net(...));
        $need = Calc::round($standing / $keeps);

        return ['need' => $need, 'sold' => $sold, 'left' => max(0, $need - $sold), 'keeps' => round($keeps * 100, 1)];
    }

    private function clone(string $from, string $to): self
    {
        return (clone $this)->between($from, $to, $this->branch);
    }

    // ------------------------------------------------------------------ one page at night

    /** @return array<string, mixed> */
    public function dayEnd(): array
    {
        $bills = $this->bills();
        $sales = $bills->whereNull('refund_of_id');
        $audits = Audit::where('created_at', '>=', $this->from)->where('created_at', '<=', "$this->to 23:59:59")->get();
        $entries = $this->rows(Entry::class)->get();

        return ['from' => $this->from, 'to' => $this->to, 'bills' => $sales->count(), 'sales' => (int) $bills->sum('total'), 'discount' => (int) $sales->sum('discount'), 'vat' => (int) $bills->sum('vat'), 'tips' => (int) $bills->sum('tips'), 'refunds' => (int) -$bills->whereNotNull('refund_of_id')->sum('total'), 'due' => (int) $entries->where('kind', 'sale_due')->sum('owed'),
            'collected' => (int) $entries->whereIn('kind', ['collect', 'deposit'])->sum('money'), 'expense' => (int) -$entries->whereIn('kind', ['expense', 'food'])->sum('money'), 'bazar' => (int) -$entries->where('kind', 'purchase')->sum('money'), 'guests' => (int) Order::whereIn('id', $sales->pluck('order_id'))->sum('guests'),
            'payments' => $this->byPayment()[1], 'channels' => array_map(fn (array $r): array => array_slice($r, 0, 3), $this->byChannel()[1]), 'top' => $this->sold(fn (array $l): string => $l['item'].'/'.$l['variant'])->sortByDesc('qty')->take(8)->map(fn (array $s): array => ['name' => $s['name'], 'qty' => round($s['qty'], 2), 'sale' => $s['sale']])->values()->all(),
            'voids' => ['count' => $audits->whereIn('action', ['item.cancel', 'order.cancel'])->count(), 'amount' => (int) $audits->whereIn('action', ['item.cancel', 'order.cancel'])->sum(fn (Audit $a): int => (int) ($a->details['amount'] ?? 0))],
            'shifts' => $this->rows(Shift::class, 'opened_at')->whereNotNull('closed_at')->get()->map(fn (Shift $s): array => ['opened' => $s->opened_at->toIso8601String(), 'closed' => $s->closed_at->toIso8601String(), 'counted' => $s->counted, 'diff' => $s->diff])->all(),
            'profit' => $this->cost ? collect($this->profit())->reduce(fn (array $sum, array $d): array => collect($d)->except('day')->map(fn (int $v, string $k): int => $v + ($sum[$k] ?? 0))->all(), []) : null, 'even' => $this->cost ? $this->breakEven() : null, 'cash' => Tenant::member() === null || Tenant::member()->can('money') ? Book::balance('cash', $this->branch) : null];
    }

    // ------------------------------------------------------------------ dishes: cost, profit, and what to do with them

    /** What every dish costs today, what it did cost, and a better price where too little stays. @return array{target: float, dishes: list<array<string, mixed>>} */
    public function costs(): array
    {
        $book = new Cookbook;
        $target = (float) Tenant::shop()->setting('alerts')['cost_pct'];
        $was = OrderItem::where('sent_at', '>=', now()->subDays(45))->where('sent_at', '<', now()->subDays(7))->where('cost', '>', 0)->whereNull('addons')->groupBy('item', 'variant')->toBase()->selectRaw('item, variant, sum(cost) / sum(qty) as one')->get()->keyBy(fn ($r): string => "$r->item/$r->variant");
        $all = [];
        foreach (Record::where('kind', 'item')->where('is_active', true)->get() as $r) {
            foreach ($r->data['variants'] as $v) {
                $combo = $r->data['combo'] ?? [];
                $cost = 0;
                $known = $combo === [] ? $book->has($r->uuid) : true;
                foreach ($combo ?: [['item' => $r->uuid, 'variant' => $v['id'], 'qty' => 1]] as $part) {
                    $dish = $combo === [] ? $r : Record::where('kind', 'item')->where('uuid', $part['item'])->first();
                    $dish && $known = $known && $book->has($dish->uuid);
                    $cost += $dish ? $part['qty'] * $book->cost($book->dish($dish->uuid, $dish->data, $part['variant'] ?? null)) : 0;
                }
                $cost = Calc::round($cost);
                $before = isset($was["$r->uuid/{$v['id']}"]) ? (int) round($was["$r->uuid/{$v['id']}"]->one) : null;
                $pct = $v['price'] > 0 ? round($cost * 100 / $v['price'], 1) : 0;
                $all[] = ['item' => $r->uuid, 'variant' => $v['id'], 'name' => $r->data['name'], 'size' => $v['name'] ?? null, 'price' => $v['price'], 'known' => $known, 'cost' => $cost, 'was' => $before, 'profit' => $v['price'] - $cost, 'pct' => $pct, 'low' => $known && $pct > $target,
                    // The next five taka at which the food is no more than its share.
                    'better' => $known && $pct > $target ? (int) ceil($cost * 100 / $target / 500) * 500 : null];
            }
        }

        return ['target' => $target, 'dishes' => collect($all)->sortByDesc('pct')->values()->all()];
    }

    /** Sells much or little, leaves much or little: four groups. @return array{dishes: list<array<string, mixed>>} */
    public function menu(): array
    {
        $sold = $this->sold(fn (array $l): string => $l['item']);
        $dishes = Record::where('kind', 'item')->where('is_active', true)->get()->keyBy('uuid');
        foreach ($dishes as $uuid => $r) {
            $sold->has($uuid) || $sold[$uuid] = ['name' => $r->data['name'], 'item' => $uuid, 'category' => $r->data['category'] ?? null, 'qty' => 0, 'sale' => 0, 'cost' => 0];
        }
        $sold = $sold->filter(fn (array $s): bool => isset($dishes[$s['item']]));
        $many = $sold->count() ? $sold->sum('qty') / $sold->count() * 0.7 : 0;
        $each = $sold->sum('qty') > 0 ? ($sold->sum('sale') - $sold->sum('cost')) / $sold->sum('qty') : 0;

        return ['dishes' => $sold->map(function (array $s) use ($many, $each, $dishes): array {
            $one = $s['qty'] > 0 ? ($s['sale'] - $s['cost']) / $s['qty'] : null;

            return ['name' => $dishes[$s['item']]->data['name'], 'profit' => $s['sale'] - $s['cost'], 'one' => $one === null ? null : (int) round($one), 'group' => match (true) {
                $s['qty'] >= $many && $s['qty'] > 0 => $one >= $each ? 'star' : 'horse',
                default => $one !== null && $one >= $each ? 'puzzle' : 'drop',
            }] + $s;
        })->sortByDesc('qty')->values()->all()];
    }

    // ------------------------------------------------------------------ channels and platforms

    /** Platform, own delivery and the table side by side: what really stays of a hundred taka. @return list<array<string, mixed>> */
    public function channels(): array
    {
        $platforms = Party::where('kind', 'platform')->get()->keyBy('id');
        $losses = $this->rows(Entry::class)->where('kind', 'platform_loss')->get()->groupBy('party_id')->map(fn (Collection $g): int => (int) -$g->sum('owed'));
        $months = max(1, CarbonImmutable::parse($this->from)->diffInDays(CarbonImmutable::parse($this->to)) + 1) / 30;

        return $this->bills()->groupBy(fn (Bill $b): string => $b->platform_id ? "p$b->platform_id" : ($b->type === 'pre' ? 'parcel' : $b->type))->map(function (Collection $g, string $key) use ($platforms, $losses, $months): array {
            $p = $platforms[(int) substr($key, 1)] ?? null;
            $sales = (int) $g->sum(self::net(...));
            $tab = $p ? Calc::round((float) ($p->data['contract']['tab'] ?? 0) * $months) : 0;
            $row = ['channel' => $p->name ?? $key, 'platform' => $p?->uuid, 'orders' => $g->whereNull('refund_of_id')->count(), 'sales' => $sales, 'food' => (int) $g->sum('cost'), 'cut' => (int) $g->sum('cut') + $tab, 'loss' => $p ? $losses[$p->id] ?? 0 : 0];
            $row['profit'] = $sales - $row['food'] - $row['cut'] - $row['loss'];
            $row['stays'] = $sales > 0 ? round($row['profit'] * 100 / $sales, 1) : 0;

            return $row;
        })->sortByDesc('sales')->values()->all();
    }

    /** What platforms still have to pay: how old it is and about how much will come. @return list<array<string, mixed>> */
    public function aging(): array
    {
        return Party::where('kind', 'platform')->where('is_active', true)->get()->map(function (Party $p): array {
            $done = Record::where(['kind' => 'statement', 'ref' => $p->uuid])->get()->filter(fn (Record $r): bool => $r->data['state'] === 'settled')->flatMap(fn (Record $r): array => array_column(array_filter($r->data['rows'], fn (array $row): bool => $row['is'] !== 'missing'), 'order'))->filter()->flip();
            $orders = Order::where('platform_id', $p->id)->pluck('uuid', 'id');
            $open = Bill::where('platform_id', $p->id)->get()->filter(fn (Bill $b): bool => $b->due !== 0 && ! isset($done[$orders[$b->order_id] ?? '']));
            $age = fn (Bill $b): int => (int) $b->day->diffInDays(today(), true);
            $days = (int) ($p->data['contract']['pay_days'] ?? 7);

            return ['platform' => $p->uuid, 'name' => $p->name, 'due' => $p->due, 'orders' => $open->whereNull('refund_of_id')->count(), 'gross' => (int) $open->sum('due'), 'expected' => (int) $open->sum(fn (Bill $b): int => $b->due - $b->cut), 'oldest' => $open->isEmpty() ? 0 : $open->max($age), 'pay_days' => $days, 'late' => (int) $open->filter(fn (Bill $b): bool => $age($b) > $days)->sum(fn (Bill $b): int => $b->due - $b->cut),
                'ages' => [(int) $open->filter(fn (Bill $b): bool => $age($b) <= 7)->sum('due'), (int) $open->filter(fn (Bill $b): bool => $age($b) > 7 && $age($b) <= 15)->sum('due'), (int) $open->filter(fn (Bill $b): bool => $age($b) > 15 && $age($b) <= 30)->sum('due'), (int) $open->filter(fn (Bill $b): bool => $age($b) > 30)->sum('due')]];
        })->values()->all();
    }

    // ------------------------------------------------------------------ prices of the market

    /** Every price that was paid, by good, and which supplier was cheapest. @return list<array<string, mixed>> */
    public function market(): array
    {
        $suppliers = Party::where('kind', 'supplier')->pluck('name', 'id');
        $moves = Move::where('reason', 'buy')->where('qty', '>', 0)->where('day', '>=', now()->subDays(180)->format('Y-m-d'))->orderBy('day')->orderBy('id')->get()->groupBy('good_id');

        return Good::whereIn('id', $moves->keys())->orderBy('name')->get()->map(function (Good $g) use ($moves, $suppliers): array {
            $paid = $moves[$g->id]->map(fn (Move $m): array => ['day' => $m->day->format('Y-m-d'), 'one' => $m->cost / $m->qty, 'party' => $m->party_id]);
            $last = $paid->last();
            $before = $paid->filter(fn (array $p): bool => $p['day'] < $last['day']);
            $mean = $before->filter(fn (array $p): bool => $p['day'] >= now()->subDays(45)->format('Y-m-d'))->avg('one') ?? $before->last()['one'] ?? null;

            return ['good' => $g->uuid, 'name' => $g->name, 'base' => $g->base, 'now' => $last['one'], 'day' => $last['day'], 'before' => $mean, 'change' => $mean ? round(($last['one'] - $mean) * 100 / $mean, 1) : null, 'paid' => $paid->take(-40)->map(fn (array $p): array => [$p['day'], $p['one'], $suppliers[$p['party']] ?? null])->values()->all(),
                'suppliers' => $paid->whereNotNull('party')->groupBy('party')->map(fn (Collection $x, int $id): array => ['name' => $suppliers[$id] ?? '-', 'last' => $x->last()['one'], 'day' => $x->last()['day'], 'mean' => $x->avg('one')])->sortBy('last')->values()->all()];
        })->all();
    }

    // ------------------------------------------------------------------ how much to cook, what to buy

    /**
     * A plain mean: the same weekday of the last four weeks. A holiday is compared with holidays, or with Fridays when there was none.
     *
     * @return array{day: string, holiday: ?string, dishes: list<array<string, mixed>>}
     */
    public function forecast(CarbonImmutable $day): array
    {
        $holidays = Record::where('kind', 'holiday')->where('is_active', true)->get()->mapWithKeys(fn (Record $r): array => [$r->day->format('Y-m-d') => $r->data['name']]);
        $rows = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')->where('orders.day', '>=', $day->subDays(120)->format('Y-m-d'))->where('orders.day', '<', $day->format('Y-m-d'))->when($this->branch, fn ($q) => $q->where('orders.branch_id', $this->branch))
            ->where('order_items.is_combo', false)->where('order_items.state', '!=', 'cancelled')->whereNotNull('order_items.sent_at')->groupBy('order_items.item', 'order_items.variant', 'orders.day')->toBase()->selectRaw('order_items.item, order_items.variant, orders.day, sum(order_items.qty) as qty')->get();
        $dishes = Record::where('kind', 'item')->where('is_active', true)->get()->keyBy('uuid');
        $by = [];
        foreach ($rows as $r) {
            $by[substr($r->day, 0, 10)]["$r->item/$r->variant"] = (float) $r->qty;
        }
        $open = array_keys($by);
        $today = $day->format('Y-m-d');
        $same = fn (int $weekday): array => array_values(array_filter(array_map(fn (int $n): string => $day->subDays(($day->dayOfWeek - $weekday + 7) % 7 + 7 * $n)->format('Y-m-d'), range(0, 4)), fn (string $d): bool => $d < $today && ! isset($holidays[$d]) && in_array($d, $open, true)));
        $days = isset($holidays[$today]) ? (array_values(array_filter($open, fn (string $d): bool => isset($holidays[$d]))) ?: $same(5)) : $same($day->dayOfWeek);
        $days = array_slice($days, 0, 4) ?: array_slice(array_reverse($open), 0, 7);
        $asked = [];
        foreach (Order::whereIn('state', ['open'])->where('due_at', '>=', $day->startOfDay())->where('due_at', '<=', $day->endOfDay())->when($this->branch, fn ($q) => $q->where('branch_id', $this->branch))->pluck('id') as $id) {
            foreach (OrderItem::where('order_id', $id)->where('is_combo', false)->where('state', 'held')->get() as $i) {
                $asked["$i->item/$i->variant"] = ($asked["$i->item/$i->variant"] ?? 0) + $i->qty;
            }
        }
        $all = [];
        foreach (array_unique([...array_merge(...array_map(array_keys(...), array_values(array_intersect_key($by, array_flip($days)))) ?: [[]]), ...array_keys($asked)]) as $key) {
            [$item, $variant] = explode('/', $key, 2);
            if (! ($dish = $dishes[$item] ?? null)) {
                continue;
            }
            $past = array_map(fn (string $d): float => $by[$d][$key] ?? 0, $days);
            $size = Menu::variant($dish->data, $variant);
            $all[] = ['item' => $item, 'variant' => $variant, 'name' => $dish->data['name'].(filled($size['name'] ?? null) ? " ({$size['name']})" : ''), 'portion' => (float) ($size['portion'] ?? 1), 'past' => $past, 'ordered' => $asked[$key] ?? 0, 'qty' => (int) ceil(($past ? array_sum($past) / count($past) : 0) + ($asked[$key] ?? 0))];
        }

        return ['day' => $today, 'holiday' => $holidays[$today] ?? null, 'days' => $days, 'dishes' => collect($all)->sortByDesc('qty')->values()->all()];
    }

    /** What has to be bought for a day: what the dishes and parties of that day need, and what runs low, less what is there. @param list<array{item: string, variant: ?string, qty: float}>|null $dishes @return list<array<string, mixed>> */
    public function shopping(CarbonImmutable $day, ?array $dishes = null, bool $parties = true, bool $low = true): array
    {
        $book = new Cookbook;
        $needs = [];
        $add = function (array $more) use (&$needs): void {
            foreach ($more as $good => $qty) {
                $needs[$good] = ($needs[$good] ?? 0) + $qty;
            }
        };
        $items = Record::where('kind', 'item')->get()->keyBy('uuid');
        foreach ($dishes ?? $this->forecast($day)['dishes'] as $d) {
            isset($items[$d['item']]) && $add(array_map(fn (float $q): float => $q * $d['qty'], $book->dish($d['item'], $items[$d['item']]->data, $d['variant'] ?? null)));
        }
        if ($parties) {
            foreach (Record::where('kind', 'event')->where('is_active', true)->get() as $e) {
                $e->data['state'] === 'booked' && ! isset($e->data['used']) && CarbonImmutable::parse($e->data['at'])->setTimezone(config('app.timezone'))->isSameDay($day) && $add(Acts\Store::eventNeeds($book, $e->data));
            }
        }
        $stock = Stock::when($this->branch, fn ($q) => $q->where('branch_id', $this->branch))->get()->groupBy('good_id')->map(fn (Collection $g): float => (float) $g->sum('qty'));
        // What is made here and still there does not have to be made again.
        foreach ($needs as $uuid => $qty) {
            $good = $book->good($uuid);
            $good?->kind === 'semi' && $needs[$uuid] = max(0, $qty - max(0, $stock[$good->id] ?? 0));
        }
        $raw = $book->raw(array_filter($needs));
        $list = [];
        foreach (Good::where('is_active', true)->where('kind', '!=', 'semi')->orderBy('category')->orderBy('name')->get() as $g) {
            $there = max(0, $stock[$g->id] ?? 0);
            $need = $raw[$g->uuid] ?? 0;
            $buy = $need + ($low ? $g->low : 0) - $there;
            $buy > 0.0001 && $list[] = ['good' => $g->uuid, 'name' => $g->name, 'base' => $g->base, 'need' => round($need, 3), 'there' => round($there, 3), 'buy' => round($buy, 3), 'price' => Calc::round($buy * ($g->last_cost ?: $g->avg_cost))];
        }

        return $list;
    }

    // ------------------------------------------------------------------ what somebody should look at

    /** Who cancels more than others, gives more discount, has less cash, and dishes without a bill. @return array<string, mixed> */
    public function suspicion(): array
    {
        $people = Member::when($this->branch, fn ($q) => $q->where('branch_id', $this->branch))->get();
        $audits = Audit::whereIn('action', ['item.cancel', 'order.cancel', 'bill.discount', 'bill.refund', 'bill.gap', 'price.differs'])->where('created_at', '>=', $this->from)->where('created_at', '<=', "$this->to 23:59:59")->get();
        $bills = $this->bills()->whereNull('refund_of_id');
        $shifts = $this->rows(Shift::class, 'opened_at')->whereNotNull('closed_at')->get();
        $sum = fn (Collection $a): int => (int) $a->sum(fn (Audit $x): int => (int) ($x->details['amount'] ?? 0));
        $rows = $people->map(function (Member $m) use ($audits, $bills, $shifts, $sum): array {
            $mine = $audits->where('member_id', $m->id);
            $made = $bills->where('member_id', $m->id);
            $sold = (int) $bills->where('waiter_id', $m->id)->sum('sub') ?: (int) $made->sum('sub');
            $off = $sum($mine->where('action', 'bill.discount'));
            $gone = $mine->whereIn('action', ['item.cancel', 'order.cancel']);

            return ['member' => $m->uuid, 'name' => $m->name, 'role' => $m->role, 'sold' => $sold, 'voids' => $gone->count(), 'void_amount' => $sum($gone), 'void_pct' => $sold > 0 ? round($sum($gone) * 100 / ($sold + $sum($gone)), 1) : ($gone->count() ? 100 : 0), 'discount' => $off, 'discount_pct' => $made->sum('sub') > 0 ? round($off * 100 / $made->sum('sub'), 1) : 0,
                'refunds' => $sum($mine->where('action', 'bill.refund')), 'short' => (int) -$shifts->where('closed_by', $m->id)->where('diff', '<', 0)->sum('diff'), 'short_times' => $shifts->where('closed_by', $m->id)->where('diff', '<', 0)->count(), 'prices' => $mine->where('action', 'price.differs')->count(), 'gaps' => $mine->where('action', 'bill.gap')->count()];
        });
        $busy = $rows->filter(fn (array $r): bool => $r['sold'] > 0);
        [$voids, $offs] = [$busy->avg('void_pct') ?? 0, $busy->avg('discount_pct') ?? 0];
        $line = Tenant::shop()->setting('alerts')['cash_short'];
        $rows = $rows->map(fn (array $r): array => $r + ['why' => array_values(array_filter([
            $r['voids'] >= 3 && $r['void_pct'] > max(3, $voids * 1.5) ? 'voids' : null, $r['discount_pct'] > max(5, $offs * 1.5) ? 'discount' : null, $r['short'] > $line ? 'short' : null, $r['prices'] ? 'prices' : null, $r['gaps'] ? 'gaps' : null, $r['refunds'] > 0 && $r['refunds'] > $r['sold'] * 0.03 ? 'refunds' : null]))]);
        $names = $people->pluck('name', 'id');
        // Dishes the kitchen made, for which nobody paid.
        $loose = $this->rows(Order::class)->whereIn('state', ['open', 'cancelled'])->where('at', '<', now()->subHours(3))->get()->map(function (Order $o) use ($names): ?array {
            $items = OrderItem::where('order_id', $o->id)->whereNotNull('sent_at')->get();
            $made = $o->state === 'open' ? $items->where('state', '!=', 'cancelled')->filter(fn (OrderItem $i): bool => $i->billed < $i->qty && $i->parent === null) : $items->whereNotNull('cooking_at');

            return $made->isEmpty() ? null : ['order' => $o->uuid, 'no' => $o->no, 'state' => $o->state, 'at' => $o->at->toIso8601String(), 'who' => $names[$o->member_id] ?? '-', 'amount' => (int) $made->sum(fn (OrderItem $i): int => Calc::round($i->price * ($i->qty - $i->billed))), 'reason' => $o->note];
        })->filter()->values()->all();

        return ['people' => $rows->sortByDesc(fn (array $r): int => count($r['why']) * 1000 + $r['voids'])->values()->all(), 'loose' => $loose];
    }

    // ------------------------------------------------------------------ the first page of the owner

    /** @return array<string, mixed> */
    public function today(): array
    {
        $me = Tenant::member();
        $may = fn (string $right): bool => $me === null || $me->can($right);
        $bills = $this->bills();
        $net = (int) $bills->sum(self::net(...));
        $yesterday = $this->clone($y = CarbonImmutable::parse($this->from)->subDay()->format('Y-m-d'), $y)->bills()->filter(fn (Bill $b): bool => $b->at->format('H:i') <= now()->format('H:i'));
        $answer = ['sales' => (int) $bills->sum('total'), 'bills' => $bills->whereNull('refund_of_id')->count(), 'before' => (int) $yesterday->sum('total'), 'hours' => $bills->groupBy(fn (Bill $b): int => $b->at->hour)->map(fn (Collection $g): int => (int) $g->sum('total')), 'warnings' => $this->warnings($may)];
        $may('money') && $answer['cash'] = Book::balance('cash', $this->branch);
        if ($may('cost')) {
            $day = $this->profit()[0];
            $answer += ['food' => $day['food'], 'food_pct' => $net > 0 ? round($day['food'] * 100 / $net, 1) : 0, 'profit' => $day['profit'], 'even' => $this->breakEven()];
        }

        return $answer;
    }

    /** @return list<array{what: string, to: string, n?: int, name?: string, amount?: int}> */
    private function warnings(callable $may): array
    {
        $alerts = Tenant::shop()->setting('alerts');
        $all = [];
        if ($may('cost')) {
            $low = array_filter($this->costs()['dishes'], fn (array $d): bool => $d['low']);
            $low && $all[] = ['what' => 'margin', 'to' => 'costs', 'n' => count($low), 'name' => reset($low)['name']];
        }
        if ($may('stock')) {
            $stock = Stock::when($this->branch, fn ($q) => $q->where('branch_id', $this->branch))->get()->groupBy('good_id')->map(fn (Collection $g): float => (float) $g->sum('qty'));
            $low = Good::where('is_active', true)->where('low', '>', 0)->get()->filter(fn (Good $g): bool => ($stock[$g->id] ?? 0) <= $g->low);
            $low->isNotEmpty() && $all[] = ['what' => 'stock', 'to' => 'stock', 'n' => $low->count(), 'name' => $low->first()->name];
            $old = Lot::where('left', '>', 0)->whereNotNull('expires_on')->where('expires_on', '<=', now()->addDay()->format('Y-m-d 23:59:59'))->when($this->branch, fn ($q) => $q->where('branch_id', $this->branch))->with('good')->get();
            $old->isNotEmpty() && $all[] = ['what' => 'expiry', 'to' => 'stock', 'n' => $old->count(), 'name' => $old->first()->good->name];
        }
        $may('money') && ($short = Shift::where('closed_at', '>=', now()->subDay())->where('diff', '<', -$alerts['cash_short'])->when($this->branch, fn ($q) => $q->where('branch_id', $this->branch))->sum('diff')) && $all[] = ['what' => 'short', 'to' => 'money', 'amount' => (int) -$short];
        foreach ($may('platforms') ? $this->aging() : [] as $p) {
            $p['late'] > 0 && $all[] = ['what' => 'platform', 'to' => 'platforms', 'name' => $p['name'], 'amount' => $p['late'], 'n' => $p['oldest']];
        }
        foreach (Record::where('kind', 'paper')->where('is_active', true)->get() as $r) {
            $left = (int) today()->diffInDays(CarbonImmutable::parse($r->data['expires']), false);
            $left <= ($r->data['warn'] ?? 30) && $all[] = ['what' => 'paper', 'to' => 'papers', 'name' => $r->data['name'], 'n' => $left];
        }
        $bad = Record::where('kind', 'feedback')->where('created_at', '>=', now()->subDays(3))->get()->filter(fn (Record $r): bool => ($r->data['stars'] ?? 5) <= 2 && ! ($r->data['seen'] ?? false));
        $bad->isNotEmpty() && $all[] = ['what' => 'feedback', 'to' => 'customers', 'n' => $bad->count(), 'name' => $bad->last()->data['text'] ?? null];
        $open = Record::where('kind', 'complaint')->where('is_active', true)->get()->filter(fn (Record $r): bool => $r->data['state'] === 'open')->count();
        $open && $all[] = ['what' => 'complaint', 'to' => 'customers', 'n' => $open];

        return $all;
    }

    /** The account of all staff for a month: days, wage, what was given and cut. @return list<array<string, mixed>> */
    public function wages(string $month): array
    {
        $from = CarbonImmutable::parse("$month-01");
        $days = $from->daysInMonth;
        $this->between($from->format('Y-m-d'), $from->endOfMonth()->format('Y-m-d'), $this->branch);
        $attend = Record::where('kind', 'attend')->where('day', '>=', $this->from)->where('day', '<=', "$this->to 23:59:59")->get()->groupBy('ref');
        $leaves = Record::where('kind', 'leave')->where('is_active', true)->where('day', '>=', $from->subDays(40)->format('Y-m-d'))->get()->groupBy(fn (Record $r): string => $r->data['member']);
        $bills = $this->bills()->groupBy('waiter_id');

        return Member::where('is_active', true)->when($this->branch, fn ($q) => $q->where('branch_id', $this->branch))->orderBy('id')->get()->map(function (Member $m) use ($attend, $leaves, $days, $bills, $month): array {
            $mine = $attend[$m->uuid] ?? collect();
            $came = $mine->filter(fn (Record $r): bool => filled($r->data['in'] ?? null))->count();
            $absent = $mine->filter(fn (Record $r): bool => (bool) ($r->data['absent'] ?? false))->count();
            $unpaid = 0;
            foreach ($leaves[$m->uuid] ?? [] as $l) {
                for ($d = $l->day; ($l->data['paid'] ?? true) === false && $d->format('Y-m-d') <= ($l->data['to'] ?? $l->day->format('Y-m-d')); $d = $d->copy()->addDay()) {
                    $unpaid += $d->format('Y-m') === $month ? 1 : 0;
                }
            }
            $amount = (int) ($m->pay['amount'] ?? 0);
            $daily = ($m->pay['type'] ?? 'monthly') === 'daily';
            $base = $daily ? $amount * $came : $amount;
            $cut = $daily ? 0 : Calc::round($amount / $days * ($absent + $unpaid));
            $mybills = $bills[$m->id] ?? collect();
            $commission = Calc::round($mybills->sum(self::net(...)) * (float) ($m->pay['commission'] ?? 0) / 100);
            $party = Party::where('kind', 'staff')->where('data->member', $m->uuid)->first();
            $lines = $party ? $this->rows(Entry::class)->where('party_id', $party->id)->get() : collect();
            $written = $party && ($w = Entry::where(['party_id' => $party->id, 'kind' => 'wage', 'ref' => "wage:$month"])->whereNull('undoes_id')->latest('id')->first()) && ! Entry::where('undoes_id', $w->id)->exists();

            return ['member' => $m->uuid, 'name' => $m->name, 'role' => $m->role, 'type' => $daily ? 'daily' : 'monthly', 'amount' => $amount, 'food' => (int) ($m->pay['food'] ?? 0), 'came' => $came, 'absent' => $absent, 'unpaid' => $unpaid, 'base' => $base, 'cut' => $cut, 'commission' => $commission, 'tips' => (int) $mybills->sum('tips'), 'wage' => max(0, $base - $cut) + $commission,
                'advance' => (int) -$lines->where('kind', 'advance_pay')->sum('money'), 'paid' => (int) -$lines->where('kind', 'wage_pay')->sum('money'), 'cuts' => (int) $lines->where('kind', 'cut')->sum('owed'), 'food_paid' => (int) -$lines->where('kind', 'food')->sum('money'), 'due' => $party ? -$party->due : 0, 'party' => $party?->uuid, 'written' => (bool) $written];
        })->all();
    }
}
