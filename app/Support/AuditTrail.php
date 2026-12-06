<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Jejak audit: siapa membuat / mengubah data (kolom created_by & updated_by) dan riwayat perubahan per field (activity_log).
 */
class AuditTrail
{
    /** Field yang tidak pernah disimpan/ditampilkan di riwayat. */
    public const HIDDEN_FIELDS = [
        'password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'api_token', 'token', 'secret',
    ];

    /** Field teknis yang perubahannya sendiri tidak dianggap "edit". */
    public const NOISE_FIELDS = ['updated_at', 'updated_by', 'created_at', 'created_by'];

    private static bool $paused = false;

    /** @var array<string, array<string, bool>> */
    private static array $columns = [];

    /** @var array<int, string>|null */
    private static ?array $userNames = null;

    /** Konteks request yang sedang berjalan (diisi middleware AuditRequestContext). */
    private static ?array $context = null;

    /** @var array<string, string|null> */
    private static array $references = [];

    public static function setContext(?array $context): void
    {
        self::$context = $context;
    }

    /** IP, perangkat, halaman & route; dari terminal: nama perintah artisan. */
    public static function context(): array
    {
        if (self::$context !== null) {
            return self::$context;
        }
        if (app()->runningInConsole()) {
            return ['source' => 'console', 'command' => mb_substr(implode(' ', array_slice($_SERVER['argv'] ?? [], 1)), 0, 255) ?: null];
        }

        return ['ip' => request()->ip(), 'url' => mb_substr(request()->fullUrl(), 0, 500), 'method' => request()->method()];
    }

    /**
     * Nama data yang dirujuk oleh field *_id (mis. customer_id 5 → "PT Maju"). Tabel ditebak dari nama field atau
     * config audit.references; null bila tabel/data tidak ditemukan (ditampilkan id-nya saja).
     */
    public static function reference(string $field, mixed $value): ?string
    {
        if (! str_ends_with($field, '_id') || ! is_scalar($value) || $value === '' || ! ctype_digit((string) $value)) {
            return null;
        }
        $references = (array) config('audit.references');
        $table = array_key_exists($field, $references) ? $references[$field] : null;
        if (! array_key_exists($field, $references)) {
            foreach ((array) config('audit.reference_suffixes') as $suffix => $suffixTable) {
                if (str_ends_with($field, $suffix)) {
                    $table = $suffixTable;
                    break;
                }
            }
            $table ??= Str::plural(Str::beforeLast($field, '_id'));
        }
        if ($table === null) {
            return null;
        }
        $key = $table . ':' . $value;
        if (array_key_exists($key, self::$references)) {
            return self::$references[$key];
        }
        $label = null;
        try {
            if (Schema::hasTable($table)) {
                $row = (array) (\Illuminate\Support\Facades\DB::table($table)->where('id', (int) $value)->first() ?? []);
                $label = self::recordLabel($row);
                if ($label !== null) {
                    $code = $row['code'] ?? $row['kode'] ?? $row['sku'] ?? null;
                    $name = $row['name'] ?? $row['nama'] ?? null;
                    $label = ($code && $name && $code !== $name) ? $code . ' · ' . $name : $label;
                }
            }
        } catch (\Throwable) {
            $label = null;
        }

        return self::$references[$key] = $label;
    }

    /** Perangkat singkat dari user agent (browser + sistem operasi). */
    public static function device(?string $userAgent): ?string
    {
        if (! $userAgent) {
            return null;
        }
        $browser = collect(['Edg/' => 'Edge', 'OPR/' => 'Opera', 'Chrome/' => 'Chrome', 'Firefox/' => 'Firefox', 'Safari/' => 'Safari'])
            ->first(fn ($name, $needle) => str_contains($userAgent, $needle)) ?? 'Browser lain';
        $os = collect(['Android' => 'Android', 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Windows' => 'Windows', 'Mac OS' => 'macOS', 'Linux' => 'Linux'])
            ->first(fn ($name, $needle) => str_contains($userAgent, $needle)) ?? 'perangkat lain';

        return $browser . ' di ' . $os;
    }

    /** Hentikan pencatatan sementara (impor massal, mis. migrasi V1) lalu jalankan ulang. */
    public static function withoutLogging(callable $callback): mixed
    {
        $previous = self::$paused;
        self::$paused = true;
        try {
            return $callback();
        } finally {
            self::$paused = $previous;
        }
    }

    public static function paused(): bool
    {
        return self::$paused;
    }

    public static function hasColumn(Model $model, string $column): bool
    {
        $table = $model->getConnectionName() . ':' . $model->getTable();
        if (! isset(self::$columns[$table])) {
            self::$columns[$table] = array_fill_keys(Schema::connection($model->getConnectionName())->getColumnListing($model->getTable()), true);
        }

        return isset(self::$columns[$table][$column]);
    }

    /** Isi created_by / updated_by dari user yang login (dipanggil dari event creating / updating). */
    public static function stamp(Model $model, bool $creating): void
    {
        $userId = Auth::id();
        if (! $userId || ! $model->usesTimestamps()) {
            return;
        }
        if ($creating && self::hasColumn($model, 'created_by') && blank($model->getAttribute('created_by'))) {
            $model->setAttribute('created_by', $userId);
        }
        if (self::hasColumn($model, 'updated_by')) {
            if ($creating) {
                $model->setAttribute('updated_by', $model->getAttribute('updated_by') ?: $userId);
            } elseif (array_diff(array_keys($model->getDirty()), self::NOISE_FIELDS) !== []) {
                $model->setAttribute('updated_by', $userId);
            }
        }
    }

    /** Nama user per id (satu query per request; jumlah user kecil). */
    public static function userName(mixed $id): ?string
    {
        if (! $id) {
            return null;
        }
        if (self::$userNames === null) {
            self::$userNames = User::query()->withoutGlobalScopes()->pluck('name', 'id')->all();
        }

        return self::$userNames[(int) $id] ?? null;
    }

    /** Untuk tes: kosongkan cache nama user dan kolom. */
    public static function flushCache(): void
    {
        self::$userNames = null;
        self::$references = [];
        self::$columns = [];
    }

    /** Hapus field rahasia dari array atribut. */
    public static function clean(array $attributes): array
    {
        return array_diff_key($attributes, array_flip(self::HIDDEN_FIELDS));
    }

    /** Label modul yang mudah dibaca dari nama class model. */
    public static function moduleLabel(?string $class): string
    {
        if (! $class) {
            return 'Sistem';
        }

        return config('audit.modules.' . class_basename($class)) ?? Str::headline(class_basename($class));
    }

    /** Label field yang mudah dibaca. */
    public static function fieldLabel(string $field): string
    {
        return config('audit.fields.' . $field) ?? Str::of($field)->replace('_id', '')->headline()->toString();
    }

    /** Nilai field untuk ditampilkan di riwayat (pendek, tanpa markup). */
    public static function displayValue(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '(kosong)';
        }
        if (is_bool($value)) {
            return $value ? 'Ya' : 'Tidak';
        }
        if (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        // Tanggal tersimpan (ISO / Y-m-d H:i:s) → waktu lokal yang terbaca
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/', $value)) {
            try {
                return \Illuminate\Support\Carbon::parse($value)->timezone(config('app.timezone'))->translatedFormat('d M Y, H:i:s');
            } catch (\Throwable) {
                // bukan tanggal valid: tampilkan apa adanya
            }
        }

        return Str::limit((string) $value, 120);
    }

    /** Nomor/nama dokumen dari atribut tersimpan, untuk judul baris riwayat. */
    public static function recordLabel(array $attributes): ?string
    {
        foreach ((array) config('audit.record_label_fields') as $field) {
            if (filled($attributes[$field] ?? null) && is_scalar($attributes[$field])) {
                return (string) $attributes[$field];
            }
        }

        return null;
    }
}
