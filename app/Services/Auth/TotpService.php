<?php

declare(strict_types=1);

namespace App\Services\Auth;

use InvalidArgumentException;

final class TotpService
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const PERIOD_SECONDS = 30;

    private const DIGITS = 6;

    public function generateSecret(int $byteLength = 20): string
    {
        return $this->base32Encode(random_bytes($byteLength));
    }

    public function codeAt(string $base32Secret, ?int $timestamp = null): string
    {
        $binarySecret = $this->base32Decode($base32Secret);
        $counter = intdiv($timestamp ?? time(), self::PERIOD_SECONDS);
        $packedCounter = pack('J', $counter);
        $hash = hash_hmac('sha1', $packedCounter, $binarySecret, true);

        $offset = ord($hash[19]) & 0x0F;
        $truncated = (
            ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF)
        );

        return str_pad((string) ($truncated % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    public function verify(string $base32Secret, string $code, int $window = 1, ?int $timestamp = null): bool
    {
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return false;
        }

        $now = $timestamp ?? time();

        for ($step = -$window; $step <= $window; $step++) {
            $expected = $this->codeAt($base32Secret, $now + ($step * self::PERIOD_SECONDS));
            if (hash_equals($expected, $code)) {
                return true;
            }
        }

        return false;
    }

    public function provisioningUri(string $issuer, string $accountEmail, string $base32Secret): string
    {
        $label = rawurlencode("{$issuer}:{$accountEmail}");

        return sprintf(
            'otpauth://totp/%s?secret=%s&issuer=%s&algorithm=SHA1&digits=%d&period=%d',
            $label,
            rawurlencode($base32Secret),
            rawurlencode($issuer),
            self::DIGITS,
            self::PERIOD_SECONDS,
        );
    }

    private function base32Encode(string $bytes): string
    {
        $bits = '';
        $length = strlen($bytes);

        for ($i = 0; $i < $length; $i++) {
            $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
        }

        $encoded = '';
        foreach (str_split($bits, 5) as $chunk) {
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            $encoded .= self::BASE32_ALPHABET[(int) bindec($chunk)];
        }

        return $encoded;
    }

    private function base32Decode(string $base32): string
    {
        $clean = strtoupper(rtrim(trim($base32), '='));
        if ($clean === '') {
            throw new InvalidArgumentException('TOTP secret cannot be empty.');
        }

        $bits = '';
        $length = strlen($clean);

        for ($i = 0; $i < $length; $i++) {
            $pos = strpos(self::BASE32_ALPHABET, $clean[$i]);
            if ($pos === false) {
                throw new InvalidArgumentException('Invalid Base32 character in TOTP secret.');
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }

        $bytes = '';
        foreach (str_split($bits, 8) as $byteBits) {
            if (strlen($byteBits) === 8) {
                $bytes .= chr((int) bindec($byteBits));
            }
        }

        return $bytes;
    }
}
