<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\Order;
use App\Models\Party;
use App\Services\Desk;
use App\Services\Feed;
use App\Services\Reports;
use App\Support\Kinds;
use App\Support\Phone;
use App\Support\Starter;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The two ways between a device and the restaurant: what it did, and what changed. Besides them only what is too old or too big to keep on a phone. */
class SyncController extends Controller
{
    public function __construct(private readonly Feed $feed) {}

    /** The app sends what it did, in order. An answer for each: done, or why not. */
    public function acts(Request $request, Desk $desk): JsonResponse
    {
        $data = $request->validate(['acts' => 'required|array|min:1|max:50', 'acts.*.uuid' => 'required|uuid', 'acts.*.type' => 'required|string|max:40', 'acts.*.data' => 'present|array', 'acts.*.at' => 'nullable|date', 'acts.*.offline' => 'nullable|boolean', 'since' => 'nullable|integer|min:0', 'stamp' => 'nullable|string|max:20', 'boot' => 'nullable|string|max:40']);
        // Read whole: the rules of each act look at its data.
        $results = array_map(fn (int $n): array => $desk->run(['data' => (array) $request->input("acts.$n.data")] + $data['acts'][$n]), array_keys($data['acts']));
        $request->attributes->get('device')?->forceFill(['synced_at' => now()])->saveQuietly();

        return response()->json(['results' => $results] + $this->news($request));
    }

    public function feed(Request $request): JsonResponse
    {
        $request->validate(['since' => 'nullable|integer|min:0', 'stamp' => 'nullable|string|max:20', 'boot' => 'nullable|string|max:40']);
        $device = $request->attributes->get('device');
        $device && ! $device->synced_at?->gt(now()->subMinutes(5)) && $device->forceFill(['synced_at' => now()])->saveQuietly();

        return response()->json($this->news($request));
    }

    /** One small number. Kitchen and tables ask for it every few seconds and read more only when it moved. */
    public function pulse(): JsonResponse
    {
        return response()->json(['rev' => Tenant::shop()->rev]);
    }

    /** @return array<string, mixed> */
    private function news(Request $request): array
    {
        Tenant::shop()->refresh();
        Tenant::member()->refresh();
        $boot = SessionController::boot($request);
        $mark = md5(json_encode($boot));
        $prefix = $request->attributes->get('device')?->prefix;

        return ['feed' => $this->feed->since((int) $request->input('since', 0), $request->input('stamp')), 'boot' => $mark === $request->input('boot') ? null : $boot + ['mark' => $mark], 'now' => now()->toIso8601String(),
            // So a device whose memory was emptied goes on with the right number.
            'last' => $prefix ? ['bill' => (int) DB::table('counters')->where(['shop_id' => Tenant::id(), 'name' => "bill:$prefix"])->value('value'), 'token' => (int) Order::where('day', '>=', today()->format('Y-m-d'))->where('no', 'like', "$prefix%")->pluck('no')->map(fn (string $no): int => preg_match("/^$prefix(\\d+)$/", $no, $m) ? (int) $m[1] : 0)->max()] : null];
    }

    /** A bill number, a phone or the code of a bill that is not on the device any more. */
    public function find(Request $request): JsonResponse
    {
        $text = trim($request->validate(['q' => 'required|string|min:3|max:60'])['q']);
        $phone = Phone::clean($text);
        $ids = Bill::where(fn ($q) => $q->where('no', $text)->orWhere('token', $text)->when($phone, fn ($q) => $q->orWhereIn('party_id', Party::where('phone', $phone)->select('id'))))->latest('id')->limit(40)->pluck('id')->all();

        return response()->json(['tables' => (object) $this->feed->bills($ids)]);
    }

    public function days(Request $request): JsonResponse
    {
        $d = $this->span($request);
        CarbonImmutable::parse($d['from'])->diffInDays($d['to']) > 31 && throw new Refused('LONG', 'একবারে ৩১ দিনের বেশি নয়।', 'Not more than 31 days at once.');

        return response()->json(['tables' => (object) $this->feed->bills(Bill::where('day', '>=', $d['from'])->where('day', '<=', $d['to'].' 23:59:59')->limit(3000)->pluck('id')->all())]);
    }

    public function party(string $uuid): JsonResponse
    {
        return response()->json(['tables' => (object) $this->feed->party(Party::need($uuid))]);
    }

    public function records(Request $request, string $kind): JsonResponse
    {
        isset(Kinds::all()[$kind]) && Kinds::mayRead(Tenant::member(), $kind) || $this->no();
        $d = $this->span($request);

        return response()->json(['tables' => ['records' => $this->feed->records($kind, $d['from'], $d['to'])]]);
    }

    public function report(Request $request, string $name, Reports $reports): JsonResponse
    {
        $d = $this->span($request);

        return response()->json($reports->between($d['from'], $d['to'], $this->branch($request))->make($name));
    }

    /** The pages that work something out: each has its own right. */
    public function work(Request $request, string $name, Reports $reports): JsonResponse
    {
        $me = Tenant::member();
        $rights = ['today' => 'reports', 'profit' => 'cost', 'day-end' => 'reports', 'costs' => 'cost', 'menu' => 'cost', 'channels' => 'cost', 'aging' => 'platforms', 'market' => 'stock', 'suspicion' => 'reports', 'wages' => 'money'];
        isset($rights[$name]) || throw new Refused('NOT_FOUND', 'পাওয়া যায়নি।', 'Not found.', 404);
        $me->can($rights[$name]) || $this->no();
        $name === 'suspicion' && ! $me->hasRole('owner', 'manager') && $this->no();
        if ($name === 'wages') {
            return response()->json(['people' => $reports->between('', '', $this->branch($request))->wages($request->validate(['month' => 'required|date_format:Y-m'])['month'])]);
        }
        $d = $this->span($request);
        $reports->between($d['from'], $d['to'], $this->branch($request));

        return response()->json(match ($name) {
            'today' => $reports->today(), 'profit' => ['days' => $reports->profit(), 'even' => $reports->breakEven()], 'day-end' => $reports->dayEnd(), 'costs' => $reports->costs(), 'menu' => $reports->menu(), 'channels' => ['channels' => $reports->channels()], 'aging' => ['platforms' => $reports->aging()], 'market' => ['goods' => $reports->market()], 'suspicion' => $reports->suspicion(),
        });
    }

    /** How much to cook on a day and what to buy for it. With "dishes" and guests it works out a party. */
    public function plan(Request $request, Reports $reports): JsonResponse
    {
        $me = Tenant::member();
        $me->can('stock') || $me->hasRole('cook', 'manager') || $this->no();
        $d = $request->validate(['day' => 'required|date_format:Y-m-d', 'dishes' => 'nullable|array|max:200', 'dishes.*.item' => 'required|uuid', 'dishes.*.variant' => 'nullable|string|max:40', 'dishes.*.qty' => 'required|numeric|between:0,1000000', 'only' => 'nullable|boolean']);
        $day = CarbonImmutable::parse($d['day']);
        $reports->between($d['day'], $d['day'], $this->branch($request) ?? Tenant::branch()->id);
        $only = (bool) ($d['only'] ?? false);
        $list = $reports->shopping($day, $d['dishes'] ?? null, ! $only, ! $only);
        // Recipes are a secret of the owner; how much rice to buy is not, but it is not for everybody either.
        $list = $me->can('stock') ? $list : [];

        return response()->json(['forecast' => $only ? null : $reports->forecast($day), 'list' => $me->can('cost') || $me->can('money') || $me->hasRole('buyer') ? $list : array_map(fn (array $l): array => ['price' => 0] + $l, $list)]);
    }

    /** A ready menu with recipes for each kind of restaurant. */
    public function starter(string $type): JsonResponse
    {
        Tenant::member()->can('menu') || $this->no();

        return response()->json(Starter::menu($type, Tenant::member()->can('cost')));
    }

    /** @return array{from: string, to: string} */
    private function span(Request $request): array
    {
        $d = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $from = $d['from'] ?? today()->format('Y-m-d');
        $to = max($from, $d['to'] ?? $from);
        CarbonImmutable::parse($from)->diffInDays($to) > 400 && throw new Refused('LONG', 'একবারে এক বছরের বেশি নয়।', 'Not more than a year at once.');

        return ['from' => $from, 'to' => $to];
    }

    /** The owner sees all branches together or one of them, everybody else the own one. */
    private function branch(Request $request): ?int
    {
        return Tenant::member()->role === 'owner' && $request->boolean('all') ? null : Tenant::branch()->id;
    }

    private function no(): never
    {
        throw new Refused('NOT_ALLOWED', 'এই তথ্য দেখার অনুমতি নেই।', 'You may not see this.', 403);
    }
}
