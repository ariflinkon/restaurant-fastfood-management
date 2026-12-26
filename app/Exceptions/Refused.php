<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Something the rules of the shop do not allow. The code is for the app, the texts are for people. */
class Refused extends RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(public readonly string $reason, public readonly string $bn, public readonly string $en, public readonly int $status = 422, public readonly array $details = [])
    {
        parent::__construct($en);
    }

    public function render(): JsonResponse
    {
        return response()->json(['error' => ['code' => $this->reason, 'bn' => $this->bn, 'en' => $this->en] + $this->details], $this->status);
    }

    public function report(): bool
    {
        return true;                                                // expected, so it does not go into the log
    }
}
