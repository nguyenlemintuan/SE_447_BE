<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class themVoucherRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }


    public function rules(): array
    {
        return [
            'ma_code'               => 'required|unique:vouchers,ma_code',
            'ten_voucher'           => 'required|string|max:255',
            'hinh_anh'              => 'nullable|string|max:255',
            'tinh_trang'            => 'nullable|boolean',
            'thoi_gian_bat_dau'     => 'required|date',
            'thoi_gian_ket_thuc'    => 'required|date|after:thoi_gian_bat_dau',
            'loai_giam'             => 'required|integer|in:0,1',
            'so_giam_gia'           => 'required|numeric|min:0' . ((int) $this->input('loai_giam') === 1 ? '|max:100' : ''),
            'so_tien_toi_da'        => 'required|numeric|min:0',
            'don_hang_toi_thieu'    => 'required|numeric|min:0',
        ];
    }
    public function messages()
    {
        return [
        'ma_code.required'          => 'Mã code là bắt buộc.',
        'ma_code.unique'            => 'Mã code này đã tồn tại.',

        'thoi_gian_bat_dau.required' => 'Thời gian bắt đầu là bắt buộc.',
        'thoi_gian_bat_dau.date'    => 'Thời gian bắt đầu phải là định dạng ngày hợp lệ.',

        'thoi_gian_ket_thuc.required' => 'Thời gian kết thúc là bắt buộc.',
        'thoi_gian_ket_thuc.date'   => 'Thời gian kết thúc phải là định dạng ngày hợp lệ.',
        'thoi_gian_ket_thuc.after'  => 'Thời gian kết thúc phải sau thời gian bắt đầu.',

        'loai_giam.required'        => 'Loại giảm giá là bắt buộc.',
        'loai_giam.integer'         => 'Loại giảm giá phải là số nguyên.',

        'so_giam_gia.required'      => 'Số giảm giá là bắt buộc.',
        'so_giam_gia.numeric'       => 'Số giảm giá phải là số.',
        'so_giam_gia.min'           => 'Số giảm giá phải lớn hơn hoặc bằng 0.',
        'so_giam_gia.max'           => 'Voucher giảm theo phần trăm chỉ được giảm tối đa 100%.',
        'loai_giam.in'              => 'Loại giảm giá không hợp lệ.',

        'so_tien_toi_da.required'   => 'Số tiền tối đa là bắt buộc.',
        'so_tien_toi_da.numeric'    => 'Số tiền tối đa phải là số.',
        'so_tien_toi_da.min'        => 'Số tiền tối đa phải lớn hơn hoặc bằng 0.',

        'don_hang_toi_thieu.required'   => 'Đơn hàng tối thiểu là bắt buộc.',
        'don_hang_toi_thieu.numeric'    => 'Đơn hàng tối thiểu phải là số.',
        'don_hang_toi_thieu.min'        => 'Đơn hàng tối thiểu phải lớn hơn hoặc bằng 0.',

        ];
    }
}
