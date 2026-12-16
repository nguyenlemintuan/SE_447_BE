<?php

namespace App\Http\Controllers;

use App\Models\GioHang;
use App\Models\OrderItem;
use App\Models\Products;
use App\Models\Orders;
use App\Models\Voucher;
use App\Services\SePayService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class GioHangController extends Controller
{
    // Thêm sản phẩm vào giỏ
    public function addToCart(Request $request)
    {
        try {
            $user = Auth::guard('sanctum')->user();
            if (!$user) return response()->json(['status' => false, 'message' => 'Bạn cần đăng nhập'], 401);

            $request->validate([
                'product_id' => 'required|integer',
                'quantity'   => 'nullable|integer|min:1',
            ]);
            $soLuongThem = (int) ($request->quantity ?? 1);

            $product = Products::find($request->product_id);
            if (!$product) return response()->json(['status' => false, 'message' => 'Sản phẩm không tồn tại'], 404);
            if ($product->status === 'inactive') {
                return response()->json(['status' => false, 'message' => 'Sản phẩm đã ngừng bán'], 422);
            }
            if ($product->status === 'out_of_stock') {
                return response()->json(['status' => false, 'message' => 'Sản phẩm tạm hết hàng'], 422);
            }

            $cartItem = GioHang::where('user_id', $user->id)
                ->where('product_id', $product->id)
                ->first();

            $tongSauKhiThem = (int) ($cartItem->quantity ?? 0) + $soLuongThem;
            if ($tongSauKhiThem > (int) $product->quantity) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Sản phẩm "' . $product->title . '" chỉ còn ' . (int) $product->quantity . ' chiếc.',
                ], 422);
            }

            if ($cartItem) {
                $cartItem->quantity = $tongSauKhiThem;
                $cartItem->save();
            } else {
                $cartItem = GioHang::create([
                    'user_id' => $user->id,
                    'product_id' => $product->id,
                    'quantity' => $soLuongThem,
                    'price' => $product->price ?? 0,
                ]);
            }

            return response()->json(['status' => true, 'data' => $cartItem]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            \Log::error('Lỗi addToCart: ' . $e->getMessage());
            return response()->json(['status' => false, 'message' => 'Có lỗi xảy ra'], 500);
        }
    }

    // Lấy danh sách giỏ hàng
    public function getCart()
    {
        $user = Auth::guard('sanctum')->user();
        $cartItems = GioHang::with('product')->where('user_id', $user->id)->get();

        // Đồng bộ giá trong giỏ với giá hiện tại admin đặt cho sản phẩm
        foreach ($cartItems as $item) {
            if ($item->product && (float) $item->price !== (float) $item->product->price) {
                $item->price = $item->product->price;
                $item->save();
            }
        }

        return response()->json(['status' => true, 'data' => $cartItems]);
    }

    // Xoá sản phẩm
    public function removeFromCart($id)
    {
        $user = Auth::guard('sanctum')->user();
        $cartItem = GioHang::where('user_id', $user->id)->where('id', $id)->first();
        if ($cartItem) $cartItem->delete();

        return response()->json(['status' => true]);
    }

    // Checkout giỏ hàng
    public function checkout(Request $request, SePayService $sePayService)
    {
        $user = Auth::guard('sanctum')->user();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'Bạn cần đăng nhập'], 401);
        }

        $items = $request->items;
        $voucherId = $request->voucher_id ?? null;

        if (empty($items)) {
            return response()->json(['status' => false, 'message' => 'Giỏ hàng trống'], 400);
        }

        $cartItems = GioHang::with('product')->where('user_id', $user->id)->get();
        if ($cartItems->isEmpty()) {
            return response()->json(['status' => false, 'message' => 'Giỏ hàng trống'], 400);
        }

        return DB::transaction(function () use ($user, $voucherId, $sePayService) {
        // Khoá các dòng sản phẩm để tồn kho không bị trừ chồng khi nhiều người đặt cùng lúc
        $cartItems = GioHang::where('user_id', $user->id)->get();
        $products = Products::whereIn('id', $cartItems->pluck('product_id'))->lockForUpdate()->get()->keyBy('id');

        // Kiểm tra sản phẩm còn bán và đủ hàng theo dữ liệu admin đang quản lý
        foreach ($cartItems as $item) {
            $product = $products->get($item->product_id);
            if (!$product || $product->status === 'inactive') {
                return response()->json([
                    'status' => false,
                    'message' => 'Sản phẩm "' . ($product->title ?? '#' . $item->product_id) . '" đã ngừng bán, vui lòng xoá khỏi giỏ hàng.',
                ], 422);
            }
            if ($product->status === 'out_of_stock') {
                return response()->json([
                    'status' => false,
                    'message' => 'Sản phẩm "' . $product->title . '" tạm hết hàng, vui lòng xoá khỏi giỏ hàng.',
                ], 422);
            }
            if ((int) $product->quantity < (int) $item->quantity) {
                return response()->json([
                    'status' => false,
                    'message' => 'Sản phẩm "' . $product->title . '" chỉ còn ' . (int) $product->quantity . ' chiếc.',
                ], 422);
            }
            // Luôn tính theo giá hiện tại do admin đặt, không dùng giá lưu lúc thêm vào giỏ
            $item->price = (float) $product->price;
            $item->setRelation('product', $product);
        }

        // Tính tổng tiền hàng trước giảm giá
        $cartSubtotal = (float) $cartItems->sum(function ($item) {
            return (float) ($item->price ?? 0) * (int) $item->quantity;
        });

        // Lấy voucher nếu có: cùng điều kiện với danh sách voucher khách nhìn thấy
        $totalDiscount = 0.0;
        $voucher = null;
        if ($voucherId) {
            $voucher = Voucher::dangHieuLuc()->find($voucherId);
            if (!$voucher) {
                return response()->json(['status' => false, 'message' => 'Voucher đã hết hạn hoặc không còn áp dụng.'], 422);
            }
            $totalDiscount = $voucher->tinhGiam($cartSubtotal);
        }

        $totalPayable      = max((int) round($cartSubtotal - $totalDiscount), 0);
        $remainingDiscount = (int) round($totalDiscount);
        $ordersCreated     = [];
        $maGiaoDich        = null;
        $lastIndex         = $cartItems->count() - 1;

        foreach ($cartItems->values() as $idx => $item) {
            $product      = $item->product;
            $productTitle = $product->title ?? 'Sản phẩm';
            $productImage = $product->images ?? 'default.jpg';
            $price        = (float) ($item->price ?? 0);

            $ma_don_hang = Orders::taoMaDonHang();
            if ($maGiaoDich === null) {
                $maGiaoDich = $ma_don_hang;
            }

            $itemSubtotal = (int) round($price * (int) $item->quantity);

            if ($remainingDiscount > 0 && $cartSubtotal > 0) {
                $itemDiscount = ($idx === $lastIndex)
                    ? $remainingDiscount
                    : min($remainingDiscount, (int) round($totalDiscount * ($itemSubtotal / $cartSubtotal)));
                $remainingDiscount -= $itemDiscount;
            } else {
                $itemDiscount = 0;
            }

            $tong_tien_sau_giam = max($itemSubtotal - $itemDiscount, 0);

            // Tạo đơn hàng
            $order = Orders::create([
                'id_khach_hang'  => $user->id,
                'ma_don_hang'    => $ma_don_hang,
                'ma_giao_dich'   => $maGiaoDich,
                'hinh_anh'       => $productImage,
                'so_luong'       => $item->quantity,
                'ten_nguoi_nhan' => $user->ho_va_ten ?? 'Khách hàng',
                'so_dien_thoai'  => $user->so_dien_thoai ?? '',
                'tien_hang'      => $price,
                'tong_tien'      => $tong_tien_sau_giam,
                'id_voucher'     => $voucher?->id,
                'is_thanh_toan'  => 0,
                'tinh_trang'     => Orders::CHO_XU_LY, // chờ: chưa thanh toán thì chưa giao
            ]);

            // Ghi dòng sản phẩm của đơn: admin dùng bảng này để tính "đã bán" và hoàn kho khi huỷ
            OrderItem::create([
                'order_id'   => $order->id,
                'product_id' => $product->id,
                'quantity'   => (int) $item->quantity,
                'price'      => $price,
                'subtotal'   => $itemSubtotal,
            ]);

            $product->quantity = max((int) $product->quantity - (int) $item->quantity, 0);
            $product->save();

            $order = Orders::with(['customer', 'product'])->find($order->id);

            $ordersCreated[] = [
                'id'              => $order->id,
                'ma_don_hang'     => $order->ma_don_hang,
                'ma_giao_dich'    => $order->ma_giao_dich,
                'ten_khach_hang'  => $order->customer->ho_va_ten ?? 'Khách hàng',
                'so_dien_thoai'   => $order->customer->so_dien_thoai ?? '',
                'title'           => $productTitle,
                'hinh_anh'        => $productImage,
                'so_luong'        => $order->so_luong,
                'tien_hang'       => (float) $order->tien_hang,
                'tong_tien'       => (float) $order->tong_tien,
                'voucher_code'    => $voucher->ma_code ?? null,
                'ngay_dat'        => $order->created_at->format('d/m/Y'),
                'is_thanh_toan'   => $order->is_thanh_toan,
                'tinh_trang'      => $order->tinh_trang,
                'trang_thai_text' => match ($order->tinh_trang) {
                    0 => 'Đã hủy',
                    1 => 'Đã giao',
                    2 => 'Đang giao',
                    3 => (int) $order->is_thanh_toan === 1 ? 'Chờ giao hàng' : 'Chờ thanh toán',
                    default => 'Không rõ',
                },
            ];
            $item->delete();
        }

        $sumCreated = (int) round(collect($ordersCreated)->sum('tong_tien'));
        $paymentInfo = $sePayService->buildPaymentInfo($maGiaoDich ?? '', $sumCreated > 0 ? $sumCreated : $totalPayable);

        return response()->json([
            'status'  => true,
            'data'    => $ordersCreated,
            'payment' => $paymentInfo,
            'message' => 'Đã tạo đơn hàng thành công.',
        ]);
        });
    }
    public function updateQuantity(Request $request, $id)
    {
        $user = Auth::guard('sanctum')->user();
        $cartItem = GioHang::where('user_id', $user->id)->where('id', $id)->first();
        if (!$cartItem) return response()->json(['status' => false, 'message' => 'Không tìm thấy sản phẩm'], 404);
        $request->validate([
            'quantity' => 'required|integer|min:1',
        ]);

        $product = $cartItem->product;
        if (!$product) {
            return response()->json(['status' => false, 'message' => 'Sản phẩm không còn tồn tại, vui lòng xoá khỏi giỏ hàng'], 422);
        }
        if ((int) $request->quantity > (int) $product->quantity) {
            return response()->json([
                'status'  => false,
                'message' => 'Sản phẩm "' . $product->title . '" chỉ còn ' . (int) $product->quantity . ' chiếc.',
            ], 422);
        }

        $cartItem->quantity = (int) $request->quantity;
        $cartItem->save();

        return response()->json(['status' => true, 'data' => $cartItem]);
    }
}
