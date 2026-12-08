<?php

namespace App\Console\Commands;

use App\Services\StockForecastService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class RunStockForecast extends Command
{
    protected $signature = 'forecast:run {--date= : Tanggal acuan Y-m-d (default: hari ini)}';

    protected $description = 'Snapshot stok lalu prediksi kebutuhan roti besok per cabang (Vertex AI)';

    public function handle(StockForecastService $service): int
    {
        $date  = $this->option('date') ? Carbon::parse($this->option('date')) : null;
        $total = $service->run($date);

        $this->info("Selesai: {$total} prediksi disimpan.");

        return self::SUCCESS;
    }
}
