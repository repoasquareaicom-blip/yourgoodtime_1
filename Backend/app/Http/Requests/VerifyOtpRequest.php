<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VerifyOtpRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:254'],
            'otp' => ['required', 'string', 'regex:/\A[0-9]{4}\z/'],
            'purpose' => ['required', 'string', 'in:login,signup,email_verification,password_reset'],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
        ];
    }
}
