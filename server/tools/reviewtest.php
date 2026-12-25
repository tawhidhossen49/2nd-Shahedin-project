<?php
/**
 * Checks reviews the admin writes himself (2026-12-25), on the live API:
 *   - an admin can add a course review (no student account) and a product review;
 *   - visitors see only published ones;
 *   - visitors and students cannot add, change or delete them;
 *   - students' own course reviews keep working as before.
 * Run on the server: php reviewtest.php
 * Its test reviews and logins are removed when it finishes. Command line only.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require getenv('HOME') . '/shahedin-app/bootstrap.php';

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
function rest(array $q, ?string $token = null): array { return api('POST', '/rest', $q, $token); }
function session(string $uid, int $aal): string
{
    $t = bin2hex(random_bytes(24));
    q('INSERT INTO sessions (token_hash, user_id, aal, expires_at) VALUES (?, ?, ?, UTC_TIMESTAMP() + INTERVAL 1 HOUR)', [hash('sha256', $t), $uid, $aal]);
    return $t;
}

const MARK = 'RTEST-REVIEW';
$course = q('SELECT id FROM courses ORDER BY sort_order LIMIT 1')->fetchColumn();
// A hidden test product (the store may be empty); removed at the end, with its reviews.
$product = uuid4();
q("INSERT INTO products (id, slug, name_bn, is_published) VALUES (?, 'rtest-product', 'টেস্ট', 0)", [$product]);
$main = q("SELECT id FROM admins WHERE role = 'main' ORDER BY created_at LIMIT 1")->fetchColumn();
// A student who is not an admin. Only a login is made for them, and removed at the end.
$student = q('SELECT u.id FROM users u WHERE u.id NOT IN (SELECT id FROM admins) AND u.id NOT IN (SELECT user_id FROM enrollments WHERE completed = 1) ORDER BY u.created_at LIMIT 1')->fetchColumn();
$admin = session($main, 2);
$stu = session($student, 1);
$cid = $pid = null;

try {
    echo "Visitors and students cannot add reviews as the admin\n";
    $r = rest(['table' => 'course_reviews', 'method' => 'insert', 'values' => ['course_id' => $course, 'user_id' => null, 'student_name' => 'X', 'rating' => 5, 'review_text' => MARK, 'is_approved' => true]]);
    ok($r['status'] >= 400, 'a visitor cannot add a course review', $r);
    $r = rest(['table' => 'course_reviews', 'method' => 'insert', 'values' => ['course_id' => $course, 'user_id' => null, 'student_name' => 'X', 'rating' => 5, 'review_text' => MARK, 'is_approved' => true]], $stu);
    ok($r['status'] >= 400, 'a student cannot add a course review in nobody\'s name', $r);
    if ($product) {
        $r = rest(['table' => 'product_reviews', 'method' => 'insert', 'values' => ['product_id' => $product, 'student_name' => 'X', 'rating' => 5, 'review_text' => MARK]]);
        ok($r['status'] >= 400, 'a visitor cannot add a product review', $r);
        $r = rest(['table' => 'product_reviews', 'method' => 'insert', 'values' => ['product_id' => $product, 'student_name' => 'X', 'rating' => 5, 'review_text' => MARK]], $stu);
        ok($r['status'] >= 400, 'a student cannot add a product review', $r);
    }
    ok(!q('SELECT 1 FROM course_reviews WHERE review_text = ? UNION SELECT 1 FROM product_reviews WHERE review_text = ?', [MARK, MARK])->fetchColumn(), 'nothing was saved');

    echo "The admin adds reviews\n";
    $r = rest(['table' => 'course_reviews', 'method' => 'insert', 'values' => ['course_id' => $course, 'user_id' => null, 'student_name' => 'রাহিম', 'rating' => 5, 'review_text' => MARK, 'is_approved' => true], 'returning' => true], $admin);
    $cid = $r['json']['data'][0]['id'] ?? null;
    ok($r['status'] === 200 && $cid && array_key_exists('user_id', $r['json']['data'][0] ?? []) && $r['json']['data'][0]['user_id'] === null, 'adds a course review with no student account', $r);
    $r = rest(['table' => 'course_reviews', 'method' => 'insert', 'values' => ['course_id' => $course, 'user_id' => null, 'student_name' => 'B', 'rating' => 4, 'review_text' => MARK, 'is_approved' => false]], $admin);
    ok($r['status'] === 200, 'and a second one for the same course (unpublished)', $r);
    $r = rest(['table' => 'course_reviews', 'method' => 'insert', 'values' => ['course_id' => $course, 'user_id' => null, 'student_name' => 'B', 'rating' => 6, 'review_text' => MARK]], $admin);
    ok($r['status'] >= 400, 'a rating above 5 is refused', $r);

    if ($product) {
        $r = rest(['table' => 'product_reviews', 'method' => 'insert', 'values' => ['product_id' => $product, 'student_name' => 'করিম', 'rating' => 4, 'review_text' => MARK, 'is_approved' => true], 'returning' => true], $admin);
        $pid = $r['json']['data'][0]['id'] ?? null;
        ok($r['status'] === 200 && $pid, 'adds a product review', $r);
        rest(['table' => 'product_reviews', 'method' => 'insert', 'values' => ['product_id' => $product, 'student_name' => 'B', 'rating' => 3, 'review_text' => MARK, 'is_approved' => false]], $admin);
        $r = rest(['table' => 'product_reviews', 'method' => 'insert', 'values' => ['product_id' => 'no-such-product', 'student_name' => 'B', 'rating' => 3, 'review_text' => MARK]], $admin);
        ok($r['status'] >= 400, 'a product that does not exist is refused', $r);
        $r = rest(['table' => 'product_reviews', 'method' => 'update', 'values' => ['rating' => 5], 'filters' => [['id', 'eq', $pid]]], $admin);
        ok($r['status'] === 200 && (int)q('SELECT rating FROM product_reviews WHERE id = ?', [$pid])->fetchColumn() === 5, 'edits a product review', $r);
        $r = rest(['table' => 'product_reviews', 'method' => 'select', 'columns' => '*, products(name_bn)', 'filters' => [['review_text', 'eq', MARK]]], $admin);
        ok(count($r['json']['data'] ?? []) === 2 && !empty($r['json']['data'][0]['products']['name_bn']), 'the Reviews page lists them with the product name', $r);
    }

    echo "What visitors see\n";
    $r = rest(['table' => 'course_reviews', 'method' => 'select', 'columns' => '*', 'filters' => [['review_text', 'eq', MARK]]]);
    ok(count($r['json']['data'] ?? []) === 1 && $r['json']['data'][0]['id'] === $cid, 'only the published course review', $r);
    if ($product) {
        $r = rest(['table' => 'product_reviews', 'method' => 'select', 'columns' => 'student_name,rating,review_text', 'filters' => [['product_id', 'eq', $product], ['review_text', 'eq', MARK]]]);
        ok(count($r['json']['data'] ?? []) === 1 && $r['json']['data'][0]['rating'] === 5, 'only the published product review', $r);
    }

    echo "Students cannot touch the admin's reviews\n";
    rest(['table' => 'course_reviews', 'method' => 'update', 'values' => ['review_text' => 'hacked'], 'filters' => [['id', 'eq', $cid]]], $stu);
    rest(['table' => 'course_reviews', 'method' => 'delete', 'filters' => [['id', 'eq', $cid]]], $stu);
    ok(q('SELECT review_text FROM course_reviews WHERE id = ?', [$cid])->fetchColumn() === MARK, 'a student cannot change or delete an admin course review');
    if ($pid) {
        rest(['table' => 'product_reviews', 'method' => 'update', 'values' => ['review_text' => 'hacked'], 'filters' => [['id', 'eq', $pid]]], $stu);
        rest(['table' => 'product_reviews', 'method' => 'delete', 'filters' => [['id', 'eq', $pid]]]);
        ok(q('SELECT review_text FROM product_reviews WHERE id = ?', [$pid])->fetchColumn() === MARK, 'nor can anyone but the admin change or delete a product review');
    }
    // Only with a student who has not finished the course and has no review there, so a real review is never touched.
    if (!q("SELECT 1 FROM enrollments WHERE user_id = ? AND course_id = ? AND completed = 1 UNION SELECT 1 FROM course_reviews WHERE user_id = ? AND course_id = ?", [$student, $course, $student, $course])->fetchColumn()) {
        $r = rest(['table' => 'course_reviews', 'method' => 'insert', 'values' => ['course_id' => $course, 'user_id' => $student, 'student_name' => 'S', 'rating' => 5, 'review_text' => MARK]], $stu);
        ok($r['status'] >= 400, 'a student still cannot review a course they have not finished', $r);
    }

    echo "The admin deletes\n";
    $r = rest(['table' => 'course_reviews', 'method' => 'delete', 'filters' => [['id', 'eq', $cid]]], $admin);
    ok($r['status'] === 200 && !q('SELECT 1 FROM course_reviews WHERE id = ?', [$cid])->fetchColumn(), 'deletes a course review', $r);
} catch (Throwable $e) {
    ok(false, 'test crashed: ' . $e->getMessage());
} finally {
    q('DELETE FROM course_reviews WHERE review_text = ? AND (user_id IS NULL OR user_id = ?)', [MARK, $student]);
    q('DELETE FROM product_reviews WHERE review_text = ?', [MARK]);
    foreach ([['course_reviews', $cid], ['product_reviews', $pid]] as [$t, $id]) if ($id) q("DELETE FROM `$t` WHERE id = ?", [$id]);
    q("DELETE FROM products WHERE id = ? AND slug = 'rtest-product'", [$product]);
    q('DELETE FROM sessions WHERE token_hash IN (?, ?)', [hash('sha256', $admin), hash('sha256', $stu)]);
}
echo $fails ? "\n$fails FAILED\n" : "\nall passed\n";
exit($fails ? 1 : 0);
