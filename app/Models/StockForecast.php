<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockForecast extends Model
{
    protected $fillable = [
        'location_id', 'product_id', 'forecast_date', 'baseline_qty', 'predicted_qty',
        'current_stock', 'restock_qty', 'status', 'suggest_voucher', 'voucher_discount',
        'reason', 'source',
    ];

    protected $casts = [
        'suggest_voucher' => 'boolean',
    ];

    public function product()
    {
        // withTrashed: roti yang sudah di-soft-delete tetap bisa ditampilkan
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function location()
    {
        return $this->belongsTo(Location::class)->withTrashed();
    }
}
