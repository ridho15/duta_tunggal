<?php

namespace App\Services\Reports;

use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AgeingReportService
{
    public function generate(array $filters = []): array
    {
        $asOf = !empty($filters['as_of_date'])
            ? Carbon::parse($filters['as_of_date'])->endOfDay()
            : now()->endOfDay();

        $cabangId = !empty($filters['cabang_id']) ? (int) $filters['cabang_id'] : null;
        $reportType = $filters['report_type'] ?? 'receivables';

        $arRecords = $reportType !== 'payables'
            ? $this->getReceivableRecords([
                'as_of_date' => $asOf,
                'cabang_id' => $cabangId,
            ])
            : collect();

        $apRecords = $reportType !== 'receivables'
            ? $this->getPayableRecords([
                'as_of_date' => $asOf,
                'cabang_id' => $cabangId,
            ])
            : collect();

        $arSummary = $this->summarizeBuckets($arRecords);
        $apSummary = $this->summarizeBuckets($apRecords);

        $projection30 = $this->projectCashFlow([
            'as_of_date' => $asOf,
            'cabang_id' => $cabangId,
        ], 30);

        $overdue = $this->calculateOverdue([
            'as_of_date' => $asOf,
            'cabang_id' => $cabangId,
        ]);

        return [
            'arRecords' => $arRecords,
            'apRecords' => $apRecords,
            'arSummary' => $arSummary,
            'apSummary' => $apSummary,
            'asOfDate' => $asOf->toDateString(),
            'cabangId' => $cabangId,
            'reportType' => $reportType,
            'expectedInflow' => $projection30['receivables'],
            'expectedOutflow' => $projection30['payables'],
            'overdueAR' => $overdue['receivables'],
            'overdueAP' => $overdue['payables'],
        ];
    }

    /**
     * Piutang per tanggal (point-in-time): faktur bertanggal sesudah as-of tidak ikut, dan pelunasan / Nota Kredit
     * sesudah as-of ditambahkan kembali ke sisa. `remaining` & `paid` di record diganti nilai per as-of (tidak disimpan);
     * sisa saat ini tetap ada di `remaining_current`.
     */
    public function getReceivableRecords(array $filters = []): Collection
    {
        $asOf = $this->normalizeAsOfDate($filters['as_of_date'] ?? null);
        $cabangId = !empty($filters['cabang_id']) ? (int) $filters['cabang_id'] : null;
        $addBack = $this->receivableSettlementsAfter($asOf);

        $records = AccountReceivable::with(['customer', 'invoice', 'ageingSchedule', 'cabang'])
            ->where(function ($query) use ($addBack) {
                $query->where('remaining', '>', 0);
                if ($addBack !== []) {
                    $query->orWhereIn('invoice_id', array_keys($addBack));
                }
            })
            ->when($cabangId, fn ($query) => $query->where('cabang_id', $cabangId))
            ->orderBy('id')
            ->get();

        return $this->asOfRecords($records, $addBack, $asOf);
    }

    /** Hutang per tanggal (point-in-time), aturan sama dengan getReceivableRecords(). */
    public function getPayableRecords(array $filters = []): Collection
    {
        $asOf = $this->normalizeAsOfDate($filters['as_of_date'] ?? null);
        $cabangId = !empty($filters['cabang_id']) ? (int) $filters['cabang_id'] : null;
        $addBack = $this->payableSettlementsAfter($asOf);

        $records = AccountPayable::with(['supplier', 'invoice', 'ageingSchedule'])
            ->where(function ($query) use ($addBack) {
                $query->where('remaining', '>', 0);
                if ($addBack !== []) {
                    $query->orWhereIn('invoice_id', array_keys($addBack));
                }
            })
            ->when($cabangId, function ($query) use ($cabangId) {
                $query->whereHas('invoice', fn ($invoiceQuery) => $invoiceQuery->where('cabang_id', $cabangId));
            })
            ->orderBy('id')
            ->get();

        return $this->asOfRecords($records, $addBack, $asOf);
    }

    /** @param  array<int, float>  $addBack  invoice_id => pelunasan sesudah as-of */
    private function asOfRecords(Collection $records, array $addBack, Carbon $asOf): Collection
    {
        return $records
            ->reject(function ($record) use ($asOf) {
                $documentDate = $record->invoice?->invoice_date ?? $record->created_at;

                return $documentDate && Carbon::parse($documentDate)->startOfDay()->gt($asOf);
            })
            ->map(function ($record) use ($addBack, $asOf) {
                $current = (float) $record->remaining;
                $later = (float) ($addBack[(int) $record->invoice_id] ?? 0);
                $record->remaining_current = $current;
                $record->remaining = round(max(0.0, $current) + $later, 2);
                $record->paid = round(max(0.0, (float) $record->paid - $later), 2);
                $record->days_outstanding_computed = $this->resolveDaysOutstanding($record, $asOf);
                $record->aging_bucket_computed = $this->resolveBucketLabel($record->days_outstanding_computed);

                return $record;
            })
            ->filter(fn ($record) => (float) $record->remaining > 0.005)
            ->values();
    }

    /**
     * Pengurang piutang yang terjadi SESUDAH as-of: rincian penerimaan customer yang tidak dibatalkan (termasuk
     * penghapusan selisih/pembulatan) dan Nota Kredit terbit (bagian yang mengurangi piutang).
     *
     * @return array<int, float> invoice_id => jumlah
     */
    private function receivableSettlementsAfter(Carbon $asOf): array
    {
        $date = $asOf->toDateString();
        $sums = [];

        $receipts = DB::table('customer_receipt_items')
            ->join('customer_receipts', 'customer_receipts.id', '=', 'customer_receipt_items.customer_receipt_id')
            ->whereNull('customer_receipt_items.deleted_at')
            ->whereNull('customer_receipts.deleted_at')
            ->whereIn(DB::raw('LOWER(customer_receipts.status)'), ['partial', 'paid'])
            ->whereDate('customer_receipts.payment_date', '>', $date)
            ->whereNotNull('customer_receipt_items.invoice_id')
            ->groupBy('customer_receipt_items.invoice_id')
            ->selectRaw('customer_receipt_items.invoice_id AS invoice_id, SUM(customer_receipt_items.amount) AS total')
            ->pluck('total', 'invoice_id');
        foreach ($receipts as $invoiceId => $total) {
            $sums[(int) $invoiceId] = ($sums[(int) $invoiceId] ?? 0) + (float) $total;
        }

        $credits = DB::table('credit_notes')
            ->whereNull('deleted_at')
            ->where('status', \App\Models\CreditNote::STATUS_ISSUED)
            ->whereDate('credit_date', '>', $date)
            ->groupBy('invoice_id')
            ->selectRaw('invoice_id, SUM(applied_to_ar) AS total')
            ->pluck('total', 'invoice_id');
        foreach ($credits as $invoiceId => $total) {
            $sums[(int) $invoiceId] = ($sums[(int) $invoiceId] ?? 0) + (float) $total;
        }

        return array_filter($sums, fn ($v) => abs($v) > 0.005);
    }

    /**
     * Pengurang hutang SESUDAH as-of: rincian pembayaran supplier berstatus partial/paid (nominal + penyesuaian,
     * dalam mata uang faktur, dikonversi dengan kurs hutang seperti VendorPaymentObserver).
     *
     * @return array<int, float> invoice_id => jumlah (IDR)
     */
    private function payableSettlementsAfter(Carbon $asOf): array
    {
        $rows = DB::table('vendor_payment_details')
            ->join('vendor_payments', 'vendor_payments.id', '=', 'vendor_payment_details.vendor_payment_id')
            ->leftJoin('account_payables', function ($join) {
                $join->on('account_payables.invoice_id', '=', 'vendor_payment_details.invoice_id')->whereNull('account_payables.deleted_at');
            })
            ->whereNull('vendor_payment_details.deleted_at')
            ->whereNull('vendor_payments.deleted_at')
            ->whereIn(DB::raw('LOWER(vendor_payments.status)'), ['partial', 'paid'])
            ->whereDate('vendor_payments.payment_date', '>', $asOf->toDateString())
            ->whereNotNull('vendor_payment_details.invoice_id')
            ->groupBy('vendor_payment_details.invoice_id', 'account_payables.exchange_rate')
            ->selectRaw('vendor_payment_details.invoice_id AS invoice_id, account_payables.exchange_rate AS rate, '
                .'SUM(vendor_payment_details.amount + COALESCE(vendor_payment_details.adjustment_amount, 0)) AS total')
            ->get();

        $sums = [];
        foreach ($rows as $row) {
            $rate = (float) ($row->rate ?? 1);
            $sums[(int) $row->invoice_id] = ($sums[(int) $row->invoice_id] ?? 0) + round((float) $row->total * ($rate > 0 ? $rate : 1.0), 2);
        }

        return array_filter($sums, fn ($v) => abs($v) > 0.005);
    }

    public function summarizeBuckets(Collection $records, bool $asciiKeys = false): array
    {
        $summary = [
            'Current' => 0.0,
            '31–60' => 0.0,
            '61–90' => 0.0,
            '>90' => 0.0,
        ];

        foreach ($summary as $bucket => $_) {
            $summary[$bucket] = (float) $records->where('aging_bucket_computed', $bucket)->sum('remaining');
        }

        if (! $asciiKeys) {
            return $summary;
        }

        $mapped = [
            'current' => ['count' => 0, 'amount' => 0.0],
            '31-60' => ['count' => 0, 'amount' => 0.0],
            '61-90' => ['count' => 0, 'amount' => 0.0],
            '>90' => ['count' => 0, 'amount' => 0.0],
            'total' => ['count' => 0, 'amount' => 0.0],
        ];

        foreach ($records as $record) {
            $key = match ($record->aging_bucket_computed) {
                'Current' => 'current',
                '31–60' => '31-60',
                '61–90' => '61-90',
                default => '>90',
            };

            $mapped[$key]['count']++;
            $mapped[$key]['amount'] += (float) $record->remaining;
            $mapped['total']['count']++;
            $mapped['total']['amount'] += (float) $record->remaining;
        }

        return $mapped;
    }

    public function projectCashFlow(array $filters = [], int $days = 30): array
    {
        $asOf = $this->normalizeAsOfDate($filters['as_of_date'] ?? null);
        $from = $asOf->toDateString();
        $to = $asOf->copy()->addDays($days)->toDateString();
        $inWindow = function ($record) use ($from, $to) {
            $due = $record->invoice?->due_date ? Carbon::parse($record->invoice->due_date)->toDateString() : null;

            return $due !== null && $due >= $from && $due <= $to;
        };

        $receivables = (float) $this->getReceivableRecords($filters)->filter($inWindow)->sum('remaining');
        $payables = (float) $this->getPayableRecords($filters)->filter($inWindow)->sum('remaining');

        return [
            'receivables' => $receivables,
            'payables' => $payables,
            'net_cash_flow' => $receivables - $payables,
        ];
    }

    public function calculateOverdue(array $filters = []): array
    {
        $asOf = $this->normalizeAsOfDate($filters['as_of_date'] ?? null)->toDateString();
        $overdue = fn ($record) => $record->invoice?->due_date && Carbon::parse($record->invoice->due_date)->toDateString() < $asOf;

        return [
            'receivables' => (float) $this->getReceivableRecords($filters)->filter($overdue)->sum('remaining'),
            'payables' => (float) $this->getPayableRecords($filters)->filter($overdue)->sum('remaining'),
        ];
    }

    public function resolveDaysOutstanding($record, Carbon|string|null $asOfDate = null): int
    {
        $asOf = $this->normalizeAsOfDate($asOfDate);

        $dueDate = $record->invoice?->due_date
            ?? $record->ageingSchedule?->due_date
            ?? $record->invoice?->invoice_date
            ?? $record->ageingSchedule?->invoice_date;

        if ($dueDate) {
            return (int) Carbon::parse($dueDate)->diffInDays($asOf, false);
        }

        return 0;
    }

    public function resolveBucketLabel(int|object $value, Carbon|string|null $asOfDate = null): string
    {
        $daysOutstanding = is_object($value)
            ? $this->resolveDaysOutstanding($value, $asOfDate)
            : (int) $value;

        if ($daysOutstanding <= 30) {
            return 'Current';
        }

        if ($daysOutstanding <= 60) {
            return '31–60';
        }

        if ($daysOutstanding <= 90) {
            return '61–90';
        }

        return '>90';
    }

    private function normalizeAsOfDate(Carbon|string|null $asOfDate): Carbon
    {
        if ($asOfDate instanceof Carbon) {
            return $asOfDate->copy()->endOfDay();
        }

        if (is_string($asOfDate) && $asOfDate !== '') {
            return Carbon::parse($asOfDate)->endOfDay();
        }

        return now()->endOfDay();
    }
}