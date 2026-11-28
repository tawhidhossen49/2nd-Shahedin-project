<?php
/**
 * Two-step login for admins, from the server (for when nobody can log in to do it from the panel).
 *
 *   php admin-2fa.php status
 *   php admin-2fa.php setup <email>                 a new one-time setup code (72 hours)
 *   php admin-2fa.php setup <email> --new-password  ...and a new random password
 *   php admin-2fa.php phone <email> <01XXXXXXXXX|none>  codes by SMS to this number (none = back to the app)
 *
 * Making a setup code wipes that admin's old authenticator and ends their admin logins.
 * The admin then logs in with email + password + setup code, scans the QR code, and
 * from then on uses password + the 6-digit code. Command line only.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require getenv('HOME') . '/shahedin-app/bootstrap.php';
require getenv('HOME') . '/shahedin-app/totp.php';
require getenv('HOME') . '/shahedin-app/security.php';
require getenv('HOME') . '/shahedin-app/auth.php';
require getenv('HOME') . '/shahedin-app/rest.php';
require getenv('HOME') . '/shahedin-app/rpc.php';

$cmd = $argv[1] ?? '';
if ($cmd === 'status') {
    foreach (q("SELECT a.email, a.role, (a.totp_secret IS NOT NULL) on2fa, a.mfa_phone, a.setup_code_expires FROM admins a ORDER BY a.created_at") as $r) {
        $how = $r['mfa_phone'] ? 'SMS ' . mask_phone($r['mfa_phone']) : ($r['on2fa'] ? 'app' : 'not set up');
        printf("  %-34s %-8s %-16s %s\n", $r['email'], $r['role'], $how,
            !$r['mfa_phone'] && !$r['on2fa'] && $r['setup_code_expires'] ? '(setup code valid until ' . $r['setup_code_expires'] . ' UTC)' : '');
    }
    exit;
}
if ($cmd === 'phone' && !empty($argv[2]) && !empty($argv[3])) {
    $email = strtolower(trim($argv[2]));
    $id = q('SELECT id FROM admins WHERE email = ?', [$email])->fetchColumn();
    if (!$id) { fwrite(STDERR, "no admin with that email\n"); exit(1); }
    $phone = $argv[3] === 'none' ? null : normalize_phone($argv[3]);
    if ($argv[3] !== 'none' && !$phone) { fwrite(STDERR, "not a Bangladeshi mobile number\n"); exit(1); }
    q('UPDATE admins SET mfa_phone = ? WHERE id = ?', [$phone, $id]);
    q('DELETE FROM trusted_devices WHERE user_id = ?', [$id]);
    security_event('admin_phone_changed', $id, $email, ($phone ? mask_phone($phone) : 'removed') . ' by server tool');
    echo "$email: codes " . ($phone ? 'by SMS to ' . mask_phone($phone) : 'from the authenticator app') . "\n";
    exit;
}
if ($cmd === 'setup' && !empty($argv[2])) {
    $email = strtolower(trim($argv[2]));
    $id = q('SELECT id FROM admins WHERE email = ?', [$email])->fetchColumn();
    if (!$id) { fwrite(STDERR, "no admin with that email\n"); exit(1); }
    $code = issue_setup_code($id);
    echo "setup code for $email: $code   (valid 72 hours, once)\n";
    if (in_array('--new-password', $argv, true)) {
        // Easy to type, hard to guess: 4 groups of 5 from an alphabet without look-alike characters (~100 bits).
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $groups = [];
        for ($g = 0; $g < 4; $g++) { $w = ''; for ($i = 0; $i < 5; $i++) $w .= $alphabet[random_int(0, strlen($alphabet) - 1)]; $groups[] = $w; }
        $pw = implode('-', $groups);
        q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_BCRYPT), $id]);
        q('DELETE FROM sessions WHERE user_id = ?', [$id]);
        echo "new password for $email: $pw\n";
    }
    security_event('mfa_reset', $id, $email, 'server tool admin-2fa.php');
    exit;
}
fwrite(STDERR, "usage: php admin-2fa.php status | setup <email> [--new-password]\n");
exit(1);
