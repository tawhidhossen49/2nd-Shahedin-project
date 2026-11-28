<?php
/**
 * Security record keeping and alerts.
 *
 *   security_event()  one row in security_events for every admin login, failed
 *                     two-step code, and change to who is an admin
 *   security_alert()  an email to config 'alert_emails' for the events an owner
 *                     must hear about at once (admin login, admin added or changed)
 *
 * Neither may ever break the request that caused it.
 */
declare(strict_types=1);

function security_event(string $event, ?string $userId = null, ?string $email = null, ?string $detail = null): void
{
    try {
        q('INSERT INTO security_events (event, user_id, email, ip, user_agent, detail) VALUES (?, ?, ?, ?, ?, ?)',
          [$event, $userId, $email, client_ip(), substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), $detail === null ? null : substr($detail, 0, 2000)]);
    } catch (Throwable $e) {
        error_log('security_event failed: ' . $e->getMessage());
    }
}

/** A short plain-text email to the owners. Sent after the reply, so nobody waits for mail. */
function security_alert(string $subject, string $body): void
{
    $to = array_filter((array)(config('alert_emails') ?? []), fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL));
    if (!$to) return;
    // The automatic tests use accounts on example.invalid, a domain that cannot exist. Their
    // events stay in security_events but send no email. (Not a way to hide a real attack: making
    // such an account already needs a two-step admin login, which itself sent an alert.)
    if (preg_match('/@example\.invalid/i', $subject)) return;
    $ip = client_ip();
    $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200);
    $when = gmdate('Y-m-d H:i') . ' UTC';
    register_shutdown_function(function () use ($to, $subject, $body, $ip, $ua, $when) {
        try {
            if (function_exists('litespeed_finish_request')) litespeed_finish_request();
            elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            $text = "$body\r\n\r\nWhen: $when\r\nFrom IP: $ip\r\nBrowser: $ua\r\n\r\n"
                  . "If this was not you or another admin, log in and check Admin -> Team & access at once.\r\n";
            $headers = "From: Shahedin Security <security@api.shahedin.com>\r\nContent-Type: text/plain; charset=UTF-8";
            foreach ($to as $addr) mail($addr, '[Shahedin security] ' . $subject, $text, $headers);
        } catch (Throwable $e) {
            error_log('security_alert failed: ' . $e->getMessage());
        }
    });
}

/* ---------- the half-finished admin login (password checked, code not yet) ---------- */

/** A short-lived signed ticket that says "this admin's password was right", nothing more. */
function mfa_ticket(string $userId): string
{
    $data = base64_encode(json_encode(['u' => $userId, 'e' => time() + 300, 'n' => bin2hex(random_bytes(8))]));
    return $data . '.' . hash_hmac('sha256', 'mfa|' . $data, config('app_secret'));
}

function mfa_ticket_user(string $ticket): ?string
{
    $i = strrpos($ticket, '.');
    if ($i === false) return null;
    $data = substr($ticket, 0, $i);
    if (!hash_equals(hash_hmac('sha256', 'mfa|' . $data, config('app_secret')), substr($ticket, $i + 1))) return null;
    $p = json_decode((string)base64_decode($data, true), true);
    if (!is_array($p) || ($p['e'] ?? 0) < time() || !is_string($p['u'] ?? null)) return null;
    return $p['u'];
}

/** Whether $scope already has $max failures in the last 15 minutes (only counts; the caller records). */
function too_many_failures(string $scope, int $max): bool
{
    return (int)q('SELECT COUNT(*) FROM auth_failures WHERE scope = ? AND failed_at > UTC_TIMESTAMP(6) - INTERVAL 15 MINUTE', [$scope])->fetchColumn() >= $max;
}

/**
 * Step-up check for powerful admin actions: the caller's own current two-step code.
 * A stolen admin session alone (without the phone) cannot add, promote or remove admins.
 */
function require_step_up(Ctx $ctx, ?string $code): void
{
    $uid = (string)$ctx->uid();
    if (too_many_failures("stepup:$uid", 5)) throw new ApiError('Too many wrong codes. Wait 15 minutes.', 429, 'over_request_rate_limit');
    // An admin with a phone number confirms with an SMS code (admin_stepup_send), otherwise with the authenticator app.
    if (!empty($ctx->admin['mfa_phone'])) {
        $ok = check_admin_code($uid, 'stepup', $code);
    } else {
        $secret = totp_decrypt($ctx->admin['totp_secret'] ?? null);
        $ok = $secret && totp_match($secret, (string)$code) !== null;
    }
    if (!$ok) {
        q('INSERT INTO auth_failures (scope) VALUES (?)', ["stepup:$uid"]);
        security_event('stepup_failed', $uid, $ctx->user['email'] ?? null);
        throw new ApiError(empty($ctx->admin['mfa_phone']) ? 'Enter the current 6-digit code from your authenticator app.' : 'Enter the 6-digit code we just sent you by SMS.', 403, 'step_up_required');
    }
}

/* ---------- second-step codes by SMS (admins with mfa_phone) ---------- */

const ADMIN_CODE_MINUTES = 5;
const ADMIN_CODE_TRIES = 5;
const ADMIN_CODES_PER_HOUR = 8;
const TRUSTED_DEVICE_DAYS = 30;

/** "8801711455449" -> "017•••••449": enough for a person to recognise their own number. */
function mask_phone(?string $p): string
{
    $p = (string)$p;
    return strlen($p) >= 13 ? '0' . substr($p, 3, 2) . '•••••' . substr($p, -3) : '';
}

function admin_code_hash(string $userId, string $purpose, string $code): string
{
    return hash_hmac('sha256', "admin|$userId|$purpose|$code", config('app_secret'));
}

/** Texts a fresh 6-digit code to the admin's own number. Only reached after the password (or an admin login) was proved. */
function send_admin_code(string $userId, string $phone, string $purpose): void
{
    $last = q('SELECT sent_at FROM admin_codes WHERE user_id = ? AND purpose = ?', [$userId, $purpose])->fetchColumn();
    if ($last && strtotime($last . ' UTC') > time() - 30) {
        throw new ApiError('A code was just sent. Please wait 30 seconds before asking for another.', 429, 'over_sms_send_rate_limit');
    }
    $hour = (int)q("SELECT COUNT(*) FROM security_events WHERE user_id = ? AND event = 'admin_code_sent' AND created_at > UTC_TIMESTAMP(6) - INTERVAL 1 HOUR", [$userId])->fetchColumn();
    if ($hour >= ADMIN_CODES_PER_HOUR) throw new ApiError('Too many codes in one hour. Please wait and try again.', 429, 'over_sms_send_rate_limit');
    $code = sprintf('%06d', random_int(0, 999999));
    q('REPLACE INTO admin_codes (user_id, purpose, code_hash, attempts, sent_at, expires_at) VALUES (?, ?, ?, 0, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) + INTERVAL ? MINUTE)',
      [$userId, $purpose, admin_code_hash($userId, $purpose, $code), ADMIN_CODE_MINUTES]);
    security_event('admin_code_sent', $userId, null, $purpose);
    // Numbers listed in config sms_sink (the automatic tests) are never texted.
    if (in_array($phone, (array)(config('sms_sink') ?? []), true)) return;
    try {
        send_sms($phone, "Shahedin admin code: $code\nকোডটি কাউকে দেবেন না।");
    } catch (ApiError $e) {
        q('DELETE FROM admin_codes WHERE user_id = ? AND purpose = ?', [$userId, $purpose]);
        throw new ApiError("Couldn't send the SMS code. Please try again in a minute.", 502, 'sms_send_failed');
    }
}

/** True once for the right code: each try is counted first (no racing past the limit), and the code is used up. */
function check_admin_code(string $userId, string $purpose, ?string $code): bool
{
    $code = preg_replace('/\D/', '', (string)$code);
    if (strlen($code) !== 6) return false;
    $counted = q('UPDATE admin_codes SET attempts = attempts + 1 WHERE user_id = ? AND purpose = ? AND attempts < ? AND expires_at > UTC_TIMESTAMP(6)',
                 [$userId, $purpose, ADMIN_CODE_TRIES])->rowCount();
    if (!$counted) return false;
    $hash = admin_code_hash($userId, $purpose, $code);
    return q('DELETE FROM admin_codes WHERE user_id = ? AND purpose = ? AND code_hash = ?', [$userId, $purpose, $hash])->rowCount() === 1;
}

/* ---------- "remember this computer for 30 days" ---------- */

function trust_device(string $userId): string
{
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    q('INSERT INTO trusted_devices (token_hash, user_id, expires_at, user_agent) VALUES (?, ?, UTC_TIMESTAMP(6) + INTERVAL ? DAY, ?)',
      [hash('sha256', $token), $userId, TRUSTED_DEVICE_DAYS, substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]);
    return $token;
}

function device_trusted(string $userId, ?string $token): bool
{
    if (!$token || !preg_match('/^[A-Za-z0-9_-]{40,}$/', $token)) return false;
    return (bool)q('SELECT 1 FROM trusted_devices WHERE token_hash = ? AND user_id = ? AND expires_at > UTC_TIMESTAMP(6)', [hash('sha256', $token), $userId])->fetchColumn();
}

/** After a password change, a phone change or a reset: every remembered computer and admin login of that person ends. */
function forget_admin_access(string $userId, ?string $keepToken = null): void
{
    q('DELETE FROM trusted_devices WHERE user_id = ?', [$userId]);
    if ($keepToken) q('DELETE FROM sessions WHERE user_id = ? AND token_hash <> ?', [$userId, hash('sha256', $keepToken)]);
    else q('DELETE FROM sessions WHERE user_id = ?', [$userId]);
}
