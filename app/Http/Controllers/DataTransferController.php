<?php

namespace App\Http\Controllers;

use App\Exports\PageDataExport;
use App\Support\Access;
use App\Support\DataTransfer;
use App\Support\TransactionImport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Export / Import Excel-CSV semua halaman data, khusus Owner / Super Admin (keputusan Ko Handy 27 Nov 2026).
 * Import hanya data master; dua langkah: periksa dulu, lalu proses.
 */
class DataTransferController extends Controller
{
    /** Export: centang Export + boleh membuka halaman datanya (tidak bisa mengambil data halaman lain lewat URL). */
    private function authorizeExport(string $page): void
    {
        abort_unless(Access::canExport(), 403,
            'Anda tidak memiliki akses: Export Excel/CSV. Solusi: minta Owner mencentang "Export / Import Excel > Export" di Peran & Hak Akses.');
        $this->authorizePage($page);
    }

    private function authorizeImport(string $page): void
    {
        abort_unless(Access::canImport(), 403,
            'Anda tidak memiliki akses: Import Excel/CSV. Solusi: minta Owner mencentang "Export / Import Excel > Import" di Peran & Hak Akses.');
        $this->authorizePage($page);
        // Import menambah/mengubah data: centang Lihat saja tidak cukup (audit keamanan 24 Des 2026)
        $user = auth()->user();
        abort_unless(Access::isSuper($user) || Access::allows("{$page}.create", $user) || Access::allows("{$page}.update", $user), 403,
            'Import Excel menambah atau mengubah data, jadi perlu centang Tambah atau Ubah di halaman ini. Solusi: minta Owner mencentangnya di Peran & Hak Akses.');
    }

    private function authorizePage(string $page): void
    {
        $user = auth()->user();
        abort_unless(Access::isSuper($user) || Access::allowsAnyOnPage($page, $user), 403,
            'Anda tidak memiliki akses ke halaman data ini. Solusi: minta Owner mencentang halaman tersebut di Peran & Hak Akses.');
    }

    public function export(Request $request, string $page): BinaryFileResponse|RedirectResponse
    {
        $this->authorizeExport($page);
        DataTransfer::dataset($page);
        $data = $request->validate([
            'format' => ['nullable', 'in:xlsx,csv'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ], ['to.after_or_equal' => 'Tanggal "sampai" harus sama atau setelah tanggal "dari".']);

        $format = $data['format'] ?? 'xlsx';
        $name = Str::slug(DataTransfer::label($page)) . '-' . now()->format('Ymd-His') . '.' . $format;

        try {
            $stamp = PageDataExport::stampFor($page, $data['from'] ?? null, $data['to'] ?? null, now());

            return Excel::download(new PageDataExport($page, $data['from'] ?? null, $data['to'] ?? null, $stamp), $name,
                $format === 'csv' ? ExcelFormat::CSV : ExcelFormat::XLSX);
        } catch (Throwable $e) {
            Log::error('Export gagal', ['page' => $page, 'error' => $e->getMessage()]);

            return back()->with('error', 'Export gagal: ' . Str::limit($e->getMessage(), 200) . '. Solusi: persempit rentang tanggal lalu coba lagi.');
        }
    }

    public function importForm(string $page): View
    {
        $this->authorizeImport($page);
        abort_unless(DataTransfer::importable($page), 404, 'Data halaman ini tidak bisa diimpor. Solusi: import hanya untuk data master.');

        return view('data-transfer.import', [
            'page' => $page,
            'label' => DataTransfer::label($page),
            'key' => DataTransfer::dataset($page)['import']['key'],
            'columns' => DataTransfer::importColumns($page),
            'required' => DataTransfer::requiredColumns($page),
            'relations' => DataTransfer::relations($page),
            'result' => null,
            'token' => null,
            'listRoute' => Access::pages()[$page]['prefix'] . '.index',
        ]);
    }

    // ------------------------------------------------------------ import dokumen transaksi (dokumen baru, Draft)

    private function authorizeDocImport(string $page): array
    {
        $this->authorizeImport($page);
        abort_unless(TransactionImport::supports($page), 404, 'Import dokumen belum tersedia untuk halaman ini.');
        $def = TransactionImport::definition($page);
        abort_unless(Access::allowsRoute($def['store_route']), 403,
            'Anda tidak memiliki akses membuat ' . $def['label'] . '. Solusi: minta Owner mencentang aksi Buat di Peran & Hak Akses.');

        return $def;
    }

    public function importDocForm(string $page): View
    {
        $def = $this->authorizeDocImport($page);

        return view('data-transfer.import-doc', ['page' => $page, 'def' => $def, 'listRoute' => Access::pages()[$page]['prefix'] . '.index']);
    }

    public function importDocTemplate(string $page): BinaryFileResponse
    {
        $def = $this->authorizeDocImport($page);

        return Excel::download(new \App\Exports\ArrayReportExport($def['columns'], [$def['example']], 'Template'),
            'template-import-' . Str::slug($def['label']) . '.xlsx', ExcelFormat::XLSX);
    }

    public function importDocStore(Request $request, string $page): RedirectResponse
    {
        $def = $this->authorizeDocImport($page);
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240']], [
            'file.required' => 'Pilih file Excel dulu.',
            'file.mimes' => 'File harus Excel (.xlsx/.xls) atau .csv. Solusi: pakai template dari halaman ini.',
            'file.max' => 'File lebih dari 10 MB. Solusi: pecah menjadi beberapa file.',
        ]);

        $result = TransactionImport::import($page, $request->file('file')->getRealPath());
        if ($result['errors'] !== []) {
            return redirect()->route('data-transfer.import-doc', $page)
                ->with('import_errors', $result['errors'])
                ->with('error', 'Import dibatalkan, tidak ada dokumen yang dibuat. Perbaiki baris di bawah lalu unggah ulang.');
        }
        Log::info('Import dokumen', ['page' => $page, 'user' => $request->user()->id, 'count' => count($result['created'])]);

        return redirect()->route('data-transfer.import-doc', $page)
            ->with('import_created', $result['created'])
            ->with('success', count($result['created']) . ' ' . $def['label'] . ' baru dibuat sebagai Draft. Periksa lalu ajukan persetujuan dari masing-masing dokumen.');
    }

    public function importTemplate(string $page): BinaryFileResponse
    {
        $this->authorizeImport($page);
        abort_unless(DataTransfer::importable($page), 404);

        // Template = judul kolom + 3 contoh data yang sudah ada (bisa ditimpa / dihapus sebelum diisi)
        $rels = DataTransfer::relations($page);
        $sample = DataTransfer::query($page)->limit(3)->get()->map(fn ($r) => DataTransfer::row($page, $r, $rels))->all();
        $export = new class(DataTransfer::headings($page), $sample) implements \Maatwebsite\Excel\Concerns\FromArray, \Maatwebsite\Excel\Concerns\WithHeadings {
            public function __construct(private array $head, private array $rows) {}

            public function array(): array
            {
                return $this->rows;
            }

            public function headings(): array
            {
                return $this->head;
            }
        };

        return Excel::download($export,
            'template-import-' . Str::slug(DataTransfer::label($page)) . '.xlsx', ExcelFormat::XLSX);
    }

    /** Langkah 1: unggah & periksa (tidak ada data yang tersimpan). */
    public function importCheck(Request $request, string $page): View|RedirectResponse
    {
        $this->authorizeImport($page);
        abort_unless(DataTransfer::importable($page), 404);
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:10240']], [
            'file.required' => 'Pilih file Excel / CSV dulu.',
            'file.mimes' => 'Format file harus .xlsx, .xls, atau .csv.',
            'file.max' => 'Ukuran file maksimal 10 MB. Solusi: pecah file menjadi beberapa bagian.',
        ]);

        $ext = strtolower($request->file('file')->getClientOriginalExtension()) ?: 'xlsx';
        $token = Str::uuid()->toString();
        $path = $request->file('file')->storeAs('imports', "{$token}.{$ext}", 'local');

        $result = $this->runImport($page, $path, false);
        if (is_string($result)) {
            Storage::disk('local')->delete($path);

            return back()->with('error', $result);
        }

        return view('data-transfer.import', [
            'page' => $page,
            'label' => DataTransfer::label($page),
            'key' => DataTransfer::dataset($page)['import']['key'],
            'columns' => DataTransfer::importColumns($page),
            'required' => DataTransfer::requiredColumns($page),
            'relations' => DataTransfer::relations($page),
            'result' => $result,
            'token' => $result['errors'] === [] ? "{$token}.{$ext}" : null,
            'listRoute' => Access::pages()[$page]['prefix'] . '.index',
        ]);
    }

    /** Langkah 2: proses file yang sudah lolos pemeriksaan. */
    public function importStore(Request $request, string $page): RedirectResponse
    {
        $this->authorizeImport($page);
        abort_unless(DataTransfer::importable($page), 404);
        $token = (string) $request->input('token');
        if (! preg_match('/^[0-9a-f-]{36}\.(xlsx|xls|csv|txt)$/', $token) || ! Storage::disk('local')->exists("imports/{$token}")) {
            return redirect()->route('data-transfer.import', $page)
                ->with('error', 'File pemeriksaan sudah tidak ada. Solusi: unggah ulang file lalu periksa lagi.');
        }

        $result = $this->runImport($page, "imports/{$token}", true);
        Storage::disk('local')->delete("imports/{$token}");
        if (is_string($result)) {
            return redirect()->route('data-transfer.import', $page)->with('error', $result);
        }
        if ($result['errors'] !== []) {
            return redirect()->route('data-transfer.import', $page)
                ->with('error', 'Import dibatalkan, tidak ada data yang berubah: ' . $result['errors'][0] . ' Solusi: perbaiki file lalu periksa ulang.');
        }

        Log::info('Import data', ['page' => $page, 'user' => $request->user()->id, 'created' => $result['created'], 'updated' => $result['updated']]);
        $listRoute = Access::pages()[$page]['prefix'] . '.index';

        return redirect()->route($listRoute)
            ->with('success', "Import {$this->label($page)} selesai: {$result['created']} data baru, {$result['updated']} data diperbarui.");
    }

    private function label(string $page): string
    {
        return DataTransfer::label($page);
    }

    /** @return array|string hasil import, atau pesan error bila file tidak terbaca */
    private function runImport(string $page, string $path, bool $commit): array|string
    {
        try {
            $sheets = Excel::toArray(new class {}, Storage::disk('local')->path($path));
        } catch (Throwable $e) {
            Log::warning('File import tidak terbaca', ['page' => $page, 'error' => $e->getMessage()]);

            return 'File tidak bisa dibaca: ' . Str::limit($e->getMessage(), 150) . '. Solusi: simpan ulang sebagai .xlsx atau .csv (UTF-8).';
        }
        $rows = $sheets[0] ?? [];
        if (count($rows) < 2) {
            return 'File kosong atau hanya berisi baris judul. Solusi: isi data mulai baris ke-2.';
        }

        try {
            return DataTransfer::import($page, $rows, $commit);
        } catch (Throwable $e) {
            Log::error('Import gagal', ['page' => $page, 'error' => $e->getMessage()]);

            return 'Import gagal: ' . Str::limit($e->getMessage(), 200) . '. Solusi: periksa isi file; bila berulang hubungi tim IT.';
        }
    }
}
