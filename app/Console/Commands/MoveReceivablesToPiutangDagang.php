<?php

namespace App\Console\Commands;

use App\Models\ChartOfAccount;
use App\Models\CreditNote;
use App\Models\CustomerReceipt;
use App\Models\CustomerReturn;
use App\Models\Invoice;
use App\Models\JournalEntry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Laporan akuntan 9 Des 2026: invoice penjualan dan penerimaan customer biasa terjurnal ke 1121.xx (Piutang Market Place, mis.
 * 1121.01 PIUTANG TOKOPEDIA) karena 1121 sempat menginduk ke 1120. Perintah ini memindahkan baris jurnal piutang dari dokumen
 * sistem (invoice, penerimaan, nota kredit, retur) ke 1120 PIUTANG DAGANG dan menyamakan invoices.ar_coa_id. Jurnal memorial manual
 * tidak disentuh. Default hanya cek + CSV; --execute untuk menjalankan. Periode yang sudah ditutup tetap ditolak oleh JournalEntry.
 */
class MoveReceivablesToPiutangDagang extends Command
{
    protected $signature = 'piutang:pindah-ke-dagang
        {--kecuali=* : Nomor referensi jurnal yang memang transaksi marketplace dan tidak dipindah (boleh lebih dari satu)}
        {--execute : Jalankan. Tanpa ini hanya menampilkan daftar}';

    protected $description = 'Pindahkan piutang dokumen penjualan dari 1121.xx (Market Place) ke 1120 Piutang Dagang';

    private const SOURCES = [
        Invoice::class => 'Invoice',
        CustomerReceipt::class => 'Penerimaan',
        CreditNote::class => 'Nota Kredit',
        CustomerReturn::class => 'Retur',
    ];

    public function handle(): int
    {
        $dagang = ChartOfAccount::where('code', '1120')->first();
        if (! $dagang) {
            $this->error('Akun 1120 PIUTANG DAGANG tidak ditemukan. Solusi: buat akun 1120 di Bagan Akun.');

            return self::FAILURE;
        }
        if ($dagang->isParent()) {
            $this->error('Akun 1120 masih punya sub-akun, jadi tidak bisa dijurnal langsung. Solusi: jalankan php artisan migrate --force '
                .'(memindahkan 1121 ke bawah 1100), atau ubah Akun Induk 1121 ke 1100 di Bagan Akun.');

            return self::FAILURE;
        }

        $marketplaceIds = ChartOfAccount::withTrashed()
            ->where(fn ($q) => $q->where('code', '1121')->orWhere('code', 'like', '1121.%'))
            ->pluck('code', 'id');
        if ($marketplaceIds->isEmpty()) {
            $this->info('Tidak ada akun 1121/1121.xx. Tidak ada yang perlu dipindah.');

            return self::SUCCESS;
        }

        $skip = array_values(array_filter(array_map('trim', (array) $this->option('kecuali'))));
        $lines = JournalEntry::query()
            ->whereIn('coa_id', $marketplaceIds->keys())
            ->whereIn('source_type', array_keys(self::SOURCES))
            ->when($skip !== [], fn ($q) => $q->whereNotIn('reference', $skip))
            ->orderBy('date')->orderBy('id')
            ->get();

        $invoiceIds = Invoice::withoutGlobalScopes()->whereIn('ar_coa_id', $marketplaceIds->keys())
            ->when($skip !== [], fn ($q) => $q->whereNotIn('invoice_number', $skip))
            ->pluck('id');

        if ($lines->isEmpty() && $invoiceIds->isEmpty()) {
            $this->info('Tidak ada jurnal invoice/penerimaan/nota kredit/retur di akun 1121.xx.');

            return self::SUCCESS;
        }

        $rows = $lines->map(fn (JournalEntry $e) => [
            $e->id,
            self::SOURCES[$e->source_type],
            $e->reference,
            optional($e->date)->format('Y-m-d') ?? (string) $e->date,
            $marketplaceIds[$e->coa_id] ?? $e->coa_id,
            number_format((float) $e->debit, 2, ',', '.'),
            number_format((float) $e->credit, 2, ',', '.'),
        ]);
        $this->table(['Jurnal', 'Jenis', 'Referensi', 'Tanggal', 'Akun lama', 'Debit', 'Kredit'], $rows->all());
        $this->line(sprintf('Baris jurnal: %d (debit %s, kredit %s). Invoice dengan akun piutang 1121.xx: %d.',
            $lines->count(),
            number_format((float) $lines->sum('debit'), 2, ',', '.'),
            number_format((float) $lines->sum('credit'), 2, ',', '.'),
            $invoiceIds->count()));

        $file = 'piutang-pindah/'.now()->format('Ymd-His').'.csv';
        $csv = "jurnal_id;jenis;referensi;tanggal;akun_lama;debit;kredit\n"
            .$rows->map(fn ($r) => implode(';', array_map(fn ($v) => str_replace(';', ',', (string) $v), $r)))->implode("\n");
        Storage::disk('local')->put($file, $csv);
        $this->line('Daftar disimpan di storage/app/'.$file);

        if (! $this->option('execute')) {
            $this->warn('Mode cek: belum ada yang diubah. Transaksi yang memang marketplace dikecualikan dengan --kecuali=<referensi>. '
                .'Setelah disetujui akuntan, jalankan lagi dengan --execute.');

            return self::SUCCESS;
        }

        try {
            DB::transaction(function () use ($lines, $invoiceIds, $dagang) {
                foreach ($lines as $line) {
                    $line->coa_id = $dagang->id;
                    $line->save();   // lewat model: periode tertutup ditolak
                }
                Invoice::withoutGlobalScopes()->whereIn('id', $invoiceIds)->update(['ar_coa_id' => $dagang->id]);
            });
        } catch (\Throwable $e) {
            $this->error('Gagal, tidak ada yang diubah: '.$e->getMessage()
                .' Solusi: bila periode akuntansi sudah ditutup, buka periodenya dulu atau kecualikan referensi tersebut.');

            return self::FAILURE;
        }

        $this->info("Selesai: {$lines->count()} baris jurnal dan {$invoiceIds->count()} invoice dipindah ke 1120 PIUTANG DAGANG.");

        return self::SUCCESS;
    }
}
