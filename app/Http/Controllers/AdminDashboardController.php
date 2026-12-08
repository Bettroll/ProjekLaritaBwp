<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\StockForecast;
use Illuminate\Support\Facades\DB;

class AdminDashboardController extends Controller
{
    public function index() {
        $count = [
            'member' => User::where('role', 'member')->count(),
            'kategori' => Category::count(),
            'lokasi_total' => Location::count(),
            'lokasi_aktif' => Location::where('is_active', 1)->count(), // Lokasi yang sedang buka
            'transaksi' => DB::table('transactions')->count(),
        ];

        // Ringkasan Prediksi Stok AI terbaru (semua cabang)
        $latest = StockForecast::max('forecast_date');
        $ai = $latest
            ? StockForecast::where('forecast_date', $latest)
                ->selectRaw('status, COUNT(*) AS total')
                ->groupBy('status')
                ->pluck('total', 'status')
            : collect();

        return view('admin_dashboard', compact('count', 'ai', 'latest'));
    }
}