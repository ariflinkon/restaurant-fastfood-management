<?php

namespace App\Services\Acts;

use App\Exceptions\Refused;
use App\Models\Branch;
use App\Models\Conflict;
use App\Models\Login;
use App\Models\Member;
use App\Models\Record;
use App\Services\Desk;
use App\Support\Audits;
use App\Support\Defaults;
use App\Support\In;
use App\Support\Kinds;
use App\Support\Look;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** People, branches, the settings, attendance, and everything that is only written down. */
class Staff
{
    public function member(array $data): array
    {
        $d = In::read($data, ['uuid' => 'required|uuid', 'name' => 'required|string|max:80', 'phone' => 'nullable|string|max:20', 'role' => ['required', Rule::in(Member::ROLES)], 'branch' => 'nullable|uuid', 'pin' => 'nullable|digits_between:4,6', 'is_active' => 'nullable|boolean', 'rights' => 'nullable|array', 'rights.discount' => 'nullable|numeric|between:0,100',
            'pay' => 'nullable|array:type,amount,food,commission', 'pay.type' => 'nullable|in:monthly,daily', 'pay.amount' => 'nullable|integer|between:0,1000000000', 'pay.food' => 'nullable|integer|between:0,10000000', 'pay.commission' => 'nullable|numeric|between:0,50']);
        $m = Member::byUuid($d['uuid']);
        ($m?->role === 'owner') !== ($d['role'] === 'owner') && throw new Refused('OWNER', 'মালিক একজনই থাকেন।', 'There is one owner.');
        $active = $d['is_active'] ?? true;
        $most = Tenant::shop()->allows('max_users');
        if ($active && ! $m?->is_active && $most !== null && Member::where('is_active', true)->count() >= $most) {
            throw new Refused('USERS', 'আপনার প্যাকেজে আর লোক যোগ করা যায় না।', 'Your package allows no more people.', 402);
        }
        $rights = $d['rights'] === null ? $m?->rights : array_filter(array_intersect_key($d['rights'], Member::RIGHTS + ['discount' => 1]), fn ($v): bool => $v !== null);
        $set = ['name' => $d['name'], 'phone' => In::phone($d['phone']), 'role' => $d['role'], 'branch_id' => $d['branch'] ? Branch::need($d['branch'])->id : ($m->branch_id ?? Tenant::branch()->id), 'is_active' => $active, 'rights' => $rights ?: null, 'pay' => $d['pay'] ?? $m?->pay];
        $d['pin'] && $set['pin'] = Hash::make($d['pin']);
        if ($m) {
            Audits::note('member.save', $m->name, array_filter(['role' => $m->role !== $d['role'] ? "$m->role → {$d['role']}" : null, 'rights' => $m->rights != $set['rights'] ? $set['rights'] : null, 'off' => $m->is_active && ! $active ?: null, 'pin' => $d['pin'] ? true : null]));
            $m->update($set);
            $active && ! $d['pin'] || Login::where('member_id', $m->id)->where('by_pin', true)->delete();
        } else {
            $d['pin'] || throw new Refused('PIN', 'এই লোকের জন্য ৪ সংখ্যার একটি পিন দিন।', 'Give this person a PIN of 4 digits.');
            $m = Member::create(['uuid' => $d['uuid']] + $set);
            Audits::note('member.new', $m->name, ['role' => $m->role]);
        }

        return ['member' => $m->uuid];
    }

    /** Letters, size and language belong to the account, so they are the same on every device. */
    public function prefs(array $data): array
    {
        $d = In::read($data, ['body' => ['nullable', Rule::in(array_keys(Look::fonts(true)))], 'heading' => ['nullable', Rule::in(array_keys(Look::fonts()))], 'size' => 'nullable|in:small,normal,large', 'language' => 'nullable|in:bn,en']);
        $me = Tenant::member();
        $me->update(['prefs' => array_filter(array_replace($me->prefs ?? [], array_intersect_key($d, $data))) ?: null]);

        return [];
    }

    public function branch(array $data): array
    {
        $d = In::read($data, ['uuid' => 'required|uuid', 'name' => 'required|string|max:80', 'phone' => 'nullable|string|max:20', 'address' => 'nullable|string|max:300', 'is_kitchen' => 'nullable|boolean', 'is_active' => 'nullable|boolean']);
        $b = Branch::byUuid($d['uuid']);
        $most = Tenant::shop()->allows('max_branches');
        $active = $d['is_active'] ?? true;
        $active && ! $b?->is_active && $most !== null && Branch::where('is_active', true)->count() >= $most && throw new Refused('BRANCHES', 'আপনার প্যাকেজে আর শাখা যোগ করা যায় না।', 'Your package allows no more branches.', 402);
        ! $active && Branch::where('is_active', true)->count() <= 1 && throw new Refused('LAST', 'অন্তত একটি শাখা চালু থাকবে।', 'One branch has to stay.');
        $set = ['name' => $d['name'], 'phone' => $d['phone'], 'address' => $d['address'], 'is_kitchen' => $d['is_kitchen'] ?? false, 'is_active' => $active];
        $b ? $b->update($set) : $b = Branch::create(['uuid' => $d['uuid']] + $set);

        return ['branch' => $b->uuid];
    }

    /** Settings, by their first name: only what is sent is changed. */
    public function shop(array $data): array
    {
        $money = 'nullable|integer|between:0,1000000000';
        $time = ['nullable', 'regex:/^\d\d:\d\d$/'];
        $printer = ['none', 'lan', 'bluetooth', 'usb', 'system'];
        $d = Validator::validate($data, ['name' => 'nullable|string|max:120', 'phone' => 'nullable|string|max:20', 'address' => 'nullable|string|max:300', 'settings' => 'nullable|array',
            'settings.type' => 'in:'.implode(',', Defaults::TYPES), 'settings.language' => 'in:bn,en', 'settings.ready' => 'boolean',
            'settings.vat' => 'array:on,rate,catering,inclusive,bin,name,address', 'settings.vat.rate' => 'nullable|numeric|between:0,50', 'settings.vat.catering' => 'nullable|numeric|between:0,50', 'settings.vat.on' => 'boolean', 'settings.vat.inclusive' => 'boolean', 'settings.vat.bin' => 'nullable|string|max:40', 'settings.vat.name' => 'nullable|string|max:160', 'settings.vat.address' => 'nullable|string|max:300',
            'settings.service' => 'array:on,pct', 'settings.service.on' => 'boolean', 'settings.service.pct' => 'nullable|numeric|between:0,50', 'settings.packing' => 'array:parcel,delivery', 'settings.packing.*' => $money,
            'settings.stations' => 'array|min:1|max:12', 'settings.stations.*.id' => 'required|string|max:40', 'settings.stations.*.name' => 'required|string|max:40', 'settings.stations.*.printer' => 'nullable|array:kind,host,width', 'settings.stations.*.printer.kind' => ['nullable', Rule::in($printer)], 'settings.stations.*.printer.host' => ['nullable', 'regex:/^[\w.:-]{1,80}$/'], 'settings.stations.*.printer.width' => 'nullable|in:58,80',
            'settings.receipt' => 'array:kind,host,width,footer,language,auto', 'settings.receipt.kind' => [Rule::in($printer)], 'settings.receipt.host' => ['nullable', 'regex:/^[\w.:-]{1,80}$/'], 'settings.receipt.width' => 'in:58,80', 'settings.receipt.footer' => 'nullable|string|max:300', 'settings.receipt.language' => 'in:bn,en', 'settings.receipt.auto' => 'boolean',
            'settings.slots' => 'array|max:10', 'settings.slots.*.id' => 'required|string|max:20', 'settings.slots.*.name' => 'required|string|max:40', 'settings.slots.*.from' => ['required', $time[1]], 'settings.slots.*.to' => ['required', $time[1]], 'settings.slots.*.ramadan' => 'nullable|boolean',
            'settings.zones' => 'array|min:1|max:12', 'settings.zones.*' => 'string|max:40', 'settings.areas' => 'array|max:60', 'settings.areas.*.name' => 'required|string|max:80', 'settings.areas.*.fee' => $money, 'settings.areas.*.min' => $money,
            'settings.online' => 'array:on,qr,open,close,closed,min,cod,prepay,note', 'settings.online.on' => 'boolean', 'settings.online.qr' => 'boolean', 'settings.online.open' => $time, 'settings.online.close' => $time, 'settings.online.closed' => 'nullable|array|max:7', 'settings.online.closed.*' => 'integer|between:0,6', 'settings.online.min' => $money, 'settings.online.cod' => 'boolean', 'settings.online.prepay' => 'boolean', 'settings.online.note' => 'nullable|string|max:300',
            'settings.pay' => 'array:name,bkash,nagad,rocket,qr', 'settings.pay.*' => 'nullable|string|max:80', 'settings.loyalty' => 'array:on,per,value,stamp_on,stamp_category,stamp_buy,birthday', 'settings.loyalty.on' => 'boolean', 'settings.loyalty.per' => 'nullable|integer|min:100', 'settings.loyalty.value' => $money, 'settings.loyalty.stamp_on' => 'boolean', 'settings.loyalty.stamp_buy' => 'nullable|integer|between:2,100', 'settings.loyalty.stamp_category' => 'nullable|uuid', 'settings.loyalty.birthday' => 'nullable|numeric|between:0,100',
            'settings.alerts' => 'array:table_minutes,late_minutes,cost_pct,absent_days,cash_short', 'settings.alerts.*' => 'nullable|integer|between:0,100000000', 'settings.ramadan' => 'array:on,iftar,slots', 'settings.ramadan.on' => 'boolean', 'settings.ramadan.iftar' => $time, 'settings.ramadan.slots' => 'nullable|array|max:12', 'settings.ramadan.slots.*' => $time,
            'settings.shifts' => 'array|max:8', 'settings.shifts.*.name' => 'required|string|max:40', 'settings.shifts.*.from' => $time, 'settings.shifts.*.to' => $time, 'settings.checks' => 'array:fridges,cold,tasks', 'settings.checks.fridges' => 'nullable|array|max:20', 'settings.checks.fridges.*' => 'string|max:60', 'settings.checks.tasks' => 'nullable|array|max:40', 'settings.checks.tasks.*' => 'string|max:120', 'settings.checks.cold' => 'nullable|array|size:2', 'settings.checks.cold.*' => 'numeric|between:-60,60',
            'settings.costs' => 'array|max:40', 'settings.costs.*' => 'string|max:40', 'settings.texts' => 'array:'.implode(',', array_keys(Defaults::TEXTS)), 'settings.texts.*' => 'nullable|string|max:600']);
        $shop = Tenant::shop();
        $set = array_intersect_key($d, ['name' => 1, 'phone' => 1, 'address' => 1]);
        array_key_exists('name', $set) && blank($set['name']) && throw new Refused('NAME', 'দোকানের নাম লিখুন।', 'Write the name.');
        if (isset($d['settings'])) {
            $new = array_intersect_key($d['settings'], array_diff_key(Defaults::settings(), ['coupons' => 1, 'referred_by' => 1]));
            $now = $shop->settings ?? [];
            foreach ($new as $key => $value) {
                // Lists are replaced, groups are filled up.
                $new[$key] = is_array($value) && ! array_is_list($value) ? $value + (array) $shop->setting($key) : $value;
            }
            isset($new['vat']) && Audits::note('shop.vat', null, $new['vat']);
            $set['settings'] = $new + $now;
        }
        $shop->update($set);

        return [];
    }

    // ------------------------------------------------------------------ what is only written down

    public function record(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['uuid' => 'required|uuid', 'kind' => 'required|string|max:12', 'day' => 'nullable|date_format:Y-m-d', 'ref' => 'nullable|string|max:60', 'data' => 'present|array', 'off' => 'nullable|boolean', 'everywhere' => 'nullable|boolean']);
        $rule = Kinds::all()[$d['kind']] ?? throw new Refused('UNKNOWN', 'অ্যাপটি আপডেট করুন।', 'Please update the app.');
        $me = Tenant::member();
        $me !== null && ! Kinds::mayWrite($me, $d['kind']) && ! ($d['kind'] === 'item' && array_keys($d['data']) === ['out'] && $me->hasRole('cashier', 'cook', 'waiter')) && throw new Refused('NOT_ALLOWED', 'এই কাজের অনুমতি আপনার নেই।', 'You are not allowed to do that.', 403);
        $r = Record::byUuid($d['uuid']);
        $r && $r->kind !== $d['kind'] && throw new Refused('UNKNOWN', 'অ্যাপটি আপডেট করুন।', 'Please update the app.');
        $before = $r->data ?? [];
        // Two people who change different things of one dish both keep their change.
        $whole = array_replace($before, $d['data']);
        $clean = Validator::validate($whole, $rule[3]);
        // What an act wrote besides the form stays.
        $kept = array_diff_key($before, $rule[3]);
        $new = array_filter($clean, fn ($v): bool => $v !== null) + $kept;
        strlen((string) json_encode($new)) > 200_000 && throw new Refused('TOO_BIG', 'তথ্য অনেক বড়।', 'This is too much.');
        $set = ['data' => $new, 'is_active' => ! ($d['off'] ?? false)];
        array_key_exists('day', $data) && $set['day'] = $d['day'];
        if ($r) {
            array_key_exists('ref', $data) && $d['kind'] !== 'table' && $set['ref'] = $d['ref'];
            $d['kind'] === 'item' && $this->prices($before, $new);
            $r->update($set);
        } else {
            // The address of a table cannot be guessed, so nobody orders from home.
            $ref = $d['kind'] === 'table' ? Str::random(28) : $d['ref'];
            $r = Record::create(['uuid' => $d['uuid'], 'kind' => $d['kind'], 'member_id' => $me?->id, 'branch_id' => ($d['everywhere'] ?? false) || in_array($d['kind'], ['category', 'item', 'addons', 'recipe', 'offer', 'fixed', 'holiday', 'template', 'mealplan'], true) ? null : Tenant::branch()->id, 'ref' => $ref] + $set);
        }
        $d['kind'] === 'event' && Accounts::event($r, $at);
        ($d['off'] ?? false) && Audits::note('record.off', $new['name'] ?? $new['title'] ?? $d['kind'], ['kind' => $d['kind']]);

        return ['record' => $r->uuid];
    }

    /** A new sign on a table: the old one leads nowhere any more. */
    public function token(array $data): array
    {
        $table = Record::where('kind', 'table')->where('uuid', In::read($data, ['table' => 'required|uuid'])['table'])->firstOrFail();
        $table->update(['ref' => Str::random(28)]);

        return [];
    }

    /** A price that changed is written down; bills that were made keep the old one. */
    private function prices(array $before, array $after): void
    {
        $old = collect($before['variants'] ?? [])->pluck('price', 'id');
        foreach ($after['variants'] as $v) {
            isset($old[$v['id']]) && $old[$v['id']] !== $v['price'] && Audits::note('price.change', trim("{$after['name']} ".($v['name'] ?? '')), ['before' => $old[$v['id']], 'after' => $v['price']]);
        }
    }

    /** Many rows at once: a ready menu for the kind of shop, or a menu from Excel. @param array<string, mixed> $data */
    public function import(array $data, CarbonImmutable $at): array
    {
        $rows = In::read($data, ['goods' => 'nullable|array|max:400', 'records' => 'nullable|array|max:1500']);
        foreach ($rows['goods'] ?? [] as $good) {
            app(Store::class)->good((array) $good);
        }
        foreach ($rows['records'] ?? [] as $r) {
            in_array($r['kind'] ?? null, ['category', 'item', 'addons', 'recipe', 'table'], true) || throw new Refused('UNKNOWN', 'অ্যাপটি আপডেট করুন।', 'Please update the app.');
            $this->record((array) $r, $at);
        }

        return ['count' => count($rows['records'] ?? [])];
    }

    /** Coming and going. Everybody can write it for himself, a manager for anybody. */
    public function attend(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['member' => 'nullable|uuid', 'what' => 'required|in:in,out,absent', 'time' => ['nullable', 'regex:/^\d\d:\d\d$/'], 'day' => 'nullable|date_format:Y-m-d']);
        $me = Tenant::member();
        $m = $d['member'] ? Member::need($d['member']) : $me;
        $mine = $m->id === $me->id;
        ($mine && $d['time'] === null && $d['day'] === null) || $me->hasRole('owner', 'manager') || throw new Refused('NOT_ALLOWED', 'শুধু নিজের হাজিরা দেওয়া যায়।', 'You can only write your own.', 403);
        $day = $d['day'] ?? $at->format('Y-m-d');
        $r = Record::where(['kind' => 'attend', 'ref' => $m->uuid])->where('day', '>=', $day)->where('day', '<=', "$day 23:59:59")->first();
        $set = $d['what'] === 'absent' ? ['absent' => true, 'in' => null, 'out' => null] : ['absent' => false, $d['what'] => $d['time'] ?? $at->format('H:i')];
        $r ? $r->update(['data' => $set + $r->data]) : Record::create(['kind' => 'attend', 'branch_id' => $m->branch_id, 'member_id' => $me->id, 'ref' => $m->uuid, 'day' => $day, 'data' => $set + ['in' => null, 'out' => null]]);

        return [];
    }

    // ------------------------------------------------------------------ what could not be done

    public function conflict(array $data, CarbonImmutable $at): array
    {
        $d = In::read($data, ['conflict' => 'required|uuid', 'do' => 'required|in:again,drop', 'data' => 'nullable|array']);
        $c = Conflict::where('state', 'open')->where('uuid', $d['conflict'])->firstOrFail();
        if ($d['do'] === 'again') {
            // Written by the person who decides now, so a missing right or PIN does not stop it a second time.
            app(Desk::class)->do($c->type, ($d['data'] ?? []) + $c->data, CarbonImmutable::parse($c->at));
        }
        $c->update(['state' => $d['do'] === 'again' ? 'done' : 'dropped']);
        Audits::note("conflict.{$d['do']}", $c->type, ['reason' => $c->reason]);

        return [];
    }
}
