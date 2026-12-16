<?php

use App\Http\Controllers\AdminAccountController;
use App\Http\Controllers\AiController;
use App\Http\Controllers\ChatBotController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DanhMucController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GioHangController;
use App\Http\Controllers\OrdersController;
use App\Http\Controllers\ProductsController;
use App\Http\Controllers\SePayWebhookController;
use App\Http\Controllers\ThanhToanController;
use App\Http\Controllers\TrainChatController;
use App\Http\Controllers\VoucherControllerr;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Route công khai (không cần đăng nhập)
|--------------------------------------------------------------------------
*/

// Đăng nhập / đăng ký / kiểm tra token
Route::post('/customer/dang-nhap', [CustomerController::class, 'Login']);
Route::post('/customer/create', [CustomerController::class, 'create']);
Route::post('/customer/logout', [CustomerController::class, 'logout']);
Route::get('/users/check-token', [CustomerController::class, 'checkToken']);

Route::post('/admin/dang-nhap', [AdminAccountController::class, 'Login']);
Route::post('/admin/logout', [AdminAccountController::class, 'logout']);
Route::get('/admin/check-token', [AdminAccountController::class, 'checkToken']);

// Sản phẩm, danh mục, đánh giá
Route::get('/customer/products/data', [ProductsController::class, 'getData']);
Route::get('/customer/products/{id}', [ProductsController::class, 'showPublic'])->whereNumber('id');
Route::get('/customer/products/{id}/reviews', [ProductsController::class, 'getReviews'])->whereNumber('id');
Route::get('/customer/danh-muc/data', [DanhMucController::class, 'getData']);
Route::get('/customer/order/new-code', [OrdersController::class, 'getNewOrderCode']);

// Thanh toán: webhook SePay tự kiểm tra API key; các route kiểm tra trạng thái được giới hạn tần suất
Route::post('/sepay/webhook', [SePayWebhookController::class, 'handle']);
Route::middleware('throttle:30,1')->group(function () {
    Route::post('/sepay/webhook/check-status', [SePayWebhookController::class, 'checkStatus']);
    Route::post('/thanh-toan/check', [ThanhToanController::class, 'pay']);
    Route::get('/thanh-toan/qr-info', [ThanhToanController::class, 'getQrInfo']);
});

// Chatbot & tính năng AI
Route::post('customer/chat', [ChatBotController::class, 'chat'])->middleware('throttle:20,1');
Route::post('/ai/search', [AiController::class, 'search'])->middleware('throttle:20,1');
Route::post('/ai/compare', [AiController::class, 'compare'])->middleware('throttle:20,1');
Route::post('/ai/recommend', [AiController::class, 'recommend'])->middleware('throttle:20,1');

/*
|--------------------------------------------------------------------------
| Route cho khách hàng đã đăng nhập
|--------------------------------------------------------------------------
*/
Route::middleware('customerMiddle')->group(function () {
    // Hồ sơ
    Route::get('/customer/data', [CustomerController::class, 'getData']);
    Route::get('/customer/profile', [CustomerController::class, 'getProfile']);
    Route::post('/customer/profile/update-profile', [CustomerController::class, 'updateProfile']);
    Route::post('/customer/profile/update-password', [CustomerController::class, 'updatePassword']);

    // Đơn hàng của chính khách hàng
    Route::get('/customer/order/data', [CustomerController::class, 'getDataOrders']);
    Route::get('/khach-hang/order/data', [OrdersController::class, 'getDonHangKhachHang']);
    Route::get('/khach-hang/order/{id}', [OrdersController::class, 'showCustomer'])->whereNumber('id');
    Route::post('/khach-hang/order/them-don-hang', [OrdersController::class, 'store']);
    Route::post('/customer/order/data-chi-tiet', [OrdersController::class, 'getChiTietDonHangKhachHang']);

    // Voucher
    Route::get('/customer/voucher/data', [CustomerController::class, 'getDataVoucher']);

    // Giỏ hàng
    Route::get('/customer/gio-hang/data', [GioHangController::class, 'getCart']);
    Route::post('/customer/gio-hang/add', [GioHangController::class, 'addToCart']);
    Route::post('/customer/gio-hang/delete/{id}', [GioHangController::class, 'removeFromCart']);
    Route::post('/customer/gio-hang/checkout', [GioHangController::class, 'checkout']);
    Route::post('/customer/gio-hang/update-quantity/{id}', [GioHangController::class, 'updateQuantity']);

    // Đánh giá
    Route::post('/customer/products/{id}/review', [ProductsController::class, 'addReview'])->whereNumber('id');
});

/*
|--------------------------------------------------------------------------
| Route quản trị (chỉ tài khoản admin)
|--------------------------------------------------------------------------
*/
Route::middleware('adminMiddle')->group(function () {
    // Tài khoản khách hàng
    Route::get('/admin/user-account/data', [AdminAccountController::class, 'getDataCustomer']);
    Route::post('/admin/user-account/create', [AdminAccountController::class, 'createCustomer']);
    Route::post('/admin/user-account/delete', [AdminAccountController::class, 'deleteCustomer']);
    Route::post('/admin/user-account/update', [AdminAccountController::class, 'updateCustomer']);
    Route::get('/admin/statistical/customers', [CustomerController::class, 'statistical']);

    // Sản phẩm
    Route::get('/admin/products/data', [ProductsController::class, 'getDataAdmin']);
    Route::post('/admin/products/update', [ProductsController::class, 'update']);
    Route::post('/admin/products/delete', [ProductsController::class, 'delete']);
    Route::post('/admin/products/create', [ProductsController::class, 'create']);
    Route::get('/admin/products/{id}', [ProductsController::class, 'show'])->whereNumber('id');

    // Tài khoản quản trị
    Route::post('/admin/account/update', [AdminAccountController::class, 'update']);
    Route::post('/admin/account/delete', [AdminAccountController::class, 'delete']);
    Route::get('/admin/account/data', [AdminAccountController::class, 'getData']);
    Route::post('/admin/account/create', [AdminAccountController::class, 'create']);

    // Đơn hàng
    Route::get('/admin/order/data', [OrdersController::class, 'getData']);
    Route::post('/admin/order/update', [OrdersController::class, 'update']);
    Route::post('/admin/order/delete', [OrdersController::class, 'delete']);
    Route::get('/admin/order/{id}', [OrdersController::class, 'show'])->whereNumber('id');

    // Dashboard
    Route::get('/admin/dashboard/thong-ke-doanh-thu', [DashboardController::class, 'thongkeDoanhThu']);
    Route::get('/admin/dashboard/data', [DashboardController::class, 'getData']);

    // Voucher
    Route::get('/admin/voucher/data', [VoucherControllerr::class, 'getData']);
    Route::post('/admin/voucher/create', [VoucherControllerr::class, 'createVoucher']);
    Route::post('/admin/voucher/update', [VoucherControllerr::class, 'updateVoucher']);
    Route::post('/admin/voucher/delete', [VoucherControllerr::class, 'deleteVoucher']);

    // Lịch sử chuyển khoản ngân hàng
    Route::get('/thanh-toan/lich-su', [ThanhToanController::class, 'lichSuChuyenTien']);

    // Train chatbot
    Route::post('/admin/chat/train-all',      [TrainChatController::class, 'trainAll']);
    Route::post('/admin/chat/train-products', [TrainChatController::class, 'trainProducts']);
    Route::post('/admin/chat/train-vouchers', [TrainChatController::class, 'trainVouchers']);
    Route::post('/admin/chat/train-static',   [TrainChatController::class, 'trainStatic']);
});
