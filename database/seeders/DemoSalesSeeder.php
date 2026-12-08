<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Data demo untuk presentasi fitur Prediksi Stok AI.
 * Membuat transaksi dummy 35 hari ke belakang (tidak mengurangi stok), bertanda DEMO-.
 *
 * Hapus data demo:
 *   DELETE d FROM transaction_details d JOIN transactions t ON t.id = d.transaction_id WHERE t.invoice_number LIKE 'DEMO-%';
 *   DELETE FROM transactions WHERE invoice_number LIKE 'DEMO-%';
 */
class DemoSalesSeeder extends Seeder
{
    public function run(): void
    {
        $user = User::where('role', 'member')->first();
        if (! $user) {
            $this->command->warn('Daftarkan minimal 1 member dulu lewat halaman /register.');
            return;
        }

        $pairs = DB::table('location_product')->get();
        if ($pairs->isEmpty()) {
            $this->command->warn('Isi dulu stok & harga per cabang di menu admin.');
            return;
        }

        for ($d = 35; $d >= 1; $d--) {
            foreach ($pairs->groupBy('location_id') as $locationId => $items) {
                $orders = rand(3, 6);

                for ($o = 0; $o < $orders; $o++) {
                    $time  = now()->subDays($d)->setTime(rand(7, 20), rand(0, 59));
                    $boost = $time->isWeekend() ? 1.6 : 1.0; // akhir pekan lebih ramai
                    $lines = [];
                    $total = 0;

                    foreach ($items->random(min(3, $items->count())) as $it) {
                        $qty     = max(1, (int) round(rand(1, 4) * $boost));
                        $lines[] = [$it, $qty];
                        $total  += $it->price * $qty;
                    }

                    $trxId = DB::table('transactions')->insertGetId([
                        'user_id'          => $user->id,
                        'location_id'      => $locationId,
                        'invoice_number'   => 'DEMO-'.$time->format('Ymd').'-'.Str::upper(Str::random(6)),
                        'total_price'      => $total,
                        'discount_amount'  => 0,
                        'final_price'      => $total,
                        'points_earned'    => 0,
                        'shipping_method'  => 'pickup',
                        'shipping_details' => 'DATA DEMO',
                        'status'           => 'completed',
                        'created_at'       => $time,
                        'updated_at'       => $time,
                    ]);

                    foreach ($lines as [$it, $qty]) {
                        DB::table('transaction_details')->insert([
                            'transaction_id'    => $trxId,
                            'product_id'        => $it->product_id,
                            'price_at_purchase' => $it->price,
                            'quantity'          => $qty,
                            'subtotal'          => $it->price * $qty,
                        ]);
                    }
                }
            }
        }

        $this->command->info('Data demo dibuat. Jalankan: php artisan forecast:run');
    }
}
