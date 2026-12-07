<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PaymentGatewayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $type = $this->has('type') ? strtoupper(trim((string) $this->input('type'))) : null;

        if ($type !== null) {
            $this->merge(['type' => $type]);
        }

        if ($this->has('reference')) {
            $reference = trim((string) $this->input('reference'));
            if ($type === 'IBAN') {
                $reference = strtoupper(preg_replace('/\s+/', '', $reference) ?? $reference);
            }
            $this->merge(['reference' => $reference]);
        }
    }

    public function rules(): array
    {
        return [
            'type' => ['required', 'string', Rule::in(['MBWAY', 'PAYPAL', 'IBAN', 'MB', 'VISA'])],
            'reference' => ['required', 'string', 'max:50'],
            'value' => ['required', 'integer', 'min:1', 'max:99'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $type = $this->input('type');
            $reference = (string) $this->input('reference');

            $isValid = match ($type) {
                'MBWAY' => preg_match('/^9\d{8}$/', $reference) === 1,
                'PAYPAL' => filter_var($reference, FILTER_VALIDATE_EMAIL) !== false,
                'IBAN' => preg_match('/^[A-Z]{2}\d{23}$/', $reference) === 1,
                'MB' => preg_match('/^\d{5}-\d{9}$/', $reference) === 1,
                'VISA' => preg_match('/^4\d{15}$/', $reference) === 1,
                default => false,
            };

            if (!$isValid) {
                $validator->errors()->add('reference', "O formato da referência é inválido para o método {$type}.");
            }
        });
    }
}