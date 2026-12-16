<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CustomerRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // Không dùng "exists" để tránh lộ email nào có tài khoản; sai email/mật khẩu trả cùng một thông báo
            'email'    => 'required|email',
            'password' => 'required|max:255',
        ];
    }
    public function messages()
    {
        return [
            'email.required'    => 'Email không được để trống.',
            'email.email'       => 'Email không đúng định dạng.',
            'password.required' => 'Mật khẩu không được để trống.',
            'password.max'      => 'Mật khẩu không được quá 255 ký tự.',
        ];
    }
}
