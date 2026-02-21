<?php

namespace App\Http\Requests;

use App\Support\AccountSanitiser;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class StoreAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', Rule::in(AccountSanitiser::VALID_TYPES)],
            'path' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * Build the validated, sanitised full account name (e.g. "assets:bank:monzo").
     *
     * @throws InvalidArgumentException if the sanitised name is invalid/empty.
     */
    public function accountFullName(): string
    {
        return AccountSanitiser::buildFullName(
            $this->validated('type'),
            $this->validated('path'),
        );
    }
}
