    {{-- Harga khusus Tipe 2 / Tipe 3: diskon % kategori produk otomatis untuk customer yang dicentang (sales masih bisa ubah). Dipakai di dalam <script>. --}}
    const tipe2CustomerIds = new Set(@json(\App\Models\Customer::query()->where('is_tipe_2', true)->pluck('id')));
    const tipe3CustomerIds = new Set(@json(\App\Models\Customer::query()->where('is_tipe_3', true)->pluck('id')));
    function customerTipeHarga() {
        const cid = Number(document.querySelector('input[name="customer_id"]')?.value || 0);
        if (!cid) return null;
        return tipe2CustomerIds.has(cid) ? 2 : (tipe3CustomerIds.has(cid) ? 3 : null);
    }
    function refreshTipeHargaBadge() {
        const tipe = customerTipeHarga();
        [2, 3].forEach((t) => document.getElementById(`tipe${t}Badge`)?.classList.toggle('hidden', t !== tipe));
    }
    function tipeHargaDiscount(prod) {
        const tipe = customerTipeHarga();
        return tipe ? (parseFloat(prod?.[`tipe${tipe}_discount`]) || 0) : 0;
    }
    document.addEventListener('change', (e) => { if (e.target?.name === 'customer_id') refreshTipeHargaBadge(); });
    document.addEventListener('DOMContentLoaded', refreshTipeHargaBadge);
    document.addEventListener('alpine:initialized', refreshTipeHargaBadge);
