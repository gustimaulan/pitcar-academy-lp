<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\BusinessMcpTool;
use App\Services\Ai\BusinessTools;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Pitcar Academy')]
#[Version('1.0.0')]
#[Instructions('Data Pitcar Academy, hanya baca: kelas, penjualan dan iklan, tren harian, corong pembelian (pengunjung -> checkout -> pesanan -> lunas), kinerja landing page, profil pengunjung dan utm_campaign, voucher, follow-up pesanan belum bayar, lead pelatihan offline, pesanan, siswa dan progresnya, diskusi kelas, masukan dan ulasan siswa. Uang dalam rupiah, waktu dalam WIB. Penjualan = pesanan DOKU lunas + pesanan Scalev selesai; Scalev hanya dihitung untuk pembelian sebelum 1 Desember 2026 00:00 WIB, sejak itu penjualan hanya DOKU. Data pengunjung mulai 20 November 2026. Untuk analisis menyeluruh, gabungkan sales_summary, traffic_trend, funnel, landing_pages, dan visitor_insights pada rentang yang sama.')]
class PitcarAcademyServer extends Server
{
    protected function boot(): void
    {
        $this->tools = array_map(
            fn (array $tool) => new BusinessMcpTool($tool['name'], $tool['description'], $tool['inputSchema']),
            app(BusinessTools::class)->definitions(),
        );
    }
}
