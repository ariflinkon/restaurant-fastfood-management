<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\Conflict;
use App\Models\Member;
use App\Models\Op;
use App\Services\Acts\Accounts;
use App\Services\Acts\Kitchen;
use App\Services\Acts\Platforms;
use App\Services\Acts\Staff;
use App\Services\Acts\Store;
use App\Services\Acts\Till;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Everything that changes a shop comes through here as an act with a uuid made on the device. An act is done once, however often it is sent, and
 * wholly or not at all. One that was written without internet and cannot be done any more is not dropped: it waits in the list of conflicts.
 */
class Desk
{
    private const ALL = Member::ROLES;

    private const FRONT = ['owner', 'manager', 'cashier', 'waiter'];

    /** Whether the act that is done now was written without internet. */
    public static bool $offline = false;

    /** act => [class, method, who, right] */
    public const ACTS = [
        'order.send' => [Kitchen::class, 'send', self::FRONT, null],
        'order.release' => [Kitchen::class, 'release', self::FRONT, null],
        'order.edit' => [Kitchen::class, 'edit', ['owner', 'manager', 'cashier', 'waiter', 'rider'], null],
        'order.join' => [Kitchen::class, 'join', self::FRONT, null],
        'order.part' => [Kitchen::class, 'part', self::FRONT, null],
        'order.cancel' => [Kitchen::class, 'cancelOrder', self::FRONT, null],
        'order.accept' => [Kitchen::class, 'accept', self::FRONT, null],
        'order.refuse' => [Kitchen::class, 'refuse', self::FRONT, null],
        'item.step' => [Kitchen::class, 'step', ['owner', 'manager', 'cashier', 'waiter', 'cook'], null],
        'item.cancel' => [Kitchen::class, 'cancel', self::FRONT, null],
        'pot.start' => [Kitchen::class, 'pot', ['owner', 'manager', 'cook'], null],
        'pot.end' => [Kitchen::class, 'potEnd', ['owner', 'manager', 'cook'], null],
        'bill.make' => [Till::class, 'bill', self::FRONT, 'bill'],
        'bill.refund' => [Till::class, 'refund', self::FRONT, 'bill'],
        'stamps.use' => [Till::class, 'stamps', self::FRONT, 'bill'],
        'shift.open' => [Till::class, 'open', self::FRONT, 'bill'],
        'shift.close' => [Till::class, 'close', self::FRONT, 'bill'],
        'good.save' => [Store::class, 'good', self::ALL, 'stock'],
        'stock.buy' => [Store::class, 'buy', self::ALL, 'stock'],
        'stock.waste' => [Store::class, 'waste', ['owner', 'manager', 'cashier', 'cook', 'buyer'], null],
        'stock.meal' => [Store::class, 'meal', ['owner', 'manager', 'cashier', 'cook', 'buyer'], null],
        'stock.count' => [Store::class, 'count', self::ALL, 'stock'],
        'stock.make' => [Store::class, 'make', ['owner', 'manager', 'cook', 'buyer'], null],
        'stock.send' => [Store::class, 'send', self::ALL, 'stock'],
        'stock.receive' => [Store::class, 'receive', self::ALL, 'stock'],
        'event.use' => [Store::class, 'event', self::ALL, 'stock'],
        'party.save' => [Accounts::class, 'party', ['owner', 'manager', 'cashier', 'waiter', 'buyer'], null],
        'money.collect' => [Accounts::class, 'collect', self::FRONT, 'bill'],
        'money.pay' => [Accounts::class, 'pay', self::ALL, 'money'],
        'money.opening' => [Accounts::class, 'opening', self::ALL, 'money'],
        'money.expense' => [Accounts::class, 'expense', ['owner', 'manager', 'cashier', 'buyer'], null],
        'money.move' => [Accounts::class, 'move', self::ALL, 'money'],
        'money.owner' => [Accounts::class, 'owner', ['owner'], null],
        'money.wage' => [Accounts::class, 'wage', self::ALL, 'money'],
        'money.undo' => [Accounts::class, 'undo', self::ALL, 'money'],
        'meal.day' => [Accounts::class, 'meal', ['owner', 'manager', 'cashier'], null],
        'statement.save' => [Platforms::class, 'statement', self::ALL, 'platforms'],
        'statement.settle' => [Platforms::class, 'settle', self::ALL, 'platforms'],
        'platform.loss' => [Platforms::class, 'loss', self::ALL, 'platforms'],
        'member.save' => [Staff::class, 'member', ['owner'], null],
        'member.prefs' => [Staff::class, 'prefs', self::ALL, null],
        'member.attend' => [Staff::class, 'attend', self::ALL, null],
        'branch.save' => [Staff::class, 'branch', ['owner'], null],
        'shop.save' => [Staff::class, 'shop', ['owner', 'manager'], 'menu'],
        'record.save' => [Staff::class, 'record', self::ALL, null],
        'table.token' => [Staff::class, 'token', ['owner', 'manager'], null],
        'menu.import' => [Staff::class, 'import', self::ALL, 'menu'],
        'conflict.fix' => [Staff::class, 'conflict', ['owner', 'manager'], null],
    ];

    /** @param array{uuid: string, type: string, data: array<string, mixed>, at?: ?string, offline?: ?bool} $act @return array<string, mixed> */
    public function run(array $act): array
    {
        $done = fn (): ?array => ($op = Op::where('uuid', $act['uuid'])->first()) ? ['uuid' => $act['uuid'], 'ok' => true, 'result' => $op->result] : null;
        if ($before = $done()) {
            return $before;
        }
        $at = CarbonImmutable::parse($act['at'] ?? 'now')->setTimezone(config('app.timezone'));
        // The clock of a phone can be wrong. Nothing happens in the future, and nothing older than what a phone may have kept.
        $at = $at->isFuture() || $at->lt(now()->subDays(60)) ? CarbonImmutable::now() : $at;
        self::$offline = (bool) ($act['offline'] ?? false);
        try {
            return Tenant::change(function () use ($act, $at, $done): array {
                if ($before = $done()) {
                    return $before;
                }
                $result = $this->do($act['type'], $act['data'], $at);
                Op::create(['uuid' => $act['uuid'], 'type' => $act['type'], 'result' => $result, 'member_id' => Tenant::member()?->id]);

                return ['uuid' => $act['uuid'], 'ok' => true, 'result' => $result];
            });
        } catch (Throwable $e) {
            $no = self::refusal($e) ?? throw $e;
            // Counted here, because what the act wrote is undone together with it.
            isset($no->details['missed']) && Doors::missed(Member::findOrFail($no->details['missed']));
            unset($act['data']['pin'], $act['data']['approve']);
            if (! ($act['offline'] ?? false)) {
                return ['uuid' => $act['uuid'], 'ok' => false, 'error' => ['code' => $no->reason, 'bn' => $no->bn, 'en' => $no->en] + $no->details];
            }

            return Tenant::change(function () use ($act, $at, $no): array {
                $c = Conflict::create(['branch_id' => Tenant::branch()->id, 'member_id' => Tenant::member()?->id, 'type' => $act['type'], 'data' => $act['data'], 'reason' => $no->reason, 'bn' => $no->bn, 'en' => $no->en, 'at' => $at]);
                $result = ['conflict' => $c->uuid];
                Op::create(['uuid' => $act['uuid'], 'type' => $act['type'], 'result' => $result, 'member_id' => Tenant::member()?->id]);

                return ['uuid' => $act['uuid'], 'ok' => true, 'result' => $result];
            });
        }
    }

    /** One act, inside a change that is open. @param array<string, mixed> $data @return array<string, mixed>|null */
    public function do(string $type, array $data, CarbonImmutable $at): ?array
    {
        [$class, $method, $roles, $right] = self::ACTS[$type] ?? throw new Refused('UNKNOWN', 'অ্যাপটি আপডেট করুন।', 'Please update the app.');
        $me = Tenant::member();
        if ($me !== null && (! $me->hasRole(...$roles) || ($right !== null && ! $me->can($right)))) {
            throw new Refused('NOT_ALLOWED', 'এই কাজের অনুমতি আপনার নেই।', 'You are not allowed to do that.', 403);
        }

        return app($class)->$method($data, $at);
    }

    public static function refusal(Throwable $e): ?Refused
    {
        return match (true) {
            $e instanceof Refused => $e,
            $e instanceof ValidationException => new Refused('INVALID', 'কিছু ঘর ঠিকভাবে পূরণ হয়নি: '.implode(', ', array_keys($e->errors())), implode(' ', array_merge(...array_values($e->errors()))), 422, ['fields' => $e->errors()]),
            $e instanceof ModelNotFoundException => new Refused('NOT_FOUND', 'যা খুঁজছেন তা পাওয়া যায়নি।', 'It was not found.', 404),
            default => null,
        };
    }
}
