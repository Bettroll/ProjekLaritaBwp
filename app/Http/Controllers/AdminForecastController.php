<?php

namespace App\Http\Controllers;

use App\Jobs\RunStockForecastJob;
use App\Models\Location;
use App\Models\StockForecast;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class AdminForecastController extends Controller
{
    public function index(Request $request)
    {
        $locations  = Location::where('is_active', 1)->get();
        $locationId = (int) $request->input('location_id', $locations->first()?->id);
        $date       = StockForecast::where('location_id', $locationId)->max('forecast_date');

        $forecasts = collect();
        if ($date) {
            // Dibaca dari Redis; bila kosong, query Cloud SQL lalu disimpan 1 jam
            $forecasts = Cache::remember("forecast:{$locationId}:{$date}", now()->addHour(), fn () =>
                StockForecast::with('product')
                    ->where('location_id', $locationId)
                    ->where('forecast_date', $date)
                    ->orderByRaw("CASE status WHEN 'menipis' THEN 0 WHEN 'berlebih' THEN 1 ELSE 2 END")
                    ->get()
            );
        }

        return view('admin_forecast', compact('locations', 'locationId', 'date', 'forecasts'));
    }

    public function run()
    {
        RunStockForecastJob::dispatch();

        return back()->with('success', 'Prediksi sedang diproses di background. Muat ulang halaman ini dalam 1-2 menit.');
    }

    public function voucherDraft($id)
    {
        $f = StockForecast::with(['product', 'location'])->findOrFail($id);

        // Mengisi otomatis form "Buat Voucher"; admin tetap memeriksa lalu menyimpan sendiri
        return redirect('/admin/voucher?'.http_build_query([
            'ai'               => 1,
            'voucher_name'     => 'Promo '.$f->product->product_name.' - '.$f->location->location_name,
            'discount_percent' => $f->voucher_discount ?? 15,
            'min_purchase'     => 0,
            'points_needed'    => 10,
            'quota'            => 20,
        ]));
    }
}
