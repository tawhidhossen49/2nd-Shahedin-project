<?php
/**
 * Two-step login for admins, from the server (for when nobody can log in to do it from the panel).
 *
 *   php admin-2fa.php status
 *   php admin-2fa.php setup <email>                 a new one-time setup code (72 hours)
 *   php admin-2fa.php setup <email> --new-password  ...and a new random password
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
require getenv('HOME') . '/shahedin-app/rest.php';
require getenv('HOME') . '/shahedin-app/rpc.php';

$cmd = $argv[1] ?? '';
if ($cmd === 'status') {
    foreach (q("SELECT a.email, a.role, (a.totp_secret IS NOT NULL) on2fa, a.setup_code_expires, u.last_sign_in_at FROM admins a JOIN users u ON u.id = a.id ORDER BY a.created_at") as $r) {
        printf("  %-34s %-8s two-step: %-3s %s\n", $r['email'], $r['role'], $r['on2fa'] ? 'on' : 'off',
            !$r['on2fa'] && $r['setup_code_expires'] ? '(setup code valid until ' . $r['setup_code_expires'] . ' UTC)' : '');
    }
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
