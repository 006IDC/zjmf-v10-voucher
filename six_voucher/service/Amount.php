<?php

namespace addon\six_voucher\service;

final class Amount
{
    public static function cents($value): int
    {
        if ((!is_string($value) && !is_int($value)) ||
            !preg_match('/^(-?)([0-9]{1,14})(?:\.([0-9]{1,2}))?$/D', (string) $value, $exact)) {
            throw new \InvalidArgumentException('金额须为最多两位小数的十进制数');
        }
        $minor = (int) $exact[2] * 100 + (int) str_pad($exact[3] ?? '', 2, '0');
        return $exact[1] === '-' ? -$minor : $minor;
    }

    public static function decimal(int $cents): string
    {
        $absolute = abs($cents);
        return ($cents < 0 ? '-' : '').intdiv($absolute, 100).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }
}
