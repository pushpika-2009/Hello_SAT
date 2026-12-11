<?php
// Hello Sat - telemetry receiver (ESP32 POSTs JSON here)

date_default_timezone_set('Asia/Colombo'); // stamp packets in Sri Lanka time (UTC+05:30)

const DATA_FILE      = __DIR__ . '/telemetry_data.json';
const LOCK_FILE      = __DIR__ . '/telemetry_data.lock';
const MAX_RECORDS    = 20000;   // about 28 hours at one packet every 5 s; oldest are dropped
const MAX_BODY_BYTES = 16384;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function readRecords($path) {
    if (!file_exists($path)) return [];
    $d = json_decode((string)@file_get_contents($path), true);
    return is_array($d) ? $d : [];
}
function fail($code, $msg) {
    http_response_code($code);
    echo json_encode(['status' => 'error', 'message' => $msg]);
    exit;
}

// ---- ESP32 sends a JSON POST ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw = file_get_contents('php://input');
    if ($raw === false || strlen($raw) > MAX_BODY_BYTES) fail(413, 'Body too large');

    $data = json_decode($raw, true);
    if (!is_array($data) || !$data) fail(400, 'Invalid JSON');

    $record = [
        'received_at' => date('c'),   // e.g. 2026-12-09T14:32:08+05:30 (timezone included)
        'data'        => $data
    ];

    // Lock so two requests can never overwrite each other
    $lock = fopen(LOCK_FILE, 'c');
    if (!$lock || !flock($lock, LOCK_EX)) fail(500, 'Could not lock data file');

    $records = readRecords(DATA_FILE);
    $records[] = $record;
    if (count($records) > MAX_RECORDS) $records = array_slice($records, -MAX_RECORDS);

    // Write to a temp file, then swap it in, so the dashboard never reads a half-written file
    $tmp = DATA_FILE . '.tmp';
    $ok = file_put_contents($tmp, json_encode($records)) !== false;
    if ($ok && !@rename($tmp, DATA_FILE)) {
        $ok = file_put_contents(DATA_FILE, json_encode($records), LOCK_EX) !== false; // fallback (e.g. Windows)
        @unlink($tmp);
    }

    flock($lock, LOCK_UN);
    fclose($lock);

    if (!$ok) fail(500, 'Could not save data');
    echo json_encode(['status' => 'ok', 'saved_count' => count($records)]);
    exit;
}

// ---- Browser GET: show saved data ----
$records = readRecords(DATA_FILE);
echo json_encode(['total' => count($records), 'records' => $records], JSON_PRETTY_PRINT);
