<?php

use Illuminate\Support\Facades\Auth;

if (!function_exists('formatAmount')) {
    /**
     * Format amount dengan pemisah ribuan titik (.) dan desimal koma (,)
     * Format Indonesia: 1.234.567,89
     *
     * @param float|int|string|null $amount
     * @param int $decimals
     * @return string
     */
    function formatAmount($amount, int $decimals = 2): string
    {
        if ($amount === null) {
            return number_format(0, $decimals, ',', '.');
        }
        return number_format((float) $amount, $decimals, ',', '.');
    }
}

if (!function_exists('formatAmountNoDecimal')) {
    /**
     * Format amount tanpa desimal
     * Format: 1.234.567
     *
     * @param float|int|string|null $amount
     * @return string
     */
    function formatAmountNoDecimal($amount): string
    {
        if ($amount === null) {
            return number_format(0, 0, ',', '.');
        }
        return number_format((float) $amount, 0, ',', '.');
    }
}

if (!function_exists('formatCurrency')) {
    /**
     * Format amount dengan prefix Rp dan pemisah ribuan titik
     * Format: Rp 1.234.567,89
     *
     * @param float|int|string|null $amount
     * @param int $decimals
     * @return string
     */
    function formatCurrency($amount, int $decimals = 2): string
    {
        return 'Rp ' . formatAmount($amount, $decimals);
    }
}

if (!function_exists('formatCurrencyNoDecimal')) {
    /**
     * Format currency tanpa desimal
     * Format: Rp 1.234.567
     *
     * @param float|int|string|null $amount
     * @return string
     */
    function formatCurrencyNoDecimal($amount): string
    {
        return 'Rp ' . formatAmountNoDecimal($amount);
    }
}

if (!function_exists('formatNumber')) {
    /**
     * Format jumlah/hitungan bulat dengan pemisah ribuan titik
     * Format: 176.291
     *
     * @param float|int|string|null $value
     * @return string
     */
    function formatNumber($value): string
    {
        return number_format((float) ($value ?? 0), 0, ',', '.');
    }
}

if (!function_exists('userHasPermission')) {
    /**
     * Check if the authenticated user has a specific permission
     * Type-safe wrapper for Spatie Laravel Permission hasPermissionTo method
     *
     * @param string $permission
     * @return bool
     */
    function userHasPermission(string $permission): bool
    {
        /** @var \App\Models\User|null $user */
        $user = Auth::user();
        return $user && $user->hasPermissionTo($permission);
    }
}

if (!function_exists('formatShortCurrency')) {
    /**
     * Format nominal besar disingkat (Rp24,3 jt, Rp1,24 M, dst)
     *
     * @param float|int|string|null $amount
     * @param bool $withPrefix
     * @return string
     */
    function formatShortCurrency($amount, bool $withPrefix = true): string
    {
        if ($amount === null || (float)$amount == 0.0) {
            return $withPrefix ? 'Rp0' : '0';
        }

        $amount = (float) $amount;
        $isNegative = $amount < 0;
        $absAmount = abs($amount);

        if ($absAmount >= 1_000_000_000) {
            $val = round($absAmount / 1_000_000_000, 2);
            $formatted = number_format($val, $val == floor($val) ? 0 : ($val * 10 == floor($val * 10) ? 1 : 2), ',', '.') . ' M';
        } elseif ($absAmount >= 1_000_000) {
            $val = round($absAmount / 1_000_000, 1);
            $formatted = number_format($val, $val == floor($val) ? 0 : 1, ',', '.') . ' jt';
        } else {
            $formatted = number_format($absAmount, 0, ',', '.');
        }

        $sign = $isNegative ? '-' : '';
        $prefix = $withPrefix ? 'Rp' : '';

        return $sign . $prefix . $formatted;
    }
}


if (!function_exists('plainQty')) {
    /**
     * Angka qty tanpa nol desimal di belakang, untuk isian form & tampilan ringkas: 30.0000 → "30", 2.50 → "2.5", 30 → "30".
     * (rtrim(..., '0') langsung pada nilai tanpa titik desimal memotong 30 jadi 3.)
     */
    function plainQty($value): string
    {
        $s = (string) $value;
        if ($s === '' || $s === null) {
            return '';
        }

        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }
}
