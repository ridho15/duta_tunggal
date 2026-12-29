<?php

namespace App\Http\Controllers\Penjualan;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\Cabang;
use App\Services\Coretax\CoretaxFakturExport;
use App\Support\Access;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use ZipArchive;

/**
 * Ekspor Faktur Pajak (Coretax): pilih invoice penjualan kena PPN per tanggal, unduh file impor Coretax
 * Single (satu file per faktur, beberapa faktur = .zip) atau Multi (gabungan satu file). Akses lewat checklist (EnforceAccess).
 */
class CoretaxExportController extends Controller
{
    public function __construct(private CoretaxFakturExport $export)
    {
    }

    /** Pengguna terikat satu cabang hanya melihat cabangnya (pola laporan owner). */
    private static function seesAllBranches(): bool
    {
        $user = Auth::user();

        return $user && (in_array('all', (array) ($user->manage_type ?? []), true) || ! $user->cabang_id || Access::isSuper($user));
    }

    /** Aksi unduh / pengaturan hanya untuk yang juga boleh membuka halaman (checklist memberi aksi non-Lihat ke semua peran). */
    private static function requireView(): void
    {
        abort_unless(Access::allows('penjualan.coretax.view'), 403,
            'Anda tidak memiliki akses: Ekspor Faktur Pajak (Coretax). Solusi: minta Owner / Super Admin mencentang akses ini di Pengaturan → Peran & Hak Akses.');
    }

    private function filters(Request $request): array
    {
        $data = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'cabang_id' => ['nullable', 'integer'],
            'belum' => ['nullable', 'boolean'],
            'tampilkan_dikecualikan' => ['nullable', 'boolean'],
        ], [
            'date_to.after_or_equal' => 'Tanggal "sampai" harus sama atau setelah tanggal "dari". Ubah salah satu tanggal lalu tampilkan lagi.',
            'date_from.date' => 'Tanggal "dari" tidak valid. Pilih tanggal dari kalender.',
            'date_to.date' => 'Tanggal "sampai" tidak valid. Pilih tanggal dari kalender.',
        ]);

        return [
            'date_from' => $data['date_from'] ?? now()->startOfMonth()->toDateString(),
            'date_to' => $data['date_to'] ?? now()->endOfMonth()->toDateString(),
            'cabang_id' => self::seesAllBranches() ? ($data['cabang_id'] ?? null)
                : (in_array((int) ($data['cabang_id'] ?? 0), Auth::user()->cabangIds(), true) ? (int) $data['cabang_id'] : (int) Auth::user()->cabang_id),
            'belum' => (bool) ($data['belum'] ?? false),
            'tampilkan_dikecualikan' => (bool) ($data['tampilkan_dikecualikan'] ?? false),
        ];
    }

    public function index(Request $request): View
    {
        $filters = $this->filters($request);
        $mode = in_array($request->query('mode'), ['single', 'multi'], true) ? $request->query('mode') : 'multi';

        $invoices = $this->export->query($filters)->paginate(25)->withQueryString();
        $checks = [];
        foreach ($invoices as $invoice) {
            $checks[$invoice->id] = $this->export->build($invoice);
        }

        // Ringkasan seluruh filter (bukan hanya halaman ini): berapa yang siap diunduh
        $ready = 0;
        $this->export->query($filters)->reorder()->chunkById(200, function ($chunk) use (&$ready) {
            foreach ($chunk as $invoice) {
                $ready += $this->export->build($invoice)['faktur'] !== null ? 1 : 0;
            }
        });

        $excludedKeywords = CoretaxFakturExport::excludedCustomers();
        $excludedCount = 0;
        if ($excludedKeywords !== []) {
            $excludedQuery = $this->export->query(array_merge($filters, ['tampilkan_dikecualikan' => true]));
            $excludedCount = CoretaxFakturExport::applyExclusions($excludedQuery, $excludedKeywords, onlyExcluded: true)->count();
        }

        return view('penjualan.coretax.index', [
            'title' => 'Ekspor Faktur Pajak',
            'filters' => $filters,
            'mode' => $mode,
            'invoices' => $invoices,
            'checks' => $checks,
            'total' => $invoices->total(),
            'ready' => $ready,
            'allBranches' => self::seesAllBranches(),
            'branches' => self::seesAllBranches() ? Cabang::query()->orderBy('nama')->get(['id', 'nama'])
                : (count(Auth::user()->cabangIds()) > 1 ? Cabang::query()->whereIn('id', Auth::user()->cabangIds())->orderBy('nama')->get(['id', 'nama']) : collect()),
            'ongkirUnit' => CoretaxFakturExport::ongkirUnitCode(),
            'canSettings' => Access::allows('penjualan.coretax.settings'),
            'facilityCodes' => CoretaxFakturExport::facilityCodes(),
            'excludedKeywords' => $excludedKeywords,
            'excludedCount' => $excludedCount,
        ]);
    }

    public function download(Request $request): BinaryFileResponse|RedirectResponse
    {
        self::requireView();
        $filters = $this->filters($request);
        $data = $request->validate([
            'mode' => ['required', 'in:single,multi'],
            'all' => ['nullable', 'boolean'],
            'ids' => ['nullable', 'array'],
            'ids.*' => ['integer'],
        ], ['mode.required' => 'Pilih jenis file: Single atau Multi (gabungan).']);
        $all = (bool) ($data['all'] ?? false);
        $ids = array_values(array_unique(array_map('intval', $data['ids'] ?? [])));
        $back = fn (string $message) => redirect()->route('penjualan.coretax.index', array_filter([
            'date_from' => $filters['date_from'], 'date_to' => $filters['date_to'], 'cabang_id' => $filters['cabang_id'],
            'belum' => $filters['belum'] ? 1 : null,
            'tampilkan_dikecualikan' => $filters['tampilkan_dikecualikan'] ? 1 : null,
            'mode' => $data['mode'],
        ]))->with('error', $message);

        if (! $all && $ids === []) {
            return $back('Belum ada faktur yang dipilih. Centang faktur berstatus Siap, atau pakai tombol "Unduh semua yang siap".');
        }

        $query = $this->export->query($filters);
        if (! $all) {
            $query->whereIn('id', $ids);
        }

        $fakturs = [];
        $blocked = [];
        foreach ($query->get() as $invoice) {
            $built = $this->export->build($invoice);
            if ($built['faktur'] === null) {
                $blocked[] = $invoice->invoice_number . ': ' . $built['reasons'][0]['text'] . (count($built['reasons']) > 1 ? ' (+' . (count($built['reasons']) - 1) . ' lainnya)' : '');
            } else {
                $fakturs[] = $built['faktur'];
            }
        }

        if (! $all && $blocked !== []) {
            return $back('Faktur berikut datanya belum lengkap sehingga tidak bisa diekspor: ' . implode('; ', $blocked)
                . '. Solusi: lengkapi data lewat tautan di kolom Status, atau hapus centangnya.');
        }
        if ($fakturs === []) {
            return $back($all
                ? 'Tidak ada faktur berstatus Siap pada filter ini. Lengkapi data faktur yang berstatus "Data kurang" lewat tautan di kolom Status.'
                : 'Faktur yang dipilih tidak ditemukan pada filter ini (mungkin sudah dibatalkan atau di luar tanggal). Muat ulang halaman lalu pilih lagi.');
        }
        if (count($fakturs) > CoretaxFakturExport::MAX_PER_DOWNLOAD) {
            return $back('Terlalu banyak faktur dalam satu unduhan (' . count($fakturs) . '), maksimal ' . CoretaxFakturExport::MAX_PER_DOWNLOAD
                . '. Persempit rentang tanggal lalu unduh per bagian.');
        }
        if ($data['mode'] === 'multi' && count(array_unique(array_column($fakturs, 'seller_npwp'))) > 1) {
            return $back('File gabungan hanya boleh untuk satu NPWP penjual, sedangkan faktur terpilih berasal dari cabang dengan NPWP berbeda. '
                . 'Solusi: pilih satu cabang di filter, atau pakai mode Single.');
        }

        try {
            [$path, $name] = $this->makeFile($fakturs, $data['mode']);
        } catch (Throwable $e) {
            report($e);

            return $back('File Coretax gagal dibuat: ' . $e->getMessage() . '. Coba lagi; bila tetap gagal, hubungi admin sistem (cek ruang disk server dan ekstensi PHP zip).');
        }

        // Penanda sudah diekspor (tanpa event model: tidak ada jurnal / nilai faktur yang tersentuh). Ekspor ulang tetap boleh.
        DB::table('invoices')->whereIn('id', array_column($fakturs, 'invoice_id'))->update(['coretax_exported_at' => now()]);

        return response()->download($path, $name)->deleteFileAfterSend();
    }

    /** @return array{0: string, 1: string} path sementara dan nama file unduhan */
    private function makeFile(array $fakturs, string $mode): array
    {
        $dir = storage_path('app/coretax-tmp');
        File::ensureDirectoryExists($dir);
        $tmp = $dir . '/' . uniqid('coretax-', true);
        $count = count($fakturs);

        if ($mode === 'multi' || $count === 1) {
            $name = $count === 1 && $mode === 'single'
                ? CoretaxFakturExport::fileName($fakturs[0]['referensi'])
                : CoretaxFakturExport::fileName($count . 'faktur');
            $this->export->write($fakturs, $tmp . '.xlsx');

            return [$tmp . '.xlsx', $name];
        }

        $zip = new ZipArchive();
        if ($zip->open($tmp . '.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('arsip zip tidak bisa dibuat di ' . $dir);
        }
        $parts = [];
        $used = [];
        foreach ($fakturs as $i => $faktur) {
            $part = $tmp . '-' . $i . '.xlsx';
            $this->export->write([$faktur], $part);
            $entry = CoretaxFakturExport::fileName($faktur['referensi']);
            $entry = isset($used[$entry]) ? str_replace('.xlsx', '-' . $i . '.xlsx', $entry) : $entry;
            $used[$entry] = true;
            $zip->addFile($part, $entry);
            $parts[] = $part;
        }
        $zip->close();
        foreach ($parts as $part) {
            @unlink($part);
        }

        return [$tmp . '.zip', CoretaxFakturExport::fileName($count . 'faktur', 'zip')];
    }

    public function settings(Request $request): RedirectResponse
    {
        self::requireView();
        $request->merge(['ongkir_unit_code' => strtoupper(trim((string) $request->input('ongkir_unit_code', '')))]);
        $data = $request->validate([
            'ongkir_unit_code' => ['required', \Illuminate\Validation\Rule::in(array_keys(config('coretax.units')))],
        ], [
            'ongkir_unit_code.required' => 'Pilih kode satuan ongkir dari daftar Coretax.',
            'ongkir_unit_code.in' => 'Kode satuan ongkir tidak ada di daftar resmi Coretax. Pilih dari daftar.',
        ]);
        AppSetting::set(CoretaxFakturExport::ONGKIR_UNIT_SETTING, $data['ongkir_unit_code'], 'Kode satuan Coretax untuk baris Ongkos Kirim (jasa) di Ekspor Faktur Pajak');

        return back()->with('success', "Kode satuan Coretax untuk ongkos kirim disimpan: {$data['ongkir_unit_code']}.");
    }

    /** Kode Coretax per alasan PPN 0% (invoice customer bebas PPN, Ko Handy 5 Des 2026). */
    public function facility(Request $request): RedirectResponse
    {
        self::requireView();
        $codes = [];
        $errors = [];
        foreach (\App\Http\Controllers\Penjualan\SalesInvoiceController::PPN_EXEMPT_REASONS as $i => $reason) {
            $row = (array) $request->input("facility.{$i}", []);
            $kode = (string) ($row['kode_transaksi'] ?? '');
            $ket = strtoupper(trim((string) ($row['keterangan'] ?? '')));
            $cap = strtoupper(trim((string) ($row['cap'] ?? '')));
            if ($kode !== '' && ! isset(CoretaxFakturExport::FACILITY_TRANSACTION_CODES[$kode])) {
                $errors["facility.{$i}.kode_transaksi"] = "Kode transaksi untuk {$reason} tidak dikenal. Pilih 02, 03, 07 atau 08.";
            }
            foreach (['keterangan' => [$ket, 'Keterangan Tambahan'], 'cap' => [$cap, 'Cap Fasilitas']] as $field => [$value, $label]) {
                if (CoretaxFakturExport::needsFacilityDetail($kode) && $value === '') {
                    $errors["facility.{$i}.{$field}"] = "{$label} untuk {$reason} wajib diisi karena kode {$kode}. Salin kodenya dari daftar resmi Coretax.";
                } elseif ($value !== '' && ! preg_match('/^[A-Z]{2}\.\d{5}$/', $value)) {
                    $errors["facility.{$i}.{$field}"] = "{$label} untuk {$reason} tidak sesuai format kode Coretax (contoh bentuk: XX.00000). Salin persis dari daftar resmi Coretax.";
                }
            }
            $codes[$reason] = ['kode_transaksi' => $kode !== '' ? $kode : null, 'keterangan' => $ket !== '' ? $ket : null, 'cap' => $cap !== '' ? $cap : null];
        }
        if ($errors !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
        AppSetting::set(CoretaxFakturExport::FACILITY_SETTING, json_encode($codes), 'Kode Coretax per alasan PPN 0% (kode transaksi, keterangan tambahan, cap fasilitas)');

        return back()->with('success', 'Kode Coretax untuk invoice PPN 0% disimpan.');
    }

    /** Daftar kata kunci customer/marketplace yang dikecualikan dari ekspor Coretax. */
    public function exclusions(Request $request): RedirectResponse
    {
        self::requireView();
        $raw = (string) $request->input('excluded_customers', '');
        $parts = preg_split('/[\r\n,;]+/', $raw) ?: [];
        $list = CoretaxFakturExport::normalizeExcludedList($parts);

        if (count($list) > 50) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'excluded_customers' => 'Maksimal 50 kata kunci pengecualian.',
            ]);
        }

        foreach ($list as $kw) {
            if (mb_strlen($kw) < 3) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'excluded_customers' => "Kata kunci \"{$kw}\" terlalu pendek (minimal 3 karakter) agar tidak menyembunyikan faktur lain secara tidak sengaja.",
                ]);
            }
            if (mb_strlen($kw) > 100) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'excluded_customers' => "Kata kunci \"{$kw}\" terlalu panjang (maksimal 100 karakter).",
                ]);
            }
            if (preg_match('/[%_\\\\]/', $kw)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'excluded_customers' => "Kata kunci \"{$kw}\" tidak boleh mengandung karakter %, _, atau \\.",
                ]);
            }
        }

        AppSetting::set(
            CoretaxFakturExport::EXCLUDED_CUSTOMERS_SETTING,
            json_encode($list),
            'Daftar kata kunci customer/marketplace yang dikecualikan dari Ekspor Faktur Pajak Coretax'
        );

        $msg = $list === []
            ? 'Pengecualian customer / marketplace dikosongkan. Semua faktur kena PPN akan tampil.'
            : 'Pengecualian Ekspor Faktur Pajak disimpan: ' . implode(', ', $list) . '.';

        return back()->with('success', $msg);
    }
}
