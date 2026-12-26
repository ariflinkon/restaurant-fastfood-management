<?php

namespace App\Models\Concerns;

use App\Support\Tenant;
use Illuminate\Support\Str;

/** A row that devices keep a copy of. Every change carries the number of the change of its shop, so a device asks only for what is newer. */
trait Synced
{
    protected static function bootSynced(): void
    {
        static::creating(function ($model): void {
            $model->uuid ??= (string) Str::uuid();
            $model->rev = Tenant::rev();
        });
        static::updating(function ($model): void {
            $model->rev = Tenant::rev();
        });
    }

    public static function byUuid(?string $uuid): ?static
    {
        return $uuid === null ? null : static::where('uuid', $uuid)->first();
    }

    public static function need(?string $uuid): static
    {
        return static::where('uuid', (string) $uuid)->firstOrFail();
    }
}
