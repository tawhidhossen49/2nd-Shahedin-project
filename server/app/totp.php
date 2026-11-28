<?php
/**
 * Two-step login for admins: time-based one-time codes (RFC 6238, the 6-digit
 * codes of Google Authenticator, Microsoft Authenticator, Authy...).
 *
 * The shared secret is stored encrypted (AES-256-GCM, key derived from
 * config app_secret), so a copy of the database alone cannot produce codes.
 */
declare(strict_types=1);

const TOTP_PERIOD = 30;
const TOTP_DIGITS = 6;
const TOTP_ISSUER = 'Shahedin Admin';

function base32_encode(string $bin): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bin) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $chunk) $out .= $alphabet[bindec(str_pad($chunk, 5, '0'))];
    return $out;
}

function base32_decode(string $b32): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32));
    $bits = '';
    foreach (str_split($b32) as $c) $bits .= str_pad(decbin(strpos($alphabet, $c)), 5, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
    return $out;
}

function totp_new_secret(): string
{
    return base32_encode(random_bytes(20));   // 160 bits, as RFC 4226 recommends
}

function totp_at(string $secretB32, int $step): string
{
    $hash = hash_hmac('sha1', pack('J', $step), base32_decode($secretB32), true);
    $o = ord($hash[19]) & 0x0f;
    $n = ((ord($hash[$o]) & 0x7f) << 24) | (ord($hash[$o + 1]) << 16) | (ord($hash[$o + 2]) << 8) | ord($hash[$o + 3]);
    return str_pad((string)($n % (10 ** TOTP_DIGITS)), TOTP_DIGITS, '0', STR_PAD_LEFT);
}

/** The step the code matches (one step of clock drift either way allowed), or null. */
function totp_match(string $secretB32, string $code, ?int $now = null): ?int
{
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== TOTP_DIGITS) return null;
    $step = intdiv($now ?? time(), TOTP_PERIOD);
    foreach ([0, -1, 1] as $d) if (hash_equals(totp_at($secretB32, $step + $d), $code)) return $step + $d;
    return null;
}

function totp_uri(string $secretB32, string $account): string
{
    return 'otpauth://totp/' . rawurlencode(TOTP_ISSUER . ':' . $account) . '?' . http_build_query([
        'secret' => $secretB32, 'issuer' => TOTP_ISSUER, 'digits' => TOTP_DIGITS, 'period' => TOTP_PERIOD, 'algorithm' => 'SHA1',
    ]);
}

function totp_key(): string
{
    return hash('sha256', 'totp-secret|' . config('app_secret'), true);
}

function totp_encrypt(string $secretB32): string
{
    $iv = random_bytes(12);
    $ct = openssl_encrypt($secretB32, 'aes-256-gcm', totp_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $ct);
}

function totp_decrypt(?string $stored): ?string
{
    if (!$stored) return null;
    $raw = base64_decode($stored, true);
    if ($raw === false || strlen($raw) < 29) return null;
    $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', totp_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $pt === false ? null : $pt;
}
