<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Transaction;
use App\Models\Location;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use App\Jobs\ExportSalesReportJob;

class AdminReportController extends Controller
{
    public function index(Request $request)
    {
        $locations = Location::all();

        // Query dasar: Ambil transaksi yang sudah selesai
        $query = Transaction::where('status', 'completed')->with(['user', 'location']);

        // Filter Berdasarkan Tanggal Mulai
        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->start_date);
        }

        // Filter Berdasarkan Tanggal Selesai
        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->end_date);
        }

        // Filter Berdasarkan Lokasi
        if ($request->filled('location_id')) {
            $query->where('location_id', $request->location_id);
        }

        $transactions = $query->latest()->get();

        // Hitung Ringkasan (Summary)
        $totalRevenue = $transactions->sum('final_price');
        $totalSales = $transactions->count();

        // Daftar arsip CSV (lokal: storage/app/reports, cloud: bucket larita-reports)
        try {
            $archives = collect(Storage::disk(config('filesystems.reports_disk'))->files())
                ->filter(fn ($f) => preg_match('/^laporan-[\d-]+\.csv$/', $f))
                ->sortDesc()
                ->take(10)
                ->values();
        } catch (\Throwable $e) {
            report($e);
            $archives = collect();
        }

        return view('admin_laporan', compact('transactions', 'locations', 'totalRevenue', 'totalSales', 'archives'));
    }

    // Ekspor laporan ke CSV di background (diproses oleh larita-worker)
    public function export(Request $request)
    {
        $request->validate([
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'location_id' => 'nullable|integer',
        ]);

        ExportSalesReportJob::dispatch($request->only('start_date', 'end_date', 'location_id'));

        return back()->with('success', 'Laporan sedang dibuat. File akan muncul di daftar arsip dalam beberapa saat.');
    }

    public function download(string $file)
    {
        abort_unless(preg_match('/^laporan-[\d-]+\.csv$/', $file), 404);

        $disk = Storage::disk(config('filesystems.reports_disk'));
        abort_unless($disk->exists($file), 404);

        return $disk->download($file);
    }
}