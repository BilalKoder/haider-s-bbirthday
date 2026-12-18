<?php
/**
 * Birthday wishes wall for scratch.html.
 *
 *   GET  wishes.php            → the latest wishes, newest first
 *   POST wishes.php {name,msg} → adds one wish
 *
 * Stored in wishes.json beside this file. Text is kept as plain text and the
 * page shows it with textContent, so nothing a guest types can run as code.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

const STORE = __DIR__ . '/wishes.json';
const LIMITS = __DIR__ . '/wishes-limits.json';
const KEEP = 300;           // wishes kept on file
const SHOW = 80;            // wishes sent to the page
const COOLDOWN = 20;        // seconds between two wishes from one visitor

function respond(int $code, array $body): never
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

/** Read-modify-write a JSON file under an exclusive lock. */
function withJson(string $file, callable $change)
{
    $h = fopen($file, 'c+');
    if (!$h) respond(500, ['error' => 'Could not save right now.']);
    flock($h, LOCK_EX);
    $data = json_decode(stream_get_contents($h) ?: '[]', true) ?: [];
    [$data, $result] = $change($data);
    ftruncate($h, 0);
    rewind($h);
    fwrite($h, json_encode($data, JSON_UNESCAPED_UNICODE));
    fflush($h);
    flock($h, LOCK_UN);
    fclose($h);
    return $result;
}

/** Plain, single-spaced text of at most $max characters. */
function clean($value, int $max): string
{
    $s = is_string($value) ? $value : '';
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    return mb_substr($s, 0, $max);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $all = is_file(STORE) ? (json_decode((string) file_get_contents(STORE), true) ?: []) : [];
    respond(200, ['wishes' => array_slice(array_reverse($all), 0, SHOW), 'total' => count($all)]);
}

if ($method !== 'POST') {
    respond(405, ['error' => 'Method not allowed.']);
}

$in = json_decode((string) file_get_contents('php://input'), true);
$name = clean($in['name'] ?? '', 40);
$msg = clean($in['msg'] ?? '', 160);
if (mb_strlen($msg) < 2) {
    respond(422, ['error' => 'Please write a short wish.']);
}
if ($name === '') {
    $name = 'A friend';
}

// One wish per visitor every COOLDOWN seconds. Only a hash of the address is kept.
$who = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|birthday');
$wait = withJson(LIMITS, function (array $seen) use ($who) {
    $now = time();
    $seen = array_filter($seen, fn ($t) => $t > $now - 3600);
    if (isset($seen[$who]) && $seen[$who] > $now - COOLDOWN) {
        return [$seen, COOLDOWN - ($now - $seen[$who])];
    }
    $seen[$who] = $now;
    return [$seen, 0];
});
if ($wait > 0) {
    respond(429, ['error' => "Please wait {$wait}s before sending another wish."]);
}

$wish = ['name' => $name, 'msg' => $msg, 'at' => time()];
withJson(STORE, function (array $all) use ($wish) {
    $all[] = $wish;
    return [array_slice($all, -KEEP), null];
});

respond(201, ['wish' => $wish]);
