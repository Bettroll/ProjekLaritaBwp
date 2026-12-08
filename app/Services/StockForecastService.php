<?php

namespace App\Services;

use App\Models\Location;
use App\Models\StockForecast;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Prediksi kebutuhan roti besok per cabang.
 *
 * Alur: snapshot stok → agregasi penjualan/like/sisa stok → baseline statistik
 * → Gemini (Vertex AI) menyesuaikan → aturan bisnis → simpan & hapus cache.
 */
class StockForecastService
{
    private const SCHEMA = [
        'type' => 'OBJECT',
        'properties' => [
            'predictions' => [
                'type'  => 'ARRAY',
                'items' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'product_id'       => ['type' => 'INTEGER'],
                        'predicted_qty'    => ['type' => 'INTEGER'],
                        'suggest_voucher'  => ['type' => 'BOOLEAN'],
                        'voucher_discount' => ['type' => 'INTEGER'],
                        'reason'           => ['type' => 'STRING'],
                    ],
                    'required' => ['product_id', 'predicted_qty', 'suggest_voucher', 'reason'],
                ],
            ],
        ],
        'required' => ['predictions'],
    ];

    public function __construct(private VertexGeminiClient $gemini) {}

    /** Alur lengkap: snapshot → agregasi → prediksi → simpan. Mengembalikan jumlah baris prediksi. */
    public function run(?Carbon $today = null): int
    {
        $today  = ($today ?? now())->copy()->startOfDay();
        $target = $today->copy()->addDay();

        $this->takeSnapshot($today);

        $saved = 0;
        foreach (Location::where('is_active', 1)->get() as $location) {
            $rows = $this->buildFeatures($location->id, $today, $target);
            if ($rows->isEmpty()) {
                continue;
            }

            $ai = $this->askGemini($location->location_name, $target, $rows);

            foreach ($rows as $row) {
                $this->saveForecast($location->id, $target, $row, $ai[$row['product_id']] ?? null);
                $saved++;
            }

            Cache::forget("forecast:{$location->id}:{$target->toDateString()}");
        }

        return $saved;
    }

    /** Langkah 1: catat sisa stok dan jumlah terjual hari ini untuk setiap roti di setiap cabang. */
    private function takeSnapshot(Carbon $today): void
    {
        $sold = DB::table('transaction_details as d')
            ->join('transactions as t', 't.id', '=', 'd.transaction_id')
            ->whereBetween('t.created_at', [$today, $today->copy()->endOfDay()])
            ->groupBy('t.location_id', 'd.product_id')
            ->selectRaw('t.location_id, d.product_id, SUM(d.quantity) AS qty')
            ->get()
            ->keyBy(fn ($r) => $r->location_id.'-'.$r->product_id);

        foreach (DB::table('location_product')->get() as $lp) {
            DB::table('stock_snapshots')->updateOrInsert(
                [
                    'location_id'   => $lp->location_id,
                    'product_id'    => $lp->product_id,
                    'snapshot_date' => $today->toDateString(),
                ],
                [
                    'stock_left' => $lp->stock,
                    'sold_qty'   => (int) ($sold->get($lp->location_id.'-'.$lp->product_id)?->qty ?? 0),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }

    /** Langkah 2–3: kumpulkan data per roti di satu cabang dan hitung baseline. */
    private function buildFeatures(int $locationId, Carbon $today, Carbon $target): Collection
    {
        $from = $today->copy()->subDays(27); // 28 hari termasuk hari ini

        $daily = DB::table('transaction_details as d')
            ->join('transactions as t', 't.id', '=', 'd.transaction_id')
            ->where('t.location_id', $locationId)
            ->whereBetween('t.created_at', [$from, $today->copy()->endOfDay()])
            ->groupBy('d.product_id', DB::raw('DATE(t.created_at)'))
            ->selectRaw('d.product_id, DATE(t.created_at) AS day, SUM(d.quantity) AS qty')
            ->get()
            ->groupBy('product_id');

        $likes7 = DB::table('product_likes')
            ->where('location_id', $locationId)
            ->where('created_at', '>=', $today->copy()->subDays(6))
            ->groupBy('product_id')
            ->selectRaw('product_id, COUNT(*) AS total')
            ->pluck('total', 'product_id');

        $leftover7 = DB::table('stock_snapshots')
            ->where('location_id', $locationId)
            ->where('snapshot_date', '>=', $today->copy()->subDays(6)->toDateString())
            ->groupBy('product_id')
            ->selectRaw('product_id, AVG(stock_left) AS avg_left')
            ->pluck('avg_left', 'product_id');

        $products = DB::table('location_product as lp')
            ->join('products as p', 'p.id', '=', 'lp.product_id')
            ->where('lp.location_id', $locationId)
            ->whereNull('p.deleted_at')
            ->select('lp.product_id', 'p.product_name', 'lp.stock')
            ->get();

        return $products->map(function ($p) use ($daily, $likes7, $leftover7, $from, $target) {
            // Deret penjualan harian 28 hari; hari tanpa penjualan diisi 0
            $byDay  = collect($daily->get($p->product_id, []))->pluck('qty', 'day');
            $series = [];
            for ($i = 0; $i < 28; $i++) {
                $day = $from->copy()->addDays($i)->toDateString();
                $series[$day] = (int) ($byDay[$day] ?? 0);
            }

            $last7       = array_slice($series, -7, 7, true);
            $sameWeekday = collect($series)->filter(
                fn ($qty, $day) => Carbon::parse($day)->dayOfWeek === $target->dayOfWeek
            );

            $avg7       = array_sum($last7) / 7;
            $avgWeekday = (float) ($sameWeekday->avg() ?? 0);
            $baseline   = (int) ceil(0.6 * $avgWeekday + 0.4 * $avg7);

            return [
                'product_id'          => (int) $p->product_id,
                'product_name'        => $p->product_name,
                'current_stock'       => (int) $p->stock,
                'sales_last_14_days'  => array_values(array_slice($series, -14)),
                'avg_sales_7_days'    => round($avg7, 1),
                'avg_same_weekday'    => round($avgWeekday, 1),
                'likes_last_7_days'   => (int) ($likes7[$p->product_id] ?? 0),
                'avg_leftover_7_days' => round((float) ($leftover7[$p->product_id] ?? 0), 1),
                'baseline_qty'        => $baseline,
            ];
        });
    }

    /** Langkah 4: minta Gemini menyesuaikan prediksi. Hasil dikunci per product_id. */
    private function askGemini(string $locationName, Carbon $target, Collection $rows): array
    {
        $prompt = "Kamu adalah analis produksi toko roti Larita Bakery cabang {$locationName}.\n"
            ."Prediksi jumlah setiap roti yang akan terjual pada {$target->format('l, d-m-Y')}.\n"
            ."Data: penjualan 14 hari terakhir (urut lama ke baru), rata-rata 7 hari, rata-rata pada hari yang sama, "
            ."jumlah like 7 hari terakhir, dan rata-rata sisa stok 7 hari.\n"
            ."baseline_qty adalah perkiraan statistik; sesuaikan hanya bila datanya menunjukkan tren yang jelas.\n"
            ."Isi suggest_voucher=true (voucher_discount 5-30) hanya untuk roti yang stoknya jauh melebihi prediksi.\n"
            ."Tulis reason dalam Bahasa Indonesia, maksimal 20 kata.\n\n"
            .'DATA: '.json_encode($rows->values(), JSON_UNESCAPED_UNICODE);

        $result = $this->gemini->generateJson($prompt, self::SCHEMA);

        return collect($result['predictions'] ?? [])
            ->filter(fn ($p) => is_array($p) && isset($p['product_id']))
            ->keyBy('product_id')
            ->all();
    }

    /** Langkah 5–6: terapkan aturan bisnis lalu simpan. Status ditentukan kode, bukan AI. */
    private function saveForecast(int $locationId, Carbon $target, array $row, ?array $ai): void
    {
        // Batasi angka dari AI agar tidak melenceng jauh dari baseline
        $predicted = isset($ai['predicted_qty'])
            ? max(0, min((int) $ai['predicted_qty'], $row['baseline_qty'] * 3 + 10))
            : $row['baseline_qty'];

        $stock = $row['current_stock'];

        $status = match (true) {
            $stock < $predicted                                   => 'menipis',
            $stock > $predicted * 1.5 && $stock - $predicted >= 5 => 'berlebih',
            default                                               => 'aman',
        };

        StockForecast::updateOrCreate(
            [
                'location_id'   => $locationId,
                'product_id'    => $row['product_id'],
                'forecast_date' => $target->toDateString(),
            ],
            [
                'baseline_qty'     => $row['baseline_qty'],
                'predicted_qty'    => $predicted,
                'current_stock'    => $stock,
                'restock_qty'      => max(0, $predicted - $stock),
                'status'           => $status,
                'suggest_voucher'  => $status === 'berlebih' && ($ai['suggest_voucher'] ?? true),
                'voucher_discount' => $status === 'berlebih' ? max(5, min(30, (int) ($ai['voucher_discount'] ?? 15))) : null,
                'reason'           => $ai['reason'] ?? 'Prediksi statistik (AI tidak tersedia).',
                'source'           => $ai ? 'gemini' : 'baseline',
            ]
        );
    }
}
