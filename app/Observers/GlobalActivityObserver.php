<?php

namespace App\Observers;

use App\Support\AuditTrail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Riwayat perubahan data (activity_log) untuk halaman Audit Trail: dibuat, diubah (hanya field yang berubah, nilai lama → baru), dihapus.
 * Field rahasia (password, token) tidak pernah disimpan.
 */
class GlobalActivityObserver
{
    public function created(Model $model): void
    {
        $this->log($model, 'created', 'dibuat', ['attributes' => AuditTrail::clean($model->getAttributes())]);
    }

    public function updated(Model $model): void
    {
        $changes = array_diff_key(AuditTrail::clean($model->getChanges()), array_flip(AuditTrail::NOISE_FIELDS));
        if ($changes === []) {
            return;
        }
        $old = array_intersect_key($model->getOriginal(), $changes);
        $this->log($model, 'updated', 'diubah', [
            'old' => $old,
            'attributes' => $changes,
            'label' => AuditTrail::recordLabel($model->getAttributes()),
            // Isi lengkap data sebelum diubah, untuk halaman detail Audit Trail
            'snapshot' => AuditTrail::clean($model->getOriginal()),
        ]);
    }

    public function deleted(Model $model): void
    {
        $this->log($model, 'deleted', 'dihapus', ['attributes' => AuditTrail::clean($model->getOriginal())]);
    }

    private function log(Model $model, string $event, string $verb, array $properties): void
    {
        if (AuditTrail::paused()) {
            return;
        }

        activity()
            ->causedBy(Auth::user())
            ->performedOn($model)
            ->event($event)
            ->withProperties($properties + ['context' => AuditTrail::context()])
            ->log(class_basename($model) . ' ' . $verb . '.');
    }
}
