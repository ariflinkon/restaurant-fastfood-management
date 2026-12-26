<?php

namespace App\Services;

use App\Models\Good;
use App\Models\Lot;
use App\Models\Move;
use App\Models\Stock;
use App\Support\Calc;
use App\Support\Tenant;
use Carbon\CarbonImmutable;

/** The one way goods come in and go out. Every step is a line in the book of the store room, and what came first goes first. */
class Stockroom
{
    /** @param array<string, mixed> $more branch_id, party_id, ref, text, expires_on, cost (whole, in paisa) */
    public static function move(Good $good, float $qty, string $reason, CarbonImmutable $at, array $more = []): Move
    {
        $branch = $more['branch_id'] ?? Tenant::branch()->id;
        $cost = $more['cost'] ?? Calc::round($qty * $good->avg_cost);
        $stock = Stock::firstOrCreate(['branch_id' => $branch, 'good_id' => $good->id], ['qty' => 0]);
        if ($reason === 'buy' || $reason === 'make') {
            // The average over everything there is, in all branches. What was sold before keeps the cost it had then.
            $there = max(0, (float) Stock::where('good_id', $good->id)->sum('qty'));
            $good->update(['avg_cost' => ($there * $good->avg_cost + $cost) / ($there + $qty), 'last_cost' => $cost / $qty]);
        }
        $stock->update(['qty' => round($stock->qty + $qty, 4)]);
        if ($qty > 0) {
            Lot::create(['branch_id' => $branch, 'good_id' => $good->id, 'got_on' => $at->format('Y-m-d'), 'qty' => $qty, 'left' => $qty,
                'expires_on' => $more['expires_on'] ?? ($good->shelf_days && in_array($reason, ['buy', 'make'], true) ? $at->addDays($good->shelf_days)->format('Y-m-d') : null)]);
        } else {
            $out = -$qty;
            foreach (Lot::where(['branch_id' => $branch, 'good_id' => $good->id])->where('left', '>', 0)->orderByRaw('case when expires_on is null then 1 else 0 end')->orderBy('expires_on')->orderBy('id')->limit(100)->get() as $lot) {
                if ($out <= 0) {
                    break;
                }
                $part = min($out, $lot->left);
                $lot->update(['left' => round($lot->left - $part, 4)]);
                $out -= $part;
            }
        }

        return Move::create(['branch_id' => $branch, 'good_id' => $good->id, 'member_id' => Tenant::member()?->id, 'party_id' => $more['party_id'] ?? null, 'reason' => $reason, 'qty' => $qty, 'cost' => $cost, 'ref' => $more['ref'] ?? null, 'text' => $more['text'] ?? null, 'day' => $at->format('Y-m-d')]);
    }

    /** Takes what dishes need. @param array<string, float> $needs uuid => qty @return list<array{good: string, qty: float, cost: int}> what was taken, so exactly that can come back */
    public static function take(Cookbook $book, array $needs, string $reason, CarbonImmutable $at, array $more = []): array
    {
        $uses = [];
        foreach ($needs as $uuid => $qty) {
            $good = $book->good($uuid);
            if ($good === null || $qty <= 0) {
                continue;
            }
            $cost = Calc::round($qty * $book->unitCost($good));
            self::move($good, -$qty, $reason, $at, ['cost' => -$cost] + $more);
            $uses[] = ['good' => $uuid, 'qty' => round($qty, 4), 'cost' => $cost];
        }

        return $uses;
    }

    /** @param list<array{good: string, qty: float, cost: int}> $uses */
    public static function giveBack(array $uses, float $share, string $reason, CarbonImmutable $at, array $more = []): void
    {
        foreach ($uses as $use) {
            self::move(Good::need($use['good']), $use['qty'] * $share, $reason, $at, ['cost' => Calc::round($use['cost'] * $share)] + $more);
        }
    }
}
