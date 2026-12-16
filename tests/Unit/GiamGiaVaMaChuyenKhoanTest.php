<?php

namespace Tests\Unit;

use App\Models\Voucher;
use App\Services\SePayService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit test thuần (không cần Laravel / database): công thức giảm giá và khớp mã chuyển khoản.
 */
class GiamGiaVaMaChuyenKhoanTest extends TestCase
{
    private function voucher(array $attrs): Voucher
    {
        $v = new Voucher();
        foreach ($attrs as $k => $val) {
            $v->setAttribute($k, $val);
        }
        return $v;
    }

    public function test_giam_theo_phan_tram_co_tran(): void
    {
        $v = $this->voucher(['loai_giam' => 1, 'so_giam_gia' => 10, 'so_tien_toi_da' => 500000, 'don_hang_toi_thieu' => 0]);

        $this->assertSame(200000.0, (float) $v->tinhGiam(2000000));   // 10% của 2tr
        $this->assertSame(500000.0, (float) $v->tinhGiam(30000000));  // 10% = 3tr nhưng trần 500k
    }

    public function test_giam_phan_tram_khong_tran_khi_tran_bang_0(): void
    {
        $v = $this->voucher(['loai_giam' => 1, 'so_giam_gia' => 20, 'so_tien_toi_da' => 0, 'don_hang_toi_thieu' => 0]);

        $this->assertSame(2000000.0, (float) $v->tinhGiam(10000000));
    }

    public function test_giam_so_tien_co_dinh_khong_vuot_tong_don(): void
    {
        $v = $this->voucher(['loai_giam' => 0, 'so_giam_gia' => 300000, 'so_tien_toi_da' => 0, 'don_hang_toi_thieu' => 0]);

        $this->assertSame(300000.0, (float) $v->tinhGiam(1000000));
        $this->assertSame(200000.0, (float) $v->tinhGiam(200000)); // không giảm quá giá trị đơn
    }

    public function test_khong_giam_khi_chua_dat_don_toi_thieu(): void
    {
        $v = $this->voucher(['loai_giam' => 0, 'so_giam_gia' => 300000, 'so_tien_toi_da' => 0, 'don_hang_toi_thieu' => 5000000]);

        $this->assertSame(0.0, (float) $v->tinhGiam(4999999));
        $this->assertSame(300000.0, (float) $v->tinhGiam(5000000));
    }

    public function test_don_0_dong_khong_giam(): void
    {
        $v = $this->voucher(['loai_giam' => 1, 'so_giam_gia' => 50, 'so_tien_toi_da' => 0, 'don_hang_toi_thieu' => 0]);

        $this->assertSame(0.0, (float) $v->tinhGiam(0));
    }

    public static function noiDungChuyenKhoan(): array
    {
        return [
            'đúng mã'                 => ['Thanh toan DH006', 'DH006', true],
            'chữ thường, có dấu cách' => ['thanh toan dh 006', 'DH006', true],
            'có gạch ngang'           => ['CK DH-006 cam on', 'DH006', true],
            'không khớp nhầm DH0060'  => ['Thanh toan DH0060', 'DH006', false],
            'không khớp nhầm ADH006'  => ['ADH006', 'DH006', false],
            'mã khác'                 => ['Thanh toan DH007', 'DH006', false],
        ];
    }

    #[DataProvider('noiDungChuyenKhoan')]
    public function test_khop_ma_giao_dich(string $noiDung, string $ma, bool $mongDoi): void
    {
        $this->assertSame($mongDoi, (new SePayService())->matchesTransactionCode($noiDung, $ma));
    }
}
