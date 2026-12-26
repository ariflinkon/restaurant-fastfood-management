<?php

return [
    // The product code in the shop and on the licence server. Never shown to customers.
    'code' => 'geckox-resto',

    // The website that keeps accounts, sign-in (Google, Facebook, e-mail) and packages. See docs/hub.md.
    'hub' => [
        'url' => env('HUB_URL', 'https://geckox.net'),
        'secret' => env('RESTO_TOOL_SECRET'),
        'fresh_minutes' => 15,
    ],

    // The name and colours until a super admin saves others on the Branding page. The same values are in ui/src/tokens.css.
    'brand' => ['name' => 'রেস্টুরেন্ট ও ফাস্টফুড', 'name_en' => 'Restaurant & Fast Food', 'colours' => ['main' => '#C62A1B', 'accent' => '#F2B01E', 'deep' => '#241614', 'ground' => '#F5F5F5', 'ink' => '#241614']],

    'plans' => ['mobile', 'web', 'both'],

    // The phone app. The id is also the address the browser goes back to after signing in; it is the same in ui/capacitor.config.ts and can never change once the app is in a store.
    'app' => ['id' => 'net.geckox.resto'],
];
