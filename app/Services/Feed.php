<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Branch;
use App\Models\Conflict;
use App\Models\Entry;
use App\Models\Good;
use App\Models\Lot;
use App\Models\Member;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\Record;
use App\Models\Shift;
use App\Models\Shop;
use App\Models\Stock;
use App\Support\Kinds;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What a device keeps of the restaurant. It asks for everything that changed after the number it has. Rows leave the server without what this
 * person may not see: recipes, costs and profit are not in the answer at all when the right is missing.
 */
class Feed
{
    /** Raise it when the rows get another form; every device then loads them anew. */
    private const FORM = 1;

    private const MOST = 2500;

    private const TABLES = ['branches' => Branch::class, 'members' => Member::class, 'parties' => Party::class, 'goods' => Good::class, 'stocks' => Stock::class, 'lots' => Lot::class, 'records' => Record::class, 'orders' => Order::class, 'order_items' => OrderItem::class, 'bills' => Bill::class, 'shifts' => Shift::class, 'entries' => Entry::class, 'conflicts' => Conflict::class];

    /** The table a number of another row leads to. */
    private const LEADS = ['branch_id' => 'branches', 'member_id' => 'members', 'waiter_id' => 'members', 'rider_id' => 'members', 'opened_by' => 'members', 'closed_by' => 'members', 'party_id' => 'parties', 'platform_id' => 'parties', 'good_id' => 'goods', 'order_id' => 'orders', 'shift_id' => 'shifts', 'refund_of_id' => 'bills', 'undoes_id' => 'entries'];

    /** Nobody without the right to costs gets these. */
    private const COST = ['goods' => ['avg_cost', 'last_cost'], 'order_items' => ['cost', 'uses'], 'bills' => ['cost']];

    /** What a device keeps of the past, in days. What is older is read when somebody asks for it. */
    private const DAYS = ['orders' => 7, 'order_items' => 7, 'bills' => 45, 'shifts' => 45, 'entries' => 60];

    /** It changes when this person may see something else than before. The device then throws its copy away. */
    public static function stamp(): string
    {
        $me = Tenant::member();
        $may = array_map(fn (string $right): bool => $me->can($right), array_combine(array_keys(Member::RIGHTS), array_keys(Member::RIGHTS)));

        return substr(hash('sha256', json_encode([self::FORM, Tenant::shop()->uuid, $me->uuid, $me->role, $may, $me->branch_id])), 0, 16);
    }

    /** @return array<string, mixed> */
    public function since(int $since, ?string $stamp): array
    {
        $now = (int) Shop::query()->whereKey(Tenant::id())->value('rev');
        $own = self::stamp();
        $fresh = $stamp !== $own || $since > $now;
        $since = $fresh ? 0 : $since;
        $upTo = $now;
        $queries = [];
        foreach ($since === $now && ! $fresh ? [] : array_keys(self::TABLES) as $table) {
            $q = $this->allowed($table)?->where('rev', '>', $since);
            if ($q === null) {
                continue;
            }
            $this->recent($table, $q, $since === 0);
            $cut = (clone $q)->toBase()->orderBy('rev')->offset(self::MOST)->limit(1)->value('rev');
            // A change is never cut in two.
            $cut !== null && $upTo = min($upTo, max((int) $cut, $since + 1));
            $queries[$table] = $q;
        }
        $tables = [];
        foreach ($queries as $table => $q) {
            $rows = $this->rows($table, $q->where('rev', '<=', $upTo));
            $rows && $tables[$table] = $rows;
        }

        return ['rev' => $upTo, 'stamp' => $own, 'fresh' => $fresh, 'more' => $upTo < $now, 'tables' => (object) $tables] + ($upTo === $now && Tenant::member()->can('money') ? ['balances' => (object) $this->balances()] : []);
    }

    /** The rows of a table this person may see; null: none at all. */
    private function allowed(string $table): ?Builder
    {
        $me = Tenant::member();
        $q = self::TABLES[$table]::query();
        // The owner sees every branch, everybody else the own one.
        $here = fn (Builder $q): Builder => $me->role === 'owner' ? $q : $q->where('branch_id', $me->branch_id);
        $rider = $me->role === 'rider';

        return match ($table) {
            'branches', 'members' => $q,
            'goods' => $rider ? null : $q,
            'stocks', 'lots' => $rider || $me->role === 'waiter' && ! $me->can('stock') ? null : $here($q),
            'parties' => $this->people($q),
            'orders' => $here($rider ? $q->where('type', 'delivery') : $q),
            'order_items' => $q->whereIn('order_id', $here(Order::query())->when($rider, fn ($o) => $o->where('type', 'delivery'))->select('id')),
            'bills' => $me->can('bill') || $me->can('reports') ? $here($q) : ($me->role === 'waiter' ? $q->where('waiter_id', $me->id) : null),
            'shifts' => $me->can('bill') ? $here($q) : null,
            'entries' => $this->book($q),
            'records' => $q->whereIn('kind', array_values(array_filter(array_keys(Kinds::all()), fn (string $kind): bool => Kinds::mayRead($me, $kind))))
                ->when($me->role !== 'owner', fn ($q) => $q->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $me->branch_id)->orWhere(fn ($q) => $q->where('kind', 'transfer')->where('ref', $me->branch->uuid)))),
            'conflicts' => $me->hasRole('owner', 'manager') ? $here($q) : null,
        };
    }

    private function people(Builder $q): ?Builder
    {
        $me = Tenant::member();
        $kinds = array_merge($me->hasRole('owner', 'manager', 'cashier', 'waiter') ? ['customer', 'office', 'platform'] : [], $me->can('stock') || $me->can('money') ? ['supplier'] : [], $me->can('money') ? ['staff'] : [], $me->can('platforms') ? ['platform'] : []);

        return $q->where(fn ($q) => $q->whereIn('kind', $kinds)->orWhere(fn ($q) => $q->where('kind', 'staff')->where('data->member', $me->uuid)));
    }

    private function book(Builder $q): ?Builder
    {
        $me = Tenant::member();
        $own = Party::where('kind', 'staff')->where('data->member', $me->uuid)->select('id');
        if ($me->can('money')) {
            return $me->role === 'owner' ? $q : $q->where(fn ($q) => $q->where('branch_id', $me->branch_id)->orWhereNotNull('party_id'));
        }

        // Who does not keep the money sees the accounts of customers and the own one.
        return $q->where(fn ($q) => $q->whereIn('party_id', $own)->when($me->can('bill'), fn ($q) => $q->orWhereIn('party_id', Party::whereIn('kind', ['customer', 'office'])->select('id'))));
    }

    private function recent(string $table, Builder $q, bool $first): void
    {
        isset(self::DAYS[$table]) && $q->where('updated_at', '>=', now()->subDays(self::DAYS[$table]));
        if ($table === 'records') {
            $q->where(function ($q): void {
                foreach (collect(Kinds::all())->groupBy(fn (array $k): string => (string) $k[2], true) as $days => $kinds) {
                    $q->orWhere(fn ($q) => $q->whereIn('kind', $kinds->keys())->when($days !== '', fn ($q) => $q->where('updated_at', '>=', now()->subDays((int) $days))));
                }
            });
            $first && $q->where('is_active', true);
        }
        $first && $table === 'lots' && $q->where('left', '>', 0);
        $first && $table === 'conflicts' && $q->where('state', 'open');
    }

    /** @return array<string, array<string, int>> branch, account, paisa */
    private function balances(): array
    {
        $names = Branch::pluck('uuid', 'id');
        $all = [];
        foreach (Entry::whereNotNull('account')->when(Tenant::member()->role !== 'owner', fn ($q) => $q->where('branch_id', Tenant::member()->branch_id))->groupBy('branch_id', 'account')->toBase()->selectRaw('branch_id, account, sum(money) as money')->get() as $row) {
            $all[$names[$row->branch_id]][$row->account] = (int) $row->money;
        }

        return $all;
    }

    /** Rows as a device keeps them: with the uuid as `id`, and the uuids of the rows they lead to. @return list<array<string, mixed>> */
    public function rows(string $table, Builder $query): array
    {
        $rows = $query->toBase()->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $me = Tenant::member();
        $cost = $me->can('cost');
        $casts = (new (self::TABLES[$table]))->getCasts();
        $hide = array_flip(['id', 'shop_id', 'hub_user_id', 'pin', 'pin_misses', 'pin_locked_until', 'updated_at', ...($cost ? [] : self::COST[$table] ?? []), ...($table === 'bills' && ! $me->can('platforms') ? ['cut'] : [])]);
        $leads = [];
        foreach (array_intersect_key(self::LEADS, (array) $rows[0]) as $column => $to) {
            $leads[$column] = DB::table($to)->where('shop_id', Tenant::id())->whereIn('id', $rows->pluck($column)->filter()->unique())->pluck('uuid', 'id');
        }

        return $rows->map(function (object $row) use ($table, $me, $cost, $casts, $hide, $leads): array {
            $one = ['id' => $row->uuid];
            foreach ((array) $row as $key => $value) {
                if (isset($hide[$key]) || $key === 'uuid') {
                    continue;
                }
                $cast = $casts[$key] ?? ($key === 'created_at' ? 'datetime' : null);
                if (isset($leads[$key])) {
                    $one[str_ends_with($key, '_id') ? substr($key, 0, -3) : $key] = $value === null ? null : ($leads[$key][$value] ?? null);
                } else {
                    $one[$key] = $value === null ? null : match (true) {
                        $cast === 'array' => json_decode($value, true),
                        $cast === 'boolean' => (bool) $value,
                        $cast === 'float' => (float) $value,
                        $cast === 'datetime' => CarbonImmutable::parse($value, config('app.timezone'))->toIso8601String(),
                        str_starts_with((string) $cast, 'date:') => substr((string) $value, 0, 10),
                        default => $value,
                    };
                }
            }
            if ($table === 'members') {
                $one['has_pin'] = $row->pin !== null;
                $mine = $row->id === $me->id;
                $me->role === 'owner' || $mine || $one['rights'] = null;
                $me->can('money') || $mine || $one['pay'] = null;
                $mine || $me->role === 'owner' || $one['prefs'] = null;
            }
            if ($table === 'bills') {
                // `by` is a number of this server and means nothing on a device.
                $one['lines'] = array_map(fn (array $l): array => array_diff_key($l, ['by' => 1] + ($cost ? [] : ['cost' => 1])), $one['lines'] ?? []);
            }
            if ($table === 'records' && ! $cost) {
                $row->kind === 'pot' && $one['data'] = array_diff_key($one['data'], ['cost' => 1, 'plate_cost' => 1]);
                $row->kind === 'event' && $one['data'] = array_diff_key($one['data'], ['used' => 1]);
            }
            if ($table === 'parties' && $row->kind === 'platform' && ! $me->can('platforms')) {
                unset($one['due']);
                $one['data'] = null;
            }

            return $one;
        })->all();
    }

    // ------------------------------------------------------------------ what is older, or asked for

    /** Everything around some bills. @param list<int> $ids @return array<string, mixed> */
    public function bills(array $ids): array
    {
        $bills = fn () => ($this->allowed('bills') ?? Bill::whereRaw('1 = 0'))->whereIn('id', $ids);

        return array_filter(['bills' => $this->rows('bills', $bills()), 'orders' => $this->rows('orders', Order::whereIn('id', $bills()->select('order_id'))), 'parties' => $this->rows('parties', Party::whereIn('id', $bills()->select('party_id')))]);
    }

    /** The whole account of somebody. @return array<string, mixed> */
    public function party(Party $party): array
    {
        return array_filter(['parties' => $this->rows('parties', $this->people(Party::query())->whereKey($party->id)), 'entries' => $this->rows('entries', $this->book(Entry::query())->where('party_id', $party->id))]) + $this->bills(Bill::where('party_id', $party->id)->latest('id')->limit(100)->pluck('id')->all());
    }

    /** Records of one kind that are too old to be on a device. @return list<array<string, mixed>> */
    public function records(string $kind, string $from, string $to): array
    {
        return $this->rows('records', $this->allowed('records')->where('kind', $kind)->where('day', '>=', $from)->where('day', '<=', "$to 23:59:59")->limit(1000));
    }
}
