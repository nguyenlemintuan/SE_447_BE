<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AdminDangNhapRequest extends FormRequest
{
     public function authorize(): bool
    {
        return true;
    }

    public function rules(): array

    {
        return [
            // Không dùng "exists" để tránh lộ email nào có tài khoản; sai email/mật khẩu trả cùng một thông báo
            'email' => 'required|email',
            'password' => 'required|max:255'
        ];
    }

}
