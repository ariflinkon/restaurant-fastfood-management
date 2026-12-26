<?php

namespace Tests;

use App\Models\Good;
use App\Models\Member;
use App\Models\Shop;
use App\Models\Stock;
use App\Services\Book;
use App\Services\Doors;
use App\Services\Setup;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected const NOW = '2026-12-24 12:00:00';

    /** @var array<int, string> */
    private array $keys = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::NOW));
        Cache::flush();
        Http::preventStrayRequests();
        Storage::fake('local');
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        Tenant::use(null);
        parent::tearDown();
    }

    /** Another moment: everybody signs in again and the package was just looked up. */
    protected function on(string $time): void
    {
        Carbon::setTestNow($time);
        $this->keys = [];
        Shop::query()->update(['access_checked_at' => now()]);
    }

    /** @param array<string, mixed> $rights @param array<string, mixed> $settings */
    protected function shop(int $hubUser = 1, array $rights = [], array $settings = []): Shop
    {
        return app(Setup::class)->open("Shop $hubUser", ['id' => $hubUser, 'name' => "Owner $hubUser", 'phone' => null], ['settings' => $settings, 'access_checked_at' => now(),
            'access' => ['license' => 'LIC-1', 'plan' => 'both', 'status' => 'active', 'ends_at' => now()->addYear()->timestamp, 'entitlements' => $rights + ['platforms' => ['web', 'android', 'ios'], 'max_branches' => 3, 'max_users' => 15, 'max_devices' => 15, 'storage_gb' => 10]]]);
    }

    protected function member(Shop $shop, string $role = 'owner'): Member
    {
        return Tenant::for($shop, fn () => $role === 'owner' ? Member::where('role', 'owner')->first() : Member::create(['branch_id' => Tenant::branch()->id, 'name' => ucfirst($role), 'role' => $role, 'pin' => Hash::make('1234')]));
    }

    /** A call to the API as this person. @param array<string, mixed> $data */
    protected function by(Member $member, string $method, string $path, array $data = []): TestResponse
    {
        $this->keys[$member->id] ??= Tenant::for(Shop::find($member->shop_id), fn () => app(Doors::class)->open($member, Request::create('/')))[1];
        $answer = $this->withHeaders(['X-Resto' => '1', 'Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->keys[$member->id]])->json($method, "/api/$path", $data);
        $this->flushHeaders();
        Tenant::use(null);

        return $answer;
    }

    /** Sends one act and gives its answer. @param array<string, mixed> $data @param array<string, mixed> $more @return array<string, mixed> */
    protected function send(Member $by, string $type, array $data, array $more = []): array
    {
        return $this->by($by, 'POST', 'acts', ['acts' => [$more + ['uuid' => self::id(), 'type' => $type, 'data' => $data, 'at' => now()->toIso8601String()]]])->assertOk()->json('results.0');
    }

    /** One act that has to work. @param array<string, mixed> $data @return array<string, mixed> */
    protected function act(Member $by, string $type, array $data): array
    {
        $r = $this->send($by, $type, $data);
        $this->assertTrue($r['ok'], $type.': '.json_encode($r['error'] ?? null, JSON_UNESCAPED_UNICODE));

        return $r['result'] ?? [];
    }

    /** One act that has to be refused for this reason. @param array<string, mixed> $data */
    protected function refused(string $code, Member $by, string $type, array $data): void
    {
        $r = $this->send($by, $type, $data);
        $this->assertSame([false, $code], [$r['ok'], $r['error']['code'] ?? null], json_encode($r, JSON_UNESCAPED_UNICODE));
    }

    protected static function id(): string
    {
        return (string) Str::uuid();
    }

    /** @param array<string, mixed> $data */
    protected function record(Member $by, string $kind, array $data, array $more = []): string
    {
        $this->act($by, 'record.save', $more + ['uuid' => $id = self::id(), 'kind' => $kind, 'data' => $data]);

        return $id;
    }

    /** A dish with one size. @param array<string, mixed> $more */
    protected function dish(Member $by, string $name, int $price, array $more = []): string
    {
        return $this->record($by, 'item', $more + ['name' => $name, 'variants' => [['id' => 'one', 'price' => $price]]]);
    }

    /** Something in the store room, bought in cash. */
    protected function good(Member $by, string $name, string $base, float $qty, string $unit, int $price, array $more = []): string
    {
        $this->act($by, 'good.save', $more + ['uuid' => $id = self::id(), 'name' => $name, 'kind' => 'raw', 'base' => $base]);
        $this->act($by, 'stock.buy', ['uuid' => self::id(), 'lines' => [['good' => $id, 'qty' => $qty, 'unit' => $unit, 'price' => $price]], 'payments' => [['account' => 'cash', 'amount' => $price]]]);

        return $id;
    }

    /** An order with dishes: [dish, how many, price]. @param list<array{0: string, 1: float, 2: int}> $dishes @return array{0: string, 1: list<string>} the order and its lines */
    protected function order(Member $by, array $dishes, array $more = []): array
    {
        $lines = array_map(fn (array $d): array => ['uuid' => self::id(), 'item' => $d[0], 'variant' => 'one', 'qty' => $d[1], 'price' => $d[2]], $dishes);
        $r = $this->act($by, 'order.send', $more + ['uuid' => self::id(), 'type' => 'dine', 'items' => $lines]);

        return [$r['order'], array_column($lines, 'uuid')];
    }

    protected function money(Shop $shop, string $account): int
    {
        return Tenant::for($shop, fn () => Book::balance($account));
    }

    protected function stock(Shop $shop, string $good): float
    {
        return Tenant::for($shop, fn () => (float) Stock::where('good_id', Good::need($good)->id)->sum('qty'));
    }
}
