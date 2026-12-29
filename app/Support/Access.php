<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hak akses checklist (Peran & Hak Akses, keputusan Ko Handy 27 Nov 2026).
 *
 * Kunci akses: "{halaman}.{aksi}" dari config/access.php (mis. "penjualan.so.approve"). Disimpan sebagai permission Spatie
 * berawalan "akses:" pada PERAN. Per USER: tambah / cabut lewat tabel user_access_overrides (allowed = 1 tambah, 0 cabut).
 * Owner & Super Admin selalu penuh (tidak bisa dikurangi). Hanya mereka yang boleh mengatur peran & export/import.
 */
class Access
{
    public const PREFIX = 'akses:';

    /** @var array<int, array<string, bool>> */
    private static array $cache = [];

    private static ?array $routeIndex = null;

    private static ?bool $hasOverridesTable = null;

    // ------------------------------------------------------------------ katalog

    /** @return array<string, array> [section => [label, icon, pages => [pageKey => page]]] */
    public static function sections(): array
    {
        return config('access.sections', []);
    }

    /** @return array<string, array> [pageKey => page + section] */
    public static function pages(): array
    {
        $pages = [];
        foreach (self::sections() as $sectionKey => $section) {
            foreach ($section['pages'] as $pageKey => $page) {
                $pages[$pageKey] = $page + ['section' => $sectionKey];
            }
        }

        return $pages;
    }

    /** @return array<int, string> semua kunci akses "{halaman}.{aksi}" */
    public static function allKeys(): array
    {
        $keys = [];
        foreach (self::pages() as $pageKey => $page) {
            foreach (array_keys($page['actions']) as $action) {
                $keys[] = "{$pageKey}.{$action}";
            }
        }

        return $keys;
    }

    public static function label(string $key): string
    {
        [$pageKey, $action] = self::split($key);
        $page = self::pages()[$pageKey] ?? null;

        return $page ? $page['label'] . ': ' . ($page['actions'][$action][0] ?? $action) : $key;
    }

    /** @return array{0: string, 1: string} */
    public static function split(string $key): array
    {
        $pos = strrpos($key, '.');

        return [substr($key, 0, $pos), substr($key, $pos + 1)];
    }

    /** Kunci akses yang dibutuhkan route ini (null = route tidak diatur checklist). "export" = khusus Owner/Super Admin. */
    public static function keyForRoute(?string $routeName): ?string
    {
        if (! $routeName) {
            return null;
        }
        self::$routeIndex ??= self::buildRouteIndex();
        $lastSegment = substr($routeName, strrpos($routeName, '.') !== false ? strrpos($routeName, '.') + 1 : 0);
        if (str_starts_with($lastSegment, 'import')) {
            return 'import';
        }
        if (in_array($lastSegment, config('access.export_route_suffixes', []), true) || str_starts_with($lastSegment, 'export')) {
            return 'export';
        }
        if (isset(config('access.route_overrides', [])[$routeName])) {
            return config('access.route_overrides')[$routeName];
        }
        foreach (config('access.shared_prefixes', []) as $shared) {
            if (str_starts_with($routeName, $shared . '.')) {
                return null;
            }
        }
        if (isset(self::$routeIndex['exact'][$routeName])) {
            return self::$routeIndex['exact'][$routeName];
        }
        // Akhiran route yang tidak terdaftar di halaman → ikut "Lihat" halaman (endpoint bantu: search, detail JSON, dll.)
        foreach (self::$routeIndex['prefixes'] as $prefix => $pageKeyOrKey) {
            if (str_starts_with($routeName, $prefix . '.')) {
                return $pageKeyOrKey;
            }
        }

        return null;
    }

    /** Halaman pemilik route menurut awalan route (mis. penjualan.laporan.excel -> penjualan.laporan); null bila tidak ada. */
    public static function pageForRoute(?string $routeName): ?string
    {
        if (! $routeName) {
            return null;
        }
        self::$routeIndex ??= self::buildRouteIndex();
        foreach (self::$routeIndex['prefixes'] as $prefix => $key) {
            if (str_starts_with($routeName, $prefix . '.')) {
                $page = self::split($key)[0];

                return $page === 'data.transfer' ? null : $page;
            }
        }

        return null;
    }

    private static function buildRouteIndex(): array
    {
        $exact = [];
        $prefixes = [];
        foreach (self::pages() as $pageKey => $page) {
            foreach ($page['actions'] as $action => $def) {
                foreach ($def[1] ?? [] as $suffix) {
                    $exact[$page['prefix'] . '.' . $suffix] = "{$pageKey}.{$action}";
                }
            }
            foreach ($page['export_suffixes'] ?? [] as $suffix) {
                $exact[$page['prefix'] . '.' . $suffix] = 'export';
            }
            $prefixes[$page['prefix']] = "{$pageKey}.view";
            foreach ($page['extra_prefixes'] ?? [] as $prefix => $action) {
                if ($action === null) {
                    // akhiran route sama dengan halaman utama (mis. master.driver.create → master.kendaraan.create)
                    foreach ($page['actions'] as $a => $def) {
                        foreach ($def[1] ?? [] as $suffix) {
                            $exact[$prefix . '.' . $suffix] = "{$pageKey}.{$a}";
                        }
                    }
                    $prefixes[$prefix] = "{$pageKey}.view";
                } else {
                    $prefixes[$prefix] = "{$pageKey}.{$action}";
                }
            }
        }
        // Awalan terpanjang dicocokkan lebih dulu
        uksort($prefixes, fn ($a, $b) => strlen($b) <=> strlen($a));

        return ['exact' => $exact, 'prefixes' => $prefixes];
    }

    // ------------------------------------------------------------------ cek akses

    public static function isSuper(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(config('access.super_roles', ['Owner', 'Super Admin']));
    }

    /**
     * Export Excel/CSV: Owner / Super Admin, atau peran dengan centang "Export / Import Excel > Export"
     * (keputusan Ko Handy 16 Des 2026; sebelumnya khusus Owner / Super Admin).
     */
    public static function canExport(?User $user = null): bool
    {
        $user ??= Auth::user();

        return self::isSuper($user) || ($user && ! self::unmanaged($user) && (self::grantedKeys($user)['data.transfer.export'] ?? false));
    }

    /** Import Excel/CSV data master: Owner / Super Admin, atau peran dengan centang "Export / Import Excel > Import". */
    public static function canImport(?User $user = null): bool
    {
        $user ??= Auth::user();

        return self::isSuper($user) || ($user && ! self::unmanaged($user) && (self::grantedKeys($user)['data.transfer.import'] ?? false));
    }

    /** Boleh salah satu (export atau import). */
    public static function canExportImport(?User $user = null): bool
    {
        return self::canExport($user) || self::canImport($user);
    }

    /**
     * Voucher Penerimaan Kas/Bank (penerimaan & titip dana customer): wajib centang "Cetak Voucher Penerimaan";
     * pencatat (mis. kasir) mencetak miliknya, Finance Manager / Owner / Super Admin semua (keputusan Ko Handy 27 Nov 2026).
     */
    public static function canPrintReceiptVoucher(?User $user, $createdBy): bool
    {
        if (! $user || ! self::allows('penjualan.receipts.voucher', $user)) {
            return false;
        }
        if (self::isSuper($user) || $user->hasRole(config('access.receipt_voucher_all_roles', []))) {
            return true;
        }

        return $createdBy !== null && (int) $createdBy === (int) $user->getKey();
    }

    /** Boleh mengatur peran & hak akses: hanya Owner / Super Admin. */
    public static function canManageRoles(?User $user = null): bool
    {
        return self::isSuper($user ?? Auth::user());
    }

    public static function allows(string $key, ?User $user = null): bool
    {
        $user ??= Auth::user();
        if (! $user) {
            return false;
        }
        if ($key === 'export') {
            return self::canExport($user);
        }
        if ($key === 'import') {
            return self::canImport($user);
        }
        if (self::isSuper($user) || self::unmanaged($user)) {
            return true;   // user tanpa peran: tombol tidak disembunyikan checklist, aturan lama di halaman yang menentukan
        }

        return self::grantedKeys($user)[$key] ?? false;
    }

    /** Boleh membuka route bernama ini (true bila route tidak diatur checklist). */
    public static function allowsRoute(string $routeName, ?User $user = null): bool
    {
        $key = self::keyForRoute($routeName);

        return $key === null || self::allows($key, $user);
    }

    /** @return array<int, string> kunci akses yang diwakili izin teknis lama ini (+ Lihat halamannya) */
    public static function keysForLegacyPermissions(array $permissions): array
    {
        if ($permissions === []) {
            return [];
        }
        $have = array_flip($permissions);
        $keys = [];
        foreach (self::pages() as $pageKey => $page) {
            foreach ($page['actions'] as $action => $def) {
                foreach ($def[2] ?? [] as $perm) {
                    if (isset($have[$perm])) {
                        $keys[] = "{$pageKey}.{$action}";
                        $keys[] = "{$pageKey}.view";
                        break;
                    }
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Centang di Peran & Hak Akses untuk route yang sedang dibuka. Dipakai pemeriksaan lama berbasis peran/izin teknis
     * di controller supaya centang Owner benar-benar berlaku (Fadhlan/Sales Manager tidak bisa Sesi Opname Baru, 21 Des 2026).
     */
    public static function grantsCurrentRoute(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        $key = self::keyForRoute(request()->route()?->getName());

        return $key !== null && self::explicitlyGranted($user, $key);
    }

    /** User tanpa peran dan tanpa akses khusus: tidak diatur checklist (aturan lama per halaman berlaku). */
    public static function unmanaged(User $user): bool
    {
        return $user->roles->isEmpty() && self::overrides($user) === [];
    }

    /**
     * Centang yang SENGAJA diberikan: ada di checklist tersimpan salah satu peran user (bukan akses bawaan) atau ditambahkan
     * sebagai akses khusus user, dan tidak dicabut. Dipakai modul yang dulu hanya mengenal nama peran, agar centang = benar-benar bisa.
     */
    public static function explicitlyGranted(User $user, string $key): bool
    {
        if (! self::allows($key, $user)) {
            return false;
        }
        if ((self::overrides($user)[$key] ?? null) === true) {
            return true;
        }

        return $user->loadMissing('roles.permissions')->roles->contains(function ($role) use ($key) {
            $names = $role->permissions->pluck('name');

            return $names->contains(self::CONFIGURED) && $names->contains(self::PREFIX . $key);
        });
    }

    /** Punya salah satu centang (Lihat atau aksi apa pun) pada halaman ini. */
    public static function allowsAnyOnPage(string $pageKey, ?User $user = null): bool
    {
        foreach (array_keys(self::pages()[$pageKey]['actions'] ?? []) as $action) {
            if (self::allows("{$pageKey}.{$action}", $user)) {
                return true;
            }
        }

        return false;
    }

    /** Boleh salah satu halaman (untuk judul kelompok menu). */
    public static function allowsAny(array $keys, ?User $user = null): bool
    {
        foreach ($keys as $key) {
            if (self::allows($key, $user)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, bool> kunci yang dimiliki user = kunci peran ± override user */
    public static function grantedKeys(User $user): array
    {
        if (isset(self::$cache[$user->getKey()])) {
            return self::$cache[$user->getKey()];
        }

        $keys = array_fill_keys(self::roleKeysForUser($user), true);
        // Izin teknis yang diberikan langsung ke user (bukan lewat peran) ikut menjadi akses
        foreach (self::keysForLegacyPermissions($user->getDirectPermissions()->pluck('name')->all()) as $key) {
            $keys[$key] = true;
        }
        $overrides = self::overrides($user);
        foreach ($overrides as $key => $allowed) {
            if ($allowed) {
                $keys[$key] = true;
            } else {
                unset($keys[$key]);
            }
        }

        // Penyetuju khusus harga / tempo pasti boleh menyetujui: tanpa ini tombolnya tidak muncul bila hanya centang khusus
        // yang diberikan (Lima5C, 29 Des 2026). Pencabutan khusus user tetap dihormati.
        if (isset($keys['penjualan.quotations.approve-below-floor']) && ($overrides['penjualan.quotations.approve'] ?? null) !== false) {
            $keys['penjualan.quotations.approve'] = true;
        }

        // Pusat Laporan hanya daftar laporan: siapa pun yang boleh membuka salah satu laporannya boleh membuka daftarnya
        // (isinya tetap disaring per laporan). Dulu laporan yang dicentang tidak bisa dijangkau bila "Pusat Laporan > Lihat"
        // tidak ikut dicentang (Admin Inventory V2 2, 15 Des 2026). Pencabutan khusus user tetap dihormati.
        if (! isset($keys['laporan.pusat.view']) && ($overrides['laporan.pusat.view'] ?? null) !== false) {
            foreach (\App\Http\Controllers\Laporan\ReportCenterController::REPORTS as [$route]) {
                $key = self::keyForRoute($route);
                if ($key !== null && $key !== 'laporan.pusat.view' && isset($keys[$key])) {
                    $keys['laporan.pusat.view'] = true;
                    break;
                }
            }
        }

        return self::$cache[$user->getKey()] = $keys;
    }

    /** Penanda peran sudah punya checklist tersimpan (peran tanpa penanda memakai akses bawaan AccessDefaults). */
    public const CONFIGURED = 'akses:__diatur';

    /** @var array<int, array<int, string>> */
    private static array $defaultsCache = [];

    /** @return array<int, string> */
    public static function roleKeysForUser(User $user): array
    {
        $keys = [];
        foreach ($user->loadMissing('roles.permissions')->roles as $role) {
            $names = $role->permissions->pluck('name');
            if ($names->contains(self::CONFIGURED)) {
                foreach ($names as $name) {
                    if (str_starts_with($name, self::PREFIX) && $name !== self::CONFIGURED) {
                        $keys[] = substr($name, strlen(self::PREFIX));
                    }
                }
            } else {
                array_push($keys, ...(self::$defaultsCache[$role->id] ??= AccessDefaults::keysFor($role)));
            }
        }

        return array_values(array_unique($keys));
    }

    /** @return array<string, bool> [kunci => true tambah / false cabut] */
    public static function overrides(User $user): array
    {
        self::$hasOverridesTable ??= Schema::hasTable('user_access_overrides');
        if (! self::$hasOverridesTable) {
            return [];
        }

        return DB::table('user_access_overrides')->where('user_id', $user->getKey())
            ->pluck('allowed', 'access_key')->map(fn ($v) => (bool) $v)->all();
    }

    public static function flush(): void
    {
        self::$cache = [];
        self::$defaultsCache = [];
        self::$hasOverridesTable = null;
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** Izin teknis lama (Spatie) yang mewakili kunci akses ini; dipakai Gate::before agar Policy lama ikut lolos. */
    public static function legacyPermissionsFor(string $key): array
    {
        [$pageKey, $action] = self::split($key);

        return self::pages()[$pageKey]['actions'][$action][2] ?? [];
    }
}
