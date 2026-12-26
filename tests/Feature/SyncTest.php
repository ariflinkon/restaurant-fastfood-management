<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Record;
use App\Support\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Phones without internet, several people at once, what nobody else may see, and guests. */
class SyncTest extends TestCase
{
    public function test_a_sale_without_internet_arrives_once(): void
    {
        $shop = $this->shop();
        $owner = $this->member($shop);
        $tea = $this->dish($owner, 'চা', 2000);
        [$order, $line, $bill] = [self::id(), self::id(), self::id()];
        $acts = ['offline' => true, 'acts' => [
            ['uuid' => self::id(), 'type' => 'order.send', 'at' => '2026-12-24T09:10:00+06:00', 'data' => ['uuid' => $order, 'no' => 'A1', 'type' => 'parcel', 'items' => [['uuid' => $line, 'item' => $tea, 'variant' => 'one', 'qty' => 3, 'price' => 2000]]]],
            ['uuid' => self::id(), 'type' => 'bill.make', 'at' => '2026-12-24T09:11:00+06:00', 'data' => ['uuid' => $bill, 'order' => $order, 'no' => 'A-000001', 'lines' => [['line' => $line, 'qty' => 3]], 'total' => 6000, 'payments' => [['account' => 'cash', 'amount' => 6000]]]],
        ]];
        // The answer got lost, so the phone sends everything again, once with the same acts and once with new ones.
        $this->by($owner, 'POST', 'acts', $acts)->assertOk()->assertJsonPath('results.1.ok', true);
        $this->by($owner, 'POST', 'acts', $acts)->assertOk()->assertJsonPath('results.1.ok', true);
        $acts['acts'] = array_map(fn (array $a): array => ['uuid' => self::id()] + $a, $acts['acts']);
        $this->by($owner, 'POST', 'acts', $acts)->assertOk();
        Tenant::for($shop, function (): void {
            $this->assertSame([1, 1, 1], [Order::count(), OrderItem::count(), Bill::count()]);
            $this->assertSame('09:11', Bill::sole()->at->format('H:i'));
        });
        $this->assertSame(6000, $this->money($shop, 'cash'));
    }

    public function test_the_feed_brings_only_what_is_new_and_the_pulse_is_small(): void
    {
        $shop = $this->shop();
        [$owner, $waiter] = [$this->member($shop), $this->member($shop, 'waiter')];
        $first = $this->by($waiter, 'GET', 'feed')->assertOk()->json();
        $tea = $this->dish($owner, 'চা', 2000);
        $pulse = $this->by($waiter, 'GET', 'pulse')->assertOk();
        $this->assertLessThan(200, strlen($pulse->getContent()));
        $this->assertNotSame($first['feed']['rev'], $pulse->json('rev'));
        $next = $this->by($waiter, 'GET', "feed?since={$first['feed']['rev']}&stamp=".urlencode((string) ($first['feed']['stamp'] ?? '')))->assertOk();
        $this->assertStringContainsString($tea, $next->getContent());
        $this->assertLessThan(strlen(json_encode($first)) + 3000, strlen($next->getContent()));
    }

    public function test_nobody_sees_another_restaurant_and_a_waiter_sees_no_cost(): void
    {
        [$one, $two] = [$this->shop(1), $this->shop(2)];
        [$owner, $other, $waiter] = [$this->member($one), $this->member($two), $this->member($one, 'waiter')];
        $flour = $this->good($owner, 'গোপন ময়দা', 'g', 10, 'kg', 61300);
        $roti = $this->dish($owner, 'রুটি', 1000);
        $recipe = $this->record($owner, 'recipe', ['of' => $roti, 'lines' => [['good' => $flour, 'qty' => 100, 'unit' => 'g']], 'note' => 'গোপন রেসিপি']);
        [$order, $lines] = $this->order($waiter, [[$roti, 2, 1000]]);
        $this->act($owner, 'bill.make', ['uuid' => $bill = self::id(), 'order' => $order, 'lines' => [['line' => $lines[0], 'qty' => 2]], 'payments' => [['account' => 'cash', 'amount' => 2000]]]);

        $theirs = $this->by($other, 'GET', 'feed')->assertOk()->getContent();
        foreach ([$flour, $roti, $order, $bill] as $id) {
            $this->assertStringNotContainsString($id, $theirs);
        }
        $this->assertFalse($this->send($other, 'order.cancel', ['order' => $order, 'reason' => 'x'])['ok']);
        $this->assertFalse($this->send($other, 'item.step', ['items' => $lines, 'state' => 'ready'])['ok'] && Tenant::for($one, fn () => OrderItem::need($lines[0])->state) === 'ready');

        $seen = $this->by($waiter, 'GET', 'feed')->assertOk()->getContent();
        $this->assertStringContainsString($roti, $seen);
        foreach ([$recipe, '"cost":', '"avg_cost":', 'uses', '61300', 'plate_cost'] as $secret) {
            $this->assertStringNotContainsString($secret, $seen);
        }
        $this->assertStringContainsString($recipe, $this->by($owner, 'GET', 'feed')->getContent());
        foreach (['report/profit', 'report/item', 'work/costs', 'work/today', 'records/recipe', 'records/statement', 'audits', 'devices'] as $path) {
            $this->assertStringNotContainsString('"cost"', $answer = $this->by($waiter, 'GET', "$path?from=2026-12-24&to=2026-12-24")->getContent(), $path);
            $this->assertStringNotContainsString('"profit"', $answer, $path);
        }
        foreach (['shop.save' => ['name' => 'X'], 'money.pay' => [], 'stock.count' => [], 'member.save' => [], 'record.save' => ['uuid' => self::id(), 'kind' => 'recipe', 'data' => []]] as $act => $data) {
            $this->refused('NOT_ALLOWED', $waiter, $act, $data);
        }
    }

    public function test_guests_order_with_the_code_of_the_table_only(): void
    {
        $shop = $this->shop(1, [], ['online' => ['on' => true, 'qr' => true, 'open' => '10:00', 'close' => '23:00', 'closed' => [], 'min' => 0, 'cod' => true, 'prepay' => false, 'note' => null]]);
        $owner = $this->member($shop);
        $tea = $this->dish($owner, 'চা', 2000, ['online' => true]);
        $table = $this->record($owner, 'table', ['name' => 'T1', 'seats' => 4, 'shape' => 'round', 'x' => 1, 'y' => 1]);
        $token = Tenant::for($shop, fn () => Record::byUuid($table)->ref);
        $this->assertSame(28, strlen($token));
        $this->getJson('/api/public/table/'.str_repeat('a', 28))->assertNotFound();
        $page = $this->getJson("/api/public/table/$token")->assertOk();
        $this->assertStringNotContainsString('"cost"', $page->getContent());
        $line = ['uuid' => $id = self::id(), 'item' => $tea, 'variant' => 'one', 'addons' => [], 'qty' => 2, 'note' => null];
        $sent = $this->withHeaders(['X-Resto' => '1'])->postJson('/api/public/order', ['uuid' => $order = self::id(), 'table' => $token, 'items' => [$line]])->assertOk()->json();
        // Nothing for the kitchen until somebody here says yes.
        $this->assertSame(['asked', 'asked'], Tenant::for($shop, fn () => [Order::need($order)->state, OrderItem::sole()->state]));
        $this->getJson("/api/public/track/{$sent['token']}")->assertOk()->assertJsonPath('order.state', 'asked');
        $this->act($owner, 'order.accept', ['order' => $order]);
        $this->assertSame(['open', 'new', 2000], Tenant::for($shop, fn () => [Order::need($order)->state, OrderItem::sole()->state, OrderItem::sole()->price]));
        // Again and again: it stops.
        for ($n = 0, $status = 200; $n < 12 && $status < 400; $n++) {
            $status = $this->withHeaders(['X-Resto' => '1'])->postJson('/api/public/order', ['uuid' => self::id(), 'table' => $token, 'items' => [['uuid' => self::id()] + $line]])->status();
        }
        $this->assertGreaterThanOrEqual(400, $status);
        $this->act($owner, 'table.token', ['table' => $table]);
        $this->travel(5)->minutes();
        $this->getJson("/api/public/table/$token")->assertNotFound();

        $this->act($owner, 'bill.make', ['uuid' => $bill = self::id(), 'order' => $order, 'lines' => [['line' => Tenant::for($shop, fn () => OrderItem::where('order_id', Order::need($order)->id)->first()->uuid), 'qty' => 2]], 'payments' => [['account' => 'cash', 'amount' => 4000]]]);
        $link = Tenant::for($shop, fn () => Bill::need($bill)->token);
        $this->getJson("/api/public/bill/$link")->assertOk()->assertJsonPath('bill.total', 4000)->assertJsonMissing(['cost' => 0]);
        $this->withHeaders(['X-Resto' => '1'])->postJson("/api/public/feedback/$link", ['stars' => 2, 'text' => 'ঠান্ডা', 'about' => ['food']])->assertOk();
        $tv = Tenant::for($shop, fn () => Tenant::shop()->tv_token);
        $this->getJson("/api/public/tv/$tv")->assertOk()->assertJsonStructure(['making', 'ready', 'rev']);
        $this->get("/t/$token")->assertOk();
    }

    public function test_the_whole_account_can_go_and_a_ready_menu_can_come(): void
    {
        [$one, $two] = [$this->shop(1), $this->shop(2)];
        $owner = $this->member($one);
        foreach (['restaurant', 'fastfood', 'cafe', 'biryani', 'hotel', 'cart', 'cloud'] as $type) {
            $this->by($owner, 'GET', "starter/$type")->assertOk();
        }
        $tea = $this->dish($owner, 'চা', 2000);
        $this->dish($this->member($two), 'চা', 2000);
        [$order, $lines] = $this->order($owner, [[$tea, 1, 2000]]);
        $this->act($owner, 'bill.make', ['uuid' => self::id(), 'order' => $order, 'lines' => [['line' => $lines[0], 'qty' => 1]], 'payments' => [['account' => 'cash', 'amount' => 2000]]]);
        $this->assertSame(0, Artisan::call('resto:forget', ['id' => $one->id, '--yes' => true]), Artisan::output());
        foreach (['shops' => 'id', 'members' => 'shop_id', 'records' => 'shop_id', 'orders' => 'shop_id', 'bills' => 'shop_id', 'entries' => 'shop_id'] as $table => $column) {
            $this->assertSame(0, DB::table($table)->where($column, $one->id)->count(), $table);
            in_array($table, ['shops', 'members', 'records'], true) && $this->assertGreaterThan(0, DB::table($table)->where($column, $two->id)->count(), $table);
        }
        $this->assertSame(0, Artisan::call('resto:night'));
    }
}
