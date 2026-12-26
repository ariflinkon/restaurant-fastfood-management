<?php

namespace App\Support;

use App\Models\Member;

/**
 * The kinds of App\Models\Record: who may read one, who may write one from a device, and what it has to hold. A kind without "write" is made only by
 * an act of its own (App\Services\Desk), because more than the record changes with it.
 */
class Kinds
{
    private const ALL = Member::ROLES;

    private const FRONT = ['owner', 'manager', 'cashier', 'waiter'];

    private const PRICE = 'integer|between:0,100000000';

    /** kind => [read, write, days kept on a device, rules]. read and write: roles, or the name of a right. @return array<string, array{0: mixed, 1: mixed, 2: ?int, 3: array<string, mixed>}> */
    public static function all(): array
    {
        $time = 'regex:/^\d\d:\d\d$/';

        return [
            'category' => [self::ALL, 'menu', null, ['name' => 'required|string|max:60', 'name_en' => 'nullable|string|max:60', 'icon' => 'nullable|string|max:20', 'sort' => 'nullable|integer']],
            'item' => [self::ALL, 'menu', null, [
                'name' => 'required|string|max:120', 'name_en' => 'nullable|string|max:120', 'category' => 'nullable|uuid', 'icon' => 'nullable|string|max:20', 'photo' => 'nullable|uuid', 'sort' => 'nullable|integer', 'station' => 'nullable|string|max:40', 'minutes' => 'nullable|integer|between:0,600', 'about' => 'nullable|string|max:300',
                'variants' => 'required|array|min:1|max:20', 'variants.*.id' => 'required|string|max:40', 'variants.*.name' => 'nullable|string|max:60', 'variants.*.name_en' => 'nullable|string|max:60', 'variants.*.price' => 'required|'.self::PRICE, 'variants.*.portion' => 'nullable|numeric|between:0.01,1000', 'variants.*.prices' => 'nullable|array|max:20', 'variants.*.prices.*' => 'nullable|'.self::PRICE,
                'addons' => 'nullable|array|max:20', 'addons.*' => 'uuid', 'combo' => 'nullable|array|max:20', 'combo.*.item' => 'required|uuid', 'combo.*.variant' => 'nullable|string|max:40', 'combo.*.qty' => 'required|numeric|between:0.1,100', 'slots' => 'nullable|array|max:10', 'slots.*' => 'string|max:20',
                'out' => 'nullable|date_format:Y-m-d', 'online' => 'nullable|boolean', 'popular' => 'nullable|boolean', 'by_kg' => 'nullable|boolean']],
            'addons' => [self::ALL, 'menu', null, ['name' => 'required|string|max:60', 'min' => 'nullable|integer|between:0,20', 'max' => 'nullable|integer|between:1,20', 'options' => 'required|array|min:1|max:30', 'options.*.id' => 'required|string|max:40', 'options.*.name' => 'required|string|max:60', 'options.*.price' => 'required|'.self::PRICE]],
            'recipe' => ['cost', 'cost', null, ['of' => 'required|string|max:60', 'variant' => 'nullable|string|max:40', 'makes' => 'nullable|numeric|between:0.001,10000000', 'unit' => 'nullable|string|max:30', 'lines' => 'required|array|max:60', 'lines.*.good' => 'required|uuid', 'lines.*.qty' => 'required|numeric|between:0.0001,10000000', 'lines.*.unit' => 'required|string|max:30', 'note' => 'nullable|string|max:2000']],
            'table' => [self::ALL, self::FRONT, null, ['name' => 'required|string|max:20', 'zone' => 'nullable|string|max:40', 'seats' => 'required|integer|between:1,60', 'shape' => 'required|in:round,square,long', 'x' => 'required|numeric|between:0,100', 'y' => 'required|numeric|between:0,100', 'dirty' => 'nullable|boolean', 'seated_at' => 'nullable|date']],
            'booking' => [self::FRONT, self::FRONT, 60, ['name' => 'required|string|max:80', 'phone' => 'nullable|string|max:20', 'at' => 'required|date', 'guests' => 'required|integer|between:1,2000', 'tables' => 'nullable|array|max:30', 'tables.*' => 'uuid', 'party' => 'nullable|uuid', 'state' => 'required|in:booked,came,noshow,cancelled', 'note' => 'nullable|string|max:300']],
            'offer' => [self::FRONT, 'menu', null, ['name' => 'required|string|max:80', 'type' => 'required|in:percent,amount,bogo', 'value' => 'nullable|numeric|between:0,100000000', 'code' => 'nullable|string|max:20', 'items' => 'nullable|array|max:200', 'items.*' => 'uuid', 'categories' => 'nullable|array|max:60', 'categories.*' => 'uuid', 'min' => 'nullable|'.self::PRICE,
                'most' => 'nullable|'.self::PRICE, 'from' => ['nullable', $time], 'to' => ['nullable', $time], 'days' => 'nullable|array|max:7', 'days.*' => 'integer|between:0,6', 'until' => 'nullable|date_format:Y-m-d', 'limit' => 'nullable|integer|min:1', 'buy' => 'nullable|integer|between:1,20', 'free' => 'nullable|integer|between:1,20', 'online' => 'nullable|boolean']],
            'complaint' => [self::FRONT, self::FRONT, 180, ['text' => 'required|string|max:1000', 'name' => 'nullable|string|max:80', 'phone' => 'nullable|string|max:20', 'party' => 'nullable|uuid', 'about' => 'nullable|string|max:60', 'solution' => 'nullable|string|max:1000', 'state' => 'required|in:open,solved']],
            'feedback' => [['owner', 'manager'], null, 180, []],
            'call' => [self::FRONT, self::FRONT, 1, ['what' => 'required|in:waiter,bill,water', 'table' => 'required|uuid', 'done' => 'nullable|boolean']],
            'pot' => [self::ALL, null, 45, []],
            'bazar' => ['stock', 'stock', 60, ['name' => 'nullable|string|max:80', 'state' => 'required|in:list,buying,done', 'buyer' => 'nullable|uuid', 'given' => 'nullable|'.self::PRICE, 'lines' => 'present|array|max:200', 'lines.*.id' => 'required|string|max:40', 'lines.*.good' => 'nullable|uuid', 'lines.*.name' => 'required|string|max:120', 'lines.*.qty' => 'required|numeric|min:0', 'lines.*.unit' => 'required|string|max:30',
                'lines.*.got' => 'nullable|numeric|min:0', 'lines.*.price' => 'nullable|'.self::PRICE, 'lines.*.done' => 'nullable|boolean', 'lines.*.supplier' => 'nullable|uuid', 'event' => 'nullable|uuid']],
            'purchase' => ['stock', null, 120, []],
            'count' => ['stock', null, 90, []],
            'transfer' => ['stock', null, 60, []],
            'statement' => ['platforms', null, 200, []],
            'loss' => ['platforms', null, 200, []],
            'template' => ['platforms', 'platforms', null, ['platform' => 'required|uuid', 'columns' => 'required|array|max:12', 'columns.*' => 'nullable|string|max:120', 'skip' => 'nullable|integer|between:0,50']],
            'event' => [['owner', 'manager', 'cashier'], ['owner', 'manager', 'cashier'], 400, ['title' => 'required|string|max:120', 'name' => 'required|string|max:80', 'phone' => 'nullable|string|max:20', 'party' => 'nullable|uuid', 'at' => 'required|date', 'place' => 'nullable|string|max:300', 'guests' => 'required|integer|between:1,100000', 'per_head' => 'required|'.self::PRICE, 'items' => 'nullable|array|max:60',
                'items.*.item' => 'required|uuid', 'items.*.variant' => 'nullable|string|max:40', 'items.*.qty' => 'required|numeric|between:0,1000', 'extras' => 'nullable|array|max:40', 'extras.*.name' => 'required|string|max:80', 'extras.*.price' => 'required|'.self::PRICE, 'discount' => 'nullable|'.self::PRICE, 'vat' => 'nullable|numeric|between:0,100', 'state' => 'required|in:quote,booked,done,cancelled', 'note' => 'nullable|string|max:1000']],
            'mealplan' => [['owner', 'manager', 'cashier'], ['owner', 'manager', 'cashier'], null, ['name' => 'required|string|max:120', 'party' => 'required|uuid', 'price' => 'required|'.self::PRICE, 'count' => 'required|integer|between:1,5000', 'days' => 'required|array|min:1|max:7', 'days.*' => 'integer|between:0,6', 'items' => 'nullable|string|max:300', 'from' => 'required|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'time' => ['nullable', $time], 'prepaid' => 'nullable|boolean']],
            'mealday' => [['owner', 'manager', 'cashier'], null, 60, []],
            'fixed' => ['money', 'money', null, ['name' => 'required|string|max:80', 'amount' => 'required|'.self::PRICE]],
            'holiday' => [self::ALL, 'menu', null, ['name' => 'required|string|max:80']],
            'attend' => [['owner', 'manager'], null, 100, []],
            'leave' => [['owner', 'manager'], ['owner', 'manager'], 200, ['member' => 'required|uuid', 'to' => 'nullable|date_format:Y-m-d', 'why' => 'nullable|string|max:200', 'paid' => 'nullable|boolean']],
            'roster' => [['owner', 'manager'], ['owner', 'manager'], 40, ['member' => 'required|uuid', 'shift' => 'required|string|max:40']],
            'paper' => [['owner', 'manager'], ['owner', 'manager'], null, ['name' => 'required|string|max:120', 'type' => 'required|in:trade,vat,fire,food,health,other', 'number' => 'nullable|string|max:80', 'expires' => 'required|date_format:Y-m-d', 'warn' => 'nullable|integer|between:1,180', 'member' => 'nullable|uuid']],
            'check' => [['owner', 'manager', 'cook'], ['owner', 'manager', 'cook'], 60, ['temps' => 'nullable|array|max:20', 'temps.*.name' => 'required|string|max:60', 'temps.*.value' => 'nullable|numeric|between:-60,120', 'temps.*.at' => ['nullable', $time], 'tasks' => 'nullable|array|max:60', 'tasks.*' => 'string|max:120', 'note' => 'nullable|string|max:500']],
            'sent' => [self::FRONT, self::FRONT, 40, ['event' => 'required|string|max:30', 'way' => 'required|in:whatsapp,sms', 'to' => 'nullable|string|max:20', 'about' => 'nullable|string|max:60']],
            'efd' => [['owner', 'manager', 'cashier'], ['owner', 'manager', 'cashier'], 120, ['number' => 'required|string|max:60']],
        ];
    }

    public static function mayRead(Member $m, string $kind): bool
    {
        return self::may($m, self::all()[$kind][0]);
    }

    public static function mayWrite(Member $m, string $kind): bool
    {
        $rule = self::all()[$kind][1] ?? null;

        return $rule !== null && self::may($m, $rule);
    }

    private static function may(Member $m, array|string $rule): bool
    {
        return is_array($rule) ? $m->hasRole(...$rule) : $m->can($rule);
    }
}
