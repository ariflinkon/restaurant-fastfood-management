# Connection with geckox.net

Accounts, packages, payment and subscriptions stay on geckox.net. The contract is in `docs/online-tools.md` of GeckoX-Business-Hub. Both sides share `RESTO_TOOL_SECRET` (64 characters) in their `.env`; without it no owner can sign in.

- **Sign in**: `/login` sends the owner to geckox.net, which comes back to `/sso` with a ticket that works once. Staff and further devices join with a code from **Staff, Devices**, then use a PIN.
- **Package**: `App\Services\Hub` asks geckox.net for the subscription and keeps the answer for a while. geckox.net calls `access-changed` when something was bought. After the term the shop can read and export, not take new orders; a shift that is open may still be finished.
- **Signed calls**: everything in `routes/hub.php` arrives under `/site/…` with `X-GX-Timestamp` and `X-GX-Signature`. A wrong or old signature gets a refusal.
- **Admin**: the pages of the product in the admin panel of geckox.net (Branding, Settings, Channels, Customers) read and write through those calls. Nothing of them is kept on geckox.net.
- **Referral**: the coupons for both sides are made by geckox.net, at the percentage of the Settings page.
- **Sending by itself** (WhatsApp, SMS, e-mail) goes through geckox.net and is off, and hidden from shops, until the admin switches it on under Channels.
- Customers buy a subscription, so nothing in the app says "license".
