<?php

namespace App\Http\Controllers;

use App\Models\Cart;
use Illuminate\Http\Request;
use App\Models\Location;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductLike;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Auth;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;


class MemberController extends Controller
{
    public function index(Request $request)
    {
        $locations = Location::where('is_active', 1)->get();
        $categories = Category::all();
        
        // Mengambil lokasi yang dipilih dari Session (Poin 10)
        $selectedLocationId = Session::get('selected_location_id');
        $selectedLocation = null;
        $products = collect();

        if ($selectedLocationId) {
            $selectedLocation = Location::find($selectedLocationId);
            
            // Query produk berdasarkan lokasi dan filter kategori
            $query = Product::whereHas('locations', function($q) use ($selectedLocationId) {
                $q->where('locations.id', $selectedLocationId);
            })->with(['locations' => function($q) use ($selectedLocationId) {
                $q->where('locations.id', $selectedLocationId);
            }]);

            if ($request->category && $request->category != 'all') {
                $query->where('category_id', $request->category);
            }

            $products = $query->get();
        }

        return view('member_home', compact('locations', 'categories', 'products', 'selectedLocation'));
    }

    // Fungsi untuk menyimpan lokasi pilihan ke Session
    public function setLocation(Request $request)
    {
        Session::put('selected_location_id', $request->location_id);
        return redirect('/home')->with('success', 'Lokasi berhasil dipilih!');
    }

    public function checkoutIndex(Request $request)
    {
        $selectedIds = $request->cart_ids;
        if (!$selectedIds) {
            return redirect('/keranjang')->with('error', 'Pilih minimal satu produk untuk checkout!');
        }

        $location_id = session('selected_location_id');
        
        // 1. Ambil item keranjang yang dipilih saja
        $cartItems = \App\Models\Cart::whereIn('id', $selectedIds)
                    ->where('user_id', Auth::id())
                    ->with('product.locations')
                    ->get();

        // 2. Ambil data lokasi aktif
        $location = \App\Models\Location::find($location_id);

        // 3. Ambil voucher yang dimiliki member dan BELUM digunakan (is_used = 0)
        $userVouchers = Auth::user()->vouchers()->wherePivot('is_used', 0)->get();

        return view('member_checkout', compact('cartItems', 'location', 'userVouchers'));
    }

    public function placeOrder(Request $request)
    {
        $request->validate([
            'cart_ids'        => 'required|array|min:1',
            'cart_ids.*'      => 'integer',
            'shipping_method' => 'required|in:pickup,delivery',
            'voucher_id'      => 'nullable|integer',
        ]);

        $user       = Auth::user();
        $locationId = session('selected_location_id');

        // Hanya keranjang milik user ini, di cabang yang sedang dipilih
        $cartItems = Cart::whereIn('id', $request->cart_ids)
            ->where('user_id', $user->id)
            ->where('location_id', $locationId)
            ->with('product')
            ->get();

        if (! $locationId || $cartItems->isEmpty()) {
            return redirect('/keranjang')->with('error', 'Keranjang tidak valid. Silakan pilih produk lagi.');
        }

        try {
            DB::transaction(function () use ($request, $user, $locationId, $cartItems) {
                // 1. Kunci baris stok: checkout lain (di instance mana pun) menunggu sampai transaksi ini selesai
                $stocks = DB::table('location_product')
                    ->where('location_id', $locationId)
                    ->whereIn('product_id', $cartItems->pluck('product_id'))
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('product_id');

                $subtotal = 0;
                foreach ($cartItems as $item) {
                    $row = $stocks->get($item->product_id);
                    if (! $row || $row->stock < $item->quantity) {
                        $nama = $item->product->product_name ?? 'produk';
                        throw new \DomainException("Stok {$nama} tidak mencukupi.");
                    }
                    $subtotal += $row->price * $item->quantity;
                }

                // 2. Voucher hanya boleh milik user ini dan belum dipakai
                $discount = 0;
                if ($request->voucher_id) {
                    $voucher = $user->vouchers()
                        ->wherePivot('is_used', 0)
                        ->where('vouchers.id', $request->voucher_id)
                        ->lockForUpdate()
                        ->first();

                    if ($voucher && $subtotal >= $voucher->min_purchase) {
                        $discount = ($subtotal * $voucher->discount_percent) / 100;
                        $user->vouchers()->updateExistingPivot($voucher->id, ['is_used' => 1]);
                    }
                }

                $shipping   = $request->shipping_method === 'delivery' ? 10000 : 0;
                $totalFinal = $subtotal + $shipping - $discount;

                // 3. Nomor invoice unik walau dua pesanan terjadi di detik yang sama
                $transaction = Transaction::create([
                    'user_id'          => $user->id,
                    'location_id'      => $locationId,
                    'invoice_number'   => 'INV-'.now()->format('Ymd').'-'.Str::upper(Str::random(6)),
                    'total_price'      => $subtotal,
                    'discount_amount'  => $discount,
                    'final_price'      => $totalFinal,
                    'shipping_method'  => $request->shipping_method,
                    'shipping_details' => $this->buildShippingInfo($request, $user),
                    'status'           => 'pending',
                    'points_earned'    => (int) floor($totalFinal / 1000),
                ]);

                foreach ($cartItems as $item) {
                    $price = $stocks->get($item->product_id)->price;

                    TransactionDetail::create([
                        'transaction_id'    => $transaction->id,
                        'product_id'        => $item->product_id,
                        'price_at_purchase' => $price,
                        'quantity'          => $item->quantity,
                        'subtotal'          => $price * $item->quantity,
                    ]);

                    // Potong stok secara atomik
                    DB::table('location_product')
                        ->where('location_id', $locationId)
                        ->where('product_id', $item->product_id)
                        ->decrement('stock', $item->quantity);
                }

                $user->increment('points', $transaction->points_earned);
                Cart::whereIn('id', $cartItems->pluck('id'))->delete();
            });
        } catch (\DomainException $e) {
            return redirect('/keranjang')->with('error', $e->getMessage());
        }

        return redirect('/home')->with('order_success', true);
    }

    private function buildShippingInfo(Request $request, $user): string
    {
        if ($request->shipping_method === 'pickup') {
            $nama = $request->pickup_name ?? $user->name;
            $jam  = $request->pickup_time ?? '-';
            return "METODE: AMBIL SENDIRI. Nama Pengambil: $nama, Estimasi Jam: $jam";
        }

        $alamat   = $request->delivery_address ?? 'Alamat tidak diisi';
        $penerima = $request->receiver_name ?? $user->name;
        $waktu    = $request->delivery_time ?? '-';
        return "METODE: DIANTAR. Alamat: $alamat, Penerima: $penerima, Waktu Tiba: $waktu";
    }

    public function history(Request $request)
    {
        $search = $request->get('search');
        
        // Mengambil transaksi milik user yang login saja
        $transactions = Transaction::where('user_id', Auth::id())
            ->with(['location', 'details.product']) // Load relasi biar gak boros query
            ->when($search, function($query) use ($search) {
                return $query->where('invoice_number', 'like', '%' . $search . '%');
            })
            ->orderBy('created_at', 'desc')
            ->get();

        return view('member_history', compact('transactions'));
    }

    public function showDetail($id)
    {
        $trx = Transaction::with(['location', 'details.product'])
            ->where('user_id', auth()->id())
            ->findOrFail($id);

        return view('member_history_detail', compact('trx'));
    }

}