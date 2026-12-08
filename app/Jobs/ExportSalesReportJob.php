<?php

namespace App\Jobs;

use App\Models\Transaction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

/** Membuat CSV laporan penjualan di background lalu menyimpannya ke bucket larita-reports. */
class ExportSalesReportJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public function __construct(public array $filters) {}

    public function handle(): void
    {
        $query = Transaction::where('status', 'completed')->with(['user', 'location']);
        if (! empty($this->filters['start_date']))  $query->whereDate('created_at', '>=', $this->filters['start_date']);
        if (! empty($this->filters['end_date']))    $query->whereDate('created_at', '<=', $this->filters['end_date']);
        if (! empty($this->filters['location_id'])) $query->where('location_id', $this->filters['location_id']);

        $csv = fopen('php://temp', 'r+');
        fputcsv($csv, ['Invoice', 'Tanggal', 'Cabang', 'Member', 'Total', 'Diskon', 'Bayar']);
        foreach ($query->orderBy('created_at')->cursor() as $t) {
            fputcsv($csv, [$t->invoice_number, $t->created_at, $t->location?->location_name,
                $t->user?->name, $t->total_price, $t->discount_amount, $t->final_price]);
        }
        rewind($csv);

        Storage::disk(config('filesystems.reports_disk'))
            ->put('laporan-'.now()->format('Ymd-His').'.csv', stream_get_contents($csv));

        fclose($csv);
    }
}
