<?php

namespace App\Support;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * Phone numbers are stored in E.164 (`+923001234567`) so the same person can
 * never sign up twice by typing `0300…` once and `+92 300…` the next time.
 * Any country is accepted; a number typed without `+` is read as Pakistani.
 */
final class Phone
{
    public const DEFAULT_REGION = 'PK';

    public static function normalize(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '' || strlen($raw) > 32) {
            return null;
        }

        // `0092…` is how many people type an international prefix.
        if (str_starts_with($raw, '00')) {
            $raw = '+'.substr($raw, 2);
        }

        $util = PhoneNumberUtil::getInstance();

        try {
            $number = $util->parse($raw, self::DEFAULT_REGION);
        } catch (NumberParseException) {
            return null;
        }

        if (! $util->isValidNumber($number)) {
            return null;
        }

        return $util->format($number, PhoneNumberFormat::E164);
    }

    public static function isValid(?string $raw): bool
    {
        return self::normalize($raw) !== null;
    }
}
