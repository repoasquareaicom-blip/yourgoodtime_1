<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendOtpMailRequest extends FormRequest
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
            'expires_minutes' => ['required', 'integer', 'min:1', 'max:15'],
            'purpose' => ['required', 'string', 'in:login,signup,email_verification,password_reset'],
        ];
    }
}
