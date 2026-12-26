<?php

namespace App\Support;

use App\Exceptions\Refused;
use Illuminate\Support\Facades\Validator;

/** Reads what a device sent. */
class In
{
    /** @param array<string, mixed> $data @param array<string, mixed> $rules @return array<string, mixed> every named key is there, null when it was not sent */
    public static function read(array $data, array $rules): array
    {
        $good = Validator::validate($data, $rules);
        foreach (array_keys($rules) as $key) {
            if (! str_contains($key, '.')) {
                $good[$key] ??= null;
            }
        }

        return $good;
    }

    /** Money that changes hands: [{account, amount}]. @return array<string, string> */
    public static function payments(string $key = 'payments'): array
    {
        return [$key => 'nullable|array|max:6', "$key.*.account" => 'required|in:'.implode(',', Defaults::ACCOUNTS), "$key.*.amount" => 'required|integer|min:1|max:10000000000'];
    }

    /** @param list<array{account: string, amount: int}>|null $payments */
    public static function sum(?array $payments): int
    {
        return (int) array_sum(array_column($payments ?? [], 'amount'));
    }

    public static function phone(?string $text): ?string
    {
        if (blank($text)) {
            return null;
        }

        return Phone::clean($text) ?? throw new Refused('PHONE', 'মোবাইল নম্বর ১১ সংখ্যার হবে, ০১ দিয়ে শুরু।', 'The mobile number has 11 digits and begins with 01.');
    }
}
