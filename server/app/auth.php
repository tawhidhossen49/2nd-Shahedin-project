<?php
/**
 * Logins. Replaces Supabase Auth:
 *   - phone + SMS code (students), sent through BulkSMSBD
 *   - email + password (admins; the bcrypt hashes copied from Supabase still work)
 *     PLUS a 6-digit code from an authenticator app (two-step login, totp.php)
 *   - Google
 *
 * A login gives the browser a random token. Only its sha256 is stored, so a
 * copy of the database cannot be used to log in as anyone.
 *
 * Admin powers come ONLY from a two-step login (sessions.aal = 2), which lasts
 * 12 hours and is never extended. A login by SMS code or Google (aal = 1) is a
 * student login, even for an admin's own account: a stolen password, phone
 * number or Google account alone never opens the admin panel.
 */
declare(strict_types=1);

const SESSION_DAYS = 30;
const ADMIN_SESSION_HOURS = 12;
const OTP_MINUTES = 10;     // SMS to some operators takes minutes; 5 was too short (2027-01-02)
const OTP_MAX_TRIES = 5;
const OTP_VERIFY_PER_IP = 60;     // code checks per address per 10 minutes (mobile networks share addresses)

final class Ctx
{
    /** @param array|null $admin the admins row, or null (always null unless the login was two-step) */
    public function __construct(public ?array $user = null, public ?array $admin = null, public int $aal = 1) {}

    public function uid(): ?string { return $this->user['id'] ?? null; }
    public function isAdmin(): bool { return $this->admin !== null; }
    public function isMain(): bool { return ($this->admin['role'] ?? '') === 'main'; }

    /** Supabase's admin_can(page): a main admin may do everything, a partial admin only their pages. */
    public function can(string $page): bool
    {
        if (!$this->admin) return false;
        return $this->isMain() || in_array($page, $this->admin['permissions'], true);
    }
}

/** Who is calling, from the "Authorization: Bearer <token>" header. */
function current_ctx(): Ctx
{
    static $ctx = null;
    if ($ctx) return $ctx;
    $token = bearer_token();
    if ($token === null) return $ctx = new Ctx();

    $row = q('SELECT s.user_id, s.last_used_at, s.aal AS session_aal, u.* FROM sessions s JOIN users u ON u.id = s.user_id
              WHERE s.token_hash = ? AND s.expires_at > UTC_TIMESTAMP(6)', [hash('sha256', $token)])->fetch();
    // A token that was sent but is unknown or expired is an error, not a visitor:
    // the browser then drops it and the page shows the person as logged out.
    if (!$row) throw new ApiError('Invalid or expired session', 401, 'bad_jwt');
    $aal = (int)$row['session_aal'];

    // Note when a session was last used, at most once an hour. Student logins are kept alive
    // for 30 days from last use; an admin (two-step) login is never extended past its 12 hours.
    if ($row['last_used_at'] === null || strtotime($row['last_used_at'] . ' UTC') < time() - 3600) {
        if ($aal >= 2) q('UPDATE sessions SET last_used_at = UTC_TIMESTAMP(6) WHERE token_hash = ?', [hash('sha256', $token)]);
        else q('UPDATE sessions SET last_used_at = UTC_TIMESTAMP(6), expires_at = UTC_TIMESTAMP(6) + INTERVAL ? DAY WHERE token_hash = ?',
               [SESSION_DAYS, hash('sha256', $token)]);
    }
    unset($row['user_id'], $row['last_used_at'], $row['session_aal']);
    // Admin powers only for a two-step login.
    $admin = $aal >= 2 ? (q('SELECT * FROM admins WHERE id = ?', [$row['id']])->fetch() ?: null) : null;
    if ($admin) $admin['permissions'] = json_decode($admin['permissions'], true) ?: [];

    // Database triggers read these to know who is making a change.
    q('SET @app_user_id = ?, @app_is_admin = ?', [$row['id'], $admin ? 1 : 0]);
    return $ctx = new Ctx($row, $admin, $aal);
}

function bearer_token(): ?string
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+([A-Za-z0-9_-]{40,})$/', trim($h), $m)) return null;
    return $m[1];
}

/** The user object the website reads (same fields as Supabase's). */
function public_user(array $u): array
{
    return [
        'id' => $u['id'],
        'aud' => 'authenticated',
        'role' => 'authenticated',
        'email' => $u['email'] ?? '',
        'phone' => $u['phone'] ?? '',
        'user_metadata' => json_decode((string)($u['user_metadata'] ?? '{}')) ?: new stdClass(),
        'app_metadata' => new stdClass(),
        'phone_confirmed_at' => iso($u['phone_confirmed_at'] ?? null),
        'email_confirmed_at' => iso($u['email_confirmed_at'] ?? null),
        'last_sign_in_at' => iso($u['last_sign_in_at'] ?? null),
        'created_at' => iso($u['created_at'] ?? null),
        'updated_at' => iso($u['updated_at'] ?? null),
    ];
}

function iso(?string $mysqlUtc): ?string
{
    if ($mysqlUtc === null || $mysqlUtc === '') return null;
    return str_replace(' ', 'T', $mysqlUtc) . '+00:00';
}

/** Log a user in: a new session, and the reply the website stores. $aal 2 = a two-step admin login. */
function start_session(string $userId, int $aal = 1): array
{
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $seconds = $aal >= 2 ? ADMIN_SESSION_HOURS * 3600 : SESSION_DAYS * 86400;
    q('INSERT INTO sessions (token_hash, user_id, aal, expires_at, user_agent) VALUES (?, ?, ?, UTC_TIMESTAMP(6) + INTERVAL ? SECOND, ?)',
      [hash('sha256', $token), $userId, $aal, $seconds, substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]);
    q('UPDATE users SET last_sign_in_at = UTC_TIMESTAMP(6) WHERE id = ?', [$userId]);
    // Old expired sessions are tidied up now and then rather than by a cron job.
    if (random_int(1, 50) === 1) q('DELETE FROM sessions WHERE expires_at < UTC_TIMESTAMP(6)');
    $user = q('SELECT * FROM users WHERE id = ?', [$userId])->fetch();
    return [
        'access_token' => $token,
        'token_type' => 'bearer',
        'expires_in' => $seconds,
        'expires_at' => time() + $seconds,
        'user' => public_user($user),
    ];
}

/* ---------------- phone + SMS code ---------------- */

/** "+8801712345678", "01712345678" ... -> "8801712345678" (how Supabase stored phones). */
function normalize_phone(string $raw): ?string
{
    $d = preg_replace('/\D/', '', $raw);
    if (str_starts_with($d, '880')) $d = substr($d, 3);
    if (str_starts_with($d, '0')) $d = substr($d, 1);
    return preg_match('/^1[3-9]\d{8}$/', $d) ? '880' . $d : null;
}

function otp_hash(string $phone, string $code): string
{
    return hash_hmac('sha256', "$phone|$code", config('app_secret'));
}

function auth_send_otp(stdClass $b): array
{
    $phone = normalize_phone((string)($b->phone ?? ''));
    if (!$phone) throw new ApiError('Invalid phone number format', 400, 'validation_failed');

    // Limits, so nobody can use the form to burn the SMS balance:
    // one code per number every 30 seconds, 5 an hour; 20 an hour per address.
    $recent = q('SELECT
        SUM(sent_at > UTC_TIMESTAMP(6) - INTERVAL 30 SECOND AND phone = ?) AS last30,
        SUM(sent_at > UTC_TIMESTAMP(6) - INTERVAL 1 HOUR AND phone = ?) AS phoneHour,
        SUM(sent_at > UTC_TIMESTAMP(6) - INTERVAL 1 HOUR AND ip = ?) AS ipHour
        FROM otp_sends WHERE sent_at > UTC_TIMESTAMP(6) - INTERVAL 1 HOUR', [$phone, $phone, client_ip()])->fetch();
    if ((int)$recent['last30'] > 0 || (int)$recent['phoneHour'] >= 5 || (int)$recent['ipHour'] >= 20) {
        throw new ApiError('For security purposes, you can only request this after some time. Too many requests, rate limit exceeded.', 429, 'over_sms_send_rate_limit');
    }

    $code = sprintf('%06d', random_int(0, 999999));
    $name = isset($b->options->data->full_name) ? trim((string)$b->options->data->full_name) : null;
    /* "Send again" must not kill the code that is still on its way: SMS can arrive
       minutes late, and the student types whichever code reached them first. So the
       previous code stays valid next to the new one (until the new one expires).
       The 5-wrong-tries limit still covers both. Assignments run left to right, so
       prev_code_hash takes the OLD code_hash and checks the OLD expiry. */
    q('INSERT INTO otp_codes (phone, code_hash, prev_code_hash, full_name, attempts, sent_at, expires_at)
       VALUES (?, ?, NULL, ?, 0, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) + INTERVAL ? MINUTE)
       ON DUPLICATE KEY UPDATE
         prev_code_hash = IF(expires_at > UTC_TIMESTAMP(6), code_hash, NULL),
         code_hash = VALUES(code_hash), full_name = VALUES(full_name), attempts = 0,
         sent_at = VALUES(sent_at), expires_at = VALUES(expires_at)',
      [$phone, otp_hash($phone, $code), $name ?: null, OTP_MINUTES]);
    q('INSERT INTO otp_sends (phone, ip) VALUES (?, ?)', [$phone, client_ip()]);

    send_sms($phone, "Shahedin OTP: $code\nকোডটি কারও সাথে শেয়ার করবেন না।");
    return [];
}

/** BulkSMSBD. Code 202 is the only "sent"; anything else is a failure the visitor must hear about. */
function send_sms(string $number, string $message): void
{
    $sms = config('bulksmsbd');
    if (empty($sms['api_key']) || empty($sms['sender_id'])) {
        error_log('send_sms: BulkSMSBD is not configured');
        throw new ApiError('Error sending sms: provider is not configured', 500, 'sms_send_failed');
    }
    $ch = curl_init('https://bulksmsbd.net/api/smsapi');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['api_key' => $sms['api_key'], 'senderid' => $sms['sender_id'], 'number' => $number, 'message' => $message]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ]);
    $raw = (string)curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $parsed = json_decode($raw, true);
    $code = is_array($parsed) ? (int)($parsed['response_code'] ?? 0) : (int)(preg_match('/\d{3,4}/', $raw, $m) ? $m[0] : 0);
    if ($code !== 202) {
        // BulkSMSBD's reply holds no code and no key, and it is the only way to tell
        // "no balance" from "sender id disabled" from "address not whitelisted".
        error_log("send_sms: BulkSMSBD rejected the message. HTTP $http, code $code, raw: " . substr($raw, 0, 300));
        throw new ApiError('Error sending sms: the SMS provider did not accept the message', 502, 'sms_send_failed');
    }
}

function auth_verify_otp(stdClass $b): array
{
    $phone = normalize_phone((string)($b->phone ?? ''));
    $code = preg_replace('/\D/', '', (string)($b->token ?? ''));
    // A person types a code a few times; a guessing script sends thousands (1,000,000 on 2026-11-27).
    // shortcut: the count lives in APCu, so a PHP restart resets it; the per-code limit below still holds.
    if (function_exists('apcu_inc')) {
        $key = 'shahedin_otpv_' . client_ip() . '_' . intdiv(time(), 600);
        apcu_add($key, 0, 700);
        if (apcu_inc($key) > OTP_VERIFY_PER_IP) throw new ApiError('Too many attempts. Please wait 10 minutes and try again.', 429, 'over_request_rate_limit');
    }
    if (!$phone || strlen($code) !== 6) throw new ApiError('Token has expired or is invalid', 403, 'otp_expired');

    // The try is counted BEFORE the code is compared, in one statement, so parallel requests
    // cannot get more than OTP_MAX_TRIES guesses at one code.
    $counted = q('UPDATE otp_codes SET attempts = attempts + 1 WHERE phone = ? AND attempts < ? AND expires_at > UTC_TIMESTAMP(6)',
                 [$phone, OTP_MAX_TRIES])->rowCount();
    $row = $counted ? q('SELECT * FROM otp_codes WHERE phone = ?', [$phone])->fetch() : false;
    $typed = otp_hash($phone, $code);
    $matches = $row && (hash_equals($row['code_hash'], $typed)
        || (!empty($row['prev_code_hash']) && hash_equals($row['prev_code_hash'], $typed)));
    if (!$matches) {
        throw new ApiError('Token has expired or is invalid', 403, 'otp_expired');
    }
    // Used once: if a parallel request already used it, this one fails.
    if (q('DELETE FROM otp_codes WHERE phone = ? AND code_hash = ?', [$phone, $row['code_hash']])->rowCount() === 0) {
        throw new ApiError('Token has expired or is invalid', 403, 'otp_expired');
    }

    $user = q('SELECT id FROM users WHERE phone = ?', [$phone])->fetch();
    if ($user) {
        q('UPDATE users SET phone_confirmed_at = COALESCE(phone_confirmed_at, UTC_TIMESTAMP(6)) WHERE id = ?', [$user['id']]);
        return start_session($user['id']);
    }
    $id = uuid4();
    $meta = $row['full_name'] ? ['full_name' => $row['full_name']] : new stdClass();
    q('INSERT INTO users (id, phone, user_metadata, phone_confirmed_at) VALUES (?, ?, ?, UTC_TIMESTAMP(6))',
      [$id, $phone, json_encode($meta, JSON_UNESCAPED_UNICODE)]);
    // Facebook: a new account. The browser sends the same event id (reg_<id>) when it sees is_new_user.
    $visitor = ['fbp' => $b->meta->fbp ?? null, 'fbc' => $b->meta->fbc ?? null] + meta_request_user();
    $url = isset($b->meta->url) ? (string)$b->meta->url : null;
    meta_later(fn() => meta_registration($id, $visitor, $url));
    return start_session($id) + ['is_new_user' => true];
}

/* ---------------- email + password (admin panel) ---------------- */

function auth_password(stdClass $b): array
{
    $email = strtolower(trim((string)($b->email ?? '')));
    $password = (string)($b->password ?? '');
    $ip = client_ip();

    // 10 failures in 15 minutes from one address, or against one email, locks it for a while.
    $fails = q("SELECT
        SUM(scope = ?) AS ip, SUM(scope = ?) AS email
        FROM auth_failures WHERE failed_at > UTC_TIMESTAMP(6) - INTERVAL 15 MINUTE", ["ip:$ip", "email:$email"])->fetch();
    if ((int)$fails['ip'] >= 10 || (int)$fails['email'] >= 10) {
        throw new ApiError('Too many login attempts. Please wait 15 minutes and try again.', 429, 'over_request_rate_limit');
    }

    $user = $email !== '' ? q('SELECT id, password_hash FROM users WHERE email = ?', [$email])->fetch() : false;
    // Checked even when there is no such user, so the reply takes the same time either way.
    $hash = $user['password_hash'] ?? '$2y$10$abcdefghijklmnopqrstuuJ5tdEw0d3oZfHk6b9jWdP0pK1G0q8xK';
    if (!password_verify($password, $hash) || !$user) {
        q('INSERT INTO auth_failures (scope) VALUES (?), (?)', ["ip:$ip", "email:$email"]);
        if ($user && q('SELECT 1 FROM admins WHERE id = ?', [$user['id']])->fetchColumn()) security_event('admin_password_failed', $user['id'], $email);
        throw new ApiError('Invalid login credentials', 400, 'invalid_credentials');
    }
    // An admin's password alone opens nothing. The second step is an SMS code to their own
    // number, or a code from their authenticator app, or (first time, app only) a setup code.
    // A computer the admin chose to remember skips the second step for 30 days.
    $admin = q('SELECT id, totp_secret, mfa_phone FROM admins WHERE id = ?', [$user['id']])->fetch();
    if ($admin) {
        security_event('admin_password_ok', $user['id'], $email);
        if (device_trusted($user['id'], isset($b->device_token) ? (string)$b->device_token : null)) {
            security_event('admin_login', $user['id'], $email, 'remembered computer');
            security_alert("Admin login: $email", "The admin account $email just logged in to the Shahedin admin panel (from a remembered computer).");
            return start_session($user['id'], 2);
        }
        if ($admin['mfa_phone']) {
            try {
                send_admin_code($user['id'], $admin['mfa_phone'], 'login');
            } catch (ApiError $e) {
                // Logged in again within 30 seconds: the code just sent still works.
                $live = q('SELECT 1 FROM admin_codes WHERE user_id = ? AND purpose = ? AND expires_at > UTC_TIMESTAMP(6)', [$user['id'], 'login'])->fetchColumn();
                if ($e->codeName !== 'over_sms_send_rate_limit' || !$live) throw $e;
            }
            return ['mfa_required' => 'sms', 'mfa_token' => mfa_ticket($user['id']), 'phone_hint' => mask_phone($admin['mfa_phone'])];
        }
        return ['mfa_required' => $admin['totp_secret'] ? 'totp' : 'setup', 'mfa_token' => mfa_ticket($user['id'])];
    }
    return start_session($user['id']);
}

/* ---------------- two-step login for admins ---------------- */

/** First time only: the one-time setup code (from a main admin, or the server tool) unlocks a new authenticator secret. */
function auth_mfa_setup(stdClass $b): array
{
    $uid = mfa_ticket_user((string)($b->mfa_token ?? ''));
    if (!$uid) throw new ApiError('The login has expired. Start again.', 401, 'mfa_expired');
    if (too_many_failures("setup:$uid", 5)) throw new ApiError('Too many wrong codes. Please wait 15 minutes.', 429, 'over_request_rate_limit');
    $a = q('SELECT a.id, a.email, a.totp_secret, a.setup_code_hash, a.setup_code_expires FROM admins a WHERE a.id = ?', [$uid])->fetch();
    if (!$a) throw new ApiError('The login has expired. Start again.', 401, 'mfa_expired');
    if ($a['totp_secret']) throw new ApiError('Two-step login is already set up for this account.', 409, 'mfa_exists');
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($b->setup_code ?? '')));
    $valid = $a['setup_code_hash'] && $a['setup_code_expires'] && strtotime($a['setup_code_expires'] . ' UTC') > time()
          && hash_equals($a['setup_code_hash'], hash('sha256', $code));
    if (!$valid) {
        q('INSERT INTO auth_failures (scope) VALUES (?)', ["setup:$uid"]);
        security_event('mfa_setup_code_failed', $uid, $a['email']);
        throw new ApiError('That setup code is wrong or has expired. Ask a main admin for a new one.', 403, 'setup_code_invalid');
    }
    $secret = totp_new_secret();
    q('UPDATE admins SET totp_pending = ? WHERE id = ?', [totp_encrypt($secret), $uid]);
    return ['secret' => $secret, 'otpauth_uri' => totp_uri($secret, (string)$a['email'])];
}

/** The 6-digit code from the authenticator app: the second step, and the end of a first-time setup. */
function auth_mfa_verify(stdClass $b): array
{
    $uid = mfa_ticket_user((string)($b->mfa_token ?? ''));
    if (!$uid) throw new ApiError('The login has expired. Start again.', 401, 'mfa_expired');
    if (too_many_failures("mfa:$uid", 5)) throw new ApiError('Too many wrong codes. Please wait 15 minutes.', 429, 'over_request_rate_limit');
    $a = q('SELECT id, email, totp_secret, totp_pending, totp_last_step, mfa_phone FROM admins WHERE id = ?', [$uid])->fetch();
    if (!$a) throw new ApiError('The login has expired. Start again.', 401, 'mfa_expired');

    if ($a['mfa_phone']) {
        // SMS code: 5 tries, 5 minutes, used once (security.php).
        if (!check_admin_code($uid, 'login', (string)($b->code ?? ''))) {
            q('INSERT INTO auth_failures (scope) VALUES (?)', ["mfa:$uid"]);
            security_event('mfa_failed', $uid, $a['email'], 'sms');
            throw new ApiError('That code is not right, or it has expired. Check the newest SMS, or ask for a new code.', 403, 'mfa_invalid');
        }
        return finish_admin_login($uid, $a['email'], $b);
    }

    $enrolling = !$a['totp_secret'];
    $secret = totp_decrypt($enrolling ? $a['totp_pending'] : $a['totp_secret']);
    $step = $secret ? totp_match($secret, (string)($b->code ?? '')) : null;
    // Each code works once: a code someone watched being typed cannot be used again.
    if ($step === null || ($a['totp_last_step'] !== null && $step <= (int)$a['totp_last_step'])) {
        q('INSERT INTO auth_failures (scope) VALUES (?)', ["mfa:$uid"]);
        security_event('mfa_failed', $uid, $a['email']);
        throw new ApiError('That code is not right. Check the time on your phone and try the newest code.', 403, 'mfa_invalid');
    }
    if ($enrolling) {
        q('UPDATE admins SET totp_secret = totp_pending, totp_pending = NULL, setup_code_hash = NULL, setup_code_expires = NULL, totp_last_step = ? WHERE id = ?', [$step, $uid]);
        security_event('mfa_enrolled', $uid, $a['email']);
        security_alert("Two-step login set up: {$a['email']}", "Two-step login was just set up for the admin account {$a['email']}.");
    } else {
        q('UPDATE admins SET totp_last_step = ? WHERE id = ?', [$step, $uid]);
    }
    return finish_admin_login($uid, $a['email'], $b);
}

/** The second step passed: an admin login, an alert, and (if asked) this computer remembered for 30 days. */
function finish_admin_login(string $uid, string $email, stdClass $b): array
{
    security_event('admin_login', $uid, $email);
    security_alert("Admin login: $email", "The admin account $email just logged in to the Shahedin admin panel.");
    $session = start_session($uid, 2);
    if (!empty($b->remember)) {
        $session['device_token'] = trust_device($uid);
        security_event('device_remembered', $uid, $email);
    }
    return $session;
}

/** "Send the code again" on the SMS step. */
function auth_mfa_resend(stdClass $b): array
{
    $uid = mfa_ticket_user((string)($b->mfa_token ?? ''));
    if (!$uid) throw new ApiError('The login has expired. Start again.', 401, 'mfa_expired');
    $phone = q('SELECT mfa_phone FROM admins WHERE id = ?', [$uid])->fetchColumn();
    if (!$phone) throw new ApiError('This account uses an authenticator app, not SMS.', 400, 'not_sms');
    send_admin_code($uid, $phone, 'login');
    return ['sent' => true, 'phone_hint' => mask_phone($phone)];
}

/* ---------------- the logged-in user ---------------- */

function auth_get_user(): array
{
    $ctx = current_ctx();
    if (!$ctx->user) throw new ApiError('Invalid or expired session', 401, 'bad_jwt');
    return public_user($ctx->user);
}

/** auth.updateUser({ data, password }) */
function auth_update_user(stdClass $b): array
{
    $ctx = current_ctx();
    if (!$ctx->user) throw new ApiError('Invalid or expired session', 401, 'bad_jwt');
    if (isset($b->data) && $b->data instanceof stdClass) {
        $meta = json_decode((string)$ctx->user['user_metadata']) ?: new stdClass();
        foreach ($b->data as $k => $v) $meta->$k = $v;
        q('UPDATE users SET user_metadata = ? WHERE id = ?', [json_encode($meta, JSON_UNESCAPED_UNICODE), $ctx->uid()]);
    }
    if (isset($b->password)) {
        $pw = (string)$b->password;
        if ($ctx->aal < 2 && q('SELECT 1 FROM admins WHERE id = ?', [$ctx->uid()])->fetchColumn()) {
            throw new ApiError("An admin's password can only be changed from a two-step admin login.", 403, 'aal2_required');
        }
        if (strlen($pw) < 12) throw new ApiError('Password should be at least 12 characters.', 422, 'weak_password');
        q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_BCRYPT), $ctx->uid()]);
        // Every other login of this account is ended; this one stays.
        q('DELETE FROM sessions WHERE user_id = ? AND token_hash <> ?', [$ctx->uid(), hash('sha256', (string)bearer_token())]);
    }
    return public_user(q('SELECT * FROM users WHERE id = ?', [$ctx->uid()])->fetch());
}

/** signOut(): ends this login only. */
function auth_logout(): array
{
    $t = bearer_token();
    if ($t !== null) q('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', $t)]);
    return [];
}

function auth_settings(): array
{
    $g = config('google');
    return ['external' => ['phone' => true, 'email' => true, 'google' => !empty($g['client_id']) && !empty($g['client_secret'])]];
}

/* ---------------- Google ---------------- */

/** Only back to the website's own pages, never to an address someone slipped in. */
function safe_redirect(string $url): string
{
    $parts = parse_url($url);
    $origin = isset($parts['scheme'], $parts['host']) ? $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') : '';
    return in_array($origin, config('allowed_origins'), true) ? $url : config('allowed_origins')[0] . '/';
}

function signed(string $data): string
{
    return $data . '.' . hash_hmac('sha256', $data, config('app_secret'));
}

function unsigned(string $value): ?string
{
    $i = strrpos($value, '.');
    if ($i === false) return null;
    $data = substr($value, 0, $i);
    return hash_equals(hash_hmac('sha256', $data, config('app_secret')), substr($value, $i + 1)) ? $data : null;
}

function auth_google_start(): never
{
    $g = config('google');
    if (empty($g['client_id'])) throw new ApiError('Google sign-in is not switched on.', 400, 'provider_disabled');
    $redirect = safe_redirect((string)($_GET['redirect_to'] ?? ''));
    $state = bin2hex(random_bytes(16));
    // The state travels in a signed cookie, so the reply from Google can only finish a login this browser started.
    // The Facebook ids ride along too: the api subdomain may not see the site's own cookies.
    $fb = ['fbp' => meta_cookie($_GET['fbp'] ?? null), 'fbc' => meta_cookie($_GET['fbc'] ?? null)];
    setcookie('g_state', signed(base64_encode(json_encode(['s' => $state, 'r' => $redirect, 't' => time(), 'fb' => $fb]))), [
        'expires' => time() + 600, 'path' => '/auth/google', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
    ]);
    header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id' => $g['client_id'],
        'redirect_uri' => config('api_url') . '/auth/google/callback',
        'response_type' => 'code',
        'scope' => 'openid email profile',
        'state' => $state,
        'prompt' => 'select_account',
    ]));
    exit;
}

function auth_google_callback(): never
{
    $g = config('google');
    $cookie = unsigned((string)($_COOKIE['g_state'] ?? ''));
    $saved = $cookie ? json_decode(base64_decode($cookie), true) : null;
    setcookie('g_state', '', ['expires' => 1, 'path' => '/auth/google', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
    $back = $saved['r'] ?? config('allowed_origins')[0] . '/';
    $fail = function (string $why) use ($back): never {
        error_log("google login: $why");
        header('Location: ' . strtok($back, '#') . '#error=google_login_failed');
        exit;
    };
    if (!$saved || !hash_equals((string)$saved['s'], (string)($_GET['state'] ?? '')) || time() - (int)$saved['t'] > 600) $fail('state mismatch');
    if (empty($_GET['code'])) $fail('no code (' . substr((string)($_GET['error'] ?? ''), 0, 50) . ')');

    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            'code' => $_GET['code'], 'client_id' => $g['client_id'], 'client_secret' => $g['client_secret'],
            'redirect_uri' => config('api_url') . '/auth/google/callback', 'grant_type' => 'authorization_code',
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ]);
    $tok = json_decode((string)curl_exec($ch), true);
    curl_close($ch);
    // The id_token came straight from Google over HTTPS in exchange for our secret,
    // so its contents can be trusted without checking the signature (OpenID Connect 3.1.3.7).
    $parts = explode('.', (string)($tok['id_token'] ?? ''));
    $claims = count($parts) === 3 ? json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true) : null;
    if (!$claims || ($claims['aud'] ?? '') !== $g['client_id'] || !in_array($claims['iss'] ?? '', ['https://accounts.google.com', 'accounts.google.com'], true)) $fail('bad id_token');

    $sub = (string)$claims['sub'];
    $email = strtolower((string)($claims['email'] ?? ''));
    $verified = !empty($claims['email_verified']);
    $user = q('SELECT id FROM users WHERE google_sub = ?', [$sub])->fetch();
    if (!$user && $email !== '' && $verified) {
        // Same person, already known by email: link Google to that account.
        $user = q('SELECT id FROM users WHERE email = ?', [$email])->fetch();
        if ($user) q('UPDATE users SET google_sub = ? WHERE id = ?', [$sub, $user['id']]);
    }
    $isNew = !$user;
    if ($user) {
        $id = $user['id'];
    } else {
        $id = uuid4();
        $meta = ['full_name' => $claims['name'] ?? '', 'name' => $claims['name'] ?? '', 'avatar_url' => $claims['picture'] ?? '', 'email' => $email, 'email_verified' => $verified];
        q('INSERT INTO users (id, email, google_sub, user_metadata, email_confirmed_at) VALUES (?, ?, ?, ?, ?)',
          [$id, $email ?: null, $sub, json_encode($meta, JSON_UNESCAPED_UNICODE), $verified ? now_utc() : null]);
        $visitor = [
            'fbp' => $saved['fb']['fbp'] ?? ($_COOKIE['_fbp'] ?? null),
            'fbc' => $saved['fb']['fbc'] ?? ($_COOKIE['_fbc'] ?? null),
        ] + meta_request_user();
        meta_later(fn() => meta_registration($id, $visitor, $back));
    }
    $s = start_session($id);
    // The token goes in the #fragment: browsers never send that part to any server or log.
    header('Location: ' . strtok($back, '#') . '#' . http_build_query([
        'access_token' => $s['access_token'], 'expires_at' => $s['expires_at'], 'token_type' => 'bearer', 'type' => 'google',
    ] + ($isNew ? ['new_user' => 1] : [])));
    exit;
}
