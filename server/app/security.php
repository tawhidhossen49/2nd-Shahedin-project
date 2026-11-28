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
    $secret = totp_decrypt($ctx->admin['totp_secret'] ?? null);
    if (!$secret || totp_match($secret, (string)$code) === null) {
        q('INSERT INTO auth_failures (scope) VALUES (?)', ["stepup:$uid"]);
        security_event('stepup_failed', $uid, $ctx->user['email'] ?? null);
        throw new ApiError('Enter the current 6-digit code from your authenticator app.', 403, 'step_up_required');
    }
}
