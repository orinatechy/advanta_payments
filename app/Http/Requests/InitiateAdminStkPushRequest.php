<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class InitiateAdminStkPushRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<mixed>|string> */
    public function rules(): array
    {
        return [
            'shortcode_id' => ['required', 'integer', 'min:1', 'exists:shortcodes,id'],
            'phone_number' => ['required', 'string', 'regex:/\A(?:\+?254|0)[17][0-9]{8}\z/'],
            'amount' => ['required', 'integer', 'min:1', 'max:150000'],
            'account_reference' => ['required', 'string', 'max:12', 'regex:/\A[A-Za-z0-9_-]+\z/'],
            'description' => ['required', 'string', 'min:1', 'max:13'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:100', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
        ];
    }
}
