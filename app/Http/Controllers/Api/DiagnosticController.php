<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pemeriksaan hanya-baca untuk tim pengembang (lihat config/diagnostics.php). Hanya SELECT; tidak ada SQL bebas.
 * Kontak pribadi (telepon, email, alamat, NIK) tidak pernah dikirim; teks log disamarkan.
 */
class DiagnosticController extends Controller
{
    /** Database V1 di server MySQL yang sama (config/legacy.php). */
    private const V1 = ['inventory' => 'knr', 'inventory_cab' => 'dtm'];

    public function summary(): JsonResponse
    {
        $today = now()->toDateString();
        $legacyOpen = DB::table('account_receivables as ar')
            ->join('invoices as i', 'i.id', '=', 'ar.invoice_id')
            ->whereNull('ar.deleted_at')->whereNull('i.deleted_at')->where('ar.remaining', '>', 0)
            ->where('i.invoice_number', 'like', 'LEGACY-%')
            ->selectRaw('COUNT(*) n, COALESCE(SUM(ar.remaining),0) sisa, COALESCE(SUM(CASE WHEN i.due_date < ? THEN ar.remaining END),0) lewat', [$today])
            ->first();

        return response()->json([
            'waktu_server' => now()->toDateTimeString(),
            'env' => app()->environment(),
            'commit' => $this->gitHead(),
            'php' => PHP_VERSION,
            'migrasi_belum_jalan' => $this->pendingMigrations(),
            'jumlah' => [
                'customers' => DB::table('customers')->whereNull('deleted_at')->count(),
                'products' => DB::table('products')->whereNull('deleted_at')->count(),
                'sale_orders' => DB::table('sale_orders')->whereNull('deleted_at')->count(),
                'invoices' => DB::table('invoices')->whereNull('deleted_at')->count(),
                'invoice_v1' => DB::table('invoices')->whereNull('deleted_at')->where('invoice_number', 'like', 'LEGACY-%')->count(),
            ],
            'piutang_terbuka_v1' => ['invoice' => (int) $legacyOpen->n, 'sisa' => (float) $legacyOpen->sisa, 'lewat_tempo' => (float) $legacyOpen->lewat],
            'arsip_v1' => DB::table('legacy_transaction_archives')
                ->selectRaw('source_name, table_name, COUNT(*) n, MAX(updated_at) terakhir')
                ->groupBy('source_name', 'table_name')->orderBy('source_name')->orderBy('table_name')->get(),
            'database_v1' => collect(self::V1)->map(fn ($prefix, $db) => $this->v1Exists($db, $prefix)
                ? ['ada' => true, 'penjualan_terakhir' => DB::scalar("SELECT MAX(sale_date) FROM `{$db}`.`{$prefix}_sales`"),
                    'pembayaran_terakhir' => DB::scalar("SELECT MAX(payment_date) FROM `{$db}`.`{$prefix}_sales_payment`")]
                : ['ada' => false]),
        ]);
    }

    /** Piutang terbuka dari invoice V1, dibandingkan dengan arsip migrasi dan database V1 yang masih ada di server. */
    public function legacyReceivables(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer' => ['nullable', 'string', 'max:100'],
            'invoice' => ['nullable', 'string', 'max:100'],
            'lewat' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $rows = DB::table('invoices as i')
            ->join('account_receivables as ar', 'ar.invoice_id', '=', 'i.id')
            ->join('customers as c', 'c.id', '=', 'ar.customer_id')
            ->leftJoin('sale_orders as so', 'so.id', '=', 'i.sale_order_id')
            ->leftJoin('legacy_transaction_archives as a', function ($join) {
                $join->on('a.source_name', '=', 'so.legacy_source_name')->on('a.legacy_id', '=', 'so.legacy_legacy_id')
                    ->where('a.table_name', 'sales')->where('a.row_kind', 'document');
            })
            ->where('i.invoice_number', 'like', 'LEGACY-INV-SO-%')
            ->whereNull('i.deleted_at')->whereNull('ar.deleted_at')->where('ar.remaining', '>', 0)
            ->when($validated['customer'] ?? null, fn ($q, $v) => $q->where('c.name', 'like', '%' . $v . '%'))
            ->when($validated['invoice'] ?? null, fn ($q, $v) => $q->where('i.invoice_number', 'like', '%' . $v . '%'))
            ->when($validated['lewat'] ?? false, fn ($q) => $q->where('i.due_date', '<', now()->toDateString()))
            ->orderBy('i.due_date')
            ->limit($validated['limit'] ?? 50)
            ->get([
                'c.name as customer', 'i.invoice_number', 'i.invoice_date', 'i.due_date', 'i.status as invoice_status',
                'ar.total', 'ar.paid', 'ar.remaining', 'ar.updated_at as ar_diperbarui',
                'so.legacy_source_name as v1_db', 'so.legacy_legacy_id as v1_id',
                'a.payment_status as arsip_status', 'a.updated_at as arsip_diperbarui',
            ]);

        $archivePaid = $this->archivePayments($rows);
        $live = $this->liveV1Sales($rows);

        $data = $rows->map(function ($r) use ($archivePaid, $live) {
            $key = $r->v1_db . ':' . $r->v1_id;
            $v1 = $live[$key] ?? null;

            return [
                'customer' => $r->customer,
                'invoice' => $r->invoice_number,
                'tanggal' => $r->invoice_date,
                'jatuh_tempo' => $r->due_date,
                'v2' => ['status' => $r->invoice_status, 'total' => (float) $r->total, 'dibayar' => (float) $r->paid, 'sisa' => (float) $r->remaining, 'diperbarui' => $r->ar_diperbarui],
                'arsip' => ['status' => $r->arsip_status, 'baris_bayar' => $archivePaid[$key]['n'] ?? 0, 'total_bayar' => $archivePaid[$key]['sum'] ?? 0.0, 'diperbarui' => $r->arsip_diperbarui],
                'v1_sekarang' => $v1,
                'temuan' => $this->finding((float) $r->remaining, (float) $r->total, $r->arsip_status, $archivePaid[$key]['sum'] ?? 0.0, $v1),
            ];
        });

        return response()->json(['jumlah' => $data->count(), 'sisa' => round($rows->sum('remaining'), 2), 'data' => $data]);
    }

    /** Rekap piutang terbuka dari invoice V1: per tahun jatuh tempo, per status bayar di V1, dan 25 customer terbesar. */
    public function legacyReceivablesSummary(): JsonResponse
    {
        $base = fn () => DB::table('invoices as i')
            ->join('account_receivables as ar', 'ar.invoice_id', '=', 'i.id')
            ->join('customers as c', 'c.id', '=', 'ar.customer_id')
            ->leftJoin('sale_orders as so', 'so.id', '=', 'i.sale_order_id')
            ->leftJoin('legacy_transaction_archives as a', function ($join) {
                $join->on('a.source_name', '=', 'so.legacy_source_name')->on('a.legacy_id', '=', 'so.legacy_legacy_id')
                    ->where('a.table_name', 'sales')->where('a.row_kind', 'document');
            })
            ->where('i.invoice_number', 'like', 'LEGACY-INV-SO-%')
            ->whereNull('i.deleted_at')->whereNull('ar.deleted_at')->where('ar.remaining', '>', 0);

        return response()->json([
            'per_tahun_jatuh_tempo' => $base()->selectRaw('YEAR(i.due_date) tahun, COUNT(*) n, SUM(ar.remaining) sisa')
                ->groupByRaw('YEAR(i.due_date)')->orderBy('tahun')->get(),
            'per_status_v1' => $base()->selectRaw("COALESCE(a.payment_status, '-') status_v1, COUNT(*) n, SUM(ar.remaining) sisa, SUM(ar.paid > 0) ada_bayar")
                ->groupBy('a.payment_status')->get(),
            'sisa_kecil_lunas_di_v1' => $base()->where('a.payment_status', 'Lunas')
                ->selectRaw('COUNT(*) n, COALESCE(SUM(ar.remaining),0) sisa')->first(),
            'customer_terbesar' => $base()->selectRaw('c.code, c.name, c.tipe_pembayaran, COUNT(*) n, SUM(ar.remaining) sisa, MIN(i.due_date) tertua, MAX(i.due_date) terbaru')
                ->groupBy('c.id', 'c.code', 'c.name', 'c.tipe_pembayaran')->orderByDesc('sisa')->limit(25)->get(),
        ]);
    }

    public function customers(Request $request): JsonResponse
    {
        $q = (string) $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']])['q'];
        $today = now()->toDateString();

        $rows = DB::table('customers as c')
            ->leftJoin('cabangs as cb', 'cb.id', '=', 'c.cabang_id')
            ->whereNull('c.deleted_at')
            ->where(fn ($w) => $w->where('c.name', 'like', '%' . $q . '%')->orWhere('c.code', 'like', '%' . $q . '%'))
            ->limit(20)
            ->get(['c.id', 'c.code', 'c.name', 'c.tipe_pembayaran', 'c.tempo_kredit', 'c.kredit_limit', 'cb.nama as cabang']);

        $ar = DB::table('account_receivables as ar')
            ->join('invoices as i', 'i.id', '=', 'ar.invoice_id')
            ->whereIn('ar.customer_id', $rows->pluck('id'))
            ->whereNull('ar.deleted_at')->whereNull('i.deleted_at')->where('ar.remaining', '>', 0)
            ->groupBy('ar.customer_id')
            ->selectRaw('ar.customer_id, COUNT(*) n, SUM(ar.remaining) sisa, SUM(CASE WHEN i.due_date < ? THEN ar.remaining ELSE 0 END) lewat, MIN(CASE WHEN i.due_date < ? THEN i.due_date END) tertua', [$today, $today])
            ->get()->keyBy('customer_id');

        return response()->json($rows->map(fn ($c) => (array) $c + ['piutang' => $ar[$c->id] ?? null]));
    }

    /** Daftar laporan legacy:migrasi-v1 dan isi laporan terakhir (atau ?file=nama). */
    public function migrationReports(Request $request): JsonResponse
    {
        $dir = (string) config('legacy.v1.report_dir');
        $files = collect(is_dir($dir) ? glob($dir . '/laporan-*.txt') : [])
            ->map(fn ($f) => ['file' => basename($f), 'ukuran' => filesize($f), 'diubah' => date('Y-m-d H:i:s', filemtime($f))])
            ->sortByDesc('diubah')->values();

        $wanted = basename((string) $request->query('file', $files->first()['file'] ?? ''));
        $path = $dir . '/' . $wanted;
        $content = $wanted !== '' && preg_match('/^laporan-[\w-]+\.txt$/', $wanted) && is_file($path)
            ? $this->mask($this->tail($path, 400))
            : null;

        return response()->json(['folder_ada' => is_dir($dir), 'laporan' => $files, 'isi' => ['file' => $content !== null ? $wanted : null, 'baris_terakhir' => $content]]);
    }

    /** Baris ERROR/CRITICAL terakhir dari storage/logs (pesan saja, tanpa stack trace), disamarkan. */
    public function errorLog(Request $request): JsonResponse
    {
        $limit = (int) ($request->validate(['limit' => ['nullable', 'integer', 'min:1', 'max:100']])['limit'] ?? 30);
        $files = glob(storage_path('logs/*.log')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));

        $entries = [];
        foreach (array_slice($files, 0, 3) as $file) {
            foreach (explode("\n", $this->tail($file, 4000)) as $line) {
                if (preg_match('/^\[(\d{4}-\d{2}-\d{2}[ T][\d:.]+)[^\]]*\] \w+\.(ERROR|CRITICAL|ALERT|EMERGENCY): (.*)$/', $line, $m)) {
                    $entries[] = ['waktu' => $m[1], 'level' => $m[2], 'file' => basename($file), 'pesan' => mb_substr($this->mask($m[3]), 0, 800)];
                }
            }
        }
        usort($entries, fn ($a, $b) => strcmp($b['waktu'], $a['waktu']));

        return response()->json(array_slice($entries, 0, $limit));
    }

    private function finding(float $remaining, float $total, ?string $archiveStatus, float $archivePaid, ?array $v1): string
    {
        if ($v1 === null) {
            return $archiveStatus === 'Lunas'
                ? 'Arsip V1 bilang Lunas tetapi baris pembayaran tidak ada di arsip; database V1 tidak tersedia di server untuk dicek.'
                : 'Database V1 tidak tersedia di server; hanya arsip yang bisa dibandingkan.';
        }
        $v1Remaining = round(max(0, $v1['total'] - $v1['total_bayar']), 2);
        if ($v1['total_bayar'] > $archivePaid + 0.5) {
            return 'V1 sekarang mencatat pembayaran lebih banyak dari arsip migrasi: pembayaran masuk V1 setelah arsip dibuat (migrasi perlu diperbarui).';
        }
        if ($v1['status'] === 'Lunas' && $v1['total_bayar'] + 0.5 < $v1['total']) {
            return 'V1 bilang Lunas tetapi tabel pembayaran V1 kurang dari total: pelunasan dicatat di luar tabel pembayaran V1.';
        }
        if (abs($v1Remaining - $remaining) <= 0.5) {
            return 'Sisa V2 sama dengan sisa di V1: piutang memang belum dibayar menurut V1.';
        }

        return 'Sisa V2 berbeda dengan V1 (V1: ' . number_format($v1Remaining, 0, ',', '.') . ', V2: ' . number_format($remaining, 0, ',', '.') . ').';
    }

    /** @return array<string, array{n:int, sum:float}> */
    private function archivePayments(Collection $rows): array
    {
        $out = [];
        foreach ($rows->whereNotNull('v1_id')->groupBy('v1_db') as $db => $group) {
            DB::table('legacy_transaction_archives')
                ->where('source_name', $db)->where('table_name', 'sales_payment')
                ->whereIn('parent_legacy_id', $group->pluck('v1_id'))
                ->get(['parent_legacy_id', 'payload'])
                ->each(function ($p) use ($db, &$out) {
                    $value = (float) (json_decode((string) $p->payload, true)['payment_value'] ?? 0);
                    if ($value <= 0) {
                        return;
                    }
                    $key = $db . ':' . $p->parent_legacy_id;
                    $out[$key]['n'] = ($out[$key]['n'] ?? 0) + 1;
                    $out[$key]['sum'] = round(($out[$key]['sum'] ?? 0) + $value, 2);
                });
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> data penjualan V1 saat ini, bila database V1 masih ada di server */
    private function liveV1Sales(Collection $rows): array
    {
        $out = [];
        foreach ($rows->whereNotNull('v1_id')->groupBy('v1_db') as $db => $group) {
            $prefix = self::V1[$db] ?? null;
            if (! $prefix || ! $this->v1Exists($db, $prefix)) {
                continue;
            }
            $ids = $group->pluck('v1_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $sales = DB::select(
                "SELECT s.id, s.payment_status, s.sale_status, s.sale_date, s.invoice_date, s.payment_due_date, s.lunas_date, s.total_sales,
                    (SELECT COUNT(*) FROM `{$db}`.`{$prefix}_sales_payment` p WHERE p.sale_id = s.id AND p.payment_value > 0) AS n_bayar,
                    (SELECT COALESCE(SUM(p.payment_value), 0) FROM `{$db}`.`{$prefix}_sales_payment` p WHERE p.sale_id = s.id AND p.payment_value > 0) AS total_bayar,
                    (SELECT MAX(p.payment_date) FROM `{$db}`.`{$prefix}_sales_payment` p WHERE p.sale_id = s.id) AS bayar_terakhir
                 FROM `{$db}`.`{$prefix}_sales` s WHERE s.id IN ({$marks})",
                $ids
            );
            foreach ($sales as $s) {
                $out[$db . ':' . $s->id] = [
                    'status' => $s->payment_status, 'status_penjualan' => $s->sale_status, 'tanggal' => $s->sale_date,
                    'tanggal_invoice' => $s->invoice_date, 'jatuh_tempo' => $s->payment_due_date, 'tanggal_lunas' => $s->lunas_date,
                    'total' => (float) $s->total_sales, 'baris_bayar' => (int) $s->n_bayar, 'total_bayar' => (float) $s->total_bayar,
                    'bayar_terakhir' => $s->bayar_terakhir,
                ];
            }
        }

        return $out;
    }

    private function v1Exists(string $db, string $prefix): bool
    {
        return (bool) DB::scalar('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$db, $prefix . '_sales']);
    }

    private function pendingMigrations(): array
    {
        $ran = DB::table('migrations')->pluck('migration')->all();
        $files = array_map(fn ($f) => basename($f, '.php'), glob(database_path('migrations/*.php')) ?: []);

        return array_values(array_diff($files, $ran));
    }

    private function gitHead(): ?string
    {
        $head = @file_get_contents(base_path('.git/HEAD'));
        if ($head === false) {
            return null;
        }
        $head = trim($head);
        if (str_starts_with($head, 'ref: ')) {
            $ref = substr($head, 5);
            $sha = @file_get_contents(base_path('.git/' . $ref));

            return $ref . ' ' . ($sha !== false ? substr(trim($sha), 0, 10) : '(packed)');
        }

        return substr($head, 0, 10);
    }

    private function tail(string $file, int $lines): string
    {
        $size = filesize($file) ?: 0;
        $handle = fopen($file, 'rb');
        if (! $handle) {
            return '';
        }
        $chunk = min($size, $lines * 400);
        fseek($handle, -$chunk, SEEK_END);
        $text = (string) fread($handle, $chunk);
        fclose($handle);

        return implode("\n", array_slice(explode("\n", $text), -$lines));
    }

    /** Samarkan email, deretan angka panjang (telepon/NIK/rekening) dan isi binding SQL. */
    private function mask(string $text): string
    {
        $text = preg_replace('/[\w.+-]+@[\w-]+\.[\w.]+/', '[email]', $text) ?? $text;
        $text = preg_replace('/(?<![\d.,])\+?\d[\d -]{7,}\d(?![\d.,])/', '[angka]', $text) ?? $text;

        return preg_replace('/(Database: [^,]*, )?SQL: .*?\)(?=\s*(\{|$))/s', 'SQL: (disembunyikan))', $text) ?? $text;
    }
}
