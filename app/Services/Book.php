<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\Entry;
use App\Models\Party;
use App\Models\Shift;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The one book. `money` goes into an account or out of it, `owed` is what the party owes us more or less; a line can have both. The balance of an
 * account and of a party is the sum of their lines. Lines are never changed: a mistake is undone with the opposite line.
 */
class Book
{
    /** What a person may undo. Everything else belongs to a bill, a purchase or a statement and is put right there. */
    public const FREE = ['expense', 'move', 'owner', 'collect', 'pay', 'opening', 'wage', 'advance_pay', 'cut', 'food', 'wage_pay', 'deposit'];

    /** @param array<string, mixed> $line account, money, party, owed, ref, text, batch */
    public static function write(string $kind, array $line, CarbonImmutable $at): Entry
    {
        /** @var ?Party $party */
        $party = $line['party'] ?? null;
        $entry = Entry::create([
            'batch' => $line['batch'] ?? (string) Str::uuid(), 'branch_id' => $line['branch_id'] ?? Tenant::branch()->id, 'member_id' => Tenant::member()?->id, 'party_id' => $party?->id, 'shift_id' => Shift::where('branch_id', $line['branch_id'] ?? Tenant::branch()->id)->whereNull('closed_at')->value('id'), 'kind' => $kind,
            'account' => $line['account'] ?? null, 'money' => $line['money'] ?? 0, 'owed' => $party ? ($line['owed'] ?? 0) : 0, 'category' => $line['category'] ?? null, 'ref' => $line['ref'] ?? null, 'text' => $line['text'] ?? null, 'day' => $at->format('Y-m-d'), 'undoes_id' => $line['undoes_id'] ?? null,
        ]);
        if ($party && $entry->owed !== 0) {
            $party->refresh();
            $party->update(['due' => $party->due + $entry->owed]);
        }

        return $entry;
    }

    /**
     * Money that changes hands, by account. $way is 1 when it comes in and -1 when it goes out; what the party owes moves the other way.
     *
     * @param  list<array{account: string, amount: int}>|null  $payments
     * @param  array<string, mixed>  $line
     */
    public static function pay(string $kind, ?array $payments, int $way, array $line, CarbonImmutable $at): int
    {
        $line['batch'] ??= (string) Str::uuid();
        $sum = 0;
        foreach ($payments ?? [] as $p) {
            self::write($kind, $line + ['account' => $p['account'], 'money' => $way * $p['amount'], 'owed' => -$way * $p['amount']], $at);
            $sum += $p['amount'];
        }

        return $sum;
    }

    public static function undo(string $batch, CarbonImmutable $at): void
    {
        $lines = Entry::where('batch', $batch)->get();
        if ($lines->isEmpty() || $lines->contains(fn (Entry $e): bool => ! in_array($e->kind, self::FREE, true) || $e->undoes_id !== null) || Entry::whereIn('undoes_id', $lines->pluck('id'))->exists()) {
            throw new Refused('UNDO', 'এই এন্ট্রি এখান থেকে ফেরানো যায় না।', 'This entry cannot be undone here.');
        }
        $new = (string) Str::uuid();
        foreach ($lines as $e) {
            self::write($e->kind, ['batch' => $new, 'branch_id' => $e->branch_id, 'party' => $e->party_id ? Party::find($e->party_id) : null, 'account' => $e->account, 'money' => -$e->money, 'owed' => -$e->owed, 'category' => $e->category, 'ref' => $e->ref, 'text' => trim("সংশোধন: $e->text"), 'undoes_id' => $e->id], $at);
        }
    }

    public static function balance(string $account, ?int $branch = null): int
    {
        return (int) Entry::where('account', $account)->when($branch, fn ($q) => $q->where('branch_id', $branch))->sum('money');
    }
}
