<?php

namespace App\Http\Controllers\Hub;

use App\Http\Controllers\Controller;
use App\Models\Login;
use App\Models\Message;
use App\Models\Shop;
use App\Services\Setup;
use App\Support\Look;
use App\Support\Phone;
use App\Support\Picture;
use App\Support\Platform;
use App\Support\Svg;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Signed calls of the shop: first setup, changes of a package, and the pages of its admin. The contract is docs/hub.md. */
class HubController extends Controller
{
    public function setup(Request $request): JsonResponse
    {
        if (Shop::where('hub_user_id', (int) $request->input('user.id'))->exists()) {
            return response()->json(['ready' => true]);
        }
        $en = $request->input('locale') === 'en';

        return response()->json(['ready' => false, 'member' => false, 'fields' => [
            ['name' => 'phone', 'type' => 'text', 'label' => $en ? 'Phone number of the restaurant' : 'রেস্টুরেন্টের মোবাইল নম্বর', 'hint' => $en ? 'It stands on every bill.' : 'প্রতিটি বিলে থাকবে।', 'max' => 20],
            ['name' => 'address', 'type' => 'text', 'label' => $en ? 'Address of the restaurant' : 'রেস্টুরেন্টের ঠিকানা', 'max' => 200],
        ]]);
    }

    public function saveSetup(Request $request, Setup $setup): JsonResponse
    {
        $user = $request->validate(['user.id' => 'required|integer', 'user.name' => 'required|string', 'user.phone' => 'nullable|string'])['user'];
        if (! Shop::where('hub_user_id', $user['id'])->exists()) {
            $answers = (array) $request->input('answers');
            $en = $request->input('locale') === 'en';
            $errors = [];
            filled($answers['company'] ?? null) || $errors['answers.company'] = [$en ? 'Enter the name.' : 'নাম লিখুন।'];
            $phone = Phone::clean($answers['phone'] ?? null);
            $phone || $errors['answers.phone'] = [$en ? 'Enter a mobile number with 11 digits.' : '১১ সংখ্যার মোবাইল নম্বর লিখুন।'];
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
            $setup->open(mb_substr(trim($answers['company']), 0, 120), ['id' => $user['id'], 'name' => mb_substr($user['name'], 0, 80), 'phone' => $phone],
                ['address' => mb_substr(trim((string) ($answers['address'] ?? '')), 0, 300) ?: null, 'access' => $request->input('access'), 'access_checked_at' => now()]);
        }

        return response()->json(['ok' => true]);
    }

    public function changed(Request $request): JsonResponse
    {
        Shop::where('hub_user_id', (int) $request->input('user'))->update(['access_checked_at' => null]);

        return response()->json(['ok' => true]);
    }

    /** The person signed out other devices in the shop: what came with that account ends here too. PINs stay. */
    public function signOut(Request $request): JsonResponse
    {
        if ($shop = Shop::where('hub_user_id', (int) $request->input('user'))->first()) {
            Tenant::for($shop, fn () => Login::where('by_pin', false)->whereHas('member', fn ($q) => $q->where('hub_user_id', $shop->hub_user_id))->delete());
        }

        return response()->json(['ok' => true]);
    }

    public function face(): JsonResponse
    {
        return response()->json(Platform::brand());
    }

    // ------------------------------------------------------------------ admin

    public function branding(): JsonResponse
    {
        $before = Platform::get('brand_before');
        $kept = Platform::get('brand') ?? [];
        $face = Platform::brand();

        // A title that is null follows the name.
        return response()->json(['title' => $kept['title'] ?? null, 'title_en' => $kept['title_en'] ?? null, 'main' => $face['colours']['main'], 'accent' => $face['colours']['accent'], 'themes' => Look::THEMES,
            // The two lists of the page: letters of texts and letters of titles. Every font here has Bangla and English.
            'font' => $face['letters']['body'], 'fonts' => Look::names(true), 'font_en' => $face['letters']['heading'], 'fonts_en' => Look::names(false), 'font_files' => ['bn' => Look::files(), 'en' => Look::files()],
            'mark' => url('mark').'/{main}.svg', 'before' => $before === null ? null : Platform::face($before)] + $face);
    }

    public function saveBranding(Request $request): JsonResponse
    {
        $colour = ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/D'];
        $data = $request->validate(['name' => 'required|string|max:60', 'name_en' => 'required|string|max:60', 'title' => 'nullable|string|max:80', 'title_en' => 'nullable|string|max:80', 'main' => $colour, 'accent' => $colour,
            'font' => ['nullable', Rule::in(array_keys(Look::fonts(true)))], 'font_en' => ['nullable', Rule::in(array_keys(Look::fonts()))], 'pictures' => 'nullable|array']);
        $now = Platform::brand()['colours'];
        foreach (['main' => 'main', 'accent' => 'supporting'] as $which => $word) {
            // The colours that count already stay allowed.
            // White words stand on the main colour, dark ones on the supporting colour.
            if (isset($data[$which]) && strcasecmp($data[$which], $now[$which]) !== 0 && Look::contrast($data[$which], $which === 'main' ? '#FFFFFF' : $now['ink']) < 4.5) {
                throw ValidationException::withMessages([$which => "Words cannot be read with this $word colour. Choose a ".($which === 'main' ? 'darker' : 'lighter').' one.']);
            }
        }
        $kept = Platform::get('brand') ?? [];
        $pictures = $kept['pictures'] ?? [];
        foreach (Platform::PICTURES as $which) {
            if (! array_key_exists($which, $data['pictures'] ?? [])) {
                continue;
            }
            $sent = $data['pictures'][$which];
            $pictures[$which] = $sent === null ? null : $this->picture($which, (string) base64_decode((string) $sent, true));
            // The mail logo was made from the logo before.
            $which === 'light' && ! array_key_exists('mail', $data['pictures']) && $pictures['mail'] = null;
        }
        // The icon of a phone was drawn from the icon or the colour before.
        if (! isset($data['pictures']['app']) && (array_key_exists('icon', $data['pictures'] ?? []) || strcasecmp($data['main'] ?? $now['main'], $now['main']) !== 0)) {
            $pictures['app'] = null;
        }
        Platform::put('brand_before', $kept);
        $new = ['name' => $data['name'], 'name_en' => $data['name_en'], 'pictures' => $pictures];
        foreach (['main', 'accent', 'font', 'font_en'] as $key) {
            $new[$key] = $data[$key] ?? $kept[$key] ?? null;
        }
        foreach (['title', 'title_en'] as $key) {
            // Sent empty it follows the name again.
            $new[$key] = array_key_exists($key, $data) ? $data[$key] : ($kept[$key] ?? null);
        }
        Platform::put('brand', $new);

        return $this->branding();
    }

    public function brandingBack(): JsonResponse
    {
        $before = Platform::get('brand_before');
        abort_if($before === null, 404);
        $now = Platform::get('brand') ?? [];
        Platform::put('brand', $before);
        Platform::put('brand_before', $now);

        return $this->branding();
    }

    public function channels(): JsonResponse
    {
        $carriers = Platform::get('carriers') ?? [];
        $show = fn (string $name, array $fields): array => ['ready' => $this->ready($name, $carriers[$name] ?? []), 'has_key' => filled($carriers[$name]['key'] ?? null)] + array_merge(array_fill_keys($fields, null), array_intersect_key($carriers[$name] ?? [], array_flip($fields)));

        return response()->json(['channels' => Platform::channels(), 'plans' => config('resto.plans'), 'agencies' => $this->shops()->countBy(fn (Shop $s): string => $s->access['plan'] ?? 'none')->only(config('resto.plans')),
            'carriers' => ['sms' => $show('sms', ['url', 'method', 'fields', 'sender', 'ok']), 'whatsapp' => $show('whatsapp', ['phone_id', 'template', 'language'])]]);
    }

    public function saveChannels(Request $request): JsonResponse
    {
        $data = $request->validate([
            'channels' => 'required|array:'.implode(',', Platform::CHANNELS), 'channels.*.mode' => 'required|in:off,test,on', 'channels.*.cost' => 'required|integer|between:0,100000', 'channels.*.plans' => 'required|array:'.implode(',', config('resto.plans')),
            'channels.*.plans.*.on' => 'required|boolean', 'channels.*.plans.*.quota' => 'nullable|integer|between:0,1000000', 'carriers' => 'nullable|array:sms,whatsapp', 'carriers.sms.url' => 'nullable|url:https|max:300', 'carriers.sms.method' => 'nullable|in:GET,POST',
            'carriers.sms.fields' => 'nullable|string|max:1000', 'carriers.sms.sender' => 'nullable|string|max:60', 'carriers.sms.ok' => 'nullable|string|max:100', 'carriers.sms.key' => 'nullable|string|max:1000', 'carriers.whatsapp.phone_id' => 'nullable|digits_between:5,30',
            'carriers.whatsapp.template' => 'nullable|string|max:200', 'carriers.whatsapp.language' => 'nullable|string|max:10', 'carriers.whatsapp.key' => 'nullable|string|max:1000',
        ]);
        $carriers = Platform::get('carriers') ?? [];
        foreach ($data['carriers'] ?? [] as $name => $sent) {
            $key = filled($sent['key'] ?? null) ? Crypt::encryptString($sent['key']) : ($carriers[$name]['key'] ?? null);
            $carriers[$name] = ['key' => $key] + $sent + ($carriers[$name] ?? []);
        }
        foreach (['sms', 'whatsapp'] as $name) {
            if (($data['channels'][$name]['mode'] ?? 'off') === 'on' && ! $this->ready($name, $carriers[$name] ?? [])) {
                throw ValidationException::withMessages(["channels.$name" => 'Fill in the account of this channel before switching it on.']);
            }
        }
        Platform::put('carriers', $carriers);
        Platform::put('channels', $data['channels'] + (Platform::get('channels') ?? []));

        return $this->channels();
    }

    public function report(Request $request): JsonResponse
    {
        $month = $request->validate(['month' => 'nullable|date_format:Y-m'])['month'] ?? now()->format('Y-m');
        $rows = Message::withoutGlobalScopes()->where('month', $month)->groupBy('shop_id', 'channel')->selectRaw("shop_id, channel, sum(case when state in ('queued', 'sent') then 1 else 0 end) as messages, sum(case when state in ('queued', 'sent') then parts else 0 end) as parts,
            sum(cost) as cost, sum(case when state = 'test' then 1 else 0 end) as test, sum(case when state = 'failed' then 1 else 0 end) as failed")->get();
        $shops = Shop::findMany($rows->pluck('shop_id')->unique())->keyBy('id');

        return response()->json(['month' => $month, 'months' => array_map(fn (int $n): string => Carbon::now()->startOfMonth()->subMonths($n)->format('Y-m'), range(0, 11)),
            'rows' => $rows->map(fn ($row): array => ['agency' => $shops[$row->shop_id]->name, 'owner' => (string) $shops[$row->shop_id]->phone, 'owner_id' => $shops[$row->shop_id]->hub_user_id, 'plan' => $shops[$row->shop_id]->access['plan'] ?? null, 'channel' => $row->channel,
                'messages' => (int) $row->messages, 'parts' => (int) $row->parts, 'cost' => (int) $row->cost, 'test' => (int) $row->test, 'failed' => (int) $row->failed])->values()]);
    }

    // ------------------------------------------------------------------ inside

    private function picture(string $which, string $bytes): string
    {
        $svg = ! in_array($which, ['mail', 'app'], true) && str_contains(substr($bytes, 0, 1000), '<svg') ? Svg::clean($bytes) : null;
        if (strlen($bytes) > 2 * 1024 * 1024 || ($svg === null && ! str_starts_with($bytes, "\x89PNG"))) {
            throw ValidationException::withMessages(["pictures.$which" => 'Use a PNG or a plain SVG, 2 MB at most.']);
        }
        if ($svg === null) {
            return Picture::keep($bytes, 'brand', 1200);
        }
        $name = substr(hash('sha256', $svg), 0, 32).'.svg';
        Storage::disk('local')->put("brand/$name", $svg);

        return $name;
    }

    /** @param array<string, mixed> $account */
    private function ready(string $name, array $account): bool
    {
        return collect(['sms' => ['key', 'url', 'method', 'fields'], 'whatsapp' => ['key', 'phone_id', 'template']][$name])->every(fn (string $field): bool => filled($account[$field] ?? null));
    }

    private function shops(): Collection
    {
        return Shop::whereNotNull('hub_user_id')->get();
    }
}
