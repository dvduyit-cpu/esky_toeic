<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

final class CandidateDetails
{
    public const COLUMNS = ['stt' => 'student_number', 'ngay_sinh' => 'birth_day', 'thang_sinh' => 'birth_month', 'nam_sinh' => 'birth_year', 'cccd' => 'national_id', 'dien_thoai' => 'phone', 'email' => 'contact_email'];

    public static function rules(): array
    {
        return ['student_number' => 'nullable|string|max:50', 'birth_day' => 'nullable|integer|between:1,31', 'birth_month' => 'nullable|integer|between:1,12', 'birth_year' => 'nullable|integer|between:1900,'.now()->year, 'national_id' => 'nullable|string|regex:/^[0-9]{9,12}$/', 'phone' => 'nullable|string|max:30', 'contact_email' => 'nullable|email|max:255'];
    }

    public static function validateDate(array $data): void
    {
        $parts = array_filter([$data['birth_day'] ?? null, $data['birth_month'] ?? null, $data['birth_year'] ?? null], fn ($v) => $v !== null && $v !== '');
        if ($parts && (count($parts) !== 3 || !checkdate((int) $data['birth_month'], (int) $data['birth_day'], (int) $data['birth_year']))) {
            throw ValidationException::withMessages(['birth_day' => 'Ngày, tháng, năm sinh phải đầy đủ và là ngày hợp lệ.']);
        }
    }
}
