<?php

namespace App\Rules;

use App\Support\EmailTypo;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Rejects email addresses that can never receive mail: an
 * incomplete domain ("name@gma") or a mistyped well-known provider
 * ("name@gmail.co"), with the likely correction named so the user
 * can fix it on the spot instead of wondering why the
 * verification email never arrives.
 */
class CompleteEmailDomain implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value) || $value === '') {
            return;
        }

        $suggestion = EmailTypo::suggestionFor($value);
        if ($suggestion !== null) {
            $fail("Did you mean {$suggestion}? Please check the email address.");
            return;
        }

        if (!EmailTypo::hasCompleteDomain($value)) {
            $fail('Please enter a complete email address, including the domain (for example, name@gmail.com).');
        }
    }
}
