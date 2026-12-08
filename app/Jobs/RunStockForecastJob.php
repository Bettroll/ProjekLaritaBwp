<?php

namespace App\Jobs;

use App\Services\StockForecastService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Dipakai tombol "Jalankan prediksi sekarang"; diproses oleh larita-worker. */
class RunStockForecastJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public function handle(StockForecastService $service): void
    {
        $service->run();
    }
}
