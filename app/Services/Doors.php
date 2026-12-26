<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\Branch;
use App\Models\Device;
use App\Models\Login;
use App\Models\Member;
use App\Models\Shop;
use App\Support\Counter;
use App\Support\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Who is in. The owner comes from the shop's sign-in. Everybody else opens with a PIN, on a device the owner has let in.
 * The browser keeps the key in a cookie no script can read; the phone app sends it as a bearer token. Only hashes are stored.
 */
class Doors
{
    public const KEY = 'resto_key';

    public const DEVICE = 'resto_device';

    private const PIN_TRIES = 5;

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** @return array{0: Login, 1: string} the login and its key, which is shown only now */
    public function open(Member $member, Request $request, ?Device $device = null, bool $byPin = false): array
    {
        $key = Str::random(48);
        // A PIN lasts for one working day, the account of the owner longer.
        $login = Login::create(['member_id' => $member->id, 'device_id' => $device?->id, 'by_pin' => $byPin, 'token' => self::hash($key), 'agent' => Str::limit((string) $request->userAgent(), 190, ''),
            'expires_at' => $byPin ? now()->addHours(14) : now()->addDays(60), 'seen_at' => now()]);

        return [$login, $key];
    }

    /**
     * The owner signs in in the browser of the phone. What goes back to the app is a code that works once, for two minutes, and only together
     * with the secret whose hash (the challenge) the app sent along at the start. Another app that catches the address can do nothing with it.
     */
    public function code(Member $member, string $challenge): string
    {
        $code = Str::random(48);
        Cache::put('enter:'.self::hash($code), ['shop' => $member->shop_id, 'member' => $member->id, 'challenge' => $challenge], 120);

        return $code;
    }

    /** The person of a code, who becomes the one of this request. */
    public function redeem(string $code, string $secret): Member
    {
        $kept = Cache::pull('enter:'.self::hash($code));
        if ($kept === null || ! hash_equals($kept['challenge'], rtrim(strtr(base64_encode(hash('sha256', $secret, true)), '+/', '-_'), '='))) {
            throw new Refused('SIGN_IN', 'ঢোকা সম্পূর্ণ হয়নি। আবার চেষ্টা করুন।', 'Signing in was not finished. Try again.');
        }
        Tenant::use(Shop::findOrFail($kept['shop']));

        return Member::where('is_active', true)->findOrFail($kept['member']);
    }

    public function find(Request $request): ?Login
    {
        $key = $request->bearerToken() ?: $request->cookie(self::KEY);
        if (! is_string($key) || $key === '') {
            return null;
        }
        $login = Login::withoutGlobalScopes()->where('token', self::hash($key))->where('expires_at', '>', now())->first();
        if ($login === null || ! ($shop = Shop::find($login->shop_id))) {
            return null;
        }
        Tenant::use($shop);
        $member = Member::with('branch')->find($login->member_id);
        if ($member === null || ! $member->is_active) {
            Tenant::use(null);

            return null;
        }
        Tenant::use($shop, $member);
        // The owner can stand in any branch; the app says in which one.
        if ($member->role === 'owner' && ($branch = Branch::where('is_active', true)->where('uuid', (string) $request->header('X-Branch'))->first())) {
            Tenant::at($branch);
        }
        $login->seen_at?->gt(now()->subMinutes(5)) || $login->forceFill(['seen_at' => now()])->saveQuietly();

        return $login;
    }

    /** The device this request comes from, and its shop becomes the tenant. */
    public function device(Request $request): ?Device
    {
        $key = $request->header('X-Resto-Device') ?: $request->cookie(self::DEVICE);
        $device = is_string($key) && $key !== '' ? Device::withoutGlobalScopes()->where('token', self::hash($key))->first() : null;
        if ($device === null) {
            return null;
        }
        Tenant::use(Shop::findOrFail($device->shop_id));
        $device->seen_at?->gt(now()->subMinutes(5)) || $device->forceFill(['seen_at' => now()])->saveQuietly();

        return $device;
    }

    /** The device of somebody who is signed in. */
    public function here(Request $request, Login $login): ?Device
    {
        $key = $request->header('X-Resto-Device') ?: $request->cookie(self::DEVICE);
        $device = is_string($key) && $key !== '' ? Device::where('token', self::hash($key))->first() : null;
        $device ??= $login->device_id ? Device::whereNotNull('token')->find($login->device_id) : null;
        $device && ! $device->seen_at?->gt(now()->subMinutes(5)) && $device->forceFill(['seen_at' => now()])->saveQuietly();

        return $device;
    }

    /** The people who may open with a PIN on this device. */
    public static function people(Device $device): Collection
    {
        return Member::where('is_active', true)->whereNotNull('pin')->when($device->member_id, fn ($q, $id) => $q->whereKey($id), fn ($q) => $q->when($device->branch_id, fn ($q, $id) => $q->where(fn ($q) => $q->where('branch_id', $id)->orWhere('role', 'owner'))))->orderBy('id')->get(['uuid', 'name', 'role']);
    }

    public function pin(Device $device, string $id, string $pin): Member
    {
        $member = Member::where('uuid', $id)->where('is_active', true)->when($device->member_id, fn ($q, $own) => $q->whereKey($own))->first();
        // The tablet of one branch opens only for the people of that branch and the owner.
        $member = $member && ! $device->member_id && $device->branch_id && $member->role !== 'owner' && $member->branch_id !== $device->branch_id ? null : $member;
        if ($member?->pin === null) {
            throw new Refused('PIN', 'PIN ঠিক নেই।', 'The PIN is not right.');
        }
        if ($member->pin_locked_until?->isFuture()) {
            throw new Refused('PIN_LOCKED', 'অনেকবার ভুল PIN দেওয়া হয়েছে। ১০ মিনিট পরে আবার চেষ্টা করুন।', 'Too many wrong PINs. Try again in 10 minutes.', 429);
        }
        if (! Hash::check($pin, $member->pin)) {
            self::missed($member);
            throw new Refused('PIN', 'PIN ঠিক নেই।', 'The PIN is not right.');
        }
        Member::whereKey($member->id)->toBase()->update(['pin_misses' => 0, 'pin_locked_until' => null]);

        return $member;
    }

    /**
     * Something that needs more than this person may do: allowed with the PIN of somebody who may. Who may do it already needs no PIN.
     *
     * @param  array<string, mixed>|null  $sent  {member, pin}
     * @param  float|null  $percent  a discount of this size instead of a right
     */
    public static function approve(?array $sent, ?string $right, ?float $percent = null): Member
    {
        $may = fn (Member $m): bool => $right !== null ? $m->can($right) : $m->discountLimit() >= $percent;
        $me = Tenant::member();
        if ($me && $may($me) && empty($sent['pin'])) {
            return $me;
        }
        $by = Member::where('uuid', (string) ($sent['member'] ?? ''))->where('is_active', true)->first();
        if ($by === null || $by->pin === null || empty($sent['pin'])) {
            throw new Refused('APPROVE', 'অনুমতির পিন লাগবে।', 'This needs the PIN of somebody who may allow it.', 422);
        }
        $by->pin_locked_until?->isFuture() && throw new Refused('PIN_LOCKED', 'অনেকবার ভুল পিন দেওয়া হয়েছে। ১০ মিনিট পরে চেষ্টা করুন।', 'Too many wrong PINs. Try again in 10 minutes.', 429);
        if (! Hash::check((string) $sent['pin'], $by->pin)) {
            throw new Refused('PIN', 'পিন ঠিক নেই।', 'The PIN is not right.', 422, ['missed' => $by->id]);
        }

        return $may($by) ? $by : throw new Refused('NOT_ALLOWED', "{$by->name} এই অনুমতি দিতে পারেন না।", "{$by->name} may not allow this.", 403);
    }

    /** One wrong PIN. Counted in the database, so guesses at the same moment all count. */
    public static function missed(Member $member): void
    {
        Member::whereKey($member->id)->toBase()->increment('pin_misses');
        if ($member->fresh()->pin_misses >= self::PIN_TRIES) {
            Member::whereKey($member->id)->toBase()->update(['pin_misses' => 0, 'pin_locked_until' => now()->addMinutes(10)]);
        }
    }

    /** Every phone and browser that works for the shop is one device: its letters stand before the numbers of the memos it writes, so two never write the same. @return array{0: Device, 1: string} */
    public function enrol(string $name, ?Member $member): array
    {
        $most = Tenant::shop()->allows('max_devices');
        if ($most !== null && Device::whereNotNull('token')->count() >= $most) {
            throw new Refused('DEVICES', 'আপনার প্যাকেজে আর ডিভাইস যোগ করা যায় না। পুরোনো একটি ডিভাইস বাদ দিন বা বড় প্যাকেজ নিন।', 'Your package allows no more devices. Remove an old one or take a bigger package.', 402);
        }
        $device = Device::create(['name' => Str::limit($name, 78, ''), 'member_id' => $member?->id, 'prefix' => self::prefix(), 'token' => self::hash($key = Str::random(48)), 'seen_at' => now()]);

        return [$device, $key];
    }

    /** A, B, … Z, AA, AB, … without I and O, which look like digits. One that was used is never given again. */
    public static function prefix(): string
    {
        $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $n = Counter::next('device') - 1;
        $text = '';
        do {
            $text = $letters[$n % 24].$text;
            $n = intdiv($n, 24) - 1;
        } while ($n >= 0);

        return $text;
    }
}
