<?php

declare(strict_types=1);

namespace App\Services\Import;

class ArabicOffsetValidator
{
    public const UNIT_CODEPOINTS = 'unicode_codepoints';

    public const UNIT_UTF8_BYTES = 'utf8_bytes';

    public const UNIT_UTF16_UNITS = 'utf16_code_units';

    /**
     * Validate and extract a slice from an Arabic text according to the specified offset convention.
     *
     * @return array{valid: bool, slice: ?string, reason: ?string}
     */
    public function validateAndSlice(
        string $text,
        int $start,
        int $end,
        string $convention = self::UNIT_CODEPOINTS,
    ): array {
        if ($start < 0 || $end <= $start) {
            return ['valid' => false, 'slice' => null, 'reason' => "Invalid offset range [{$start}, {$end}]."];
        }

        if ($convention === self::UNIT_CODEPOINTS) {
            $len = mb_strlen($text, 'UTF-8');
            if ($end > $len) {
                return ['valid' => false, 'slice' => null, 'reason' => "Codepoint end [{$end}] exceeds length [{$len}]."];
            }

            $slice = mb_substr($text, $start, $end - $start, 'UTF-8');

            return ['valid' => true, 'slice' => $slice, 'reason' => null];
        }

        if ($convention === self::UNIT_UTF8_BYTES) {
            $len = strlen($text);
            if ($end > $len) {
                return ['valid' => false, 'slice' => null, 'reason' => "UTF-8 byte end [{$end}] exceeds length [{$len}]."];
            }

            $slice = substr($text, $start, $end - $start);
            if (! mb_check_encoding($slice, 'UTF-8')) {
                return ['valid' => false, 'slice' => null, 'reason' => 'Byte slice split a multibyte UTF-8 character (invalid UTF-8).'];
            }

            return ['valid' => true, 'slice' => $slice, 'reason' => null];
        }

        if ($convention === self::UNIT_UTF16_UNITS) {
            $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
            $len = intdiv(strlen($utf16), 2);
            if ($end > $len) {
                return ['valid' => false, 'slice' => null, 'reason' => "UTF-16 end [{$end}] exceeds length [{$len}]."];
            }

            $raw = substr($utf16, $start * 2, ($end - $start) * 2);
            $slice = mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE');
            if (! mb_check_encoding($slice, 'UTF-8')) {
                return ['valid' => false, 'slice' => null, 'reason' => 'UTF-16 slice produced invalid UTF-8.'];
            }

            return ['valid' => true, 'slice' => $slice, 'reason' => null];
        }

        return ['valid' => false, 'slice' => null, 'reason' => "Unsupported offset convention [{$convention}]."];
    }
}
