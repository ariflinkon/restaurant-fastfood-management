<?php

namespace App\Support;

/** What a restaurant starts with, and what the super admin can change for all of them (App\Support\Platform::rules). */
class Defaults
{
    public const TYPES = ['restaurant', 'fastfood', 'cafe', 'biryani', 'hotel', 'cart', 'cloud'];

    /** Where money lies. "rider" is money a rider still carries; it is owed by the rider and lies in no account. */
    public const ACCOUNTS = ['cash', 'bkash', 'nagad', 'rocket', 'card', 'qr', 'bank'];

    /** Added to the number of a restaurant to make its referral code. */
    public const REFERRAL = 4100;

    private const SETTINGS = [
        'type' => 'restaurant', 'language' => 'bn', 'ready' => false,
        'vat' => ['on' => false, 'rate' => null, 'catering' => null, 'inclusive' => true, 'bin' => null, 'name' => null, 'address' => null],
        'service' => ['on' => false, 'pct' => 5],
        'packing' => ['parcel' => 0, 'delivery' => 0],
        'stations' => [['id' => 'main', 'name' => 'রান্নাঘর', 'printer' => ['kind' => 'none', 'host' => null, 'width' => 80]]],
        'receipt' => ['kind' => 'system', 'host' => null, 'width' => 80, 'footer' => 'ধন্যবাদ, আবার আসবেন।', 'language' => 'bn', 'auto' => false],
        'slots' => [['id' => 'breakfast', 'name' => 'সকালের নাস্তা', 'from' => '06:00', 'to' => '11:00'], ['id' => 'lunch', 'name' => 'দুপুর', 'from' => '11:00', 'to' => '16:00'], ['id' => 'snacks', 'name' => 'বিকাল', 'from' => '16:00', 'to' => '19:00'],
            ['id' => 'dinner', 'name' => 'রাত', 'from' => '19:00', 'to' => '23:59'], ['id' => 'iftar', 'name' => 'ইফতার', 'from' => '15:00', 'to' => '19:00', 'ramadan' => true], ['id' => 'sehri', 'name' => 'সেহরি', 'from' => '01:00', 'to' => '05:00', 'ramadan' => true]],
        'zones' => ['এসি', 'নন-এসি', 'ছাদ', 'পরিবার'],
        'areas' => [],                                                  // [{name, fee, min}] money in paisa
        'online' => ['on' => false, 'qr' => true, 'open' => '10:00', 'close' => '23:00', 'closed' => [], 'min' => 0, 'cod' => true, 'prepay' => true, 'note' => null],
        'pay' => ['name' => null, 'bkash' => null, 'nagad' => null, 'rocket' => null, 'qr' => null],   // qr: uuid of a picture
        'loyalty' => ['on' => false, 'per' => 10000, 'value' => 100, 'stamp_on' => false, 'stamp_category' => null, 'stamp_buy' => 10, 'birthday' => 0],
        'alerts' => ['table_minutes' => 60, 'late_minutes' => 15, 'cost_pct' => 45, 'absent_days' => 30, 'cash_short' => 5000],
        'ramadan' => ['on' => false, 'iftar' => '18:00', 'slots' => ['17:00', '17:30', '18:00']],
        'shifts' => [['name' => 'সকাল', 'from' => '08:00', 'to' => '16:00'], ['name' => 'বিকাল', 'from' => '16:00', 'to' => '24:00']],
        'checks' => ['fridges' => ['ডিপ ফ্রিজ', 'নরমাল ফ্রিজ'], 'cold' => [-18, 5], 'tasks' => ['রান্নাঘরের মেঝে ধোয়া', 'চুলা ও হুড পরিষ্কার', 'কাটিং বোর্ড জীবাণুমুক্ত', 'ফ্রিজ মোছা', 'ডাস্টবিন খালি', 'টয়লেট পরিষ্কার']],
        'costs' => ['ভাড়া', 'গ্যাস', 'বিদ্যুৎ', 'পানি', 'মেরামত', 'যাতায়াত', 'মার্কেটিং', 'অন্যান্য'],
        'texts' => [],
        'referred_by' => null, 'coupons' => [],
    ];

    /** Rules that change outside this product. A super admin edits them in the admin of geckox.net. */
    public const RULES = [
        'support_whatsapp' => null,
        'vat_restaurant' => 5,
        'vat_catering' => 15,
        'referral_percent' => 10,
        'warn_days' => 7,
        'help_video' => null,
    ];

    public const TEXTS = [
        'bill' => '{shop}: আপনার বিল {no}, মোট {total}। বিল দেখুন: {link}',
        'due' => '{shop}: {name}, আপনার কাছে {amount} বাকি আছে। সময়মতো দিলে উপকার হয়। {phone}',
        'booking' => '{shop}: {name}, {when} সময়ে {guests} জনের টেবিল রাখা হলো। দেরি হলে জানাবেন। {phone}',
        'event' => '{shop}: {name}, {when} তারিখের অনুষ্ঠানের অর্ডার নেওয়া হয়েছে। মোট {total}, বাকি {amount}। {phone}',
        'offer' => '{shop}: {name}, {offer} অর্ডার করুন: {link}',
        'ready' => '{shop}: আপনার অর্ডার {no} রেডি। {phone}',
        'track' => '{shop}: আপনার অর্ডার {no} নেওয়া হয়েছে। কী অবস্থা দেখুন: {link}',
        'birthday' => '{shop}: {name}, জন্মদিনের শুভেচ্ছা। আজ আপনার জন্য {offer} ছাড়। {phone}',
    ];

    /** @return array<string, mixed> */
    public static function settings(): array
    {
        $all = self::SETTINGS;
        $all['vat']['rate'] = (float) Platform::rule('vat_restaurant');
        $all['vat']['catering'] = (float) Platform::rule('vat_catering');

        return $all;
    }
}
