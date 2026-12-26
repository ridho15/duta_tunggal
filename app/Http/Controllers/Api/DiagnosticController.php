<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pemeriksaan hanya-baca untuk tim pengembang (lihat config/diagnostics.php). Endpoint /sql menerima satu query baca
 * di sesi READ ONLY (mati kecuali DIAGNOSTIC_SQL=true); endpoint lain hanya query tetap.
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
            ->where(function ($q) {
                foreach (\App\Models\Invoice::migratedNumberPrefixes() as $prefix) {
                    $q->orWhere('i.invoice_number', 'like', $prefix . '%');
                }
            })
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
                'invoice_v1' => DB::table('invoices')->whereNull('deleted_at')->where(function ($q) {
                    foreach (\App\Models\Invoice::migratedNumberPrefixes() as $prefix) {
                        $q->orWhere('invoice_number', 'like', $prefix . '%');
                    }
                })->count(),
            ],
            'piutang_terbuka_v1' => ['invoice' => (int) $legacyOpen->n, 'sisa' => (float) $legacyOpen->sisa, 'lewat_tempo' => (float) $legacyOpen->lewat],
            'arsip_v1' => DB::table('transaction_archives')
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
            ->leftJoin('transaction_archives as a', function ($join) {
                $join->on('a.source_name', '=', 'so.legacy_source_name')->on('a.legacy_id', '=', 'so.legacy_legacy_id')
                    ->where('a.table_name', 'sales')->where('a.row_kind', 'document');
            })
            ->where(function ($q) {
                foreach (\App\Models\Invoice::migratedNumberPrefixes() as $prefix) {
                    $q->orWhere('i.invoice_number', 'like', $prefix . 'INV-SO-%');
                }
            })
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
            ->leftJoin('transaction_archives as a', function ($join) {
                $join->on('a.source_name', '=', 'so.legacy_source_name')->on('a.legacy_id', '=', 'so.legacy_legacy_id')
                    ->where('a.table_name', 'sales')->where('a.row_kind', 'document');
            })
            ->where(function ($q) {
                foreach (\App\Models\Invoice::migratedNumberPrefixes() as $prefix) {
                    $q->orWhere('i.invoice_number', 'like', $prefix . 'INV-SO-%');
                }
            })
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

    /**
     * Kartu stok satu produk di satu gudang: stok tercatat sekarang, kunci stok (reservasi) yang aktif, dan riwayat gerakan stok +
     * peristiwa kunci/lepas stok pada rentang tanggal. `selisih_tanpa_gerakan` ≠ 0 berarti stok pernah diubah langsung tanpa
     * gerakan stok (mis. impor stok V1/stok awal).
     */
    public function stockCard(Request $request): JsonResponse
    {
        $input = $request->validate([
            'produk' => ['required', 'string', 'max:100'],
            'gudang' => ['required', 'string', 'max:100'],
            'dari' => ['nullable', 'date'],
            'sampai' => ['nullable', 'date', 'after_or_equal:dari'],
        ]);
        $from = \Carbon\Carbon::parse($input['dari'] ?? now()->subDays(30))->startOfDay();
        $to = \Carbon\Carbon::parse($input['sampai'] ?? now())->endOfDay();

        $products = $this->matchRows('products', $input['produk'], ['sku'], ['id', 'sku', 'name']);
        $warehouses = $this->matchRows('warehouses', $input['gudang'], ['kode'], ['id', 'kode', 'name']);
        if ($products->count() !== 1 || $warehouses->count() !== 1) {
            return response()->json([
                'pesan' => 'Produk dan gudang harus cocok tepat satu. Ulangi dengan id, kode, atau nama yang lebih lengkap.',
                'produk_cocok' => $products, 'gudang_cocok' => $warehouses,
            ], 422);
        }
        $product = $products->first();
        $warehouse = $warehouses->first();
        $pair = fn ($q, string $alias = '') => $q->where($alias . 'product_id', $product->id)->where($alias . 'warehouse_id', $warehouse->id);

        $stocks = $pair(DB::table('inventory_stocks'))->whereNull('deleted_at')
            ->get(['rak_id', 'qty_available', 'qty_reserved', 'updated_at']);

        $signed = 'CASE WHEN type IN (' . $this->quoted(\App\Models\StockMovement::IN_TYPES) . ') THEN quantity '
            . 'WHEN type IN (' . $this->quoted(\App\Models\StockMovement::OUT_TYPES) . ') THEN -quantity ELSE 0 END';
        $movements = $pair(DB::table('stock_movements'))->whereNull('deleted_at');
        $netAll = (float) (clone $movements)->sum(DB::raw($signed));
        $netAfter = (float) (clone $movements)->where('date', '>', $to)->sum(DB::raw($signed));
        $netBefore = (float) (clone $movements)->where('date', '<', $from)->sum(DB::raw($signed));
        $physical = (float) $stocks->sum('qty_available');

        $rows = (clone $movements)->whereBetween('date', [$from, $to])->orderBy('date')->orderBy('id')->limit(300)
            ->get(['id', 'date', 'type', 'quantity', 'rak_id', 'from_model_type', 'from_model_id', 'notes', 'created_at', 'created_by']);
        $balance = $netBefore;
        $rows = $rows->map(function ($m) use (&$balance) {
            $delta = in_array($m->type, \App\Models\StockMovement::IN_TYPES, true) ? (float) $m->quantity
                : (in_array($m->type, \App\Models\StockMovement::OUT_TYPES, true) ? -(float) $m->quantity : 0.0);
            $balance += $delta;

            return [
                'tanggal' => $m->date, 'dicatat' => $m->created_at, 'jenis' => $m->type, 'masuk_keluar' => $delta, 'saldo_dari_gerakan' => round($balance, 4),
                'dokumen' => $m->from_model_type ? class_basename($m->from_model_type) . ' #' . $m->from_model_id : null,
                'nomor_dokumen' => $this->documentNumber($m->from_model_type, $m->from_model_id),
                'rak_id' => $m->rak_id, 'oleh_user_id' => $m->created_by, 'catatan' => $m->notes ? mb_substr($this->mask((string) $m->notes), 0, 200) : null,
            ];
        });

        $reservations = $pair(DB::table('stock_reservations as r'), 'r.')
            ->leftJoin('delivery_orders as d', 'd.id', '=', 'r.delivery_order_id')
            ->leftJoin('sale_orders as s', 's.id', '=', 'r.sale_order_id')
            ->get(['r.quantity', 'd.do_number', 'd.status as do_status', 's.so_number', 'r.stock_transfer_item_id', 'r.material_issue_id', 'r.created_at']);

        $events = $pair(DB::table('stock_reservation_events as e'), 'e.')
            ->leftJoin('delivery_orders as d', 'd.id', '=', 'e.delivery_order_id')
            ->leftJoin('sale_orders as s', 's.id', '=', 'e.sale_order_id')
            ->whereBetween('e.created_at', [$from, $to])->orderBy('e.id')->limit(200)
            ->get(['e.created_at as waktu', 'e.event', 'e.quantity', 'd.do_number', 's.so_number', 'e.reason', 'e.actor_id']);

        return response()->json([
            'produk' => $product, 'gudang' => $warehouse,
            'rentang' => [$from->toDateString(), $to->toDateString()],
            'stok_sekarang' => [
                'fisik' => $physical, 'dikunci' => (float) $stocks->sum('qty_reserved'),
                'bebas' => $physical - (float) $stocks->sum('qty_reserved'), 'per_rak' => $stocks,
            ],
            'saldo_dari_gerakan' => ['awal_rentang' => $netBefore, 'akhir_rentang' => $netAll - $netAfter, 'seluruhnya' => $netAll],
            'selisih_tanpa_gerakan' => round($physical - $netAll, 4),
            'kunci_aktif' => $reservations,
            'gerakan' => $rows,
            'gerakan_terpotong' => $rows->count() === 300,
            'kunci_lepas' => $events->map(fn ($e) => (array) $e + ['reason' => $e->reason ? mb_substr($this->mask((string) $e->reason), 0, 200) : null]),
        ]);
    }

    /** Cari baris aktif menurut id, kode persis, atau potongan nama (maks. 10). */
    private function matchRows(string $table, string $term, array $codeColumns, array $columns): Collection
    {
        $base = DB::table($table)->whereNull('deleted_at');
        if (ctype_digit($term) && ($row = (clone $base)->where('id', (int) $term)->first($columns))) {
            return collect([$row]);
        }
        $exact = (clone $base)->where(fn ($w) => collect($codeColumns)->each(fn ($c) => $w->orWhere($c, $term)))
            ->orWhere(fn ($w) => $w->whereNull('deleted_at')->where('name', $term))->limit(10)->get($columns);

        return $exact->isNotEmpty() ? $exact : (clone $base)->where('name', 'like', '%' . $term . '%')->limit(10)->get($columns);
    }

    private function quoted(array $values): string
    {
        return implode(',', array_map(fn ($v) => DB::getPdo()->quote($v), $values));
    }

    /** Nomor dokumen sumber gerakan stok (kolom nomor yang umum), bila ada. */
    private function documentNumber(?string $type, $id): ?string
    {
        if (! $type || ! $id || ! class_exists($type) || ! is_subclass_of($type, \Illuminate\Database\Eloquent\Model::class)) {
            return null;
        }
        $table = (new $type)->getTable();
        foreach (['do_number', 'sj_number', 'transfer_number', 'adjustment_number', 'number', 'code', 'receipt_number', 'so_number'] as $column) {
            if (\Illuminate\Support\Facades\Schema::hasColumn($table, $column)) {
                return DB::table($table)->where('id', $id)->value($column);
            }
        }

        return null;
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
            DB::table('transaction_archives')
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

    /** Kolom rahasia yang tidak boleh disebut di query dan selalu disamarkan di hasil. */
    // Kolom rahasia: disamarkan di output & query yang menyebutnya ditolak. \b pada nama pendek (token/salt/otp/cvv/pin)
    // agar tidak over-match kolom umum (mis. "shipping" tak mengandung kata "pin", "key"/"value" sengaja tak disaring).
    private const SECRET_COLUMNS = '/(password|passwd|passphrase|pass_hash|remember_token|two_factor_\w*|api_token|access_token|refresh_token|reset_token|verification_token|\btoken\b|private_key|signing_key|secret|credential|\bsalt\b|\botp\b|\bcvv\b|\bpin\b)/i';

    /**
     * Satu query baca di sesi MySQL READ ONLY (DIAGNOSTIC_SQL=true). Ditolak: lebih dari satu perintah, perintah selain
     * SELECT/WITH/SHOW/DESCRIBE/EXPLAIN, fungsi berkas/kunci/tunda, dan penyebutan kolom rahasia. Maks 1000 baris.
     */
    public function sql(Request $request): JsonResponse
    {
        if (! config('diagnostics.sql.enabled')) {
            return response()->json(['message' => 'Query SQL diagnostik belum diaktifkan. Isi DIAGNOSTIC_SQL=true di .env server lalu php artisan optimize:clear.'], 403);
        }

        // Default-tolak bila tak ada user DB khusus hak SELECT: jangan diam-diam jalan sebagai user aplikasi berhak penuh.
        if (blank(config('diagnostics.sql.username')) && ! config('diagnostics.sql.allow_app_user')) {
            return response()->json(['message' => 'Query SQL diagnostik butuh user database khusus hak SELECT. '
                . 'Solusi: isi DIAGNOSTIC_DB_USERNAME & DIAGNOSTIC_DB_PASSWORD di .env (user MySQL yang hanya punya hak SELECT). '
                . 'Bila memang sengaja memakai user aplikasi, set DIAGNOSTIC_SQL_ALLOW_APP_USER=true.'], 403);
        }

        $validated = $request->validate(['q' => ['required', 'string', 'max:20000']]);
        $sql = rtrim(trim($validated['q']), "; \t\n\r");

        if ($reason = $this->rejectSql($sql)) {
            return response()->json(['message' => $reason], 422);
        }

        $name = 'diagnostik_sql';
        $base = config('database.connections.' . config('database.default'));
        config(["database.connections.{$name}" => array_merge($base, array_filter([
            'username' => config('diagnostics.sql.username'),
            'password' => config('diagnostics.sql.password'),
        ], fn ($v) => filled($v)))]);

        $maxRows = (int) config('diagnostics.sql.max_rows', 1000);
        $started = microtime(true);
        try {
            $pdo = DB::connection($name)->getPdo();
            $pdo->exec('SET SESSION TRANSACTION READ ONLY');
            $timeout = (int) config('diagnostics.sql.timeout_seconds', 20);
            foreach (['SET SESSION max_execution_time = ' . ($timeout * 1000), 'SET SESSION max_statement_time = ' . $timeout] as $limit) {
                try {
                    $pdo->exec($limit);   // MySQL memakai yang pertama, MariaDB yang kedua; yang tidak dikenal diabaikan
                } catch (\Throwable) {
                }
            }

            $stmt = $pdo->query($sql);
            $rows = [];
            $truncated = false;
            while (($row = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
                if (count($rows) >= $maxRows) {
                    $truncated = true;
                    break;
                }
                foreach ($row as $col => $val) {
                    if (preg_match(self::SECRET_COLUMNS, (string) $col)) {
                        $row[$col] = $val === null ? null : '***';
                    }
                }
                $rows[] = $row;
            }
            $stmt->closeCursor();
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Query gagal dijalankan: ' . $this->mask($e->getMessage())], 422);
        } finally {
            DB::purge($name);
        }

        \Illuminate\Support\Facades\Log::info('diagnostik: sql', ['ip' => $request->ip(), 'sql' => mb_substr($sql, 0, 2000), 'baris' => count($rows)]);

        return response()->json([
            'baris' => count($rows),
            'terpotong' => $truncated,
            'maks_baris' => $maxRows,
            'detik' => round(microtime(true) - $started, 3),
            'data' => $rows,
        ]);
    }

    /** Alasan menolak query, atau null bila boleh dijalankan. */
    private function rejectSql(string $sql): ?string
    {
        // Abaikan isi string literal saat memeriksa titik koma & kata terlarang, agar teks seperti 'a;b' tidak salah ditolak.
        $code = preg_replace("/'(?:[^'\\\\]|\\\\.)*'|\"(?:[^\"\\\\]|\\\\.)*\"/s", "''", $sql);
        $code = preg_replace('/--[^\n]*|#[^\n]*|\/\*.*?\*\//s', ' ', (string) $code);

        if (str_contains((string) $code, ';')) {
            return 'Hanya satu perintah per permintaan (tanpa titik koma di tengah).';
        }
        if (! preg_match('/^\s*\(?\s*(select|with|show|describe|desc|explain)\b/i', (string) $code)) {
            return 'Hanya query baca yang diizinkan: SELECT, WITH, SHOW, DESCRIBE, atau EXPLAIN.';
        }
        if (preg_match('/\b(into\s+(outfile|dumpfile|@)|load_file|sleep|benchmark|get_lock|release_lock|is_used_lock|for\s+update|lock\s+in\s+share\s+mode|insert|update|delete|replace\s+into|drop|alter|create|truncate|grant|revoke|rename|call|handler|load\s+data|set\s+@)\b/i', (string) $code, $m)) {
            return 'Perintah "' . strtoupper(trim($m[1])) . '" tidak diizinkan di query diagnostik (hanya baca).';
        }
        // Alias UNION/subquery bisa mengganti nama kolom rahasia, jadi tabel berisi kredensial ditolak utuh (audit 24 Des 2026).
        if (! preg_match('/^\s*\(?\s*(show|describe|desc|explain)\b/i', (string) $code) && preg_match('/\\b(?:(?:from|join)\\s+`?(?:\\w+`?\\.`?)?(\\w*user\\w*|sessions?|password_reset\\w*|personal_access_tokens|oauth_\\w+|cache\\w*)|,\\s*`?(users?|sessions|password_reset_tokens|personal_access_tokens))`?\\b/i', (string) $code, $m)) {
            return 'Tabel "'.($m[1] ?: ($m[2] ?? '')).'" berisi data login dan tidak boleh dibaca lewat diagnostik.';
        }
        if (preg_match(self::SECRET_COLUMNS, $sql, $m)) {
            return 'Kolom rahasia "' . $m[1] . '" tidak boleh dibaca lewat diagnostik.';
        }

        return null;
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
        $handle = $size > 0 ? fopen($file, 'rb') : false;   // log kosong (mis. baru dirotasi): fread(0) error di PHP 8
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
