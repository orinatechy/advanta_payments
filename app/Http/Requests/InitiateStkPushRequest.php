<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class InitiateStkPushRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'phone_number' => ['required', 'string', 'regex:/^(?:\\+?254|0)(?:1|7)\\d{8}$/'],
            'amount' => ['required', 'integer', 'min:1', 'max:150000'],
            'account_reference' => ['nullable', 'string', 'max:12', 'regex:/^[A-Za-z0-9_-]+$/'],
        ];
    }
}
