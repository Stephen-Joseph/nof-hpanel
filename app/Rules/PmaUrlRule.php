<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Validates per-node phpMyAdmin URLs: HTTPS scheme, host only, no port, path, query, or fragment.
 */
class PmaUrlRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value)) {
            $fail('The phpMyAdmin URL must be a valid HTTPS URL (host only, no path).');

            return;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return;
        }

        if (preg_match('/\s/', $trimmed) === 1 || str_contains($trimmed, '?') || str_contains($trimmed, '#')) {
            $fail('The phpMyAdmin URL must contain only https:// and the host name (no path, query, or fragment).');

            return;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            $fail('The phpMyAdmin URL is invalid.');

            return;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($scheme !== 'https') {
            $fail('The phpMyAdmin URL must use the https:// scheme.');

            return;
        }

        if ($host === '' || ! str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            $fail('The phpMyAdmin URL must specify a valid hostname.');

            return;
        }

        if (
            isset($parts['port'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['path']) && $parts['path'] !== '')
        ) {
            $fail('The phpMyAdmin URL must be host-only with no port, credentials, or path.');
        }
    }
}
