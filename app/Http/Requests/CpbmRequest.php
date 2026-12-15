<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CpbmRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check();
    }

    public function rules(): array
    {
        $cpbmId = $this->route('cpbm')?->id ?? $this->route('cpbm');

        return [
            'nik' => ['nullable', 'string', 'max:20', \Illuminate\Validation\Rule::unique('cpbms', 'nik')->ignore($cpbmId)],
            'name' => 'required|string|max:255',
            'address' => 'nullable|string|max:500',
            'rt' => 'nullable|string|max:10',
            'rw' => 'nullable|string|max:10',
            'district_id' => 'nullable|exists:regions,id',
            'region_id' => 'nullable|exists:regions,id',
            'phone' => 'nullable|string|max:30',
            'latitude' => 'nullable|numeric|between:-6.7500,-6.6900',
            'longitude' => 'nullable|numeric|between:108.5350,108.5800',
            'notes' => 'nullable|string|max:1000',
        ];
    }

    public function messages(): array
    {
        return [
            'nik.unique' => 'NIK ini sudah terdaftar dalam data CPBM.',
            'name.required' => 'Nama Kepala Keluarga wajib diisi.',
            'region_id.exists' => 'Kelurahan yang dipilih tidak valid.',
        ];
    }
}
