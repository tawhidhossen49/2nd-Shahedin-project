<?php
/**
 * Checks two course features on the live API (2026-12-04):
 *   - a coupon made for one course works on that course only;
 *   - a free-preview lesson of any kind (not only a video) is open to visitors,
 *     and every other lesson of a paid course stays locked.
 * Run on the server: php coursetest.php
 * Its test coupons, logins and changes are removed when it finishes. Command line only.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require getenv('HOME') . '/shahedin-app/bootstrap.php';
foreach (['auth', 'policies', 'rest', 'rpc'] as $f) require_once getenv('HOME') . "/shahedin-app/$f.php";

define('LOCAL', 'api.shahedin.com:443:' . gethostbyname('api.shahedin.com'));
$fails = 0;
function ok(bool $cond, string $what, $extra = null): void
{
    global $fails;
    echo ($cond ? "  ok    " : "  FAIL  ") . $what . ($cond || $extra === null ? '' : '  -> ' . substr(json_encode($extra), 0, 300)) . "\n";
    if (!$cond) $fails++;
}
function api(string $method, string $path, $body = null, ?string $token = null): array
{
    $ch = curl_init("https://api.shahedin.com$path");
    $h = ['Content-Type: application/json', 'Origin: https://www.shahedin.com'];
    if ($token) $h[] = "Authorization: Bearer $token";
    curl_setopt_array($ch, [CURLOPT_RESOLVE => [LOCAL], CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $raw = (string)curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'json' => json_decode($raw, true)];
}
function coupon(string $code, ?string $kind, ?string $course): array
{
    return api('POST', '/rpc/validate_coupon', ['p_code' => $code, 'p_subtotal' => 1000, 'p_kind' => $kind, 'p_course' => $course])['json'] ?? [];
}

$courses = q('SELECT id, slug FROM courses ORDER BY sort_order LIMIT 2')->fetchAll();
[$one, $other] = [$courses[0], $courses[1] ?? null];
$main = q("SELECT id FROM admins WHERE role = 'main' ORDER BY created_at LIMIT 1")->fetchColumn();
$token = bin2hex(random_bytes(24));
q('INSERT INTO sessions (token_hash, user_id, aal, expires_at) VALUES (?, ?, 2, UTC_TIMESTAMP() + INTERVAL 1 HOUR)', [hash('sha256', $token), $main]);
$codes = ['CTEST-ONE', 'CTEST-ALL', 'CTEST-BAD', 'CTEST-API'];

try {
    echo "A coupon for one course\n";
    q("INSERT INTO coupons (code, discount_type, discount_value, applies_to, course_id) VALUES ('CTEST-ONE', 'percent', 10, 'course', ?)", [$one['id']]);
    q("INSERT INTO coupons (code, discount_type, discount_value, applies_to) VALUES ('CTEST-ALL', 'percent', 10, 'course')");
    $r = coupon('CTEST-ONE', 'course', $one['slug']);
    ok(($r['valid'] ?? null) === true && $r['discount_bdt'] === 100, 'works on its course (named by web address)', $r);
    $r = coupon('ctest-one', 'course', $one['id']);
    ok(($r['valid'] ?? null) === true, 'works on its course (named by id, code in any case)', $r);
    if ($other) {
        $r = coupon('CTEST-ONE', 'course', $other['slug']);
        ok(($r['valid'] ?? null) === false && $r['reason'] === 'wrong_course', 'refused on another course', $r);
        $r = coupon('CTEST-ALL', 'course', $other['slug']);
        ok(($r['valid'] ?? null) === true, 'a coupon for every course still works on any course', $r);
    }
    $r = coupon('CTEST-ONE', 'course', null);
    ok(($r['valid'] ?? null) === false && $r['reason'] === 'wrong_course', 'refused when no course is named (an old checkout page)', $r);
    $r = coupon('CTEST-ONE', 'course', "x' OR '1'='1");
    ok(($r['valid'] ?? null) === false && $r['reason'] === 'wrong_course', 'a made-up course name does not trick it', $r);
    $r = coupon('CTEST-ONE', 'product', $one['slug']);
    ok(($r['valid'] ?? null) === false && $r['reason'] === 'wrong_scope', 'refused on a store product', $r);
    $v = validate_coupon('CTEST-ONE', 1000, 'course', $one['id']);
    ok($v['valid'] === true, 'the payment step (course id) accepts it');
    if ($other) ok(validate_coupon('CTEST-ONE', 1000, 'course', $other['id'])['valid'] === false, 'the payment step refuses it on another course');

    echo "The Coupons page\n";
    $r = api('POST', '/rest', ['table' => 'coupons', 'method' => 'insert', 'values' => ['code' => 'CTEST-API', 'discount_type' => 'fixed', 'discount_value' => 50, 'applies_to' => 'course', 'course_id' => $one['id']], 'returning' => true], $token);
    ok($r['status'] === 200 && ($r['json']['data'][0]['course_id'] ?? null) === $one['id'], 'an admin can make a one-course coupon', $r);
    $r = api('POST', '/rest', ['table' => 'coupons', 'method' => 'select', 'columns' => 'code,course_id', 'filters' => [['code', 'eq', 'CTEST-ONE']]], $token);
    ok(($r['json']['data'][0]['course_id'] ?? null) === $one['id'], 'and sees which course it is for', $r);
    $r = api('POST', '/rest', ['table' => 'coupons', 'method' => 'insert', 'values' => ['code' => 'CTEST-BAD', 'discount_type' => 'fixed', 'discount_value' => 50, 'applies_to' => 'all', 'course_id' => $one['id']]], $token);
    ok($r['status'] >= 400 && !q("SELECT 1 FROM coupons WHERE code = 'CTEST-BAD'")->fetchColumn(), 'a course can only be set on a course coupon', $r);
    $r = api('POST', '/rest', ['table' => 'coupons', 'method' => 'insert', 'values' => ['code' => 'CTEST-BAD', 'discount_type' => 'fixed', 'discount_value' => 50, 'applies_to' => 'course', 'course_id' => 'no-such-course']], $token);
    ok($r['status'] >= 400 && !q("SELECT 1 FROM coupons WHERE code = 'CTEST-BAD'")->fetchColumn(), 'a course that does not exist is refused', $r);
    $r = api('POST', '/rest', ['table' => 'coupons', 'method' => 'select', 'columns' => '*']);
    ok($r['status'] === 200 && $r['json']['data'] === [], 'visitors still cannot list coupons', $r);

    echo "Free preview on any kind of lesson\n";
    $blocks = [
        ['id' => 'v1', 'type' => 'video', 'title' => 'V', 'youtube_url' => 'https://youtu.be/a', 'free_preview' => true],
        ['id' => 'p1', 'type' => 'pdf', 'title' => 'P', 'pdf_url' => 'https://x.test/p.pdf', 'free_preview' => true],
        ['id' => 'r1', 'type' => 'resource', 'title' => 'R', 'url' => 'https://x.test/r', 'free_preview' => true],
        ['id' => 'l1', 'type' => 'live_class', 'title' => 'L', 'meeting_link' => 'https://meet.test/l', 'free_preview' => true],
        ['id' => 'q1', 'type' => 'quiz', 'title' => 'Q', 'questions' => [['question' => '?', 'options' => ['a', 'b'], 'correct_index' => 1]], 'free_preview' => true],
        ['id' => 'v2', 'type' => 'video', 'title' => 'V2', 'youtube_url' => 'https://youtu.be/secret'],
        ['id' => 'p2', 'type' => 'pdf', 'title' => 'P2', 'pdf_url' => 'https://x.test/secret.pdf', 'free_preview' => false],
        ['id' => 'q2', 'type' => 'quiz', 'title' => 'Q2', 'questions' => [['question' => '?', 'options' => ['a'], 'correct_index' => 0]], 'free_preview' => 'yes'],
    ];
    $row = ['id' => 'no-such-course', 'is_free' => false, 'content_blocks' => $blocks];
    $out = apply_view('courses_safe', $row, new Ctx(null, null, 0))['content_blocks'];
    $byId = [];
    foreach ($out as $b) $byId[$b->id] = $b;
    ok(($byId['p1']->pdf_url ?? null) === 'https://x.test/p.pdf' && ($byId['r1']->url ?? null) === 'https://x.test/r'
        && ($byId['l1']->meeting_link ?? null) === 'https://meet.test/l' && isset($byId['q1']->questions) && ($byId['v1']->youtube_url ?? null) === 'https://youtu.be/a',
        'a visitor gets the video, PDF, link, live class and quiz marked free preview');
    $leak = json_encode([$byId['v2'], $byId['p2'], $byId['q2']]);
    ok(!str_contains($leak, 'secret') && !str_contains($leak, 'questions') && !empty($byId['v2']->locked) && !empty($byId['p2']->locked) && !empty($byId['q2']->locked),
        'every other lesson is only a title and a lock (only a real tick counts)', $leak);
    $open = apply_view('courses_safe', ['id' => 'x', 'is_free' => true, 'content_blocks' => $blocks], new Ctx(null, null, 0))['content_blocks'];
    ok(count(array_filter($open, fn($b) => !empty(((object)$b)->locked))) === 0, 'a free course stays open to everyone');
} catch (Throwable $e) {
    ok(false, 'test crashed: ' . $e->getMessage());
} finally {
    q('DELETE FROM coupons WHERE code IN (' . implode(',', array_fill(0, count($codes), '?')) . ')', $codes);
    q("DELETE FROM activity_log WHERE record_id IN ('CTEST-API', 'CTEST-BAD') AND created_at > UTC_TIMESTAMP() - INTERVAL 10 MINUTE");
    q('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', $token)]);
}
echo $fails ? "\n$fails FAILED\n" : "\nall passed\n";
exit($fails ? 1 : 0);
