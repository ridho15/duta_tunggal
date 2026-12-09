<?php

namespace Database\Factories;

use App\Models\Cabang;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Warehouse>
 */
class WarehouseFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'kode' => 'GDG-' . $this->faker->unique()->numerify('###'),
            'name' => 'Gudang ' . $this->faker->word,
            'cabang_id' => Cabang::inRandomOrder()->first()->id ?? Cabang::factory()->create()->id,
            'tipe' => $this->faker->randomElement(['Kecil', 'Besar']),
            'location' => $this->faker->address,
            'telepon' => $this->faker->phoneNumber,
            'status' => true, // gudang aktif; status acak membuat tes DO lulus/gagal acak sejak gudang nonaktif ditolak (8 Des 2026)
            'warna_background' => $this->faker->safeHexColor,
        ];
    }
}
