<?php

namespace Tests\Feature;

use App\Models\Shop;
use App\Services\Hub;
use App\Support\Look;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The way in from geckox.net, the package, and what its admin decides. */
class HubTest extends TestCase
{
    /** @param array<string, mixed> $data */
    private function site(string $path, array $data = [], ?string $secret = null, int $late = 0)
    {
        $own = config('resto.hub.secret');
        config(['resto.hub.secret' => $secret ?? $own]);
        [$body, $time] = [json_encode($data + ['locale' => 'en']), (string) (time() - $late)];
        $signature = Hub::signature('site-to-tool', "/site/$path", $time, $body);
        config(['resto.hub.secret' => $own]);

        return $this->call('POST', "/site/$path", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_GX_TIMESTAMP' => $time, 'HTTP_X_GX_SIGNATURE' => $signature], $body);
    }

    public function test_an_account_of_geckox_opens_a_shop_and_signs_in(): void
    {
        $new = ['user' => ['id' => 7, 'name' => 'Rafiq'], 'answers' => ['company' => 'Rafiq Biryani', 'phone' => '01712345678'], 'access' => ['status' => 'active', 'plan' => 'both']];
        $this->site('setup/save', $new, 'another-secret')->assertUnauthorized();
        $this->site('setup/save', $new, null, 900)->assertUnauthorized();
        $this->assertSame(0, Shop::count());
        $this->site('setup/save', $new)->assertOk();
        $this->assertSame('Rafiq Biryani', Shop::sole()->name);

        $access = ['license' => 'LIC-1', 'plan' => 'both', 'status' => 'active', 'ends_at' => now()->addDays(14)->timestamp, 'trial' => true, 'entitlements' => ['platforms' => ['web', 'android'], 'max_branches' => 3, 'max_users' => 15, 'max_devices' => 15, 'storage_gb' => 10]];
        Http::fake(['hub.test/*' => Http::response(['ok' => true, 'user' => ['id' => 7, 'name' => 'Rafiq'], 'access' => $access])]);
        $to = $this->get('/login')->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://hub.test/', $to);
        parse_str(parse_url($to, PHP_URL_QUERY), $query);
        $this->get('/sso?code=abc&state=wrong')->assertRedirect('/login');
        parse_str(parse_url($this->get('/login')->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get('/sso?code=abc&state='.$query['state'])->assertRedirect('/')->assertCookie('resto_key', null, false);
    }

    public function test_the_package_decides_who_writes_and_where(): void
    {
        $shop = $this->shop(1, ['platforms' => ['android', 'ios'], 'max_users' => 2]);
        $owner = $this->member($shop);
        $act = ['acts' => [['uuid' => self::id(), 'type' => 'record.save', 'data' => ['uuid' => self::id(), 'kind' => 'category', 'data' => ['name' => 'X']]]]];
        $this->by($owner, 'POST', 'acts', $act)->assertStatus(402)->assertJsonPath('error.code', 'PLATFORM');

        $shop->update(['access' => ['status' => 'expired', 'ends_at' => now()->subDay()->timestamp] + $shop->access]);
        $this->by($owner, 'POST', 'acts', $act)->assertStatus(402)->assertJsonPath('error.code', 'PACKAGE_ENDED');
        // What is there can still be seen and taken along.
        $this->by($owner, 'GET', 'feed')->assertOk()->assertJsonPath('boot.running', false)->assertJsonPath('boot.package.ends_at', now()->subDay()->format('Y-m-d\TH:i:sP'));
        $this->by($owner, 'GET', 'report/day?from=2026-12-01&to=2026-12-31')->assertOk();
    }

    public function test_the_admin_changes_name_colour_letters_and_rules(): void
    {
        $shop = $this->shop();
        $owner = $this->member($shop);
        $this->assertSame('google', $this->by($owner, 'GET', 'feed')->json('boot.look.body'));
        $this->site('admin/branding/save', ['name' => 'আমার দোকান', 'name_en' => 'My Shop', 'main' => '#FFEE88'])->assertStatus(422);
        $fonts = array_values(array_diff(array_keys(Look::fonts(true)), ['google']));
        $this->site('admin/branding/save', ['name' => 'আমার দোকান', 'name_en' => 'My Shop', 'main' => '#0B5A72', 'font' => $fonts[0], 'font_en' => $fonts[1]])->assertOk();
        $boot = $this->by($owner, 'GET', 'feed')->json('boot');
        $this->assertSame(['#0B5A72', $fonts[0], $fonts[1]], [strtoupper($boot['brand']['colours']['main']), $boot['look']['body'], $boot['look']['heading']]);
        // The choice of the shop is stronger, and it can go back.
        $this->act($owner, 'member.prefs', ['body' => $fonts[2], 'heading' => $fonts[2], 'size' => 'large']);
        $this->assertSame([$fonts[2], 'large'], array_values(array_intersect_key($this->by($owner, 'GET', 'feed')->json('boot.look'), ['body' => 1, 'size' => 1])));

        $this->site('admin/settings/save', ['settings' => ['support_whatsapp' => '123']])->assertStatus(422);
        $this->site('admin/settings/save', ['settings' => ['support_whatsapp' => '01712345678', 'vat_restaurant' => 7.5, 'referral_percent' => 20]])->assertOk();
        $this->assertStringContainsString('01712345678', json_encode($this->by($owner, 'GET', 'feed')->json('boot.support')));
        $this->assertEquals(7.5, $this->shop(9)->setting('vat')['rate']);
        // Sending by itself is off and nobody hears of it until the admin switches it on.
        $this->assertSame([], (array) $this->by($owner, 'GET', 'feed')->json('boot.auto'));
        foreach (['overview', 'customers', 'settings', 'channels', 'branding', 'report'] as $page) {
            $this->site("admin/$page")->assertOk();
        }
    }
}
