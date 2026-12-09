<?php

namespace App\Support;

use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;

/**
 * Jam kerja sistem. Di luar jam kerja peran, user tidak bisa membuka sistem kecuali peran itu diberi lembur
 * (tanggal hari ini, sampai jam tertentu). Hari libur tertutup penuh, termasuk lembur.
 * Owner / Super Admin tidak pernah dibatasi agar selalu bisa membuka atau mengubah pengaturan ini.
 */
class WorkHours
{
    public const CACHE_KEY = 'work_schedules.v1';

    public const DAY_NAMES = [1 => 'Senin', 2 => 'Selasa', 3 => 'Rabu', 4 => 'Kamis', 5 => 'Jumat', 6 => 'Sabtu', 7 => 'Minggu'];

    /** @return array<int, array{open: bool, start: string, end: string}> */
    public static function defaultDays(): array
    {
        $days = [];
        foreach (array_keys(self::DAY_NAMES) as $d) {
            $days[$d] = ['open' => $d <= 6, 'start' => '08:00', 'end' => $d === 6 ? '13:00' : '17:00'];
        }

        return $days;
    }

    /** @return array{global: array, roles: array<int, array>} */
    public static function config(): array
    {
        return Cache::remember(self::CACHE_KEY, 60, function () {
            $rows = WorkSchedule::query()->get();
            $global = $rows->firstWhere('role_id', null);

            return [
                'global' => [
                    'enabled' => (bool) $global?->enabled,
                    'days' => self::normalizeDays($global?->days),
                ],
                'roles' => $rows->whereNotNull('role_id')->mapWithKeys(fn (WorkSchedule $r) => [$r->role_id => [
                    'use_custom' => $r->use_custom,
                    'days' => self::normalizeDays($r->days),
                    'overtime_date' => $r->overtime_date?->toDateString(),
                    'overtime_until' => $r->overtime_until ? substr($r->overtime_until, 0, 5) : null,
                    'overtime_note' => $r->overtime_note,
                ]])->all(),
            ];
        });
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    public static function normalizeDays(?array $days): array
    {
        $out = self::defaultDays();
        foreach ($out as $d => $def) {
            $in = $days[$d] ?? $days[(string) $d] ?? null;
            if (is_array($in)) {
                $out[$d] = [
                    'open' => (bool) ($in['open'] ?? false),
                    'start' => self::hm($in['start'] ?? $def['start']),
                    'end' => self::hm($in['end'] ?? $def['end']),
                ];
            }
        }

        return $out;
    }

    private static function hm(string $v): string
    {
        return substr($v, 0, 5);
    }

    /** Jadwal & lembur efektif untuk satu peran. */
    public static function scheduleForRole(?int $roleId): array
    {
        $cfg = self::config();
        $role = $roleId !== null ? ($cfg['roles'][$roleId] ?? null) : null;

        return [
            'days' => $role && $role['use_custom'] ? $role['days'] : $cfg['global']['days'],
            'overtime_date' => $role['overtime_date'] ?? null,
            'overtime_until' => $role['overtime_until'] ?? null,
        ];
    }

    /** Batas jam buka peran pada waktu $now: null bila tertutup. */
    public static function closingTimeForRole(?int $roleId, CarbonInterface $now): ?string
    {
        $s = self::scheduleForRole($roleId);
        $day = $s['days'][$now->isoWeekday()];
        if (! $day['open']) {
            return null;
        }
        $hm = $now->format('H:i');
        $end = $day['end'];
        if ($s['overtime_date'] === $now->toDateString() && $s['overtime_until'] && $s['overtime_until'] > $end) {
            $end = $s['overtime_until'];
        }

        return $hm >= $day['start'] && $hm < $end ? $end : null;
    }

    /**
     * Null bila user boleh membuka sistem sekarang; selain itu pesan penolakan (sebab + solusi).
     */
    public static function denialFor(?User $user, ?CarbonInterface $now = null): ?string
    {
        if (! $user || ! self::config()['global']['enabled'] || Access::isSuper($user)) {
            return null;
        }
        $now ??= now();
        $roleIds = $user->roles()->pluck('roles.id')->all() ?: [null];
        foreach ($roleIds as $roleId) {
            if (self::closingTimeForRole($roleId, $now) !== null) {
                return null;
            }
        }

        $dayName = self::DAY_NAMES[$now->isoWeekday()];
        $today = self::scheduleForRole($roleIds[0])['days'][$now->isoWeekday()];
        $when = $today['open'] ? "jam kerja {$dayName} {$today['start']}–{$today['end']}" : "hari {$dayName} libur";

        return "Sistem tertutup di luar jam kerja ({$when}, sekarang {$now->format('H:i')}). "
            . 'Solusi: minta Owner / Super Admin memberi lembur untuk peran Anda di Pengaturan → Peran & Hak Akses, atau ubah jam kerja di Pengaturan → Jam Kerja Sistem.';
    }
}
