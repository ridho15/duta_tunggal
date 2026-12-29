<?php

namespace App\Models;

use App\Traits\LogsGlobalActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductCategory extends Model
{
    use SoftDeletes, HasFactory,LogsGlobalActivity;
    protected $table = 'product_categories';
    protected $fillable = [
        'name',
        'kode',
        'coretax_code',
        'kenaikan_harga',
        'diskon_tipe_2',
        'diskon_tipe_3',
    ];

    public function product()
    {
        return $this->hasMany(Product::class, 'product_category_id');
    }

    public function getDeletionBlockers(): array
    {
        $blockers = [];

        if ($this->product()->exists()) {
            $blockers[] = 'sedang digunakan oleh ' . $this->product()->count() . ' produk';
        }

        return $blockers;
    }
}
