<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'account_type' => $this->input('account_type', 'customer'),
            'gst_number' => strtoupper(trim((string) $this->input('gst_number', ''))),
            'pan_number' => strtoupper(trim((string) $this->input('pan_number', ''))),
        ]);
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $gst = $this->input('gst_number');
            $pan = $this->input('pan_number');
            if ($this->input('account_type') === 'supplier'
                && is_string($gst) && strlen($gst) === 15
                && is_string($pan) && strlen($pan) === 10
                && substr($gst, 2, 10) !== $pan) {
                $validator->errors()->add('gst_number', 'The GST Number must contain the entered PAN Number.');
            }
        });
    }

    public function rules(): array
    {
        $supplier = $this->input('account_type') === 'supplier';

        return [
            'account_type' => ['required', Rule::in(['customer', 'supplier'])],
            'name' => [$supplier ? 'nullable' : 'required', 'string', 'max:255'],
            'company_name' => [$supplier ? 'required' : 'nullable', 'string', 'max:255'],
            'address' => [$supplier ? 'required' : 'nullable', 'string', 'max:2000'],
            'gst_number' => [
                $supplier ? 'required' : 'nullable',
                'string',
                'size:15',
                'regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][0-9A-Z]Z[0-9A-Z]$/',
                Rule::unique('supplier_profiles', 'gst_number'),
            ],
            'pan_number' => [
                $supplier ? 'required' : 'nullable',
                'string',
                'size:10',
                'regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/',
            ],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'mobile_no' => [$supplier ? 'required' : 'nullable', 'string', 'max:20'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ];
    }
}
