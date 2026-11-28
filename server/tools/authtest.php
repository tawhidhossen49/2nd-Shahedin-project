<?php
/**
 * Proves the fixes for the 2026-11-27 penetration test. Run on the server:
 *
 *   php authtest.php
 *
 * F-01  an admin's password alone opens nothing; two-step login; codes work once
 * F-02  adding, promoting or removing an admin needs a fresh two-step code
 * F-03  a login by SMS code or Google never carries admin powers; admin logins last 12 hours
 * F-04  visitors get only the settings the pages display; secrets never leave the API
 * F-05  SMS-code guessing is capped per code even with parallel requests; brute force locks out
 *
 * Uses throwaway accounts on example.invalid (no alert emails) and removes them at the end.
 * Command line only.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require getenv('HOME') . '/shahedin-app/bootstrap.php';
require getenv('HOME') . '/shahedin-app/totp.php';
$db = db();
define('LOCAL', 'api.shahedin.com:443:' . gethostbyname('api.shahedin.com'));
$fails = 0;
function ok(bool $cond, string $what, $extra = null): void
{
    global $fails;
    echo ($cond ? "  ok    " : "  FAIL  ") . $what . ($cond || $extra === null ? '' : '  -> ' . substr(json_encode($extra, JSON_UNESCAPED_UNICODE), 0, 300)) . "\n";
    if (!$cond) $fails++;
}
function api(string $method, string $path, $body = null, ?string $token = null): array
{
    $ch = curl_init("https://api.shahedin.com$path");
    $h = ['Content-Type: application/json', 'Origin: https://www.shahedin.com', 'X-Meta-Test-Code: TESTAUTHTEST1'];
    if ($token) $h[] = "Authorization: Bearer $token";
    curl_setopt_array($ch, [CURLOPT_RESOLVE => [LOCAL], CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $raw = (string)curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'json' => json_decode($raw, true)];
}
function rest(array $req, ?string $t = null): array { return api('POST', '/rest', $req, $t); }
function uid(): string { return bin2hex(random_bytes(4)) . '-0000-4000-8000-' . bin2hex(random_bytes(6)); }
function session_for(string $userId, int $aal): string
{
    $t = bin2hex(random_bytes(24));
    q('INSERT INTO sessions (token_hash, user_id, aal, expires_at) VALUES (?, ?, ?, UTC_TIMESTAMP() + INTERVAL 1 HOUR)', [hash('sha256', $t), $userId, $aal]);
    return $t;
}
// A code from a later time step, for logging in twice within one 30-second window.
function code_at(string $secret, int $offsetSteps): string { return totp_at($secret, intdiv(time(), TOTP_PERIOD) + $offsetSteps); }

$PW = 'Authtest-pass-' . bin2hex(random_bytes(4));
$mainId = uid(); $partId = uid(); $mainEmail = 'authtest-main@example.invalid'; $partEmail = 'authtest-partial@example.invalid';
$mainSecret = totp_new_secret();
foreach ([[$mainId, $mainEmail, 'main'], [$partId, $partEmail, 'partial']] as [$id, $em, $role]) {
    q('INSERT INTO users (id, email, password_hash) VALUES (?, ?, ?)', [$id, $em, password_hash($PW, PASSWORD_BCRYPT)]);
    q('INSERT INTO admins (id, email, role, permissions) VALUES (?, ?, ?, ?)', [$id, $em, $role, '["orders"]']);
}
q('UPDATE admins SET totp_secret = ? WHERE id = ?', [totp_encrypt($mainSecret), $mainId]);
$setupCode = 'AUTH-TEST-' . strtoupper(bin2hex(random_bytes(2)));
q('UPDATE admins SET setup_code_hash = ?, setup_code_expires = UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE id = ?', [hash('sha256', str_replace('-', '', $setupCode)), $partId]);
$otpPhone = '88019' . sprintf('%08d', random_int(0, 99999999));

try {
    echo "F-01  A password alone opens nothing\n";
    $r = api('POST', '/auth/token', ['email' => $mainEmail, 'password' => $PW]);
    ok($r['status'] === 200 && ($r['json']['mfa_required'] ?? '') === 'totp' && !isset($r['json']['access_token']), 'right admin password: no login, a code is asked for', $r['json']);
    $ticket = $r['json']['mfa_token'] ?? '';
    $r = api('POST', '/auth/mfa', ['mfa_token' => $ticket, 'code' => '000000']);
    ok($r['status'] === 403, 'a wrong code is refused');
    $r = api('POST', '/auth/mfa', ['mfa_token' => $ticket . 'x', 'code' => code_at($mainSecret, 0)]);
    ok($r['status'] === 401, 'a forged login ticket is refused');
    $good = code_at($mainSecret, 0);
    $r = api('POST', '/auth/mfa', ['mfa_token' => $ticket, 'code' => $good]);
    $mainToken = $r['json']['access_token'] ?? '';
    ok($r['status'] === 200 && strlen($mainToken) >= 40, 'password + right code = an admin login', $r['json']);
    $exp = q('SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), expires_at) FROM sessions WHERE token_hash = ?', [hash('sha256', $mainToken)])->fetchColumn();
    ok($exp > 11 * 60 && $exp <= 12 * 60, "an admin login lasts 12 hours (here $exp minutes), not 30 days");
    $r2 = api('POST', '/auth/token', ['email' => $mainEmail, 'password' => $PW]);
    $r = api('POST', '/auth/mfa', ['mfa_token' => $r2['json']['mfa_token'] ?? '', 'code' => $good]);
    ok($r['status'] === 403, 'the same code cannot be used a second time (someone who saw it typed cannot reuse it)');
    $r = rest(['table' => 'admins', 'method' => 'select', 'columns' => '*'], $mainToken);
    ok($r['status'] === 200 && count($r['json']['data']) >= 2, 'the two-step admin login works in the panel');

    echo "      First-time setup needs the one-time setup code\n";
    $r = api('POST', '/auth/token', ['email' => $partEmail, 'password' => $PW]);
    ok(($r['json']['mfa_required'] ?? '') === 'setup', 'an admin without two-step is sent to setup, not let in', $r['json']);
    $pt = $r['json']['mfa_token'] ?? '';
    $r = api('POST', '/auth/mfa', ['mfa_token' => $pt, 'code' => '123456']);
    ok($r['status'] === 403, 'with no setup done, no code can log in (a stolen password cannot set up its own app)');
    $r = api('POST', '/auth/mfa/setup', ['mfa_token' => $pt, 'setup_code' => 'WRONG-CODE-1234']);
    ok($r['status'] === 403, 'a wrong setup code is refused');
    $r = api('POST', '/auth/mfa/setup', ['mfa_token' => $pt, 'setup_code' => strtolower($setupCode)]);
    $partSecret = $r['json']['secret'] ?? '';
    ok($r['status'] === 200 && strlen($partSecret) >= 32 && str_starts_with($r['json']['otpauth_uri'] ?? '', 'otpauth://totp/'), 'the right setup code gives a new authenticator secret (QR code)', $r['json']);
    $r = api('POST', '/auth/mfa', ['mfa_token' => $pt, 'code' => code_at($partSecret, 0)]);
    $partToken = $r['json']['access_token'] ?? '';
    ok($r['status'] === 200 && $partToken !== '', 'the first code from the new app finishes setup and logs in');
    $row = q('SELECT totp_secret, setup_code_hash FROM admins WHERE id = ?', [$partId])->fetch();
    ok($row['totp_secret'] && !$row['setup_code_hash'] && !str_contains((string)$row['totp_secret'], $partSecret), 'the setup code is used up, and the secret is stored encrypted');
    $r = api('POST', '/auth/token', ['email' => $partEmail, 'password' => $PW]);
    $r = api('POST', '/auth/mfa/setup', ['mfa_token' => $r['json']['mfa_token'] ?? '', 'setup_code' => $setupCode]);
    ok($r['status'] === 409, 'once set up, a setup code cannot replace the app');

    echo "      Brute force locks out\n";
    $r = api('POST', '/auth/token', ['email' => $mainEmail, 'password' => $PW]);
    $bt = $r['json']['mfa_token'] ?? '';
    for ($i = 0; $i < 5; $i++) api('POST', '/auth/mfa', ['mfa_token' => $bt, 'code' => sprintf('%06d', $i)]);
    $r = api('POST', '/auth/mfa', ['mfa_token' => $bt, 'code' => code_at($mainSecret, 1)]);
    ok($r['status'] === 429, 'after 5 wrong codes even the right one is refused for 15 minutes', $r['json']);
    q("DELETE FROM auth_failures WHERE scope IN (?, ?, ?)", ["mfa:$mainId", "mfa:$partId", "setup:$partId"]);

    echo "F-02  Changing who is an admin needs a fresh code\n";
    $req = ['p_admin_id' => $partId, 'p_role' => 'main', 'p_permissions' => []];
    $r = api('POST', '/rpc/admin_set_access', $req, $mainToken);
    ok($r['status'] === 403 && ($r['json']['code'] ?? '') === 'step_up_required', 'promoting without a code is refused', $r['json']);
    $r = api('POST', '/rpc/admin_set_access', $req + ['p_totp' => '000000'], $mainToken);
    ok($r['status'] === 403, 'promoting with a wrong code is refused');
    ok(q('SELECT role FROM admins WHERE id = ?', [$partId])->fetchColumn() === 'partial', 'nothing changed');
    $r = api('POST', '/rpc/admin_set_access', ['p_role' => 'partial', 'p_permissions' => ['orders', 'students']] + $req + ['p_totp' => code_at($mainSecret, 0)], $mainToken);
    ok($r['status'] === 200 && !isset($r['json']['totp_secret']), 'with the right code the change is made (and no secret comes back)', $r['json']);
    $r = api('POST', '/functions/admin-users', ['email' => 'authtest-new@example.invalid', 'password' => 'Long-enough-pass-1', 'role' => 'main'], $mainToken);
    ok($r['status'] === 403, 'adding an admin without a code is refused');
    $r = api('POST', '/functions/admin-users', ['email' => 'authtest-new@example.invalid', 'password' => 'short-pass', 'role' => 'partial', 'totp' => code_at($mainSecret, 0)], $mainToken);
    ok($r['status'] === 400, 'a password under 12 characters is refused');
    $r = api('POST', '/functions/admin-users', ['email' => 'authtest-new@example.invalid', 'password' => 'Long-enough-pass-1', 'role' => 'partial', 'totp' => code_at($mainSecret, 0)], $mainToken);
    ok($r['status'] === 200 && preg_match('/^[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $r['json']['setup_code'] ?? ''), 'with a code: added, and a one-time setup code is handed back', $r['json']);
    $r = api('POST', '/rpc/admin_set_access', $req + ['p_totp' => code_at($mainSecret, 0)], $partToken);
    ok($r['status'] === 403, 'a partial admin cannot promote anyone, code or not');
    $r = api('POST', '/rpc/admin_2fa_status', new stdClass(), $mainToken);
    $st = []; foreach ($r['json'] ?? [] as $x) $st[$x['id'] ?? ''] = $x['enabled'] ?? null;
    ok($r['status'] === 200 && ($st[$mainId] ?? null) === true, 'the Team page can see who has two-step login on', $r['json']);
    $r = api('POST', '/rpc/admin_2fa_status', new stdClass(), $partToken);
    ok($r['status'] === 403, '...but only a main admin can');
    $r = api('POST', '/rpc/admin_new_setup_code', ['p_admin_id' => $partId, 'p_totp' => code_at($mainSecret, 0)], $mainToken);
    ok($r['status'] === 200 && !empty($r['json']['setup_code']), 'a main admin can reset another admin (lost phone)');
    ok(!q('SELECT 1 FROM sessions WHERE user_id = ? AND aal = 2', [$partId])->fetchColumn(), "the reset ends that admin's admin logins");
    ok((int)q("SELECT COUNT(*) FROM security_events WHERE email IN (?, ?) AND created_at > UTC_TIMESTAMP() - INTERVAL 10 MINUTE", [$mainEmail, $partEmail])->fetchColumn() >= 5, 'logins and changes are recorded in security_events');

    echo "F-03  Only a two-step login carries admin powers\n";
    $weak = session_for($mainId, 1);   // what an SMS-code or Google login of the same account gives
    $r = rest(['table' => 'orders', 'method' => 'select', 'columns' => 'id', 'limit' => 5], $weak);
    $own = (int)q('SELECT COUNT(*) FROM orders WHERE user_id = ?', [$mainId])->fetchColumn();
    ok($r['status'] === 200 && count($r['json']['data']) === $own, "a phone/Google login of an admin's account sees only its own orders");
    $r = rest(['table' => 'admins', 'method' => 'select', 'columns' => 'id', 'filters' => [['id', 'eq', $mainId]]], $weak);
    ok($r['status'] === 200 && $r['json']['data'] === [], '...does not even see itself as an admin (the panel sends it to the admin login, no empty pages)');
    $r = api('POST', '/functions/admin-users', ['email' => 'authtest-x@example.invalid', 'password' => 'Long-enough-pass-1', 'role' => 'main', 'totp' => code_at($mainSecret, 0)], $weak);
    ok($r['status'] === 403, '...and cannot add admins, even with a code');
    $r = api('PUT', '/auth/user', ['password' => 'Another-long-pass-1'], $weak);
    ok($r['status'] === 403, "...and cannot change the admin's password");
    $r = api('POST', '/storage/upload', null, $weak);
    ok($r['status'] === 403, '...and cannot upload files');

    echo "F-04  Visitors get only what the pages show\n";
    $r = rest(['table' => 'site_settings', 'method' => 'select', 'columns' => 'key,value']);
    $byKey = []; foreach ($r['json']['data'] ?? [] as $row) $byKey[$row['key']] = $row['value'];
    ok(isset($byKey['meta_pixel']['pixel_id']) && !isset($byKey['meta_pixel']['ad_account_id']), 'the ad account id is no longer public (the Pixel id has to be)', $byKey['meta_pixel'] ?? null);
    ok(!isset($byKey['community']), 'community group links are hidden from visitors');
    $stuToken = session_for($partId, 1);
    $r = rest(['table' => 'site_settings', 'method' => 'select', 'columns' => 'key,value', 'filters' => [['key', 'eq', 'community']]], $stuToken);
    ok(count($r['json']['data'] ?? []) === (int)q("SELECT COUNT(*) FROM site_settings WHERE `key` = 'community'")->fetchColumn(), 'logged-in students still see the community links');
    $r = rest(['table' => 'site_settings', 'method' => 'select', 'columns' => 'key,value', 'filters' => [['key', 'eq', 'meta_pixel']]], $mainToken);
    ok(isset($r['json']['data'][0]['value']['ad_account_id']), 'admins still see every setting');
    $r = rest(['table' => 'admins', 'method' => 'select', 'columns' => 'id,totp_secret'], $mainToken);
    ok($r['status'] === 400, 'the two-step secret cannot be read, even by a main admin', $r['json']);
    $r = rest(['table' => 'orders', 'method' => 'select', 'columns' => 'bkash_signature', 'limit' => 1], $mainToken);
    ok($r['status'] === 400, 'bKash signatures cannot be read through the API');
    $r = rest(['table' => 'orders', 'method' => 'select', 'columns' => '*', 'limit' => 1], $mainToken);
    ok(!array_key_exists('bkash_signature', $r['json']['data'][0] ?? []) && !array_key_exists('meta_fbp', $r['json']['data'][0] ?? []), 'and "*" does not include them');

    echo "F-05  SMS codes: 5 tries per code, whatever the speed\n";
    $cfg = config();
    $code = sprintf('%06d', random_int(0, 999999));
    q('REPLACE INTO otp_codes (phone, code_hash, attempts, sent_at, expires_at) VALUES (?, ?, 0, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) + INTERVAL 5 MINUTE)',
      [$otpPhone, hash_hmac('sha256', "$otpPhone|$code", $cfg['app_secret'])]);
    $mh = curl_multi_init(); $handles = [];
    for ($i = 0; $i < 20; $i++) {   // 20 wrong guesses at the same moment
        $ch = curl_init('https://api.shahedin.com/auth/verify');
        curl_setopt_array($ch, [CURLOPT_RESOLVE => [LOCAL], CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode(['phone' => $otpPhone, 'token' => sprintf('%06d', ((int)$code + 1 + $i) % 1000000)])]);
        curl_multi_add_handle($mh, $ch); $handles[] = $ch;
    }
    do { curl_multi_exec($mh, $running); curl_multi_select($mh); } while ($running);
    foreach ($handles as $ch) { curl_multi_remove_handle($mh, $ch); curl_close($ch); }
    $attempts = (int)q('SELECT attempts FROM otp_codes WHERE phone = ?', [$otpPhone])->fetchColumn();
    ok($attempts === 5, "20 parallel guesses used exactly 5 tries (no race past the limit): $attempts");
    $r = api('POST', '/auth/verify', ['phone' => $otpPhone, 'token' => $code]);
    ok($r['status'] === 403, 'after 5 tries even the right code is refused');

    echo "SMS codes, remembered computers, passwords\n";
    $sink = ((array)(config('sms_sink') ?? []))[0] ?? null;
    ok($sink !== null, 'config sms_sink names a test number that is never texted');
    $smsId = uid(); $smsEmail = 'authtest-sms@example.invalid';
    q('INSERT INTO users (id, email, password_hash) VALUES (?, ?, ?)', [$smsId, $smsEmail, password_hash($PW, PASSWORD_BCRYPT)]);
    q("INSERT INTO admins (id, email, role, permissions, mfa_phone) VALUES (?, ?, 'main', '[]', ?)", [$smsId, $smsEmail, $sink]);
    $setCode = function (string $uid, string $purpose, string $code) {
        q('UPDATE admin_codes SET code_hash = ? WHERE user_id = ? AND purpose = ?', [hash_hmac('sha256', "admin|$uid|$purpose|$code", config('app_secret')), $uid, $purpose]);
    };
    $r = api('POST', '/auth/token', ['email' => $smsEmail, 'password' => $PW]);
    ok(($r['json']['mfa_required'] ?? '') === 'sms' && str_contains($r['json']['phone_hint'] ?? '', '•') && !isset($r['json']['access_token']), 'an SMS admin: the password sends a code, the number is shown masked', $r['json']);
    $st = $r['json']['mfa_token'] ?? '';
    ok((bool)q("SELECT 1 FROM admin_codes WHERE user_id = ? AND purpose = 'login'", [$smsId])->fetchColumn(), 'a login code waits (only its hash is stored)');
    $r = api('POST', '/auth/mfa/resend', ['mfa_token' => $st]);
    ok($r['status'] === 429, 'asking again within 30 seconds is refused');
    $setCode($smsId, 'login', '424242');
    $r = api('POST', '/auth/mfa', ['mfa_token' => $st, 'code' => '111111']);
    ok($r['status'] === 403, 'a wrong SMS code is refused');
    $r = api('POST', '/auth/mfa', ['mfa_token' => $st, 'code' => '424242', 'remember' => true]);
    $smsToken = $r['json']['access_token'] ?? '';
    $device = $r['json']['device_token'] ?? '';
    ok($r['status'] === 200 && $smsToken !== '' && strlen($device) >= 40, 'the right SMS code logs in, and "remember this computer" gives this browser a token', array_keys($r['json'] ?? []));
    $r = api('POST', '/auth/mfa', ['mfa_token' => $st, 'code' => '424242']);
    ok($r['status'] === 403, 'an SMS code works only once');
    $r = api('POST', '/auth/token', ['email' => $smsEmail, 'password' => $PW, 'device_token' => $device]);
    ok($r['status'] === 200 && strlen($r['json']['access_token'] ?? '') >= 40 && !isset($r['json']['mfa_required']), 'a remembered computer logs in with the password alone');
    $r = api('POST', '/auth/token', ['email' => $smsEmail, 'password' => 'wrong-' . $PW, 'device_token' => $device]);
    ok($r['status'] === 400, '...but never without the right password');
    $r = api('POST', '/auth/token', ['email' => $partEmail, 'password' => $PW, 'device_token' => $device]);
    ok(isset($r['json']['mfa_required']), "one admin's remembered computer does not skip the code for another admin");
    q("DELETE FROM admin_codes WHERE user_id = ?", [$smsId]);

    // Step-up by SMS: a phone number for the partial test admin.
    $r = api('POST', '/rpc/admin_stepup_send', new stdClass(), $smsToken);
    ok(($r['json']['method'] ?? '') === 'sms', 'before a team change an SMS admin gets a code by SMS', $r['json']);
    $setCode($smsId, 'stepup', '515151');
    $r = api('POST', '/rpc/admin_set_phone', ['p_admin_id' => $smsId, 'p_phone' => '01711111111', 'p_totp' => '515151'], $smsToken);
    ok($r['status'] === 400, 'nobody can change their own SMS number (a stolen login cannot move its codes)');
    $r = api('POST', '/rpc/admin_set_phone', ['p_admin_id' => $partId, 'p_phone' => $sink, 'p_totp' => '515151'], $smsToken);
    ok($r['status'] === 200 && q('SELECT mfa_phone FROM admins WHERE id = ?', [$partId])->fetchColumn() === $sink, "a main admin sets another admin's number with an SMS code", $r['json']);
    $r = api('POST', '/rpc/admin_set_phone', ['p_admin_id' => $partId, 'p_phone' => '', 'p_totp' => '515151'], $smsToken);
    ok($r['status'] === 403, 'the same step-up code cannot be used twice');

    // Reset another admin's password, and change your own.
    sleep(31);
    api('POST', '/rpc/admin_stepup_send', new stdClass(), $smsToken);
    $setCode($smsId, 'stepup', '626262');
    $r = api('POST', '/rpc/admin_reset_password', ['p_admin_id' => $partId, 'p_totp' => '626262'], $smsToken);
    $newPw = $r['json']['password'] ?? '';
    ok($r['status'] === 200 && strlen($newPw) >= 20, 'a main admin resets a forgotten password: a new random one, shown once');
    ok(api('POST', '/auth/token', ['email' => $partEmail, 'password' => $PW])['status'] === 400, 'the old password no longer works');
    ok(isset(api('POST', '/auth/token', ['email' => $partEmail, 'password' => $newPw])['json']['mfa_required']), 'the new one does (and still needs the code)');
    q("DELETE FROM admin_codes WHERE user_id = ?", [$partId]);
    $other = session_for($smsId, 2);
    sleep(31);
    api('POST', '/rpc/admin_stepup_send', new stdClass(), $smsToken);
    $setCode($smsId, 'stepup', '737373');
    $r = api('POST', '/rpc/admin_change_password', ['p_current' => 'not-my-password', 'p_new' => 'Brand-new-pass-1', 'p_totp' => '737373'], $smsToken);
    ok($r['status'] === 403, 'changing your password needs your current one');
    $r = api('POST', '/rpc/admin_change_password', ['p_current' => $PW, 'p_new' => 'Brand-new-pass-1', 'p_totp' => '737373'], $smsToken);
    ok($r['status'] === 200, 'current password + new password + code: changed', $r['json']);
    ok(!q('SELECT 1 FROM sessions WHERE token_hash = ?', [hash('sha256', $other)])->fetchColumn() && !q('SELECT 1 FROM trusted_devices WHERE user_id = ?', [$smsId])->fetchColumn(),
       'every other login and remembered computer of that admin ends');
    ok(api('GET', '/auth/user', null, $smsToken)['status'] === 200, 'the login that made the change stays');
} finally {
    $ids = [$mainId, $partId];
    if (!empty($smsId)) $ids[] = $smsId;
    $new = q('SELECT id FROM users WHERE email IN (?, ?)', ['authtest-new@example.invalid', 'authtest-x@example.invalid'])->fetchAll(PDO::FETCH_COLUMN);
    $all = array_merge($ids, $new);
    $in = implode(',', array_fill(0, count($all), '?'));
    q("DELETE FROM sessions WHERE user_id IN ($in)", $all);
    q("DELETE FROM admins WHERE id IN ($in)", $all);
    q("DELETE FROM users WHERE id IN ($in)", $all);
    q('DELETE FROM users WHERE phone = ?', [$otpPhone]);
    q('DELETE FROM otp_codes WHERE phone = ?', [$otpPhone]);
    // Only this run's own failure records; real ones are evidence and stay.
    $scopes = [];
    foreach ($all as $id) foreach (['mfa', 'setup', 'stepup'] as $k) $scopes[] = "$k:$id";
    q('DELETE FROM auth_failures WHERE scope IN (' . implode(',', array_fill(0, count($scopes), '?')) . ')', $scopes);
    ok(!q("SELECT 1 FROM users WHERE email LIKE 'authtest-%@example.invalid'")->fetchColumn(), 'clean-up: test accounts removed');
}
echo $fails ? "\n$fails FAILED\n" : "\nall passed\n";
exit($fails ? 1 : 0);
