<?php
/**
 * The database functions the website calls with supabase.rpc(name, args),
 * rewritten from the live Postgres definitions (2026-11-07).
 */
declare(strict_types=1);

const ADMIN_PAGE_KEYS = ['home', 'portfolio', 'courses', 'reviews', 'submissions', 'students',
                         'products', 'orders', 'coupons', 'analytics', 'community', 'legal', 'settings', 'ads'];

function rpc_handle(string $name, stdClass $a)
{
    $ctx = current_ctx();
    return match ($name) {
        'validate_coupon' => validate_coupon((string)($a->p_code ?? ''), (int)($a->p_subtotal ?? 0), isset($a->p_kind) ? (string)$a->p_kind : null,
                                             is_scalar($a->p_course ?? null) ? (string)$a->p_course : null),
        'admin_add_existing' => admin_add_existing($ctx, $a),
        'admin_set_access' => admin_set_access($ctx, $a),
        'admin_remove' => admin_remove($ctx, (string)($a->p_admin_id ?? ''), $a),
        'admin_new_setup_code' => admin_new_setup_code($ctx, $a),
        'admin_2fa_status' => admin_2fa_status($ctx),
        'admin_stepup_send' => admin_stepup_send($ctx),
        'admin_set_phone' => admin_set_phone($ctx, $a),
        'admin_reset_password' => admin_reset_password($ctx, $a),
        'admin_change_password' => admin_change_password($ctx, $a),
        default => throw new ApiError("Could not find the function public.$name in the schema cache", 404, 'PGRST202'),
    };
}

/**
 * Is this coupon usable, and how much does it take off? Never guesses in the buyer's favour.
 * $course is the course being bought (its id or slug); a one-course code needs it.
 */
function validate_coupon(string $code, int $subtotal, ?string $kind, ?string $course = null): array
{
    $code = strtoupper(trim($code));
    if ($code === '') return ['valid' => false, 'reason' => 'empty'];
    $v = q('SELECT * FROM coupons WHERE code = ?', [$code])->fetch();
    if (!$v) return ['valid' => false, 'reason' => 'not_found'];
    if (!$v['is_active']) return ['valid' => false, 'reason' => 'inactive'];
    if ($v['expires_at'] !== null && strtotime($v['expires_at'] . ' UTC') < time()) return ['valid' => false, 'reason' => 'expired'];
    if ($v['max_uses'] !== null && (int)$v['used_count'] >= (int)$v['max_uses']) return ['valid' => false, 'reason' => 'used_up'];
    // A code for courses only (or products only) needs to be told what is being bought.
    if ($v['applies_to'] !== 'all' && $v['applies_to'] !== $kind) {
        return ['valid' => false, 'reason' => 'wrong_scope', 'applies_to' => $v['applies_to']];
    }
    // A code for one course: any other course (or no course named) is refused.
    if ($v['course_id'] !== null) {
        $same = $kind === 'course' && $course !== null && $course !== ''
            && q('SELECT 1 FROM courses WHERE id = ? AND (id = ? OR slug = ?)', [$v['course_id'], $course, $course])->fetchColumn();
        if (!$same) return ['valid' => false, 'reason' => 'wrong_course'];
    }
    if ($subtotal < (int)$v['min_order_bdt']) return ['valid' => false, 'reason' => 'min_order', 'min_order_bdt' => (int)$v['min_order_bdt']];

    $off = $v['discount_type'] === 'percent'
        ? (int)floor($subtotal * min((int)$v['discount_value'], 100) / 100)
        : (int)$v['discount_value'];
    $off = max(0, min($off, $subtotal));
    return ['valid' => true, 'code' => $v['code'], 'applies_to' => $v['applies_to'],
            'discount_type' => $v['discount_type'], 'discount_value' => (int)$v['discount_value'], 'discount_bdt' => $off];
}

function clean_permissions($list): array
{
    $list = is_array($list) ? $list : [];
    return array_values(array_unique(array_filter($list, fn($x) => is_string($x) && in_array($x, ADMIN_PAGE_KEYS, true))));
}

function admin_out(array $row): array
{
    $row = row_out($row, 'admins');
    return $row;
}

function require_main(Ctx $ctx, string $what): void
{
    if (!$ctx->isMain()) throw new ApiError("Only a main admin can $what.", 403, '42501');
}

/**
 * A one-time setup code for an admin's two-step login (72 hours). Whoever holds it, together
 * with that admin's password, can set up the authenticator app once. Any old secret is wiped
 * and the admin's current logins end.
 */
function issue_setup_code(string $adminId): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code = '';
    for ($i = 0; $i < 12; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    q('UPDATE admins SET totp_secret = NULL, totp_pending = NULL, totp_last_step = NULL, setup_code_hash = ?, setup_code_expires = UTC_TIMESTAMP(6) + INTERVAL 72 HOUR WHERE id = ?',
      [hash('sha256', $code), $adminId]);
    q('DELETE FROM sessions WHERE user_id = ? AND aal >= 2', [$adminId]);
    return implode('-', str_split($code, 4));
}

function admin_email(string $id): string
{
    return (string)(q('SELECT email FROM admins WHERE id = ?', [$id])->fetchColumn() ?: $id);
}

function admin_add_existing(Ctx $ctx, stdClass $a): array
{
    require_main($ctx, 'add an admin');
    $role = (string)($a->p_role ?? '');
    if (!in_array($role, ['main', 'partial'], true)) throw new ApiError('Role must be main or partial.', 400, '22023');
    $email = strtolower(trim((string)($a->p_email ?? '')));
    $found = q('SELECT id FROM users WHERE email = ?', [$email])->fetchColumn();
    if (!$found) throw new ApiError('No login exists for that email yet.', 404, 'P0002');
    if (q('SELECT 1 FROM admins WHERE id = ?', [$found])->fetchColumn()) throw new ApiError('That person is already an admin.', 409, '23505');
    admin_phone_arg($a->p_phone ?? null);   // a bad number is refused before the code is used
    require_step_up($ctx, $a->p_totp ?? null);
    return in_transaction(function () use ($ctx, $a, $role, $email) {
        $user = q('SELECT id FROM users WHERE email = ?', [$email])->fetch();
        if (!$user) throw new ApiError('No login exists for that email yet.', 404, 'P0002');
        if (q('SELECT 1 FROM admins WHERE id = ?', [$user['id']])->fetchColumn()) throw new ApiError('That person is already an admin.', 409, '23505');
        $name = trim((string)($a->p_full_name ?? ''));
        q('INSERT INTO admins (id, email, full_name, role, permissions) VALUES (?, ?, ?, ?, ?)',
          [$user['id'], $email, $name === '' ? null : $name, $role, json_encode(clean_permissions($a->p_permissions ?? []))]);
        $phone = admin_phone_arg($a->p_phone ?? null);
        if ($phone) q('UPDATE admins SET mfa_phone = ? WHERE id = ?', [$phone, $user['id']]);
        $setup = $phone ? null : issue_setup_code($user['id']);
        $by = $ctx->user['email'] ?? $ctx->uid();
        security_event('admin_added', $user['id'], $email, "role $role, by $by");
        security_alert("Admin added: $email", "$email was made a $role admin by $by.");
        return admin_out(q('SELECT * FROM admins WHERE id = ?', [$user['id']])->fetch()) + ['setup_code' => $setup];
    });
}

function admin_set_access(Ctx $ctx, stdClass $a): array
{
    require_main($ctx, 'change who has access');
    $role = (string)($a->p_role ?? '');
    if (!in_array($role, ['main', 'partial'], true)) throw new ApiError('Role must be main or partial.', 400, '22023');
    require_step_up($ctx, $a->p_totp ?? null);
    $id = (string)($a->p_admin_id ?? '');
    return in_transaction(function () use ($ctx, $a, $role, $id) {
        // Locks every admin row, so two main admins demoting each other at once cannot leave nobody in charge.
        $all = q('SELECT id, role FROM admins FOR UPDATE')->fetchAll();
        $target = null;
        foreach ($all as $r) if ($r['id'] === $id) $target = $r;
        if (!$target) throw new ApiError('That admin no longer exists.', 404, 'P0002');
        if ($id === $ctx->uid() && $role !== $target['role']) throw new ApiError('You cannot change your own role. Ask another main admin.', 400, '22023');
        $mains = count(array_filter($all, fn($r) => $r['role'] === 'main'));
        if ($target['role'] === 'main' && $role !== 'main' && $mains <= 1) throw new ApiError('There must always be at least one main admin.', 400, '22023');
        $name = trim((string)($a->p_full_name ?? ''));
        q('UPDATE admins SET role = ?, permissions = ?, full_name = COALESCE(?, full_name) WHERE id = ?',
          [$role, json_encode(clean_permissions($a->p_permissions ?? [])), $name === '' ? null : $name, $id]);
        $email = admin_email($id);
        security_event('admin_access_changed', $id, $email, "from {$target['role']} to $role, by " . ($ctx->user['email'] ?? $ctx->uid()));
        if ($target['role'] !== $role) security_alert("Admin role changed: $email", "$email is now a $role admin (was {$target['role']}). Changed by " . ($ctx->user['email'] ?? $ctx->uid()) . '.');
        return admin_out(q('SELECT * FROM admins WHERE id = ?', [$id])->fetch());
    });
}

function admin_remove(Ctx $ctx, string $id, stdClass $a)
{
    require_main($ctx, 'remove an admin');
    if ($id === $ctx->uid()) throw new ApiError('You cannot remove yourself.', 400, '22023');
    require_step_up($ctx, $a->p_totp ?? null);
    return in_transaction(function () use ($ctx, $id) {
        $all = q('SELECT id, role FROM admins FOR UPDATE')->fetchAll();
        $target = null;
        foreach ($all as $r) if ($r['id'] === $id) $target = $r;
        if (!$target) return null;
        $mains = count(array_filter($all, fn($r) => $r['role'] === 'main'));
        if ($target['role'] === 'main' && $mains <= 1) throw new ApiError('There must always be at least one main admin.', 400, '22023');
        $email = admin_email($id);
        q('DELETE FROM admins WHERE id = ?', [$id]);
        q('DELETE FROM sessions WHERE user_id = ? AND aal >= 2', [$id]);
        security_event('admin_removed', $id, $email, 'by ' . ($ctx->user['email'] ?? $ctx->uid()));
        security_alert("Admin removed: $email", "$email is no longer an admin. Removed by " . ($ctx->user['email'] ?? $ctx->uid()) . '.');
        return null;
    });
}

/** A main admin gives another admin a fresh setup code (lost phone, new admin). Their old app stops working. */
function admin_new_setup_code(Ctx $ctx, stdClass $a): array
{
    require_main($ctx, 'reset two-step login');
    $id = (string)($a->p_admin_id ?? '');
    if ($id === $ctx->uid()) throw new ApiError('Ask another main admin to reset your own two-step login.', 400, '22023');
    if (!q('SELECT 1 FROM admins WHERE id = ?', [$id])->fetchColumn()) throw new ApiError('That admin no longer exists.', 404, 'P0002');
    require_step_up($ctx, $a->p_totp ?? null);
    $code = issue_setup_code($id);
    $email = admin_email($id);
    security_event('mfa_reset', $id, $email, 'by ' . ($ctx->user['email'] ?? $ctx->uid()));
    security_alert("Two-step login reset: $email", "A new setup code was made for $email by " . ($ctx->user['email'] ?? $ctx->uid()) . '. Their old authenticator code no longer works.');
    return ['setup_code' => $code];
}

/** How each admin does the second step (main admins only): 'sms' with the number masked, 'app', or none yet. */
function admin_2fa_status(Ctx $ctx): array
{
    require_main($ctx, 'see two-step status');
    return array_map(fn($r) => [
        'id' => $r['id'],
        'method' => $r['mfa_phone'] ? 'sms' : ($r['totp_secret'] ? 'app' : null),
        'phone_hint' => mask_phone($r['mfa_phone']),
        'enabled' => (bool)($r['mfa_phone'] || $r['totp_secret']),
    ], q('SELECT id, mfa_phone, totp_secret FROM admins')->fetchAll());
}

/** A phone number given for an admin: "" or null means none, anything else must be a Bangladeshi mobile. */
function admin_phone_arg($raw): ?string
{
    $raw = trim((string)$raw);
    if ($raw === '') return null;
    $phone = normalize_phone($raw);
    if (!$phone) throw new ApiError('Enter a Bangladeshi mobile number, like 017XXXXXXXX.', 400, '22023');
    return $phone;
}

/** Before a powerful action: an SMS-code admin gets a fresh code by SMS; an app admin is told to use the app. */
function admin_stepup_send(Ctx $ctx): array
{
    if (!$ctx->isAdmin()) throw new ApiError('Only admins can do this.', 403, '42501');
    $phone = $ctx->admin['mfa_phone'] ?? null;
    if (!$phone) return ['method' => 'app'];
    send_admin_code((string)$ctx->uid(), $phone, 'stepup');
    return ['method' => 'sms', 'phone_hint' => mask_phone($phone)];
}

/**
 * A main admin sets (or clears) another admin's SMS number. Never your own: otherwise a stolen
 * login could move its own codes to the thief's phone. That admin's remembered computers and
 * admin logins end.
 */
function admin_set_phone(Ctx $ctx, stdClass $a): array
{
    require_main($ctx, "change an admin's phone number");
    // Checked before the code is used, so a refused request does not burn the SMS code.
    $id = (string)($a->p_admin_id ?? '');
    if ($id === $ctx->uid()) throw new ApiError('Ask another main admin (or your developer) to change your own number.', 400, '22023');
    if (!q('SELECT 1 FROM admins WHERE id = ?', [$id])->fetchColumn()) throw new ApiError('That admin no longer exists.', 404, 'P0002');
    $phone = admin_phone_arg($a->p_phone ?? null);
    require_step_up($ctx, $a->p_totp ?? null);
    q('UPDATE admins SET mfa_phone = ? WHERE id = ?', [$phone, $id]);
    q('DELETE FROM trusted_devices WHERE user_id = ?', [$id]);
    q('DELETE FROM sessions WHERE user_id = ? AND aal >= 2', [$id]);
    $email = admin_email($id);
    $by = $ctx->user['email'] ?? $ctx->uid();
    security_event('admin_phone_changed', $id, $email, ($phone ? mask_phone($phone) : 'removed') . " by $by");
    security_alert("Admin phone number changed: $email", "The SMS number for $email was " . ($phone ? 'set to ' . mask_phone($phone) : 'removed') . " by $by.");
    return ['phone_hint' => mask_phone($phone)];
}

/** A main admin gives another admin a new random password (forgotten password). Shown once. */
function admin_reset_password(Ctx $ctx, stdClass $a): array
{
    require_main($ctx, "reset an admin's password");
    $id = (string)($a->p_admin_id ?? '');
    if ($id === $ctx->uid()) throw new ApiError('Use "Change my password" for your own password.', 400, '22023');
    if (!q('SELECT 1 FROM admins WHERE id = ?', [$id])->fetchColumn()) throw new ApiError('That admin no longer exists.', 404, 'P0002');
    require_step_up($ctx, $a->p_totp ?? null);
    $pw = random_password();
    q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_BCRYPT), $id]);
    forget_admin_access($id);
    $email = admin_email($id);
    $by = $ctx->user['email'] ?? $ctx->uid();
    security_event('admin_password_reset', $id, $email, "by $by");
    security_alert("Admin password reset: $email", "A new password was made for $email by $by. Their old password no longer works.");
    return ['password' => $pw];
}

/** An admin changes their own password: the current one, the new one, and a fresh code. */
function admin_change_password(Ctx $ctx, stdClass $a): array
{
    if (!$ctx->isAdmin()) throw new ApiError('Only admins can do this here.', 403, '42501');
    $uid = (string)$ctx->uid();
    $hash = (string)q('SELECT password_hash FROM users WHERE id = ?', [$uid])->fetchColumn();
    if (!password_verify((string)($a->p_current ?? ''), $hash)) {
        q('INSERT INTO auth_failures (scope) VALUES (?)', ["stepup:$uid"]);
        throw new ApiError('Your current password is not right.', 403, 'invalid_credentials');
    }
    require_step_up($ctx, $a->p_totp ?? null);
    $new = (string)($a->p_new ?? '');
    if (strlen($new) < 12) throw new ApiError('The new password must be at least 12 characters.', 400, 'weak_password');
    if (password_verify($new, $hash)) throw new ApiError('Choose a password different from the current one.', 400, 'weak_password');
    q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_BCRYPT), $uid]);
    // Every other login and remembered computer ends; this login stays.
    forget_admin_access($uid, bearer_token());
    security_event('admin_password_changed', $uid, $ctx->user['email'] ?? null);
    security_alert('Admin password changed: ' . ($ctx->user['email'] ?? $uid), 'The password of ' . ($ctx->user['email'] ?? $uid) . ' was just changed.');
    return ['changed' => true];
}

/** Easy to type, hard to guess: 4 groups of 5 from an alphabet without look-alike characters (~100 bits). */
function random_password(): string
{
    $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $groups = [];
    for ($g = 0; $g < 4; $g++) { $w = ''; for ($i = 0; $i < 5; $i++) $w .= $alphabet[random_int(0, strlen($alphabet) - 1)]; $groups[] = $w; }
    return implode('-', $groups);
}
