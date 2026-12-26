<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Audit;
use App\Models\Branch;
use App\Models\Device;
use App\Models\File;
use App\Models\Login;
use App\Models\Member;
use App\Models\Message;
use App\Models\Shop;
use App\Services\Doors;
use App\Services\Hub;
use App\Support\Audits;
use App\Support\Defaults;
use App\Support\Platform;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** What only the owner looks after: devices, who did what, the room for pictures, who invited whom, and the end of the account. */
class OfficeController extends Controller
{
    public function devices(): JsonResponse
    {
        return response()->json(['most' => Tenant::shop()->allows('max_devices'), 'devices' => Device::with('member')->where(fn ($q) => $q->whereNotNull('token')->orWhere('join_until', '>', now()))->orderBy('id')->get()
            ->map(fn (Device $d): array => ['id' => $d->id, 'name' => $d->name, 'prefix' => $d->prefix, 'person' => $d->member?->name, 'waits' => $d->token === null, 'seen_at' => $d->seen_at?->toIso8601String(), 'synced_at' => $d->synced_at?->toIso8601String()])]);
    }

    /** A code for one more phone, tablet or computer. It works once, for a day. */
    public function invite(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:80', 'member' => 'nullable|uuid', 'branch' => 'nullable|uuid']);
        $most = Tenant::shop()->allows('max_devices');
        if ($most !== null && Device::whereNotNull('token')->count() >= $most) {
            throw new Refused('DEVICES', 'আপনার প্যাকেজে আর ডিভাইস যোগ করা যায় না। পুরোনো একটি বাদ দিন বা বড় প্যাকেজ নিন।', 'Your package allows no more devices.', 402);
        }
        // Without letters and digits that look alike, so it can be read out on the phone.
        $code = implode('', array_map(fn (): string => 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'[random_int(0, 30)], range(1, 8)));
        DB::transaction(fn () => Device::create(['name' => $data['name'], 'member_id' => isset($data['member']) ? Member::need($data['member'])->id : null, 'branch_id' => isset($data['branch']) ? Branch::need($data['branch'])->id : null, 'prefix' => Doors::prefix(), 'join_code' => Doors::hash($code), 'join_until' => now()->addDay()]));
        Audits::note('device.invite', $data['name']);

        return response()->json(['code' => $code]);
    }

    public function drop(int $id): JsonResponse
    {
        $device = Device::findOrFail($id);
        Login::where('device_id', $device->id)->delete();
        // The row stays, so its letters are never given to another device.
        $device->update(['token' => null, 'join_code' => null, 'join_until' => null]);
        Audits::note('device.drop', $device->name);

        return response()->json(['ok' => true]);
    }

    public function audits(Request $request): JsonResponse
    {
        $before = $request->validate(['before' => 'nullable|integer'])['before'] ?? null;

        return response()->json(['audits' => Audit::with('member')->when($before, fn ($q) => $q->where('id', '<', $before))->latest('id')->limit(100)->get()->map(fn (Audit $a): array => $a->only('id', 'action', 'subject', 'details') + ['by' => $a->member?->name, 'at' => $a->created_at->toIso8601String()])]);
    }

    public function usage(): JsonResponse
    {
        $shop = Tenant::shop();
        $auto = Message::where('month', now()->format('Y-m'))->whereIn('state', ['queued', 'sent'])->groupBy('channel')->selectRaw('channel, count(*) as n')->pluck('n', 'channel');

        return response()->json(['people' => [Member::where('is_active', true)->count(), $shop->allows('max_users')], 'branches' => [Branch::where('is_active', true)->count(), $shop->allows('max_branches')], 'devices' => [Device::whereNotNull('token')->count(), $shop->allows('max_devices')], 'room' => [(int) File::sum('bytes'), $shop->allows('storage_gb')],
            'messages' => collect(Platform::allowed($shop))->except('share')->map(fn (array $rule, string $channel): array => [(int) ($auto[$channel] ?? 0), $rule['quota']])]);
    }

    /** The address of the order page. */
    public function slug(Request $request): JsonResponse
    {
        $slug = Str::lower($request->validate(['slug' => ['required', 'string', 'min:3', 'max:40', 'regex:/^[a-zA-Z0-9]+(-[a-zA-Z0-9]+)*$/']])['slug']);
        $shop = Tenant::shop();
        $shop->newQuery()->where('slug', $slug)->whereKeyNot($shop->id)->exists() && throw new Refused('TAKEN', 'এই ঠিকানা আরেক রেস্টুরেন্ট নিয়েছে।', 'Another restaurant has this address.');
        $shop->update(['slug' => $slug]);

        return response()->json(['ok' => true]);
    }

    /** Seven days to think again. After that a nightly job removes everything (App\Console\Commands\Night). */
    public function delete(Request $request): JsonResponse
    {
        $shop = Tenant::shop();
        if ($request->boolean('stay')) {
            $shop->update(['delete_requested_at' => null]);
        } else {
            $request->validate(['name' => 'required|string'])['name'] === $shop->name || throw new Refused('NAME', 'রেস্টুরেন্টের নাম হুবহু লিখুন।', 'Write the name exactly.');
            $shop->update(['delete_requested_at' => now()]);
        }
        Audits::note($shop->delete_requested_at ? 'shop.delete' : 'shop.stay');

        return response()->json(['at' => $shop->delete_requested_at?->addDays(7)->toIso8601String()]);
    }

    /** Somebody else told this owner about the product: both get a coupon, which geckox.net makes. */
    public function referral(Request $request, Hub $hub): JsonResponse
    {
        $code = Str::upper(trim($request->validate(['code' => 'required|string|max:20'])['code']));
        $shop = Tenant::shop();
        $percent = (int) Platform::rule('referral_percent');
        $percent > 0 || throw new Refused('NOT_FOUND', 'পাওয়া যায়নি।', 'Not found.', 404);
        $from = preg_match('/^R(\d+)$/', $code, $m) ? Shop::whereNotNull('hub_user_id')->whereKeyNot($shop->id)->find((int) $m[1] - Defaults::REFERRAL) : null;
        $from ?? throw new Refused('CODE', 'রেফারেল কোডটি ঠিক নেই।', 'The referral code is not right.');
        ($shop->settings['referred_by'] ?? null) !== null && throw new Refused('TWICE', 'রেফারেল কোড একবারই দেওয়া যায়।', 'A referral code counts once.');
        $shop->created_at->lt(now()->subDays(60)) && throw new Refused('LATE', 'নতুন অ্যাকাউন্টের প্রথম ৬০ দিনে কোড দেওয়া যায়।', 'A code can be used in the first 60 days.');
        $coupons = $hub->call('referral', ['from' => $from->hub_user_id, 'friend' => $shop->hub_user_id, 'percent' => $percent])['coupons'];
        $shop->update(['settings' => ['referred_by' => $from->id, 'coupons' => [...($shop->settings['coupons'] ?? []), ['code' => $coupons['friend'], 'percent' => $percent]]] + ($shop->settings ?? [])]);
        $from->update(['settings' => ['coupons' => [...($from->settings['coupons'] ?? []), ['code' => $coupons['from'], 'percent' => $percent]]] + ($from->settings ?? [])]);

        return response()->json(['code' => $coupons['friend'], 'percent' => $percent]);
    }
}
