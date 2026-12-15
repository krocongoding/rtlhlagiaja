<?php

namespace App\Http\Requests;

use App\Models\Cpbm;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CpbmRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check();
    }

    /**
     * Copy-pasting from Excel often brings spaces, dashes, or a leading
     * apostrophe in the NIK. Normalize before the uniqueness check so
     * "3274 0111 2233 0001" is recognized as the same NIK already stored.
     */
    protected function prepareForValidation(): void
    {
        $nik = preg_replace('/\D+/', '', (string) $this->input('nik', '')) ?? '';

        $this->merge([
            'nik' => $nik !== '' ? $nik : null,
            'name' => trim((string) $this->input('name', '')),
            'address' => $this->filled('address') ? trim((string) $this->input('address')) : null,
        ]);
    }

    /**
     * Duplicate guard at input time: saving a CPBM whose NIK already exists
     * is rejected with a message naming the existing record, so manual
     * copy-paste input cannot create duplicates.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $nik = $this->input('nik');
            if (! $nik) {
                return;
            }

            $cpbmId = $this->route('cpbm')?->id ?? $this->route('cpbm');
            $existing = Cpbm::with('region')
                ->where('nik', $nik)
                ->when($cpbmId, fn ($q) => $q->where('id', '!=', $cpbmId))
                ->first();

            if ($existing) {
                $where = $existing->region ? " di Kelurahan {$existing->region->name}" : '';
                $validator->errors()->add(
                    'nik',
                    "NIK {$nik} sudah terdaftar atas nama {$existing->name}{$where}. Data tidak disimpan agar tidak duplikat."
                );
            }
        });
    }

    public function rules(): array
    {
        $cpbmId = $this->route('cpbm')?->id ?? $this->route('cpbm');

        return [
            'nik' => ['nullable', 'string', 'max:20'], // uniqueness + message handled in withValidator()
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
            'name.required' => 'Nama Kepala Keluarga wajib diisi.',
            'region_id.exists' => 'Kelurahan yang dipilih tidak valid.',
        ];
    }
}
