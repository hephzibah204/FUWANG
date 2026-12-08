<?php

namespace App\Support;

/**
 * Catches mistyped email domains at registration (owner ruling
 * 2026-12-08, after the verification-email investigation found
 * accounts registered with addresses like "name@gma" and
 * "name@gmail.co" that can never receive mail).
 *
 * Deliberately conservative: it only speaks up when the domain is
 * a near miss of a well-known provider, so real custom domains
 * (example.com, mygmail.com, a school's own domain) pass silently.
 */
class EmailTypo
{
    private const PROVIDERS = [
        'gmail.com',
        'yahoo.com',
        'yahoo.co.uk',
        'hotmail.com',
        'hotmail.co.uk',
        'outlook.com',
        'live.com',
        'icloud.com',
        'proton.me',
        'protonmail.com',
        'aol.com',
        'gmx.com',
        'mail.com',
        'zoho.com',
        'yandex.com',
    ];

    /**
     * The corrected email when the domain looks like a mistyped
     * well-known provider, or null when nothing looks wrong.
     */
    public static function suggestionFor(string $email): ?string
    {
        $email = trim(mb_strtolower($email));
        $at = strrpos($email, '@');
        if ($at === false) {
            return null;
        }

        $local = substr($email, 0, $at);
        $domain = substr($email, $at + 1);
        if ($local === '' || $domain === '') {
            return null;
        }

        // No dot at all ("gma", "gmail", "yaho"): suggest when the
        // fragment is close to a provider's name.
        if (!str_contains($domain, '.')) {
            foreach (self::PROVIDERS as $provider) {
                $name = substr($provider, 0, strpos($provider, '.'));
                if (levenshtein($domain, $name) <= 2) {
                    return $local . '@' . $provider;
                }
            }

            return null;
        }

        if (in_array($domain, self::PROVIDERS, true)) {
            return null;
        }

        $name = substr($domain, 0, strpos($domain, '.'));
        $suffix = substr($domain, strpos($domain, '.') + 1);

        foreach (self::PROVIDERS as $provider) {
            [$providerName, $providerSuffix] = explode('.', $provider, 2);

            // Same name, mistyped suffix: gmail.co, gmail.con, yahoo.cm
            if ($name === $providerName && levenshtein($suffix, $providerSuffix) <= 1) {
                return $local . '@' . $provider;
            }

            // Right suffix, name out by one letter or one swapped
            // pair: gmial.com, gmal.com, hotmial.com
            if ($suffix === $providerSuffix
                && (levenshtein($name, $providerName) === 1 || self::isSingleTransposition($name, $providerName))) {
                return $local . '@' . $provider;
            }
        }

        return null;
    }

    /**
     * True when $a becomes $b by swapping one pair of adjacent
     * letters (the most common typing slip, which plain
     * levenshtein counts as two edits).
     */
    private static function isSingleTransposition(string $a, string $b): bool
    {
        if (strlen($a) !== strlen($b) || $a === $b) {
            return false;
        }

        $diffs = [];
        for ($i = 0, $n = strlen($a); $i < $n; $i++) {
            if ($a[$i] !== $b[$i]) {
                $diffs[] = $i;
            }
        }

        if (count($diffs) !== 2 || $diffs[1] !== $diffs[0] + 1) {
            return false;
        }

        return $a[$diffs[0]] === $b[$diffs[1]] && $a[$diffs[1]] === $b[$diffs[0]];
    }

    /**
     * A complete domain has at least one dot and a final part of
     * two or more characters ("gma" is not complete).
     */
    public static function hasCompleteDomain(string $email): bool
    {
        $email = trim($email);
        $at = strrpos($email, '@');
        if ($at === false) {
            return false;
        }

        $domain = substr($email, $at + 1);
        if (!str_contains($domain, '.')) {
            return false;
        }

        return strlen(substr(strrchr($domain, '.'), 1)) >= 2;
    }
}
