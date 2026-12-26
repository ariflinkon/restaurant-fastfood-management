<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Good;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Party;
use App\Models\Record;
use App\Models\Shop;
use App\Services\Reports;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Throwable;

/** One day of a restaurant: from the table to the drawer, with the sums that must be right. */
class DayTest extends TestCase
{
    private function report(int $shop, string $what): mixed
    {
        return Tenant::for($this->find($shop), fn () => (new Reports)->between('2026-12-24', '2026-12-24', null)->$what());
    }

    private function find(int $id)
    {
        return Shop::find($id);
    }

    public function test_from_the_table_to_the_closed_drawer(): void
    {
        $shop = $this->shop();
        [$owner, $waiter, $cook, $cashier] = [$this->member($shop), $this->member($shop, 'waiter'), $this->member($shop, 'cook'), $this->member($shop, 'cashier')];
        $this->act($cashier, 'shift.open', ['uuid' => $shift = self::id(), 'opening' => 100000]);
        [$fry, $tea] = [$this->dish($owner, 'চিকেন ফ্রাই', 15000), $this->dish($owner, 'চা', 2000)];
        $table = $this->record($owner, 'table', ['name' => 'T1', 'seats' => 4, 'shape' => 'square', 'x' => 10, 'y' => 10]);
        [$order, $lines] = $this->order($waiter, [[$fry, 2, 15000], [$tea, 4, 2000]], ['tables' => [$table], 'no' => 'A1']);
        // The second waiter has the same table open on another phone: both orders stay.
        [$same, $more] = $this->order($cashier, [[$tea, 1, 2000]], ['tables' => [$table], 'no' => 'B1']);
        $this->assertSame([$order, 4], [$same, 1 + Tenant::for($shop, fn () => OrderItem::where('state', 'new')->count())]);
        $this->assertSame([1, 2], Tenant::for($shop, fn () => OrderItem::orderBy('id')->pluck('kot')->unique()->values()->all()));

        $this->act($cook, 'item.step', ['items' => $lines, 'state' => 'cooking']);
        // The kitchen has it: no reason, no PIN, no cancelling.
        $this->refused('REASON', $waiter, 'item.cancel', ['item' => $lines[1], 'qty' => 1]);
        $this->assertFalse($this->send($waiter, 'item.cancel', ['item' => $lines[1], 'qty' => 1, 'reason' => 'ভুল'])['ok']);
        $this->act($owner, 'member.save', ['uuid' => $owner->uuid, 'name' => $owner->name, 'role' => 'owner', 'pin' => '7788']);
        $this->act($waiter, 'item.cancel', ['item' => $lines[1], 'qty' => 1, 'reason' => 'ভুল', 'approve' => ['member' => $owner->uuid, 'pin' => '7788']]);
        $this->assertSame([3.0, 1.0], Tenant::for($shop, fn () => [(float) OrderItem::need($lines[1])->qty, (float) OrderItem::where('state', 'cancelled')->sole()->qty]));
        $this->act($cook, 'item.step', ['items' => [...$lines, ...$more], 'state' => 'ready']);

        // 30000 for the chicken with two ways of paying, then the tea as a part that stays unpaid.
        $bill = ['uuid' => $one = self::id(), 'order' => $order, 'no' => 'A-000001', 'lines' => [['line' => $lines[0], 'qty' => 2]], 'vat_rate' => 5, 'vat_in' => false, 'total' => 31500, 'split' => ['way' => 'items', 'parts' => 2], 'payments' => [['account' => 'cash', 'amount' => 20000], ['account' => 'bkash', 'amount' => 11500, 'trx' => 'TX1']]];
        $this->refused('TOTAL', $cashier, 'bill.make', ['total' => 30000] + $bill);
        $this->act($cashier, 'bill.make', $bill);
        $this->assertSame('open', Tenant::for($shop, fn () => Order::need($order)->state));
        $tea2 = ['order' => $order, 'no' => 'A-000002', 'lines' => [['line' => $lines[1], 'qty' => 3], ['line' => $more[0], 'qty' => 1]], 'total' => 8000, 'payments' => [['account' => 'cash', 'amount' => 5000]]];
        $this->refused('WHO', $cashier, 'bill.make', ['uuid' => self::id()] + $tea2);
        $this->act($cashier, 'party.save', ['uuid' => $rahim = self::id(), 'kind' => 'customer', 'name' => 'Rahim', 'phone' => '01712345678']);
        $this->act($cashier, 'bill.make', ['uuid' => self::id(), 'party' => $rahim] + $tea2);
        $this->refused('CLOSED', $cashier, 'bill.make', ['uuid' => self::id(), 'no' => 'A-000003'] + $tea2);
        $this->assertSame(['closed', 3000], Tenant::for($shop, fn () => [Order::need($order)->state, Party::need($rahim)->due]));

        // A closed bill cannot be changed or taken away, not even in the database.
        foreach ([fn () => DB::table('bills')->where('uuid', $one)->update(['total' => 1]), fn () => DB::table('bills')->where('uuid', $one)->delete(), fn () => DB::table('entries')->delete()] as $try) {
            try {
                $try();
                $this->fail('It was changed.');
            } catch (Throwable $e) {
                $this->assertStringNotContainsString('It was changed.', $e->getMessage());
            }
        }
        $this->act($owner, 'bill.refund', ['uuid' => self::id(), 'bill' => $one, 'no' => 'A-000003', 'amount' => 3150, 'reason' => 'ঠান্ডা ছিল', 'payments' => [['account' => 'cash', 'amount' => 3150]]]);
        $this->assertSame(31500, Tenant::for($shop, fn () => Bill::need($one)->total));

        $this->act($cashier, 'money.collect', ['party' => $rahim, 'payments' => [['account' => 'nagad', 'amount' => 3000]]]);
        $this->assertSame([121850, 11500, 3000], [$this->money($shop, 'cash'), $this->money($shop, 'bkash'), $this->money($shop, 'nagad')]);
        $end = $this->act($cashier, 'shift.close', ['shift' => $shift, 'counted' => 121000]);
        $this->assertSame([121850, -850], [$end['expected'], $end['diff']]);
        $this->assertSame(121000, $this->money($shop, 'cash'));
    }

    public function test_the_recipe_takes_from_the_stock_and_the_market_changes_the_cost(): void
    {
        $shop = $this->shop();
        $owner = $this->member($shop);
        $chicken = $this->good($owner, 'মুরগি', 'g', 10, 'kg', 200000, ['trim' => 20]);      // 200 taka a kilo, 20 % is cut off
        $oil = $this->good($owner, 'তেল', 'ml', 5, 'l', 90000);
        $egg = $this->good($owner, 'ডিম', 'pcs', 5, 'dozen', 72000);
        $fry = $this->dish($owner, 'চিকেন ফ্রাই', 15000);
        $this->record($owner, 'recipe', ['of' => $fry, 'variant' => 'one', 'lines' => [['good' => $chicken, 'qty' => 0.2, 'unit' => 'kg'], ['good' => $oil, 'qty' => 50, 'unit' => 'ml'], ['good' => $egg, 'qty' => 1, 'unit' => 'pcs']]]);
        $this->assertSame([10000.0, 5000.0, 60.0], [$this->stock($shop, $chicken), $this->stock($shop, $oil), $this->stock($shop, $egg)]);

        [$order, $lines] = $this->order($owner, [[$fry, 2, 15000]]);
        // 200 g on the plate are 250 g from the market.
        $this->assertSame([9500.0, 4900.0, 58.0], [$this->stock($shop, $chicken), $this->stock($shop, $oil), $this->stock($shop, $egg)]);
        $this->act($owner, 'bill.make', ['uuid' => $bill = self::id(), 'order' => $order, 'lines' => [['line' => $lines[0], 'qty' => 2]], 'payments' => [['account' => 'cash', 'amount' => 30000]]]);
        $cost = 2 * (5000 + 900 + 1200);
        $this->assertSame($cost, Tenant::for($shop, fn () => Bill::need($bill)->cost));

        // Cancelled before cooking the goods come back, afterwards they are waste.
        [, [$early]] = $this->order($owner, [[$fry, 1, 15000]]);
        $this->act($owner, 'item.cancel', ['item' => $early, 'reason' => 'ভুল']);
        $this->assertSame(9500.0, $this->stock($shop, $chicken));
        [, [$late]] = $this->order($owner, [[$fry, 1, 15000]]);
        $this->act($owner, 'item.step', ['items' => [$late], 'state' => 'cooking']);
        $this->act($owner, 'item.cancel', ['item' => $late, 'reason' => 'চলে গেছে']);
        $this->assertSame(9250.0, $this->stock($shop, $chicken));
        $this->assertSame(7100, $this->report($shop->id, 'profit')[0]['waste']);

        $before = collect($this->report($shop->id, 'costs')['dishes'])->firstWhere('item', $fry);
        $this->act($owner, 'stock.buy', ['uuid' => self::id(), 'lines' => [['good' => $chicken, 'qty' => 9.25, 'unit' => 'kg', 'price' => 370000]], 'payments' => [['account' => 'cash', 'amount' => 370000]]]);
        $after = collect($this->report($shop->id, 'costs')['dishes'])->firstWhere('item', $fry);
        $this->assertSame([7100, 9600], [$before['cost'], $after['cost']]);       // the mean of 200 and 400 taka a kilo is 300
        $this->assertTrue($after['low'] && $after['better'] > 15000);
        $this->assertSame([15000, $cost], Tenant::for($shop, fn () => [Record::byUuid($fry)->data['variants'][0]['price'], Bill::need($bill)->cost]));
        $this->assertSame(200, (int) round(Tenant::for($shop, fn () => Good::need($chicken)->avg_cost) * 1000 / 150));

        // A pot: 20 plates planned, 12 sold, 5 left, so 3 are missing.
        $rice = $this->dish($owner, 'খিচুড়ি', 8000);
        $this->record($owner, 'recipe', ['of' => $rice, 'lines' => [['good' => $oil, 'qty' => 10, 'unit' => 'ml']]]);
        $this->act($owner, 'pot.start', ['uuid' => $pot = self::id(), 'name' => 'বড় হাঁড়ি', 'items' => [$rice], 'plates' => 20]);
        $oilNow = $this->stock($shop, $oil);
        $this->order($owner, [[$rice, 12, 8000]]);
        $this->assertSame($oilNow, $this->stock($shop, $oil));
        $this->assertEquals(3, $this->act($owner, 'pot.end', ['pot' => $pot, 'left' => 5])['short']);
    }

    public function test_a_statement_shows_missing_wrong_and_right_orders(): void
    {
        $shop = $this->shop();
        $owner = $this->member($shop);
        $this->act($owner, 'party.save', ['uuid' => $panda = self::id(), 'kind' => 'platform', 'name' => 'ফুডপান্ডা', 'contract' => ['commission' => 25, 'vat' => 15, 'pay_days' => 7]]);
        $burger = $this->dish($owner, 'বার্গার', 20000);
        foreach (['P1', 'P2', 'P3'] as $no) {
            [$order, $lines] = $this->order($owner, [[$burger, 1, 20000]], ['type' => 'platform', 'platform' => $panda, 'data' => ['platform_no' => $no]]);
            $this->act($owner, 'bill.make', ['uuid' => self::id(), 'order' => $order, 'lines' => [['line' => $lines[0], 'qty' => 1]]]);
        }
        $this->refused('TWICE', $owner, 'order.send', ['uuid' => self::id(), 'type' => 'platform', 'platform' => $panda, 'data' => ['platform_no' => 'P1'], 'items' => []]);
        // Right is 25 % and 15 % VAT on that: 5000 + 750.
        $this->act($owner, 'statement.save', ['uuid' => $s = self::id(), 'platform' => $panda, 'from' => '2026-12-20', 'to' => '2026-12-24', 'rows' => [
            ['no' => 'P1', 'gross' => 20000, 'commission' => 5000, 'vat' => 750, 'net' => 14250],
            ['no' => 'P2', 'gross' => 20000, 'commission' => 6000, 'vat' => 900, 'net' => 13100],
            ['no' => 'X9', 'gross' => 9000, 'commission' => 2250, 'net' => 6750],
        ]]);
        $found = Tenant::for($shop, fn () => collect(Record::byUuid($s)->data['rows'])->mapWithKeys(fn (array $r): array => [$r['no'] => [$r['is'], $r['diff']]])->all());
        $this->assertSame(['ok', 0], $found['P1']);
        $this->assertSame(['over', 1150], $found['P2']);
        $this->assertSame(['missing', 14250], $found['P3']);
        $this->assertSame('unknown', $found['X9'][0]);
        $this->assertSame(60000, Tenant::for($shop, fn () => Party::need($panda)->due));
        $this->assertSame(3 * 5750, $this->report($shop->id, 'profit')[0]['cut']);
    }

    public function test_profit_wages_dues_and_vat(): void
    {
        $shop = $this->shop();
        $owner = $this->member($shop);
        $flour = $this->good($owner, 'ময়দা', 'g', 10, 'kg', 60000);
        $roti = $this->dish($owner, 'রুটি', 1000);
        $this->record($owner, 'recipe', ['of' => $roti, 'lines' => [['good' => $flour, 'qty' => 100, 'unit' => 'g']]]);
        [$order, $lines] = $this->order($owner, [[$roti, 50, 1000]]);
        $this->act($owner, 'bill.make', ['uuid' => self::id(), 'order' => $order, 'lines' => [['line' => $lines[0], 'qty' => 50]], 'vat_rate' => 5, 'vat_in' => true, 'tips' => 500, 'payments' => [['account' => 'cash', 'amount' => 50500]]]);
        $this->record($owner, 'fixed', ['name' => 'ভাড়া', 'amount' => 310000]);                               // 100 taka a day in December
        $this->act($owner, 'member.save', ['uuid' => $boy = self::id(), 'name' => 'Karim', 'role' => 'waiter', 'pin' => '1111', 'pay' => ['type' => 'monthly', 'amount' => 620000]]);
        $this->act($owner, 'money.expense', ['category' => 'গ্যাস', 'payments' => [['account' => 'cash', 'amount' => 3000]]]);
        $vat = 50000 - (int) round(50000 / 1.05);
        $p = $this->report($shop->id, 'profit')[0];
        $this->assertSame([50000 - $vat, 30000, 20000, 10000, 3000], [$p['sales'], $p['food'], $p['wages'], $p['fixed'], $p['expense']]);
        $this->assertSame(50000 - $vat - 63000, $p['profit']);
        $this->assertSame($vat, $this->report($shop->id, 'dayEnd')['vat']);
        $this->assertSame($vat, Tenant::for($shop, fn () => (new Reports)->between('2026-12-01', '2026-12-31', null)->make('vat'))['rows'][0][4]);

        // Wage of the month less an advance and a cut.
        $this->act($owner, 'money.wage', ['member' => $boy, 'kind' => 'advance_pay', 'amount' => 100000, 'account' => 'cash']);
        $this->act($owner, 'money.wage', ['member' => $boy, 'kind' => 'wage', 'amount' => 620000, 'month' => '2026-12']);
        $this->refused('TWICE', $owner, 'money.wage', ['member' => $boy, 'kind' => 'wage', 'amount' => 620000, 'month' => '2026-12']);
        $this->act($owner, 'money.wage', ['member' => $boy, 'kind' => 'cut', 'amount' => 20000]);
        $this->assertSame(-500000, Tenant::for($shop, fn () => Party::where('kind', 'staff')->sole()->due));

        // A party with 15 % VAT: the deposit comes off what is owed.
        $this->act($owner, 'party.save', ['uuid' => $who = self::id(), 'kind' => 'customer', 'name' => 'Salma', 'phone' => '01812345678']);
        $event = $this->record($owner, 'event', ['title' => 'গায়ে হলুদ', 'name' => 'Salma', 'party' => $who, 'at' => '2027-01-10T18:00:00+06:00', 'guests' => 100, 'per_head' => 30000, 'items' => [['item' => $roti, 'qty' => 3]], 'vat' => 15, 'state' => 'booked']);
        $this->act($owner, 'money.collect', ['party' => $who, 'kind' => 'deposit', 'ref' => $event, 'payments' => [['account' => 'bank', 'amount' => 1000000]]]);
        $this->assertSame(2450000, Tenant::for($shop, fn () => Party::need($who)->due));
    }

    public function test_tomorrow_is_planned_from_the_same_weekdays(): void
    {
        $shop = $this->shop();
        $owner = $this->member($shop);
        $flour = $this->good($owner, 'ময়দা', 'g', 1, 'kg', 6000);
        $roti = $this->dish($owner, 'রুটি', 1000);
        $this->record($owner, 'recipe', ['of' => $roti, 'lines' => [['good' => $flour, 'qty' => 100, 'unit' => 'g']]]);
        foreach (['2026-12-11 13:00' => 20, '2026-12-18 13:00' => 30, '2026-12-22 13:00' => 90] as $time => $many) {
            $this->on($time);
            $this->order($this->member($shop), [[$roti, $many, 1000]]);
        }
        $this->on('2026-12-24 12:00');
        $plan = Tenant::for($shop, fn () => (new Reports)->forecast(CarbonImmutable::parse('2026-12-25')));
        $this->assertSame([25, ['2026-12-18', '2026-12-11']], [$plan['dishes'][0]['qty'], $plan['days']]);
        $list = Tenant::for($shop, fn () => (new Reports)->shopping(CarbonImmutable::parse('2026-12-25')));
        $this->assertStringContainsString($flour, json_encode($list));
    }
}
