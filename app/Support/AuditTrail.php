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
        $userId = Auth::user()?->getAuthIdentifier();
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

    /** Halaman sudah menampilkan bagian audit trail untuk data ini (mencegah dobel bila komponen dipakai 2x). */
    private static array $sectionShown = [];

    public static function claimSection(Model $model): bool
    {
        $key = $model->getMorphClass() . ':' . $model->getKey();
        if (isset(self::$sectionShown[$key])) {
            return false;
        }

        return self::$sectionShown[$key] = true;
    }

    /**
     * Riwayat satu data untuk bagian "Audit trail" di bawah halaman: catatan data itu sendiri, ditambah perubahan lain
     * yang tersimpan pada klik yang sama (mis. barang-barang dokumen). Terbaru dulu.
     *
     * @return array{items: \Illuminate\Support\Collection, total: int}
     */
    public static function historyFor(Model $model, int $limit = 30): array
    {
        $activity = config('activitylog.activity_model', \Spatie\Activitylog\Models\Activity::class);
        $own = $activity::query()->where('subject_type', $model->getMorphClass())->where('subject_id', $model->getKey());
        $batches = (clone $own)->whereNotNull('batch_uuid')->distinct()->limit(500)->pluck('batch_uuid');

        $query = $activity::query()->where(function ($q) use ($model, $batches) {
            $q->where(fn ($s) => $s->where('subject_type', $model->getMorphClass())->where('subject_id', $model->getKey()));
            if ($batches->isNotEmpty()) {
                $q->orWhereIn('batch_uuid', $batches);
            }
        });

        return ['total' => (clone $query)->count(), 'items' => $query->latest('id')->limit($limit)->get()];
    }

    /** Untuk tes: kosongkan cache nama user dan kolom. */
    public static function flushCache(): void
    {
        self::$userNames = null;
        self::$references = [];
        self::$sectionShown = [];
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
        if ($label = config('audit.fields.' . $field)) {
            return $label;
        }
        // Terjemahan kata umum agar label bawaan tetap bahasa Indonesia
        $parts = Str::of($field)->replaceLast('_id', '')->explode('_')->filter()->values();
        $map = (array) config('audit.words');
        $known = $parts->every(fn ($w) => array_key_exists(strtolower($w), $map));
        $translated = $parts->map(fn ($w) => $map[strtolower($w)] ?? $w);
        // Nama field bahasa Inggris (semua kata dikenal): susunan dibalik ke gaya Indonesia, "sales coa" → "akun penjualan"
        $words = ($known ? $translated->reverse() : $translated)->implode(' ');

        return Str::ucfirst(trim(preg_replace('/\s+/', ' ', $words)));
    }

    /** Jenis angka sebuah field: uang (Rp), persen, ya/tidak, atau angka biasa. */
    public static function fieldKind(?string $field): ?string
    {
        if ($field === null) {
            return null;
        }
        $f = strtolower($field);
        if (str_ends_with($f, '_id') || in_array($f, ['id', 'created_by', 'updated_by'], true)) {
            return 'id';
        }
        if (in_array($f, (array) config('audit.plain_fields'), true)) {
            return null;
        }
        if (str_starts_with($f, 'is_') || str_starts_with($f, 'has_') || str_starts_with($f, 'can_') || str_starts_with($f, 'lihat_')) {
            return 'bool';
        }
        foreach ((array) config('audit.percent_words') as $word) {
            if (str_contains($f, $word)) {
                return 'percent';
            }
        }
        foreach ((array) config('audit.money_words') as $word) {
            if (str_contains($f, $word)) {
                return 'money';
            }
        }

        return null;
    }

    /** Angka gaya Indonesia: 1.500.000 / 12,5 (desimal nol dibuang). */
    public static function number(float $value): string
    {
        $decimals = fmod(abs($value), 1) < 0.0000001 ? 0 : (fmod(abs($value) * 100, 1) < 0.0000001 ? 2 : 4);
        $text = number_format($value, $decimals, ',', '.');

        return $decimals > 0 ? rtrim(rtrim($text, '0'), ',') : $text;
    }

    /** Nilai field untuk ditampilkan di riwayat: uang "Rp 1.500.000", persen "11%", ya/tidak, tanggal lokal. */
    public static function displayValue(mixed $value, ?string $field = null): string
    {
        if ($value === null || $value === '') {
            return '(kosong)';
        }
        $kind = self::fieldKind($field);
        if (is_bool($value) || ($kind === 'bool' && in_array((string) $value, ['0', '1'], true))) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'Ya' : 'Tidak';
        }
        if (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        if (is_numeric($value) && $kind !== 'id' && ! preg_match('/^0\d/', (string) $value)) {
            // Uang: dibulatkan 2 desimal agar terbaca (nilai persis ada di database)
            $number = self::number($kind === 'money' ? round((float) $value, 2) : (float) $value);

            return match ($kind) {
                'money' => ((float) $value < 0 ? '-Rp ' . ltrim($number, '-') : 'Rp ' . $number),
                'percent' => $number . '%',
                default => $number,
            };
        }
        // Tanggal tersimpan (ISO / Y-m-d H:i:s) → waktu lokal yang terbaca
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/', $value)) {
            try {
                return \Illuminate\Support\Carbon::parse($value)->timezone(config('app.timezone'))->translatedFormat('d M Y, H:i:s');
            } catch (\Throwable) {
                // bukan tanggal valid: tampilkan apa adanya
            }
        }
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            try {
                return \Illuminate\Support\Carbon::parse($value)->translatedFormat('d M Y');
            } catch (\Throwable) {
                // bukan tanggal valid
            }
        }

        return Str::limit((string) $value, 160);
    }

    /**
     * Selisih angka lama → baru, mis. "naik Rp 250.000 (+20%)" atau "turun 5"; null bila bukan angka.
     *
     * @return array{text: string, up: bool}|null
     */
    public static function difference(?string $field, mixed $old, mixed $new): ?array
    {
        $kind = self::fieldKind($field);
        if (in_array($kind, ['id', 'bool'], true) || ! is_numeric($old) || ! is_numeric($new)) {
            return null;
        }
        $diff = (float) $new - (float) $old;
        if (abs($diff) < 0.0000001) {
            return null;
        }
        $amount = self::number($kind === 'money' ? round(abs($diff), 2) : abs($diff));
        $amount = match ($kind) {
            'money' => 'Rp ' . $amount,
            'percent' => $amount . ' poin',
            default => $amount,
        };
        $ratio = abs((float) $old) >= 0.0000001 && $kind !== 'percent'
            ? ' (' . ($diff > 0 ? '+' : '-') . self::number(round(abs($diff) / abs((float) $old) * 100, 1)) . '%)'
            : '';

        return ['text' => ($diff > 0 ? 'naik ' : 'turun ') . $amount . $ratio, 'up' => $diff > 0];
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
