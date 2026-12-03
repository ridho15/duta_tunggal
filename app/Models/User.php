<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;

use App\Traits\LogsGlobalActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasFactory, Notifiable, HasRoles {
        hasPermissionTo as protected spatieHasPermissionTo;
        hasRole as protected spatieHasRole;
    }
    use LogsGlobalActivity;
    protected $fillable = [
        'name', // Gabungan dari first name dan last name
        'email',
        'username',
        'telepon',
        'password',
        'manage_type',
        'cabang_id', // nullable
        'first_name',
        'last_name',
        'status',
        'kode_user',
        'posisi',
        'signature',
        'warehouse_id' // nullable
    ];


    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            // 'manage_type' => 'array', // Removed to handle manually
        ];
    }

    protected static function booted()
    {
        static::creating(function ($user) {
            if (empty($user->kode_user)) {
                $latestUser = static::where('kode_user', 'like', 'USR-%')
                    ->orderBy('id', 'desc')
                    ->first();

                $number = 1;
                if ($latestUser && preg_match('/^USR-(\d+)$/', $latestUser->kode_user, $matches)) {
                    $number = intval($matches[1]) + 1;
                } else {
                    $count = static::where('kode_user', 'like', 'USR-%')->count();
                    $number = $count + 1;
                }

                while (static::where('kode_user', 'USR-' . str_pad($number, 4, '0', STR_PAD_LEFT))->exists()) {
                    $number++;
                }

                $user->kode_user = 'USR-' . str_pad($number, 4, '0', STR_PAD_LEFT);
            }
        });
    }

    public function getManageTypeAttribute($value)
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && str_starts_with(trim($value), '[')) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return explode(',', $value ?? '');
    }

    public function setManageTypeAttribute($value)
    {
        if (is_array($value)) {
            $this->attributes['manage_type'] = implode(',', $value);
        } else {
            $this->attributes['manage_type'] = $value;
        }
    }

    public function initials(): string
    {
        return Str::of($this->name)
            ->explode(' ')
            ->map(fn(string $name) => Str::of($name)->substr(0, 1))
            ->implode('');
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id')->withDefault();
    }

    public function cabang()
    {
        return $this->belongsTo(Cabang::class, 'cabang_id')->withDefault();
    }

    /**
     * Check if user has a specific permission
     * This is a type-safe wrapper for hasPermissionTo method
     */
    public function hasPermission(string $permission): bool
    {
        return $this->hasPermissionTo($permission);
    }

    /**
     * Peran hasil duplikat (roles.base_role, mis. "Sales 2" dari "Sales") ikut lolos cek nama peran lama.
     * Owner / Super Admin tidak pernah diwarisi lewat base_role (akses penuh hanya untuk peran aslinya).
     */
    public function hasRole($roles, ?string $guard = null): bool
    {
        if ($this->spatieHasRole($roles, $guard)) {
            return true;
        }
        $this->loadMissing('roles');
        $bases = $this->roles->pluck('base_role')->filter()
            ->diff(config('access.super_roles', ['Owner', 'Super Admin']))->values();
        if ($bases->isEmpty()) {
            return false;
        }
        $wanted = is_string($roles) ? explode('|', $roles) : collect($roles)->flatten()->all();
        foreach ($wanted as $role) {
            $name = $role instanceof \Spatie\Permission\Contracts\Role ? $role->name : (string) $role;
            if ($bases->contains($name)) {
                return true;
            }
        }

        return false;
    }

    public function hasPermissionTo($permission, $guardName = null): bool
    {
        try {
            return $this->spatieHasPermissionTo($permission, $guardName);
        } catch (PermissionDoesNotExist $exception) {
            return false;
        }
    }

    /** @var array<string, int[]> cache per instance: cabang & gudang penugasan */
    protected array $assignmentCache = [];

    /**
     * Semua cabang penugasan user: cabang utama (users.cabang_id) + cabang tambahan (cabang_user).
     * Dibaca lewat DB::table agar tidak memicu CabangScope (yang memanggil fungsi ini).
     *
     * @return int[]
     */
    public function cabangIds(): array
    {
        return $this->assignmentCache['cabang'] ??= $this->assignedIds('cabang_user', 'cabang_id', $this->cabang_id);
    }

    /**
     * Semua gudang penugasan user: gudang utama (users.warehouse_id) + gudang tambahan (user_warehouse).
     *
     * @return int[]
     */
    public function warehouseIds(): array
    {
        return $this->assignmentCache['warehouse'] ??= $this->assignedIds('user_warehouse', 'warehouse_id', $this->warehouse_id);
    }

    /**
     * Cabang tambahan / gudang tambahan (tanpa yang utama), untuk form.
     *
     * @return int[]
     */
    public function extraCabangIds(): array
    {
        return array_values(array_diff($this->cabangIds(), [(int) $this->cabang_id]));
    }

    /** @return int[] */
    public function extraWarehouseIds(): array
    {
        return array_values(array_diff($this->warehouseIds(), [(int) $this->warehouse_id]));
    }

    /**
     * Simpan penugasan tambahan. Bila utama kosong, item pertama jadi utama
     * (cabang_id/warehouse_id tetap penanda "user dibatasi").
     *
     * @param  int[]  $extraCabangIds
     * @param  int[]  $extraWarehouseIds
     */
    public function syncAssignments(array $extraCabangIds, array $extraWarehouseIds): void
    {
        $extraCabangIds = array_values(array_unique(array_map('intval', array_filter($extraCabangIds))));
        $extraWarehouseIds = array_values(array_unique(array_map('intval', array_filter($extraWarehouseIds))));

        if (! $this->cabang_id && $extraCabangIds) {
            $this->cabang_id = array_shift($extraCabangIds);
        }
        if (! $this->warehouse_id && $extraWarehouseIds) {
            $this->warehouse_id = array_shift($extraWarehouseIds);
        }
        if ($this->isDirty(['cabang_id', 'warehouse_id'])) {
            $this->save();
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($extraCabangIds, $extraWarehouseIds) {
            \Illuminate\Support\Facades\DB::table('cabang_user')->where('user_id', $this->getKey())->delete();
            \Illuminate\Support\Facades\DB::table('cabang_user')->insert(collect($extraCabangIds)
                ->reject(fn ($id) => $id === (int) $this->cabang_id)
                ->map(fn ($id) => ['user_id' => $this->getKey(), 'cabang_id' => $id])->values()->all());
            \Illuminate\Support\Facades\DB::table('user_warehouse')->where('user_id', $this->getKey())->delete();
            \Illuminate\Support\Facades\DB::table('user_warehouse')->insert(collect($extraWarehouseIds)
                ->reject(fn ($id) => $id === (int) $this->warehouse_id)
                ->map(fn ($id) => ['user_id' => $this->getKey(), 'warehouse_id' => $id])->values()->all());
        });

        $this->assignmentCache = [];
    }

    /** @return int[] */
    protected function assignedIds(string $table, string $column, $primary): array
    {
        $ids = $primary ? [(int) $primary] : [];
        if ($this->getKey()) {
            $ids = array_merge($ids, \Illuminate\Support\Facades\DB::table($table)
                ->where('user_id', $this->getKey())->pluck($column)->map(fn ($id) => (int) $id)->all());
        }

        return array_values(array_unique($ids));
    }

    /** True bila user tidak dibatasi cabang ('all' atau tanpa cabang penugasan). */
    public function seesAllCabang(): bool
    {
        return ! $this->cabang_id || in_array('all', (array) ($this->manage_type ?? []), true);
    }

    /**
     * Determine whether the user can access records for a specific cabang.
     */
    public function canAccessCabang(?int $cabangId): bool
    {
        // If user has no branch assigned, has 'all', or record has no branch, allow access
        if (! $cabangId || $this->seesAllCabang()) {
            return true;
        }

        return in_array((int) $cabangId, $this->cabangIds(), true);
    }

    public function canManageAllCabang(): bool
    {
        $manageType = $this->manage_type ?? [];
        if (is_array($manageType) && in_array('all', $manageType)) {
            return true;
        }

        return $this->hasRole(['Super Admin', 'Director']);
    }
}
