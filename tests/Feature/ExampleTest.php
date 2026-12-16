<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_trang_chu_backend_tra_ve_200(): void
    {
        // Trang welcome dùng @vite; khi test không có file build nên tắt Vite
        $this->withoutVite();

        $this->get('/')->assertStatus(200);
    }

    public function test_health_check(): void
    {
        $this->get('/up')->assertStatus(200);
    }
}
