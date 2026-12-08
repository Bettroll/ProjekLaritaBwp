<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Product;
use App\Models\Category;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AdminProductController extends Controller
{
    public function index() {
        $products = Product::with('category')->get(); // Mengambil produk beserta nama kategorinya
        $categories = Category::all(); // Untuk pilihan di modal tambah/edit
        return view('admin_produk', compact('products', 'categories'));
    }

    public function store(Request $request) {
        $request->validate([
            'product_name' => 'required',
            'category_id' => 'required',
            'description' => 'required',
            'image' => 'required|image|mimes:jpeg,png,jpg|max:2048', // Max 2MB
        ]);

        // Upload gambar ke disk media (lokal: public/images, cloud: bucket Cloud Storage)
        $imageName = $this->storeImage($request->file('image'));

        Product::create([
            'product_name' => $request->product_name,
            'category_id' => $request->category_id,
            'description' => $request->description,
            'image' => $imageName,
        ]);

        return back()->with('success', 'Roti baru berhasil ditambahkan!');
    }

    public function update(Request $request, $id) {
        $product = Product::findOrFail($id);

        $request->validate([
            'product_name' => 'required',
            'category_id' => 'required',
            'description' => 'required',
            'image' => 'nullable|image|mimes:jpeg,png,jpg|max:2048',
        ]);

        // Cek jika ada upload gambar baru
        if ($request->hasFile('image')) {
            $oldImage = $product->image;
            $product->image = $this->storeImage($request->file('image'));

            // Hapus gambar lama setelah gambar baru berhasil diunggah
            if ($oldImage) {
                $this->mediaDisk()->delete('products/'.$oldImage);
            }
        }

        $product->product_name = $request->product_name;
        $product->category_id = $request->category_id;
        $product->description = $request->description;
        $product->save();

        return back()->with('success', 'Data roti berhasil diperbarui!');
    }

    public function destroy($id) {
        Product::where('id', $id)->delete(); // Ini otomatis Soft Delete
        return back()->with('success', 'Roti berhasil dihapus (Soft Delete)!');
    }

    private function mediaDisk()
    {
        return Storage::disk(config('filesystems.media_disk'));
    }

    /** Simpan gambar ke folder products/ dan kembalikan nama filenya. */
    private function storeImage(UploadedFile $file): string
    {
        $imageName = time().'_'.Str::lower(Str::random(6)).'.'.$file->extension();
        $this->mediaDisk()->putFileAs('products', $file, $imageName);

        return $imageName;
    }
}
