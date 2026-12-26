<?php

namespace App\Http\Middleware;

use App\Exceptions\Refused;
use App\Services\Doors;
use App\Services\Hub;
use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Chooses the shop and the person of this request. Everything after it sees only that shop. */
class SignedIn
{
    public function __construct(private readonly Doors $doors, private readonly Hub $hub) {}

    public function handle(Request $request, Closure $next): Response
    {
        $login = $this->doors->find($request);
        if ($login === null) {
            throw new Refused('SIGNED_OUT', 'আবার ঢুকুন।', 'Please sign in again.', 401);
        }
        $request->attributes->set('login', $login);
        $request->attributes->set('device', $this->doors->here($request, $login));
        $this->hub->refresh(Tenant::shop());
        // For the list of customers in the admin of the shop.
        Tenant::shop()->active_at?->gt(now()->subHour()) || Tenant::shop()->forceFill(['active_at' => now()])->saveQuietly();
        if (Tenant::shop()->suspended_reason !== null && ! $request->isMethodSafe() && ! $request->routeIs('session.*')) {
            throw new Refused('SUSPENDED', 'এই অ্যাকাউন্টে নতুন এন্ট্রি বন্ধ রাখা হয়েছে। GeckoX সাপোর্টে যোগাযোগ করুন।', 'New entries are stopped for this account. Please contact GeckoX support.', 402);
        }
        if (! $request->isMethodSafe() && ! $request->routeIs('session.*') && ! Tenant::shop()->isRunning()) {
            throw new Refused('PACKAGE_ENDED', 'প্যাকেজের মেয়াদ শেষ। আগের সব তথ্য দেখা যাবে, নতুন এন্ট্রির জন্য নবায়ন করুন।', 'The package has ended. You can still see everything; renew to add new work.', 402);
        }

        // A package can be for the phone app only, or for the browser only. Reading and saving a copy is always possible.
        $app = $request->header('X-Resto-App') === '1';
        if (! $request->isMethodSafe() && ! $request->routeIs('session.*') && ! Tenant::shop()->runsOn($app ? 'android' : 'web')) {
            throw new Refused('PLATFORM', $app ? 'আপনার প্যাকেজ শুধু কম্পিউটার বা ব্রাউজারের জন্য। মোবাইল অ্যাপে লিখতে প্যাকেজ বদলান।' : 'আপনার প্যাকেজ শুধু মোবাইল অ্যাপের জন্য। কম্পিউটারে লিখতে প্যাকেজ বদলান।', $app ? 'Your package is for the browser. Change it to write in the phone app.' : 'Your package is for the phone app. Change it to write in the browser.', 402);
        }

        return $next($request);
    }

    public function terminate(): void
    {
        Tenant::use(null);
    }
}
