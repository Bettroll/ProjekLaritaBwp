@extends('admin_master')

@section('konten_admin')
<div class="container-fluid">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h3 class="fw-bold mb-0">🤖 Prediksi Stok AI</h3>
            <small class="text-secondary">
                Prediksi penjualan untuk {{ $date ? \Carbon\Carbon::parse($date)->format('d M Y') : '-' }}
                · dihitung otomatis setiap malam oleh Vertex AI (Gemini)
            </small>
        </div>
        <form action="/admin/prediksi/jalankan" method="POST">
            @csrf
            <button class="btn btn-dark btn-sm">Jalankan prediksi sekarang</button>
        </form>
    </div>

    <form method="GET" class="mb-3" style="max-width:320px">
        <select name="location_id" class="form-select" onchange="this.form.submit()">
            @foreach($locations as $loc)
                <option value="{{ $loc->id }}" @selected($loc->id == $locationId)>{{ $loc->location_name }}</option>
            @endforeach
        </select>
    </form>

    @if($forecasts->isEmpty())
        <div class="alert alert-info">Belum ada prediksi untuk cabang ini. Klik "Jalankan prediksi sekarang".</div>
    @else
        <div class="row mb-3">
            <div class="col-md-4"><div class="card border-0 shadow-sm p-3 bg-danger text-white">
                <h6>Stok menipis</h6><h3 class="fw-bold">{{ $forecasts->where('status', 'menipis')->count() }}</h3></div></div>
            <div class="col-md-4"><div class="card border-0 shadow-sm p-3 bg-warning">
                <h6>Stok berlebih</h6><h3 class="fw-bold">{{ $forecasts->where('status', 'berlebih')->count() }}</h3></div></div>
            <div class="col-md-4"><div class="card border-0 shadow-sm p-3 bg-success text-white">
                <h6>Aman</h6><h3 class="fw-bold">{{ $forecasts->where('status', 'aman')->count() }}</h3></div></div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Roti</th><th class="text-end">Stok sekarang</th><th class="text-end">Prediksi terjual</th>
                            <th class="text-end">Saran produksi</th><th>Status</th><th>Alasan</th><th></th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($forecasts as $f)
                        <tr>
                            <td>
                                @if($f->product)
                                    <img src="{{ $f->product->image_url }}" width="40" class="rounded me-2">
                                    {{ $f->product->product_name }}
                                @else
                                    <span class="text-muted">Produk #{{ $f->product_id }}</span>
                                @endif
                            </td>
                            <td class="text-end">{{ $f->current_stock }}</td>
                            <td class="text-end fw-bold">{{ $f->predicted_qty }}</td>
                            <td class="text-end">{{ $f->restock_qty > 0 ? '+'.$f->restock_qty : '-' }}</td>
                            <td>
                                @php $badge = ['menipis' => 'danger', 'berlebih' => 'warning', 'aman' => 'success'][$f->status] ?? 'secondary'; @endphp
                                <span class="badge bg-{{ $badge }}">{{ ucfirst($f->status) }}</span>
                                <span class="badge bg-light text-dark border">{{ $f->source === 'gemini' ? 'AI' : 'Statistik' }}</span>
                            </td>
                            <td class="small text-secondary">{{ $f->reason }}</td>
                            <td>
                                @if($f->suggest_voucher)
                                    <a href="/admin/prediksi/voucher/{{ $f->id }}" class="btn btn-outline-primary btn-sm">
                                        Buat voucher {{ $f->voucher_discount }}%
                                    </a>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
@endsection
