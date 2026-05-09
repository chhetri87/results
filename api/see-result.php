<?php
define('PORTAL_ACCESS', true);
require_once __DIR__ . '/../config.php';
header('Content-Type: application/json; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('X-XSS-Protection: 1; mode=block');
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, ALLOWED_ORIGINS)) {
    header("Access-Control-Allow-Origin: $origin");
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(405, false, null, 'Method Not Allowed. Use POST.');
}
rateLimit();
$body = json_decode(file_get_contents('php://input'), true);
$symbolNumber = trim($body['symbol_number'] ?? '');
$fullname = trim($body['fullname'] ?? 'Student');
$mobile = trim($body['mobile'] ?? '9800000000');
$district = strtolower(trim($body['district'] ?? 'kathmandu'));

if (empty($symbolNumber)) {
    respond(400, false, null, 'Symbol number is required.');
}
if (!preg_match('/^\d{7,10}$/', $symbolNumber)) {
    respond(400, false, null, 'Invalid symbol number. Must be 7–10 digits.');
}
if (empty($district)) {
    respond(400, false, null, 'District is required.');
}
$raw = callEkantipur($symbolNumber, $fullname, $mobile, $district);
if ($raw['curl_error']) {
    logError("cURL Error | {$raw['curl_error']}");
    $devMsg = APP_ENV === 'development' ? ' [Dev] cURL: ' . $raw['curl_error'] : '';
    respond(502, false, ['_debug' => $raw['curl_error']], 'Network error while fetching result. Please try again.' . $devMsg);
}

// ─── Parse HTML response ──────────────────────────────────────
$parsed = parseEkantipurResponse($raw['body'], $symbolNumber, $fullname, $district);

if ($parsed['found']) {
    respond(200, true, $parsed['data'], 'Result fetched successfully.');
} elseif ($parsed['no_result']) {
    respond(404, false, null, 'No result found for symbol number ' . $symbolNumber . '. Please verify your symbol number and district.');
} else {
    $snippet = substr($raw['body'], 0, 600);
    logError("Parse Error | HTTP {$raw['http_code']} | Symbol: $symbolNumber | Body: " . $snippet);
    // In development, expose the raw body so you can see what Ekantipur returned
    $debugData = null;
    if (APP_ENV === 'development') {
        $debugData = [
            '_debug_http_code' => $raw['http_code'],
            '_debug_body' => $snippet,
            '_debug_note' => 'This is a dev-mode debug response. Remove APP_ENV dev in production.',
        ];
    }
    respond(502, false, $debugData, 'Unable to retrieve result at this time. The result server may be temporarily unavailable.');
}
function callEkantipur(string $symbol, string $fullname, string $mobile, string $district): array
{
    $postData = http_build_query([
        'fullname' => $fullname,
        'mobile' => $mobile,
        'symbol' => $symbol,
        'district' => $district,
    ]);

    $ch = curl_init('https://results.ekantipur.com/submit/see.php');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $postData,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_ENCODING => '',          // handle gzip/deflate/br automatically
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
        CURLOPT_HTTPHEADER => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
            'Accept-Language: en-US,en;q=0.9,ne;q=0.8',
            'Cache-Control: no-cache',
            'Pragma: no-cache',
            'Referer: https://results.ekantipur.com/see/',
            'Origin: https://results.ekantipur.com',
            'Content-Type: application/x-www-form-urlencoded',
            'X-Requested-With: XMLHttpRequest',
        ],
    ]);

    $body = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    return [
        'body' => $body ?: '',
        'http_code' => $httpCode,
        'curl_error' => $curlError,
    ];
}
function parseEkantipurResponse(string $html, string $symbol, string $fullname, string $district): array
{
    $notFound = ['found' => false, 'no_result' => false, 'data' => null];
    $noResult = ['found' => false, 'no_result' => true, 'data' => null];

    if (empty($html))
        return $notFound;

    // ── Detect "not found" phrases ─────────────────────────────
    $lowerHtml = strtolower($html);
    $noResultPhrases = [
        'no result found',
        'result not found',
        'invalid symbol',
        'symbol number not found',
        'no record found',
        'not found',
        'गलत symbol',
        'परिणाम फेला परेन',
    ];
    foreach ($noResultPhrases as $phrase) {
        if (str_contains($lowerHtml, $phrase))
            return $noResult;
    }

    // ── Try JSON response first ────────────────────────────────
    $json = json_decode($html, true);
    if (is_array($json)) {
        return buildFromJson($json, $symbol, $district);
    }

    // ── Parse HTML with DOMDocument ───────────────────────────
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xpath = new DOMXPath($dom);

    // ── Strategy 1: Look for any <table> with result data ─────
    $tables = $xpath->query('//table');
    $data = null;

    foreach ($tables as $table) {
        $rows = $xpath->query('.//tr', $table);
        $kvMap = [];
        $subjectRows = [];

        foreach ($rows as $row) {
            $cells = $xpath->query('.//td|.//th', $row);
            $cellTexts = [];
            foreach ($cells as $cell) {
                $cellTexts[] = cleanText($cell->textContent);
            }
            if (count($cellTexts) >= 2) {
                $key = strtolower($cellTexts[0]);
                $val = $cellTexts[1];
                $kvMap[$key] = $val;

                // Detect subject rows: they usually have 4–6 columns
                if (count($cellTexts) >= 4 && isSubjectRow($cellTexts)) {
                    $subjectRows[] = $cellTexts;
                }
            }
        }

        if (!empty($kvMap)) {
            $data = buildFromKVMap($kvMap, $subjectRows, $symbol, $fullname, $district);
            if ($data)
                break;
        }
    }

    // ── Strategy 2: dl/dt/dd key-value pairs ──────────────────
    if (!$data) {
        $dts = $xpath->query('//dl/dt | //dl/dd');
        $kvMap = [];
        $lastKey = null;
        foreach ($dts as $node) {
            if (strtolower($node->nodeName) === 'dt') {
                $lastKey = strtolower(cleanText($node->textContent));
            } elseif ($lastKey !== null) {
                $kvMap[$lastKey] = cleanText($node->textContent);
                $lastKey = null;
            }
        }
        if (!empty($kvMap)) {
            $data = buildFromKVMap($kvMap, [], $symbol, $fullname, $district);
        }
    }

    // ── Strategy 3: Regex fallback on raw HTML ─────────────────
    if (!$data) {
        $data = regexFallback($html, $symbol, $fullname, $district);
    }

    if ($data) {
        return ['found' => true, 'no_result' => false, 'data' => $data];
    }

    // If the HTML has meaningful content but we couldn't parse it — return the
    // raw body so it can be logged (don't expose to frontend).
    return $notFound;
}

/**
 * Build structured data from a JSON response.
 */
function buildFromJson(array $json, string $symbol, string $district): array
{
    // Try to normalise common JSON field names
    $name = $json['name'] ?? $json['student_name'] ?? $json['fullname'] ?? '';
    $gpa = (float) ($json['gpa'] ?? $json['grade_point'] ?? 0);
    $status = strtoupper($json['status'] ?? ($gpa >= 1.6 ? 'PASSED' : 'NOT PASSED'));
    $subjects = normaliseSubjects($json['subjects'] ?? $json['marks'] ?? []);

    if (empty($name) && empty($subjects)) {
        return ['found' => false, 'no_result' => false, 'data' => null];
    }

    $data = assembleResult(
        $name,
        $symbol,
        $gpa,
        $status,
        $district,
        $json['school'] ?? $json['school_name'] ?? '',
        $json['dob'] ?? '',
        $json['year'] ?? date('Y'),
        $subjects,
        $json['division'] ?? getDivision($gpa)
    );

    return ['found' => true, 'no_result' => false, 'data' => $data];
}

/**
 * Build structured data from key-value map extracted from an HTML table.
 */
function buildFromKVMap(array $kv, array $subjectRows, string $symbol, string $fullname, string $district): ?array
{
    // Common label patterns used by Ekantipur result pages
    $name = findValue($kv, ['student name', 'name', 'full name', 'नाम', 'विद्यार्थीको नाम']) ?: $fullname;
    $school = findValue($kv, ['school', 'school name', 'विद्यालय', 'school/college']);
    $gpaRaw = findValue($kv, ['gpa', 'grade point average', 'grade point', 'jpa', 'overall gpa']);
    $status = strtoupper(findValue($kv, ['status', 'result', 'परिणाम']) ?? '');
    $dob = findValue($kv, ['dob', 'date of birth', 'जन्म मिति']);
    $year = findValue($kv, ['year', 'exam year', 'exam_year', 'batch']) ?: date('Y');
    $div = findValue($kv, ['division', 'श्रेणी']);

    $gpa = $gpaRaw ? (float) preg_replace('/[^\d.]/', '', $gpaRaw) : 0.0;

    // If we can't even find a GPA or name in an otherwise full kv map, skip
    if ($gpa === 0.0 && empty($name) && empty($school))
        return null;

    if (empty($status))
        $status = $gpa >= 1.6 ? 'PASSED' : 'NOT PASSED';

    // Parse subjects from the dedicated rows array
    $subjects = [];
    foreach ($subjectRows as $cells) {
        // Expected columns: [SN/Code, Subject, Credit/FullMark, Grade, GPA/PointObtained, ...]
        $s = parseSubjectRow($cells);
        if ($s)
            $subjects[] = $s;
    }

    // Also try to detect subjects from kvMap keys like "Nepali", "English" etc
    if (empty($subjects)) {
        $subjects = extractSubjectsFromKV($kv);
    }

    $data = assembleResult(
        $name,
        $symbol,
        $gpa,
        $status,
        $district,
        $school,
        $dob,
        $year,
        $subjects,
        $div ?: getDivision($gpa)
    );

    return $data;
}

/**
 * Last-resort regex extraction from raw HTML.
 */
function regexFallback(string $html, string $symbol, string $fullname, string $district): ?array
{
    $gpa = 0.0;
    $name = $fullname;
    $school = '';
    $status = '';

    // GPA pattern: e.g. "GPA: 3.20" or ">3.20<" near the word GPA
    if (preg_match('/gpa[^\d]*(\d+\.\d+)/i', $html, $m)) {
        $gpa = (float) $m[1];
    }

    // Name pattern
    if (preg_match('/(?:student\s+name|full\s*name|name)[^\w]*:?\s*([A-Z][a-zA-Z\s]+?)(?:<|\n|,)/i', $html, $m)) {
        $name = trim($m[1]);
    }

    // School
    if (preg_match('/(?:school|college)[^\w]*:?\s*([A-Za-z\s]+?)(?:<|\n|,)/i', $html, $m)) {
        $school = trim($m[1]);
    }

    // Status
    if (stripos($html, 'passed') !== false)
        $status = 'PASSED';
    elseif (stripos($html, 'failed') !== false || stripos($html, 'not passed') !== false)
        $status = 'NOT PASSED';
    else
        $status = $gpa >= 1.6 ? 'PASSED' : 'NOT PASSED';

    if ($gpa === 0.0 && $name === $fullname)
        return null; // nothing useful found

    return assembleResult($name, $symbol, $gpa, $status, $district, $school, '', date('Y'), [], getDivision($gpa));
}

// ── Helpers ─────────────────────────────────────────────────────

function assembleResult(
    string $name,
    string $symbol,
    float $gpa,
    string $status,
    string $district,
    string $school,
    string $dob,
    string $year,
    array $subjects,
    string $division
): array {
    return [
        'name' => $name,
        'symbol_number' => $symbol,
        'school' => $school,
        'district' => ucfirst($district),
        'dob' => $dob,
        'year' => $year,
        'subjects' => $subjects,
        'gpa' => $gpa,
        'division' => $division,
        'status' => $status,
        'exam_type' => 'SEE (Secondary Education Examination)',
        'board' => 'National Examination Board (NEB), Nepal',
    ];
}

function findValue(array $kv, array $keys): string
{
    foreach ($keys as $k) {
        if (isset($kv[$k]))
            return $kv[$k];
        // partial match
        foreach ($kv as $label => $val) {
            if (str_contains($label, $k))
                return $val;
        }
    }
    return '';
}

function isSubjectRow(array $cells): bool
{
    // A subject row usually has a grade letter in one of the cells
    foreach ($cells as $c) {
        if (preg_match('/^(A\+|A|B\+|B|C\+|C|D\+|D|NG|E)$/i', trim($c)))
            return true;
    }
    return false;
}

function parseSubjectRow(array $cells): ?array
{
    // Try to find grade (letter) among cells
    $grade = null;
    $gpa = null;
    $credit = null;
    $code = '';
    $subjectName = '';

    foreach ($cells as $i => $c) {
        $c = trim($c);
        if (preg_match('/^(A\+|A|B\+|B|C\+|C|D\+|D|NG)$/i', $c)) {
            $grade = strtoupper($c);
            continue;
        }
        if (preg_match('/^\d+\.\d+$/', $c) && $gpa === null) {
            $gpa = (float) $c;
            continue;
        }
        if (preg_match('/^\d{1,3}$/', $c) && $i === 0) {
            $code = $c;
            continue;
        }
        if (preg_match('/^\d+$/', $c) && $credit === null && (int) $c <= 8) {
            $credit = (int) $c;
            continue;
        }
        if (!empty($c) && empty($subjectName) && strlen($c) > 2) {
            $subjectName = $c;
        }
    }

    if (!$grade && !$subjectName)
        return null;
    return [
        'code' => $code ?: '—',
        'name' => $subjectName ?: '—',
        'credit' => $credit ?? 4,
        'grade' => $grade ?? '—',
        'gpa' => $gpa ?? gradeToGPA($grade),
    ];
}

function extractSubjectsFromKV(array $kv): array
{
    $knownSubjectKeys = [
        'compulsory nepali',
        'compulsory english',
        'mathematics',
        'science',
        'social studies',
        'hpe',
        'optional math',
        'computer science',
        'account',
        'economics',
        'english',
        'nepali',
        'physics',
        'chemistry',
        'biology',
    ];
    $subjects = [];
    foreach ($kv as $label => $val) {
        foreach ($knownSubjectKeys as $sk) {
            if (str_contains($label, $sk)) {
                $grade = preg_match('/^(A\+|A|B\+|B|C\+|C|D)$/i', trim($val)) ? strtoupper(trim($val)) : null;
                $subjects[] = [
                    'code' => '—',
                    'name' => ucwords($label),
                    'credit' => 4,
                    'grade' => $grade ?? '—',
                    'gpa' => gradeToGPA($grade),
                ];
                break;
            }
        }
    }
    return $subjects;
}

function normaliseSubjects(array $raw): array
{
    $out = [];
    foreach ($raw as $s) {
        $out[] = [
            'code' => $s['code'] ?? $s['subject_code'] ?? '—',
            'name' => $s['name'] ?? $s['subject_name'] ?? '—',
            'credit' => $s['credit'] ?? 4,
            'grade' => strtoupper($s['grade'] ?? $s['letter_grade'] ?? '—'),
            'gpa' => (float) ($s['gpa'] ?? $s['grade_point'] ?? 0),
        ];
    }
    return $out;
}

function gradeToGPA(?string $grade): float
{
    $map = ['A+' => 4.0, 'A' => 3.6, 'B+' => 3.2, 'B' => 2.8, 'C+' => 2.4, 'C' => 2.0, 'D+' => 1.6, 'D' => 1.2, 'NG' => 0.0];
    return $map[strtoupper($grade ?? '')] ?? 0.0;
}

function getDivision(float $gpa): string
{
    if ($gpa >= 3.6)
        return 'Distinction';
    if ($gpa >= 3.2)
        return 'First Division';
    if ($gpa >= 2.8)
        return 'Second Division';
    if ($gpa >= 2.0)
        return 'Third Division';
    return 'Not Passed';
}

function cleanText(string $text): string
{
    return trim(preg_replace('/\s+/', ' ', $text));
}

// ─── Rate limiter ─────────────────────────────────────────────
function rateLimit(): void
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $dir = sys_get_temp_dir() . '/nep_edu_rl/';
    $key = $dir . md5($ip) . '.json';
    if (!is_dir($dir))
        @mkdir($dir, 0700, true);

    $now = time();
    $data = file_exists($key) ? json_decode(file_get_contents($key), true) : ['count' => 0, 'start' => $now];
    if ($now - $data['start'] > 60) {
        $data = ['count' => 1, 'start' => $now];
    } else {
        $data['count']++;
    }

    file_put_contents($key, json_encode($data), LOCK_EX);

    if ($data['count'] > RATE_LIMIT_PER_MINUTE) {
        respond(429, false, null, 'Too many requests. Please wait a minute and try again.');
    }
}

// ─── Response & logging ───────────────────────────────────────
function respond(int $code, bool $success, $data, string $message): void
{
    http_response_code($code);
    echo json_encode(
        ['success' => $success, 'message' => $message, 'data' => $data],
        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
    );
    exit;
}

function logError(string $msg): void
{
    if (!defined('LOG_ERRORS') || !LOG_ERRORS)
        return;
    $dir = dirname(LOG_FILE);
    if (!is_dir($dir))
        @mkdir($dir, 0700, true);
    file_put_contents(LOG_FILE, '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL, FILE_APPEND | LOCK_EX);
}
