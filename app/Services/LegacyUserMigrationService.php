<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

/**
 * Migrasi akun pengguna dari database V1 (*_users + *_levels) ke tabel users V2 beserta peran Spatie.
 * Menulis password hash langsung lewat Query Builder agar tidak di-double-hash oleh cast 'hashed' Eloquent.
 * Hash 53 karakter tanpa prefiks (format lama V1) dilengkapi prefiks bcrypt `$2y$10$`.
 */
class LegacyUserMigrationService
{
    private const LEVEL_ROLE_MAP = [
        'hassee' => 'Super Admin',
        'owner' => 'Owner',
        'admin toko - keuangan' => 'Admin Keuangan',
        'admin toko - keuangan/surat jalan' => 'Admin Keuangan',
        'admin cabang - keuangan' => 'Admin Keuangan',
        'admin cabang - keuangan/surat jalan' => 'Admin Keuangan',
        'admin finance' => 'Admin Keuangan',
        'sales' => 'Sales',
        'cashier' => 'Kasir',
        'manajer' => 'Sales Manager',
        'admin toko - inventory' => 'Admin Inventory',
        'admin cabang - inventory' => 'Admin Inventory',
        'admin gudang' => 'Warehouse Staff',
        'staff gudang/toko' => 'Warehouse Staff',
        'staff gudang/cabang' => 'Warehouse Staff',
        'admin inventory' => 'Admin Inventory',
        'manajer operasional' => 'Inventory Manager',
        'accounting' => 'Accounting',
        'accounting utama' => 'Accounting',
        'accounting cabang' => 'Accounting',
        'admin online & cabang' => 'Admin',
        'inventory manager' => 'Inventory Manager',
        'finance manager' => 'Finance Manager',
        'sales manager' => 'Sales Manager',
        'manajer fungsional' => 'Admin',
        'eksekutor gudang' => 'Warehouse Staff',
        'purchasing & cabang' => 'Purchasing',
    ];

    public function __construct(private readonly LegacyV1TargetResolver $targets)
    {
    }

    /**
     * @return array{total: int, created: int, updated: int, active: int, inactive: int, synthetic_email: int, role_mapped: int, unmapped_levels: array<string, int>, bcrypt_prefixed: int, raw_hash: int}
     */
    public function import(string $source, bool $execute): array
    {
        $usersTable = LegacyV1MigrationService::table($source, 'users');
        $levelsTable = LegacyV1MigrationService::table($source, 'levels');
        $rows = DB::select("SELECT u.*, l.level_name FROM {$usersTable} u LEFT JOIN {$levelsTable} l ON l.id = u.level_id ORDER BY u.id");

        $storeCabangs = $execute ? $this->targets->storeCabangs($source) : [];
        $placeWarehouses = $execute ? $this->targets->placeWarehouses($source) : [];
        $defaultCabangId = $storeCabangs ? (int) reset($storeCabangs) : null;

        $stats = [
            'total' => count($rows),
            'created' => 0,
            'updated' => 0,
            'active' => 0,
            'inactive' => 0,
            'synthetic_email' => 0,
            'role_mapped' => 0,
            'unmapped_levels' => [],
            'bcrypt_prefixed' => 0,
            'raw_hash' => 0,
        ];

        $usedEmails = [];
        foreach (DB::table('users')->get(['id', 'username', 'email']) as $u) {
            $usedEmails[strtolower((string) $u->email)] = strtolower((string) $u->username);
        }

        foreach ($rows as $row) {
            $username = trim((string) $row->username);
            if ($username === '') {
                $username = 'user_v1_' . (int) $row->id;
            }
            $usernameKey = strtolower($username);
            $isActive = strtolower(trim((string) $row->status)) === 'aktif';
            $stats[$isActive ? 'active' : 'inactive']++;

            $rawEmail = strtolower(trim((string) ($row->email ?? '')));
            $validEmail = $rawEmail !== '' && filter_var($rawEmail, FILTER_VALIDATE_EMAIL);
            $emailTakenByOther = $validEmail && isset($usedEmails[$rawEmail]) && $usedEmails[$rawEmail] !== $usernameKey;

            if ($validEmail && ! $emailTakenByOther) {
                $email = $rawEmail;
            } else {
                $slug = preg_replace('/[^a-z0-9._-]+/', '.', $usernameKey) ?: ('user.' . (int) $row->id);
                $email = trim($slug, '.') . '@nepelindo.local';
                $n = 1;
                while (isset($usedEmails[$email]) && $usedEmails[$email] !== $usernameKey) {
                    $n++;
                    $email = trim($slug, '.') . '.' . $n . '@nepelindo.local';
                }
                $stats['synthetic_email']++;
            }
            $usedEmails[$email] = $usernameKey;

            $rawPw = (string) ($row->password ?? '');
            if (str_starts_with($rawPw, '$2y$') || str_starts_with($rawPw, '$2a$') || str_starts_with($rawPw, '$argon2')) {
                $password = $rawPw;
                $stats['raw_hash']++;
            } elseif (strlen($rawPw) === 53 && preg_match('/^[.\/A-Za-z0-9]{53}$/', $rawPw)) {
                $password = '$2y$10$' . $rawPw;
                $stats['bcrypt_prefixed']++;
            } else {
                $password = $rawPw;
                $stats['raw_hash']++;
            }

            $firstName = mb_substr(trim((string) ($row->first_name ?: $username)), 0, 50);
            $lastName = trim((string) ($row->last_name ?? ''));
            $lastName = $lastName !== '' ? mb_substr($lastName, 0, 50) : null;
            $fullName = trim($firstName . ' ' . ($lastName ?? '')) ?: $username;
            $phone = trim((string) ($row->phone ?? ''));
            $phone = $phone !== '' ? mb_substr($phone, 0, 20) : null;
            $position = trim((string) ($row->position ?? ''));
            $position = $position !== '' ? mb_substr($position, 0, 50) : null;
            $kodeUser = trim((string) ($row->user_code ?? ''));
            $kodeUser = $kodeUser !== '' ? $kodeUser : sprintf('NPL-USR-%04d', (int) $row->id);

            $manageType = strtolower(trim((string) ($row->manage_type ?? '')));
            $manageId = (int) ($row->manage_id ?? 0);
            $cabangId = $defaultCabangId;
            $warehouseId = null;
            if ($manageType === 'store' && $manageId > 0) {
                $cabangId = $storeCabangs[$manageId] ?? $defaultCabangId;
                $warehouseId = $placeWarehouses['store#' . $manageId] ?? null;
            } elseif ($manageType === 'warehouse' && $manageId > 0) {
                $warehouseId = $placeWarehouses['warehouse#' . $manageId] ?? null;
            }

            $levelKey = strtolower(trim((string) ($row->level_name ?? '')));
            $roleName = self::LEVEL_ROLE_MAP[$levelKey] ?? null;
            if (! $roleName) {
                $stats['unmapped_levels'][$levelKey ?: '(empty)'] = ($stats['unmapped_levels'][$levelKey ?: '(empty)'] ?? 0) + 1;
            }

            $existing = DB::table('users')->whereRaw('LOWER(username) = ?', [$usernameKey])->first(['id']);
            $stats[$existing ? 'updated' : 'created']++;

            if (! $execute) {
                continue;
            }

            $payload = [
                'name' => $fullName,
                'email' => $email,
                'username' => $username,
                'telepon' => $phone,
                'password' => $password,
                'manage_type' => $manageType !== '' ? $manageType : 'all',
                'cabang_id' => $cabangId,
                'warehouse_id' => $warehouseId,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'status' => $isActive ? 1 : 0,
                'kode_user' => $kodeUser,
                'posisi' => $position,
                'updated_at' => now(),
            ];

            if ($existing) {
                DB::table('users')->where('id', $existing->id)->update($payload);
                $userId = (int) $existing->id;
            } else {
                $payload['created_at'] = now();
                $userId = (int) DB::table('users')->insertGetId($payload);
            }

            if ($roleName) {
                $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
                $user = User::find($userId);
                if ($user) {
                    $user->syncRoles([$role->name]);
                    $stats['role_mapped']++;
                }
            }
        }

        return $stats;
    }
}
