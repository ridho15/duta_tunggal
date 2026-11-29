<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\MenuAccess;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class MasterViewsSingleAlertTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Data Master khusus peran tingkat manajer (access.master_data_roles, 27 Nov) —
     * jangan bergantung pada User::first() yang perannya acak sisa data lain.
     */
    protected function getAdminUser(): User
    {
        $user = User::factory()->create(['manage_type' => ['all']]);
        $user->assignRole('Super Admin');
        MenuAccess::flush();

        return $user;
    }

    /**
     * Data provider untuk ke-10 route master view yang telah diremediasi
     */
    public static function masterRoutesProvider(): array
    {
        return [
            'Master Satuan' => ['master.satuan.index'],
            'Master Kategori' => ['master.kategori.index'],
            'Master Mata Uang' => ['master.mata-uang.index'],
            'Master Cabang' => ['master.cabang.index'],
            'Master Pajak' => ['master.pajak.index'],
            'Master COA' => ['master.coa.index'],
            'Master Gudang' => ['master.gudang.index'],
            'Master Driver' => ['master.driver.index'],
            'Master Kendaraan' => ['master.kendaraan.index'],
        ];
    }

    /**
     * @dataProvider masterRoutesProvider
     */
    public function test_master_view_renders_exactly_one_success_alert(string $routeName): void
    {
        $user = $this->getAdminUser();
        $message = "Pesan Sukses Verifikasi {$routeName}";

        $response = $this->actingAs($user)
            ->withSession(['success' => $message])
            ->get(route($routeName));

        $response->assertStatus(200);

        // Verifikasi teks pesan muncul tepat 1 KALI (tidak ganda/duplikat)
        $content = $response->getContent();
        $occurrences = substr_count($content, $message);
        $this->assertSame(1, $occurrences, "Route {$routeName} harus menampilkan tepat 1 alert sukses, tetapi ditemukan {$occurrences}");
    }

    /**
     * @dataProvider masterRoutesProvider
     */
    public function test_master_view_renders_exactly_one_error_alert(string $routeName): void
    {
        $user = $this->getAdminUser();
        $message = "Pesan Error Verifikasi {$routeName}";

        $response = $this->actingAs($user)
            ->withSession(['error' => $message])
            ->get(route($routeName));

        $response->assertStatus(200);

        // Verifikasi teks pesan muncul tepat 1 KALI (tidak ganda/duplikat)
        $content = $response->getContent();
        $occurrences = substr_count($content, $message);
        $this->assertSame(1, $occurrences, "Route {$routeName} harus menampilkan tepat 1 alert error, tetapi ditemukan {$occurrences}");
    }
}
