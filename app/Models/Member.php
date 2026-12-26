<?php

namespace App\Models;

use App\Models\Concerns\BelongsToShop;
use App\Models\Concerns\Synced;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A person who works in the restaurant. The owner comes with the account of geckox.net, everybody else with a PIN on a known device. */
class Member extends Model
{
    use BelongsToShop, Synced;

    public const ROLES = ['owner', 'manager', 'cashier', 'waiter', 'cook', 'buyer', 'rider'];

    /** What the owner can allow or take away, and who has it from the start. */
    public const RIGHTS = [
        'cost' => ['owner'],                                            // recipes, what a dish costs, profit
        'menu' => ['owner', 'manager'],
        'bill' => ['owner', 'manager', 'cashier'],                      // taking money and closing bills
        'void' => ['owner', 'manager'],                                 // cancelling what the kitchen has, giving money back; also the PIN that allows it to others
        'stock' => ['owner', 'manager', 'buyer'],                       // purchases, waste, counting
        'money' => ['owner', 'manager'],                                // costs, suppliers, accounts, wages
        'reports' => ['owner', 'manager'],
        'platforms' => ['owner', 'manager'],
    ];

    protected $guarded = ['id', 'shop_id'];

    protected $hidden = ['pin'];

    protected $casts = ['is_active' => 'boolean', 'pin_locked_until' => 'datetime', 'rights' => 'array', 'pay' => 'array', 'prefs' => 'array'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function hasRole(string ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    public function can(string $right): bool
    {
        return $this->role === 'owner' || ($this->rights[$right] ?? in_array($this->role, self::RIGHTS[$right], true));
    }

    /** The highest discount in percent this person gives without asking. */
    public function discountLimit(): float
    {
        return $this->role === 'owner' ? 100 : (float) ($this->rights['discount'] ?? ($this->role === 'manager' ? 20 : 5));
    }
}
