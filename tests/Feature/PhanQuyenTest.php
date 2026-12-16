<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Mọi route quản trị phải chặn người chưa đăng nhập và cả khách hàng;
 * mọi route khách hàng phải chặn người chưa đăng nhập.
 */
class PhanQuyenTest extends TestCase
{
    use RefreshDatabase;

    /** Route công khai có tiền tố /admin (đăng nhập, đăng xuất, kiểm tra token) */
    private const ADMIN_CONG_KHAI = ['api/admin/dang-nhap', 'api/admin/logout', 'api/admin/check-token'];

    private function routes(callable $loc): array
    {
        $ds = [];
        foreach (Route::getRoutes() as $route) {
            if ($loc($route)) {
                $method = collect($route->methods())->first(fn ($m) => $m !== 'HEAD');
                $ds[] = [$method, '/' . str_replace(['{id}'], ['1'], $route->uri())];
            }
        }
        return $ds;
    }

    public function test_tat_ca_route_admin_deu_co_middleware_admin(): void
    {
        $thieu = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            $laAdmin = str_starts_with($uri, 'api/admin/') || $uri === 'api/thanh-toan/lich-su';
            if ($laAdmin && !in_array($uri, self::ADMIN_CONG_KHAI, true)
                && !in_array('adminMiddle', $route->gatherMiddleware(), true)) {
                $thieu[] = $uri;
            }
        }
        $this->assertSame([], $thieu, 'Các route quản trị chưa được bảo vệ');
    }

    public function test_route_admin_tu_choi_khong_token_va_token_khach(): void
    {
        $khach = $this->token($this->taoKhach());
        $routes = $this->routes(fn ($r) => in_array('adminMiddle', $r->gatherMiddleware(), true));
        $this->assertNotEmpty($routes);

        foreach ($routes as [$method, $uri]) {
            $this->api($method, $uri)->assertStatus(401);
            $this->api($method, $uri, [], $khach)->assertStatus(401);
        }
    }

    public function test_route_khach_tu_choi_khong_token_va_token_admin(): void
    {
        $admin = $this->token($this->taoAdmin());
        $routes = $this->routes(fn ($r) => in_array('customerMiddle', $r->gatherMiddleware(), true));
        $this->assertNotEmpty($routes);

        foreach ($routes as [$method, $uri]) {
            $this->api($method, $uri)->assertStatus(401);
            $this->api($method, $uri, [], $admin)->assertStatus(401);
        }
    }

    public function test_admin_goi_duoc_cac_api_doc_du_lieu(): void
    {
        $admin = $this->token($this->taoAdmin());
        foreach (['/api/admin/order/data', '/api/admin/products/data', '/api/admin/account/data',
                  '/api/admin/user-account/data', '/api/admin/voucher/data', '/api/admin/dashboard/data',
                  '/api/admin/statistical/customers'] as $uri) {
            $this->api('GET', $uri, [], $admin)->assertOk();
        }
    }

    public function test_danh_sach_tai_khoan_khong_lo_mat_khau(): void
    {
        $this->taoKhach();
        $admin = $this->token($this->taoAdmin());

        $this->api('GET', '/api/admin/user-account/data', [], $admin)->assertOk()->assertJsonMissingPath('data.0.password');
        $this->api('GET', '/api/admin/account/data', [], $admin)->assertOk()->assertJsonMissingPath('data.0.password');
    }
}
