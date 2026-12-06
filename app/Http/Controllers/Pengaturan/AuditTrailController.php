<?php

namespace App\Http\Controllers\Pengaturan;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AuditTrail;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;

/** Laporan Audit Trail: siapa membuat, mengubah, menghapus data apa dan kapan, dengan nilai lama → baru. */
class AuditTrailController extends Controller
{
    /** Aksi di filter → event activity_log (data lama tanpa event dikenali dari deskripsinya). */
    private const ACTIONS = [
        'created' => ['label' => 'Dibuat', 'words' => ['dibuat']],
        'updated' => ['label' => 'Diubah', 'words' => ['diubah', 'diperbarui']],
        'deleted' => ['label' => 'Dihapus', 'words' => ['dihapus']],
        'login' => ['label' => 'Login, logout & login gagal', 'words' => []],
        'other' => ['label' => 'Lainnya (persetujuan, notifikasi, dll.)', 'words' => []],
    ];

    public function index(Request $request)
    {
        $filters = $request->validate([
            'dari' => ['nullable', 'date'],
            'sampai' => ['nullable', 'date', 'after_or_equal:dari'],
            'user_id' => ['nullable', 'integer'],
            'modul' => ['nullable', 'string', 'max:100'],
            'aksi' => ['nullable', 'in:' . implode(',', array_keys(self::ACTIONS))],
            'subject_type' => ['nullable', 'string', 'max:255'],
            'subject_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
        ], [
            'sampai.after_or_equal' => 'Tanggal "sampai" harus sama atau setelah tanggal "dari".',
        ]);

        $from = isset($filters['dari']) ? Carbon::parse($filters['dari'])->startOfDay() : now()->subDays(30)->startOfDay();
        $to = isset($filters['sampai']) ? Carbon::parse($filters['sampai'])->endOfDay() : now()->endOfDay();
        $recordMode = filled($filters['subject_type'] ?? null) && filled($filters['subject_id'] ?? null);

        $query = Activity::query()->latest('id');
        if ($recordMode) {
            // Riwayat satu data: semua waktu
            $query->where('subject_type', $filters['subject_type'])->where('subject_id', $filters['subject_id']);
        } else {
            $query->whereBetween('created_at', [$from, $to]);
        }
        if (filled($filters['user_id'] ?? null)) {
            $query->where('causer_type', (new User())->getMorphClass())->where('causer_id', $filters['user_id']);
        }
        if (filled($filters['modul'] ?? null)) {
            $query->where('subject_type', 'like', '%\\' . str_replace(['%', '_'], ['\%', '\_'], $filters['modul']));
        }
        if (filled($filters['aksi'] ?? null)) {
            $this->filterAction($query, $filters['aksi']);
        }
        if (filled($filters['q'] ?? null)) {
            $term = '%' . str_replace(['%', '_'], ['\%', '\_'], $filters['q']) . '%';
            $query->where(fn ($q) => $q->where('properties', 'like', $term)->orWhere('description', 'like', $term)
                ->orWhere('subject_id', ctype_digit($filters['q']) ? (int) $filters['q'] : -1));
        }

        $activities = $query->paginate(25)->withQueryString();

        $modules = Activity::query()->whereNotNull('subject_type')->distinct()->pluck('subject_type')
            ->map(fn ($type) => ['id' => class_basename($type), 'label' => AuditTrail::moduleLabel($type)])
            ->unique('id')->sortBy('label')->values();
        $users = User::query()->withoutGlobalScopes()->orderBy('name')->get(['id', 'name', 'email'])
            ->map(fn ($u) => ['id' => $u->id, 'label' => $u->name, 'subtext' => $u->email]);

        return view('pengaturan.audit-trail.index', [
            'activities' => $activities,
            'filters' => $filters,
            'from' => $from,
            'to' => $to,
            'recordMode' => $recordMode,
            'recordTitle' => $recordMode ? AuditTrail::moduleLabel($filters['subject_type']) . ' #' . $filters['subject_id'] : null,
            'modules' => $modules,
            'users' => $users,
            'actions' => collect(self::ACTIONS)->map(fn ($a, $key) => ['id' => $key, 'label' => $a['label']])->values(),
        ]);
    }

    /** Rincian satu catatan: semua field sebelum → sesudah, siapa, dari mana, dan perubahan lain dalam simpan yang sama. */
    public function show(Activity $activity)
    {
        $event = self::eventOf($activity);
        $props = $activity->properties ? $activity->properties->toArray() : [];
        $after = AuditTrail::clean((array) ($props['attributes'] ?? []));
        $changedOld = AuditTrail::clean((array) ($props['old'] ?? []));
        $before = match ($event) {
            'updated' => AuditTrail::clean((array) ($props['snapshot'] ?? [])) + $changedOld,
            'deleted' => $after,
            default => [],
        };
        if ($event === 'updated') {
            // Isi sesudah = snapshot sebelum + field yang berubah; pengubah & waktu ubah dari catatan ini
            $after = array_replace($before, $after);
            if (array_key_exists('updated_by', $before) && $activity->causer_id) {
                $after['updated_by'] = $activity->causer_id;
            }
            if (array_key_exists('updated_at', $before) && $activity->created_at) {
                $after['updated_at'] = $activity->created_at->toIso8601String();
            }
        } elseif ($event === 'deleted') {
            $after = [];
        }

        $fields = collect(array_unique([...array_keys($before), ...array_keys($after)]))
            ->reject(fn ($key) => in_array($key, ['id'], true))
            ->map(function ($key) use ($before, $after, $changedOld, $props, $event) {
                $old = $before[$key] ?? null;
                $new = $after[$key] ?? null;

                return [
                    'key' => $key,
                    'label' => AuditTrail::fieldLabel($key),
                    'before' => $old,
                    'after' => $new,
                    'before_ref' => self::describe($key, $old),
                    'after_ref' => self::describe($key, $new),
                    'changed' => $event === 'updated' && (array_key_exists($key, $changedOld) || array_key_exists($key, (array) ($props['attributes'] ?? []))),
                ];
            })
            // Field yang berubah di atas, lalu urutan aslinya
            ->sortBy(fn ($f) => $f['changed'] ? 0 : 1, SORT_REGULAR, false)
            ->values();

        $related = $activity->batch_uuid
            ? Activity::query()->where('batch_uuid', $activity->batch_uuid)->whereKeyNot($activity->getKey())->orderBy('id')->limit(200)->get()
            : collect();

        return view('pengaturan.audit-trail.show', [
            'activity' => $activity,
            'event' => $event,
            'props' => $props,
            'context' => (array) ($props['context'] ?? array_filter(['ip' => $props['ip'] ?? null, 'user_agent' => $props['user_agent'] ?? null])),
            'fields' => $fields,
            'label' => $props['label'] ?? AuditTrail::recordLabel($after ?: $before),
            'related' => $related,
            'causer' => $activity->causer_id ? User::query()->withoutGlobalScopes()->with('roles')->find($activity->causer_id) : null,
        ]);
    }

    /** Nama pengguna / data rujukan untuk field id (created_by, customer_id, ...). */
    private static function describe(string $key, mixed $value): ?string
    {
        if (in_array($key, ['created_by', 'updated_by', 'approved_by', 'deleted_by', 'posted_by', 'rejected_by'], true)) {
            return AuditTrail::userName($value);
        }

        return AuditTrail::reference($key, $value);
    }

    /** Deskripsi catatan login / logout / login gagal. */
    private const LOGIN_DESCRIPTIONS = ['User login', 'User logout', 'Login gagal'];

    /** Event baku untuk tampilan: created / updated / deleted / login / other. */
    public static function eventOf(Activity $activity): string
    {
        if (in_array($activity->event, ['created', 'updated', 'deleted'], true)) {
            return $activity->event;
        }
        if (in_array($activity->description, self::LOGIN_DESCRIPTIONS, true)) {
            return 'login';
        }
        foreach (['created', 'updated', 'deleted'] as $key) {
            foreach (self::ACTIONS[$key]['words'] as $word) {
                if (str_ends_with(rtrim((string) $activity->description, '.'), $word)) {
                    return $key;
                }
            }
        }

        return 'other';
    }

    private function filterAction($query, string $action): void
    {
        if ($action === 'login') {
            $query->whereIn('description', self::LOGIN_DESCRIPTIONS);

            return;
        }
        if ($action === 'other') {
            $query->where(fn ($q) => $q->whereNull('event')->orWhereNotIn('event', ['created', 'updated', 'deleted']))
                ->whereNotIn('description', self::LOGIN_DESCRIPTIONS);
            foreach (['created', 'updated', 'deleted'] as $key) {
                foreach (self::ACTIONS[$key]['words'] as $word) {
                    $query->where('description', 'not like', '%' . $word . '.');
                }
            }

            return;
        }

        $query->where(function ($q) use ($action) {
            $q->where('event', $action);
            foreach (self::ACTIONS[$action]['words'] as $word) {
                $q->orWhere(fn ($old) => $old->whereNull('event')->where('description', 'like', '%' . $word . '.'));
            }
        });
    }
}
