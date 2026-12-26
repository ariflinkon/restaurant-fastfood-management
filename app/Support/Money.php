<?php

namespace App\Support;

use DateTimeInterface;

/** Numbers as people here write them. Texts that leave the server are in Bangla. */
class Money
{
    public static function digits(string $text): string
    {
        return strtr($text, ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯']);
    }

    /** ১,২৩,৪৫৬ টাকা */
    public static function taka(int $paisa): string
    {
        $minus = $paisa < 0 ? '-' : '';
        $paisa = abs($paisa);
        $whole = (string) intdiv($paisa, 100);
        $last = substr($whole, -3);
        $front = substr($whole, 0, -3);
        $whole = $front === '' ? $last : preg_replace('/\B(?=(\d{2})+$)/', ',', $front).','.$last;

        return self::digits($minus.$whole.($paisa % 100 ? '.'.str_pad((string) ($paisa % 100), 2, '0', STR_PAD_LEFT) : '')).' টাকা';
    }

    public static function day(DateTimeInterface $day): string
    {
        return self::digits($day->format('j')).' '.['জানুয়ারি', 'ফেব্রুয়ারি', 'মার্চ', 'এপ্রিল', 'মে', 'জুন', 'জুলাই', 'আগস্ট', 'সেপ্টেম্বর', 'অক্টোবর', 'নভেম্বর', 'ডিসেম্বর'][(int) $day->format('n') - 1].' '.self::digits($day->format('Y'));
    }
}
