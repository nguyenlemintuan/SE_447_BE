<?php

namespace App\Http\Controllers;

use App\Http\Requests\AdminDangNhapRequest;
use App\Http\Requests\capNhatAccountRequest;
use App\Http\Requests\capNhatCustomerRequest;
use App\Http\Requests\deleteAdminAccountRequest;
use App\Http\Requests\themAdminRequest;
use App\Http\Requests\themCustomerRequest;
use App\Http\Requests\xoaCustomerRequest;
use App\Models\AdminAccount;
use App\Models\Orders;
use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;


class AdminAccountController extends Controller
{
    public function getData(Request $request)
    {
        $data = AdminAccount::get();

        return response()->json([
            'data' => $data
        ]);
    }
    public function getDataCustomer(Request $request)
    {
        $data = Customer::get();

        return response()->json([
            'data' => $data
        ]);
    }
    public function update(capNhatAccountRequest $request)
    {
        $account = AdminAccount::find($request->id);
        $data = [
            'ho_va_ten'   => $request->ho_va_ten,
            'email'       => $request->email,
            'so_dien_thoai' => $request->so_dien_thoai,
            'dia_chi'     => $request->dia_chi,
            'ngay_sinh'   => $request->ngay_sinh,
        ];

        // Mật khẩu để trống = giữ nguyên mật khẩu cũ
        if ($request->filled('password') && !Hash::check($request->password, $account->password)) {
            $data['password'] = Hash::make($request->password);
        }

        $account->update($data);
        return response()->json([
            'status' => true,
            'message' => "Đã cập nhật tài khoản " . $request->ho_va_ten . " thành công.",
        ]);
    }

    public function delete(deleteAdminAccountRequest $request)
    {
        $admin = AdminAccount::find($request->id);

        // Không cho tự xoá chính mình hoặc xoá admin cuối cùng: tránh mất quyền vào trang quản trị
        $current = Auth::guard('sanctum')->user();
        if ($current instanceof AdminAccount && $current->id === $admin->id) {
            return response()->json(['status' => false, 'message' => 'Bạn không thể tự xoá tài khoản đang đăng nhập.'], 422);
        }
        if (AdminAccount::count() <= 1) {
            return response()->json(['status' => false, 'message' => 'Không thể xoá tài khoản quản trị cuối cùng.'], 422);
        }

        $admin->tokens()->delete();
        $admin->delete();
        return response()->json([
            'status' => true,
            'message' => "Đã xóa tài khoản thành công.",
        ]);
    }

    public function Login(AdminDangNhapRequest $request)
    {
        $admin = AdminAccount::where('email', $request->email)->first();
        if ($admin && Hash::check($request->password, $admin->password)) {
            return response()->json([
                'status' => 1,
                'message' => "Đã đăng nhập thành công.",
                'token' => $admin->createToken('token_admin')->plainTextToken,
            ]);
        } else {
            return response()->json([
                'status' => 0,
                'message' => "Tài khoản hoặc mật khẩu của bạn không chính xác.",
            ]);
        }
    }

    public function checkToken()
    {
        $user_login = Auth::guard('sanctum')->user();
        // Chỉ token của tài khoản quản trị mới hợp lệ ở đây (token khách hàng bị từ chối)
        if ($user_login instanceof AdminAccount) {
            return response()->json([
                'status' => 1,
                'ho_ten' => $user_login->ho_va_ten
            ]);
        } else {
            return response()->json([
                'status' => 0,
                'message' => 'Bạn cần đăng nhập hệ thống'
            ]);
        }
    }
    public function logout(Request $request)
    {
         $user = Auth::guard('sanctum')->user();
        if ($user) {
            DB::table('personal_access_tokens')
                ->where('id', $user->currentAccessToken()->id)
                ->delete();
            return response()->json([
                'status'  => 1,
                'message' => "Đăng xuất thành công",
            ]);
        } else {
            return response()->json([
                'status'  => 0,
                'message' => "Có lỗi xảy ra",
            ]);
        }
    }
    public function create(themAdminRequest $request)
    {
        AdminAccount::create([
            'ho_va_ten'     => $request->ho_va_ten,
            'email'         => $request->email,
            'password'      => Hash::make($request->password),
            'so_dien_thoai' => $request->so_dien_thoai,
            'dia_chi'       => $request->dia_chi,
            'ngay_sinh'     => $request->ngay_sinh,
        ]);
        return response()->json([
            'status' => true,
            'message' => "Đã đăng ký tài khoản thành công.",
        ]);
    }
        public function createCustomer(themCustomerRequest $request)
    {
        Customer::create([
            'ho_va_ten'     => $request->ho_va_ten,
            'email'         => $request->email,
            'password'      => Hash::make($request->password),
            'so_dien_thoai' => $request->so_dien_thoai,
            'dia_chi'       => $request->dia_chi,
            'ngay_sinh'     => $request->ngay_sinh,
        ]);
        return response()->json([
            'status' => true,
            'message' => "Đã đăng ký tài khoản thành công.",
        ]);
    }
     public function updateCustomer(capNhatCustomerRequest $request)
    {
        $customer = Customer::find($request->id);
        $data = [
            'ho_va_ten'   => $request->ho_va_ten,
            'email'       => $request->email,
            'so_dien_thoai' => $request->so_dien_thoai,
            'dia_chi'     => $request->dia_chi,
            'ngay_sinh'   => $request->ngay_sinh,
        ];

        // Mật khẩu để trống = giữ nguyên mật khẩu cũ
        if ($request->filled('password') && !Hash::check($request->password, $customer->password)) {
            $data['password'] = Hash::make($request->password);
        }

        $customer->update($data);
        return response()->json([
            'status' => true,
            'message' => "Đã cập nhật tài khoản " . $request->ho_va_ten . " thành công.",
        ]);
    }

    public function deleteCustomer(xoaCustomerRequest $request)
    {
        $customer = Customer::find($request->id);

        // Bảng orders có khoá ngoại cascade: xoá khách sẽ xoá luôn đơn hàng và doanh thu đã ghi nhận
        if (Orders::where('id_khach_hang', $customer->id)->exists()) {
            return response()->json([
                'status' => false,
                'message' => 'Khách hàng này đã có đơn hàng nên không thể xoá (để giữ lịch sử đơn và doanh thu).',
            ], 422);
        }

        $customer->tokens()->delete();
        $customer->delete();
        return response()->json([
            'status' => true,
            'message' => "Đã xóa tài khoản thành công.",
        ]);
    }
}
