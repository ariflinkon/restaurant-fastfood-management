# Restaurant & Fast Food (`geckox-resto`)

Software for restaurants, fast food, cafes, biryani houses, rice hotels, food carts and cloud kitchens in Bangladesh: orders, tables, kitchen, bills, recipes and food cost, shopping and stock, delivery platforms, own online orders, dues, parties, staff and real daily profit. It runs in the browser at `/resto` on geckox.net and as an Android app, also without internet. The list of what it does is in [FEATURES.md](FEATURES.md).

| Folder | What is there |
| --- | --- |
| `app/`, `routes/`, `database/` | The server: Laravel 13, PHP 8.3, MySQL or MariaDB |
| `ui/` | The app for browser and Android: React, Vite, Capacitor. Colours, letters and sizes are in `ui/src/tokens.css` |
| `public/build`, `public/fonts` | The built app. The server has no Node, so it is kept here. Never edit it by hand |
| `deploy/` | First set-up and every later update of the live server |

## Working on it

```sh
composer install && cp .env.example .env && php artisan key:generate   # set DB_CONNECTION=sqlite for a quick start
php artisan migrate && php artisan serve
cd ui && npm ci && npm run build      # after every change in ui/src, and commit public/build and public/fonts
```

Checks: `php artisan test`, `vendor/bin/pint --test`, and in `ui/` `npm test`. GitHub runs them on every push, the server part on MySQL as well.

## Rules that must stay

- One writing goes through one act (`POST /api/acts`), with a UUID made on the device. The same act sent twice counts once.
- What went to the kitchen is never removed silently: a reason, a PIN and a ticket for the kitchen.
- A closed bill never changes. `bills`, `entries` and the other ledgers are append-only, by database triggers too. Bill numbers have no gaps and carry the letters of the device.
- Recipes, costs and profit leave the server only for people who may see them (`app/Services/Feed.php`).
- Every table of a shop has `shop_id`, and every model of it uses `BelongsToShop`.
- Money is whole paisa.

More: [connection with GeckoX](docs/hub.md), [live server](docs/deploy-bn.md), [Android app](docs/app-bn.md).
