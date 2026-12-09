<?php

namespace App\Http\Controllers\Pengaturan;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\WorkSchedule;
use App\Support\Access;
use App\Support\WorkHours;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class WorkHoursController extends Controller
{
    private function authorizeManage(): void
    {
        abort_unless(Access::canManageRoles(), 403, 'Jam kerja sistem hanya bisa diatur Owner / Super Admin.');
    }

    public function edit(): View
    {
        $this->authorizeManage();
        $cfg = WorkHours::config();
        $roles = Role::query()->where('guard_name', 'web')->orderBy('name')->get(['id', 'name']);

        return view('pengaturan.jam-kerja.edit', [
            'enabled' => $cfg['global']['enabled'],
            'days' => $cfg['global']['days'],
            'roles' => $roles,
            'roleCfg' => $cfg['roles'],
            'superRoles' => (array) config('access.super_roles', []),
            'today' => now()->toDateString(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->authorizeManage();
        $days = $this->validatedDays($request);

        try {
            WorkSchedule::updateOrCreate(['role_id' => null], [
                'enabled' => $request->boolean('enabled'),
                'days' => $days,
                'updated_by' => Auth::id(),
            ]);
            WorkHours::forget();
        } catch (Throwable $e) {
            Log::error('Gagal menyimpan jam kerja sistem', ['error' => $e->getMessage()]);

            return back()->withInput()->with('error', 'Jam kerja gagal disimpan: ' . $e->getMessage() . '. Solusi: coba lagi; bila berulang hubungi tim IT.');
        }

        return redirect()->route('settings.work-hours.edit')->with('success', $request->boolean('enabled')
            ? 'Jam kerja sistem aktif. User di luar jam kerja akan dikeluarkan otomatis (Owner / Super Admin tidak dibatasi).'
            : 'Jam kerja tersimpan, tapi pembatasan masih nonaktif. Centang "Aktifkan jam kerja" untuk mulai membatasi.');
    }

    public function updateRole(Request $request, Role $role): RedirectResponse
    {
        $this->authorizeManage();
        if (in_array($role->name, (array) config('access.super_roles', []), true)) {
            return back()->with('error', "Peran {$role->name} tidak dibatasi jam kerja, jadi tidak perlu jadwal atau lembur.");
        }

        $useCustom = $request->boolean('use_custom');
        $days = $useCustom ? $this->validatedDays($request) : null;
        $overtime = $request->boolean('overtime');
        $data = $request->validate([
            'overtime_until' => [$overtime ? 'required' : 'nullable', 'date_format:H:i'],
            'overtime_note' => ['nullable', 'string', 'max:200'],
        ], [
            'overtime_until.required' => 'Isi jam selesai lembur. Solusi: isi "Lembur sampai jam", misalnya 21:00.',
            'overtime_until.date_format' => 'Format jam lembur harus JJ:MM, misalnya 21:00.',
        ]);

        if ($overtime) {
            $now = now();
            $todayDays = $days ?? WorkHours::config()['global']['days'];
            $today = $todayDays[$now->isoWeekday()];
            if (! $today['open']) {
                throw ValidationException::withMessages(['overtime_until' => 'Hari ini (' . WorkHours::DAY_NAMES[$now->isoWeekday()] . ') diatur libur, jadi lembur tidak berlaku. Solusi: buka hari ini di jadwal kerja dulu.']);
            }
            if ($data['overtime_until'] <= $today['end']) {
                throw ValidationException::withMessages(['overtime_until' => "Jam lembur harus setelah jam pulang hari ini ({$today['end']})."]);
            }
        }

        try {
            WorkSchedule::updateOrCreate(['role_id' => $role->id], [
                'use_custom' => $useCustom,
                'days' => $days,
                'overtime_date' => $overtime ? now()->toDateString() : null,
                'overtime_until' => $overtime ? $data['overtime_until'] : null,
                'overtime_note' => $overtime ? ($data['overtime_note'] ?? null) : null,
                'updated_by' => Auth::id(),
            ]);
            WorkHours::forget();
        } catch (Throwable $e) {
            Log::error('Gagal menyimpan jam kerja peran', ['role' => $role->id, 'error' => $e->getMessage()]);

            return back()->withInput()->with('error', 'Jam kerja peran gagal disimpan: ' . $e->getMessage() . '. Solusi: coba lagi; bila berulang hubungi tim IT.');
        }

        $msg = "Jam kerja peran {$role->name} tersimpan.";
        if ($overtime) {
            $msg .= " Lembur hari ini sampai {$data['overtime_until']}.";
        }

        return redirect()->to(route('settings.roles.edit', $role) . '#jam-kerja')->with('success', $msg);
    }

    /** @return array<int, array{open: bool, start: string, end: string}> */
    private function validatedDays(Request $request): array
    {
        $rules = [];
        foreach (array_keys(WorkHours::DAY_NAMES) as $d) {
            $rules["days.$d.start"] = ['nullable', 'date_format:H:i'];
            $rules["days.$d.end"] = ['nullable', 'date_format:H:i'];
        }
        $request->validate($rules, ['date_format' => 'Format jam harus JJ:MM, misalnya 08:00.']);

        $out = [];
        $errors = [];
        foreach (WorkHours::DAY_NAMES as $d => $name) {
            $open = $request->boolean("days.$d.open");
            $start = $request->input("days.$d.start") ?: '08:00';
            $end = $request->input("days.$d.end") ?: '17:00';
            if ($open && $end <= $start) {
                $errors["days.$d.end"] = "{$name}: jam tutup ({$end}) harus setelah jam buka ({$start}).";
            }
            $out[$d] = ['open' => $open, 'start' => $start, 'end' => $end];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }
}
