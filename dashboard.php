<?php
session_start();

$file = __DIR__ . '/telemetry_data.json';
const LINK_TIMEOUT = 30; // seconds without a new packet before Emergency Mode starts

// ---- Login settings (change these to your own credentials) ----
const AUTH_USER = 'hellosat';
const AUTH_PASS_PLAIN = 'sat123'; // Change this immediately on your live site!
const SESSION_IDLE_TIMEOUT = 1800; // 30 minutes auto-logout on inactivity

function isLoggedIn() {
    if (empty($_SESSION['hellosat_auth']) || $_SESSION['hellosat_auth'] !== true) {
        return false;
    }
    $last = (int)($_SESSION['hellosat_last_active'] ?? 0);
    if ($last > 0 && (time() - $last) > SESSION_IDLE_TIMEOUT) {
        $_SESSION = [];
        return false;
    }
    $_SESSION['hellosat_last_active'] = time();
    return true;
}

// ---- Time settings ----
const DISPLAY_TZ = 'Asia/Colombo'; // timezone shown on the website (Sri Lanka, UTC+05:30)
const STORAGE_TZ = 'Asia/Colombo'; // timezone telemetry.php uses when it writes received_at (use 'UTC' if it stores UTC)
date_default_timezone_set(DISPLAY_TZ);

function parseTs($s) {
    $s = trim((string)$s);
    if ($s === '') return false;
    try { return (new DateTime($s, new DateTimeZone(STORAGE_TZ)))->getTimestamp(); } catch (Exception $e) { return false; }
}
function formatSriLankaTime($s, $fmt = 'Y-m-d H:i:s') {
    $t = parseTs($s);
    return $t === false ? (string)$s : date($fmt, $t);
}

function readTelemetryRecords($p) {
    if (!file_exists($p)) return [];
    for ($i = 0; $i < 3; $i++) {
        $d = json_decode((string)@file_get_contents($p), true);
        if (is_array($d)) return $d;
        usleep(40000);
    }
    return [];
}
function num($v) {
    if (!isset($v) || $v === '' || is_bool($v) || !is_numeric($v)) return null;
    $f = (float)$v;
    return is_finite($f) ? $f : null;
}
function validP($v) { $n = num($v); return ($n !== null && $n > 0) ? $n : null; }
function validH($v) { $n = num($v); return ($n !== null && $n >= 0 && $n <= 100) ? $n : null; }
function dataOf($row) { return (is_array($row) && isset($row['data']) && is_array($row['data'])) ? $row['data'] : []; }
function buildMapsUrl($lat, $lng) {
    $la = num($lat); $lo = num($lng);
    if ($la === null || $lo === null || ($la === 0.0 && $lo === 0.0) || abs($la) > 90 || abs($lo) > 180) return '#';
    return 'https://www.google.com/maps?q=' . urlencode($la . ',' . $lo);
}

function haversineKm($lat1, $lon1, $lat2, $lon2) {
    $r = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = pow(sin($dLat / 2), 2) + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * pow(sin($dLon / 2), 2);
    return 2 * $r * asin(min(1.0, sqrt(max(0.0, $a))));
}

function bearingDeg($lat1, $lon1, $lat2, $lon2) {
    $phi1 = deg2rad($lat1);
    $phi2 = deg2rad($lat2);
    $dLam = deg2rad($lon2 - $lon1);
    $y = sin($dLam) * cos($phi2);
    $x = cos($phi1) * sin($phi2) - sin($phi1) * cos($phi2) * cos($dLam);
    return fmod((rad2deg(atan2($y, $x)) + 360.0), 360.0);
}

function compassDir($deg) {
    $dirs = ['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW'];
    return $dirs[(int)round($deg / 45.0) % 8];
}

function minmaxStats(array $vals, $dec = 1) {
    $clean = array_values(array_filter($vals, function ($v) {
        return is_float($v) || is_int($v);
    }));
    if (!$clean) return ['min' => null, 'max' => null, 'label' => ''];
    $min = min($clean);
    $max = max($clean);
    return [
        'min' => $min,
        'max' => $max,
        'label' => 'Min ' . number_format($min, $dec) . ' · Max ' . number_format($max, $dec)
    ];
}

function computeWeatherEstimate($records) {
    if (!$records) return ['condition' => 'NO DATA', 'summary' => 'Weather trend cannot be calculated until telemetry arrives.', 'pressure_delta' => 'N/A', 'level' => 'neutral'];
    $P = $H = $T = $A = [];
    foreach ($records as $row) {
        $d = dataOf($row);
        if (($v = validP($d['pressure_hpa'] ?? null)) !== null) $P[] = $v;
        if (($v = validH($d['humidity_pct'] ?? null)) !== null) $H[] = $v;
        $t = num($d['temperature_c'] ?? null); if ($t !== null && $t > -100) $T[] = $t;
        if (($v = num($d['altitude_m'] ?? null)) !== null) $A[] = $v;
    }
    $lp = $P ? end($P) : null;
    $pp = count($P) >= 6 ? $P[count($P) - 6] : (count($P) >= 2 ? $P[0] : null);
    $dp = ($lp !== null && $pp !== null) ? ($lp - $pp) : 0.0;
    $lh = $H ? end($H) : null;
    $lt = $T ? end($T) : null;
    $ad = count($A) >= 6 ? (end($A) - $A[count($A) - 6]) : 0.0;
    $lbl = ($lp !== null && $pp !== null) ? (($dp >= 0 ? '+' : '') . number_format($dp, 2) . ' hPa') : 'N/A';

    if (abs($ad) > 25.0) return ['condition' => 'ALTITUDE SHIFT', 'summary' => 'The balloon altitude is changing (' . ($ad >= 0 ? '+' : '') . number_format($ad, 1) . ' m), so the pressure change mostly reflects height.', 'pressure_delta' => $lbl, 'level' => 'info'];
    if ($lp !== null && $dp <= -1.5 && $lh !== null && $lh >= 75.0) return ['condition' => 'RAIN / STORM RISK', 'summary' => 'Pressure is falling (' . $lbl . ') while humidity is high (' . number_format($lh, 1) . '%), which hints at rain or storms.', 'pressure_delta' => $lbl, 'level' => 'alert'];
    if ($lp !== null && $dp <= -0.8) return ['condition' => 'PRESSURE FALLING', 'summary' => 'Atmospheric pressure is dropping (' . $lbl . '). Expect more cloud or a change in weather.', 'pressure_delta' => $lbl, 'level' => 'alert'];
    if ($lp !== null && $dp >= 0.8 && ($lh === null || $lh < 70.0)) return ['condition' => 'CLEAR / FAIR', 'summary' => 'Pressure is rising (' . $lbl . ') and steady, which points to clear weather.', 'pressure_delta' => $lbl, 'level' => 'info'];

    $parts = [];
    if ($lt !== null) $parts[] = 'Temp ' . number_format($lt, 1) . '°C';
    if ($lh !== null) $parts[] = 'Hum ' . number_format($lh, 1) . '%';
    return ['condition' => 'STEADY TREND', 'summary' => 'Sensor readings are relatively stable' . ($parts ? ' (' . implode(' • ', $parts) . ').' : '.'), 'pressure_delta' => $lbl, 'level' => 'info'];
}

function verticalSpeed($records) {
    $pts = [];
    foreach (array_slice($records, -12) as $r) {
        $a = num(dataOf($r)['altitude_m'] ?? null);
        $t = parseTs($r['received_at'] ?? '');
        if ($a !== null && $t !== false) $pts[] = [$a, $t];
    }
    if (count($pts) < 2) return null;
    $lastIdx = count($pts) - 1;
    $a1 = $pts[$lastIdx][0];
    $t1 = $pts[$lastIdx][1];
    for ($i = $lastIdx - 1; $i >= 0; $i--) {
        $dt = $t1 - $pts[$i][1];
        if ($dt >= 3) return ($a1 - $pts[$i][0]) / $dt;
    }
    return null;
}

function extractTrackPoints($records) {
    $track = [];
    foreach ($records as $it) {
        $d = dataOf($it);
        $la = num($d['latitude'] ?? null) ?? 0.0;
        $lo = num($d['longitude'] ?? null) ?? 0.0;
        $al = num($d['altitude_m'] ?? null);
        if (!($la === 0.0 && $lo === 0.0) && abs($la) <= 90 && abs($lo) <= 180) {
            $ts = parseTs($it['received_at'] ?? '');
            $track[] = [
                'lat' => $la,
                'lng' => $lo,
                'alt' => $al ?? 0.0,
                'time' => formatSriLankaTime($it['received_at'] ?? ''),
                'iso_time' => date('c', $ts !== false ? $ts : time())
            ];
        }
    }
    return $track;
}

function buildDashboardPayload($records, $fallbackTs) {
    $records = array_values(array_filter($records, function ($r) {
        return is_array($r);
    }));
    $latest = $records ? $records[count($records) - 1] : null;
    $ld = dataOf($latest);
    $slice = array_slice($records, -40);
    $labels = $temps = $alts = $press = $hum = [];
    foreach ($slice as $it) {
        $d = dataOf($it);
        $ts = (string)($it['received_at'] ?? '');
        $labels[] = formatSriLankaTime($ts, 'H:i:s');
        $temps[] = num($d['temperature_c'] ?? null);
        $alts[] = num($d['altitude_m'] ?? null);
        $press[] = validP($d['pressure_hpa'] ?? null);
        $hum[] = validH($d['humidity_pct'] ?? null);
    }

    $allP = $allT = $allH = $allA = [];
    $maxAlt = null; $gpsLockCount = 0;
    foreach ($records as $it) {
        $d = dataOf($it);
        if (!empty($d['gps_fix'])) $gpsLockCount++;
        if (($v = validP($d['pressure_hpa'] ?? null)) !== null) $allP[] = $v;
        if (($v = validH($d['humidity_pct'] ?? null)) !== null) $allH[] = $v;
        $tVal = num($d['temperature_c'] ?? null);
        if ($tVal !== null && $tVal > -100) $allT[] = $tVal;
        $al = num($d['altitude_m'] ?? null);
        if ($al !== null) {
            $allA[] = $al;
            if ($maxAlt === null || $al > $maxAlt) $maxAlt = $al;
        }
    }

    $track = extractTrackPoints($records);
    $rangeKm = null;
    $rangeBearing = null;
    if (count($track) >= 2) {
        $first = $track[0];
        $lastPt = $track[count($track) - 1];
        $rangeKm = haversineKm($first['lat'], $first['lng'], $lastPt['lat'], $lastPt['lng']);
        $deg = bearingDeg($first['lat'], $first['lng'], $lastPt['lat'], $lastPt['lng']);
        $rangeBearing = round($deg) . '° ' . compassDir($deg);
    }

    $lat = $ld['latitude'] ?? '0.000000'; $lng = $ld['longitude'] ?? '0.000000';
    $p = validP($ld['pressure_hpa'] ?? null);
    $recent = [];
    foreach (array_slice(array_reverse($records), 0, 30) as $row) {
        $d = dataOf($row);
        $rp = validP($d['pressure_hpa'] ?? null);
        $recent[] = [
            'received_at' => formatSriLankaTime($row['received_at'] ?? ''), 'gps_fix' => !empty($d['gps_fix']),
            'lat' => $d['latitude'] ?? '', 'lng' => $d['longitude'] ?? '',
            'map_url' => buildMapsUrl($d['latitude'] ?? '', $d['longitude'] ?? ''),
            'altitude_m' => $d['altitude_m'] ?? '', 'pressure_hpa' => $rp !== null ? number_format($rp, 2) : '-',
            'temperature_c' => $d['temperature_c'] ?? '', 'humidity_pct' => $d['humidity_pct'] ?? '',
            'buzzer_alert' => !empty($d['buzzer_alert'])
        ];
    }
    $ts = $latest ? parseTs($latest['received_at'] ?? '') : false;
    if ($latest && $ts === false) $ts = $fallbackTs;
    $t = num($ld['temperature_c'] ?? null); $h = num($ld['humidity_pct'] ?? null); $a = num($ld['altitude_m'] ?? null);
    return [
        'has_data' => !empty($latest), 'total_packets' => count($records), 'gps_lock_count' => $gpsLockCount,
        'chart_count' => count($slice),
        'last_update' => formatSriLankaTime($latest['received_at'] ?? ''), 'tz' => DISPLAY_TZ,
        'age' => ($ts !== false && $ts !== null) ? max(0, time() - (int)$ts) : 0,
        'link_timeout' => LINK_TIMEOUT,
        'gps_fix' => !empty($ld['gps_fix']),
        'lat' => $lat, 'lng' => $lng, 'map_url' => buildMapsUrl($lat, $lng),
        'range_km' => $rangeKm !== null ? number_format($rangeKm, 2) : null,
        'range_bearing' => $rangeBearing,
        'altitude_raw' => $a, 'altitude' => $a !== null ? number_format($a, 2) : '0.00',
        'vspeed' => verticalSpeed($records), 'max_alt' => $maxAlt,
        'pressure' => $p !== null ? number_format($p, 2) : 'N/A',
        'temperature' => $t !== null ? number_format($t, 1) : '—',
        'humidity' => $h !== null ? number_format($h, 1) : '—',
        'minmax' => [
            'pressure' => minmaxStats($allP, 2)['label'],
            'temperature' => minmaxStats($allT, 1)['label'],
            'humidity' => minmaxStats($allH, 1)['label'],
            'altitude' => minmaxStats($allA, 1)['label'],
        ],
        'buzzer_alert' => !empty($ld['buzzer_alert']),
        'weather' => computeWeatherEstimate($records),
        'labels' => $labels, 'temps' => $temps, 'alts' => $alts, 'pressures' => $press, 'humidity_series' => $hum,
        'track_points' => $track, 'recent' => $recent
    ];
}
function payloadJson($file) {
    return json_encode(buildDashboardPayload(readTelemetryRecords($file), @filemtime($file) ?: time()),
        JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
}

$action = $_GET['action'] ?? '';
$self = rawurlencode(basename($_SERVER['PHP_SELF']));
$loginError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'login') {
    $u = trim((string)($_POST['username'] ?? ''));
    $p = (string)($_POST['password'] ?? '');
    if (hash_equals(AUTH_USER, $u) && hash_equals(AUTH_PASS_PLAIN, $p)) {
        session_regenerate_id(true);
        $_SESSION['hellosat_auth'] = true;
        $_SESSION['hellosat_user'] = $u;
        $_SESSION['hellosat_last_active'] = time();
        header('Location: ' . $self . '?auth=1');
        exit;
    }
    $loginError = 'Invalid username or password.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    header('Location: ' . $self . '?logged_out=1');
    exit;
}

if ($action === 'live_json') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo payloadJson($file);
    exit;
}

if ($action === 'export_csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="hello_sat_telemetry_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['received_at','sat_id','gps_fix','latitude','longitude','altitude_m','bmp_alt_m','temperature_c','bmp_temp_c','humidity_pct','pressure_hpa','buzzer_alert']);
    foreach (readTelemetryRecords($file) as $row) {
        $d = dataOf($row);
        fputcsv($out, [formatSriLankaTime($row['received_at'] ?? ''), $d['sat_id'] ?? 'Hello Sat', !empty($d['gps_fix']) ? 'true' : 'false',
            $d['latitude'] ?? '', $d['longitude'] ?? '', $d['altitude_m'] ?? '', $d['bmp_alt_m'] ?? '', $d['temperature_c'] ?? '',
            $d['bmp_temp_c'] ?? '', $d['humidity_pct'] ?? '', $d['pressure_hpa'] ?? '', !empty($d['buzzer_alert']) ? 'true' : 'false']);
    }
    fclose($out);
    exit;
}

if ($action === 'export_gpx') {
    $pts = extractTrackPoints(readTelemetryRecords($file));
    header('Content-Type: application/gpx+xml; charset=utf-8');
    header('Content-Disposition: attachment; filename="hello_sat_track_' . date('Ymd_His') . '.gpx"');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<gpx version="1.1" creator="Hello Sat Telemetry">' . "\n";
    echo "<trk><name>Hello Sat Flight Path</name><trkseg>\n";
    foreach ($pts as $pt) {
        $lat = htmlspecialchars((string)$pt['lat'], ENT_XML1);
        $lon = htmlspecialchars((string)$pt['lng'], ENT_XML1);
        $ele = htmlspecialchars(number_format((float)$pt['alt'], 2, '.', ''), ENT_XML1);
        $time = htmlspecialchars((string)$pt['iso_time'], ENT_XML1);
        echo "  <trkpt lat=\"{$lat}\" lon=\"{$lon}\"><ele>{$ele}</ele><time>{$time}</time></trkpt>\n";
    }
    echo "</trkseg></trk></gpx>\n";
    exit;
}

if ($action === 'export_kml') {
    $pts = extractTrackPoints(readTelemetryRecords($file));
    header('Content-Type: application/vnd.google-earth.kml+xml; charset=utf-8');
    header('Content-Disposition: attachment; filename="hello_sat_track_' . date('Ymd_His') . '.kml"');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<kml xmlns="http://www.opengis.net/kml/2.2">' . "\n<Document>\n";
    echo "  <name>Hello Sat Flight Path</name>\n";
    echo "  <Style id=\"flightLine\"><LineStyle><color>ffffc07f</color><width>3</width></LineStyle><PolyStyle><color>33ffc07f</color></PolyStyle></Style>\n";

    if ($pts) {
        $first = $pts[0];
        $last = $pts[count($pts) - 1];
        echo "  <Placemark><name>Launch / First Fix</name><description>" . htmlspecialchars($first['time'], ENT_XML1) . "</description><Point><altitudeMode>absolute</altitudeMode><coordinates>{$first['lng']},{$first['lat']},{$first['alt']}</coordinates></Point></Placemark>\n";
        echo "  <Placemark><name>Latest Position</name><description>" . htmlspecialchars($last['time'], ENT_XML1) . "</description><Point><altitudeMode>absolute</altitudeMode><coordinates>{$last['lng']},{$last['lat']},{$last['alt']}</coordinates></Point></Placemark>\n";

        echo "  <Placemark>\n    <name>Flight Track (3D)</name>\n    <styleUrl>#flightLine</styleUrl>\n    <LineString>\n      <extrude>1</extrude>\n      <tessellate>1</tessellate>\n      <altitudeMode>absolute</altitudeMode>\n      <coordinates>\n";
        foreach ($pts as $pt) {
            echo "        {$pt['lng']},{$pt['lat']},{$pt['alt']}\n";
        }
        echo "      </coordinates>\n    </LineString>\n  </Placemark>\n";
    }
    echo "</Document>\n</kml>\n";
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'clear_data') {
    if (!isLoggedIn()) {
        header('Location: ' . $self . '?auth_required=1');
        exit;
    }
    file_put_contents($file, json_encode([], JSON_PRETTY_PRINT), LOCK_EX);
    header('Location: ' . $self . '?cleared=1');
    exit;
}

$notice = '';
if (($_GET['cleared'] ?? '') === '1') $notice = 'All telemetry data has been deleted.';
elseif (($_GET['auth'] ?? '') === '1') $notice = 'Signed in as ' . (string)($_SESSION['hellosat_user'] ?? AUTH_USER) . '.';
elseif (($_GET['logged_out'] ?? '') === '1') $notice = 'Signed out / session expired.';
elseif (($_GET['auth_required'] ?? '') === '1') $notice = 'Please sign in to clear telemetry data.';
$authed = isLoggedIn();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Hello Sat</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Barlow:wght@300;400;500;600&display=swap" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1"></script>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="https://unpkg.com/lucide@latest"></script>
<style>
:root{--ink:#fff;--mute:rgba(255,255,255,.58);--line:rgba(255,255,255,.18);--alert:#ff4d3d;--ok:#3dff9a;--glow:#7fc0ff;--glow2:#2a6fb8}
body.lost{--glow:#ff6b5a;--glow2:#a3261a;--line:rgba(255,120,100,.28)}
*{box-sizing:border-box}
html{scroll-behavior:smooth;background:#000}
body{margin:0;background:#000;color:var(--ink);font:300 16px/1.6 Barlow,sans-serif}
a{color:inherit}
.caps{text-transform:uppercase;letter-spacing:.2em;font-weight:500;font-size:12px}
.num{font-variant-numeric:tabular-nums}
.mute{color:var(--mute)}
[hidden]{display:none!important}
.ico{width:15px;height:15px;stroke-width:1.7;vertical-align:-2px;display:inline-block}
.sh h2 .ico{width:28px;height:28px;vertical-align:-4px;margin-right:10px;opacity:.72}

/* Subtle scroll reveal */
.reveal{opacity:0;transform:translateY(22px);transition:opacity .7s cubic-bezier(.22,1,.36,1),transform .7s cubic-bezier(.22,1,.36,1)}
.reveal.in{opacity:1;transform:none}

/* New packet highlight pulse */
@keyframes rxFlash{0%{color:var(--ok);text-shadow:0 0 12px rgba(61,255,154,.45)}100%{color:var(--mute);text-shadow:none}}
.rx-flash{animation:rxFlash 1.2s ease-out}

nav{position:fixed;inset:0 0 auto 0;z-index:50;display:flex;justify-content:space-between;align-items:center;padding:22px 4vw;transition:background .3s}
nav.solid{background:rgba(0,0,0,.82);backdrop-filter:blur(10px)}
.brand{font-weight:600;letter-spacing:.42em;font-size:17px;text-decoration:none;text-transform:uppercase;display:inline-flex;align-items:center;gap:10px}
body.lost .brand{color:var(--alert)}
.links{display:flex;gap:22px;align-items:center}
.links a,.links button.nav-btn{text-decoration:none;opacity:.85;background:none;border:0;color:inherit;padding:0;cursor:pointer;font:inherit;display:inline-flex;align-items:center;gap:6px}
.links a:hover,.links button.nav-btn:hover{opacity:1;text-decoration:underline;text-underline-offset:8px}
@media(max-width:920px){.links a:not(.keep),#clock{display:none}}

.btn{display:inline-flex;align-items:center;gap:8px;border:1px solid #fff;background:rgba(255,255,255,.04);color:#fff;padding:15px 34px;font:500 12px Barlow,sans-serif;letter-spacing:.2em;text-transform:uppercase;text-decoration:none;cursor:pointer;transition:background .25s,color .25s,transform .2s}
.btn:hover{background:#fff;color:#000}
.btn:active{transform:translateY(1px)}
.btn:focus-visible,.tab:focus-visible{outline:2px solid #fff;outline-offset:3px}
.btn.sm{padding:10px 20px}
.btn.danger{border-color:var(--alert);color:var(--alert)}
.btn.danger:hover{background:var(--alert);color:#000}

.hero{position:relative;min-height:100vh;display:flex;flex-direction:column;justify-content:flex-end;padding:0 4vw 9vh;overflow:hidden;background:#000}
.stars{position:absolute;inset:0;pointer-events:none;z-index:0;
  background:
   radial-gradient(1.2px 1.2px at 12% 22%,#fff,transparent),radial-gradient(1px 1px at 28% 61%,#fff,transparent),
   radial-gradient(1.4px 1.4px at 47% 14%,#fff,transparent),radial-gradient(1px 1px at 63% 38%,#fff,transparent),
   radial-gradient(1.2px 1.2px at 78% 18%,#fff,transparent),radial-gradient(1px 1px at 91% 52%,#fff,transparent),
   radial-gradient(1px 1px at 8% 74%,#fff,transparent),radial-gradient(1.3px 1.3px at 55% 70%,#fff,transparent),
   radial-gradient(1px 1px at 84% 80%,#fff,transparent),radial-gradient(1px 1px at 36% 36%,#fff,transparent);
  animation:starTwinkle 7s ease-in-out infinite}
@keyframes starTwinkle{0%,100%{opacity:.42}50%{opacity:1}}
.hero::before{content:"";position:absolute;left:-30%;right:-30%;bottom:-62vw;height:78vw;border-radius:50%;z-index:0;pointer-events:none;
  background:radial-gradient(closest-side,#02050a 92.2%,#091a30 95.8%,color-mix(in srgb,var(--glow) 42%,transparent) 98.4%,var(--glow2) 99.3%,var(--glow) 100%);
  box-shadow:0 -4px 75px 10px color-mix(in srgb,var(--glow) 44%,transparent);transition:box-shadow 1s}
.hero::after{content:"";position:absolute;inset:0;pointer-events:none;opacity:0;z-index:3}
.hero.lost::after{opacity:1;box-shadow:inset 0 0 160px 20px rgba(255,60,40,.55);animation:vig 1.6s ease-in-out infinite}
@keyframes vig{50%{box-shadow:inset 0 0 90px 5px rgba(255,60,40,.25)}}
.pane{position:relative;z-index:2}
.orbit{position:absolute;inset:0;width:100%;height:100%;z-index:1;pointer-events:none}
.orbit .path{fill:none;stroke:rgba(255,255,255,.14);stroke-dasharray:3 9}
.orbit .ring{fill:none;stroke:#7fc0ff;stroke-width:1.5}
.orbit .body{fill:#dfe4ec;stroke:#8c97a8}
.orbit .panel{fill:#17457f;stroke:#fff;stroke-width:.8}
.orbit .grid{stroke:rgba(255,255,255,.55);stroke-width:.6}
.orbit .dish{fill:none;stroke:#dfe4ec;stroke-width:1.4}
.orbit .seam{stroke:#8c97a8;stroke-width:.8}
.orbit .tip{fill:#dfe4ec}
.orbit .x{display:none;stroke:var(--alert);stroke-width:3;fill:none}
.hero.lost .ring,.hero.lost .path{display:none}
.hero.lost .x{display:block;animation:blink .8s steps(2) infinite}
.hero.lost .tilt{animation:tumble 3.2s linear infinite;transform-box:fill-box;transform-origin:center}
@keyframes tumble{to{transform:rotate(360deg)}}
@keyframes blink{50%{opacity:0}}

.hero h1{margin:0;font-weight:300;font-size:clamp(46px,9vw,132px);letter-spacing:.14em;line-height:1;text-transform:uppercase}
.hero .lead{max-width:56ch;color:var(--mute);margin:18px 0 34px}
.live{display:flex;align-items:center;gap:10px;margin-bottom:18px;flex-wrap:wrap}
.live-badge{display:inline-flex;align-items:center;gap:10px}
.live-badge.is-live{color:var(--ok);animation:livePulse 2.2s ease-in-out infinite}
.dot{width:8px;height:8px;border-radius:50%;background:#777;transition:background .25s}
.live-badge.is-live .dot{background:var(--ok);box-shadow:0 0 12px rgba(61,255,154,.75);animation:ping 1.8s infinite}
@keyframes livePulse{0%,100%{text-shadow:0 0 6px rgba(61,255,154,.2)}50%{text-shadow:0 0 14px rgba(61,255,154,.65)}}
@keyframes ping{0%{box-shadow:0 0 0 0 rgba(61,255,154,.7)}70%,100%{box-shadow:0 0 0 11px rgba(61,255,154,0)}}
.age-pill{border:1px solid var(--line);padding:3px 10px;font-size:11px;color:var(--mute)}
.hero-alt{position:absolute;right:0;bottom:0;text-align:right}
.hero-alt b{display:block;font-weight:200;font-size:clamp(44px,7vw,96px);line-height:1}
.hero-alt b small{font-size:.3em;margin-left:6px;color:var(--mute)}
.vtrend{display:inline-flex;align-items:center;gap:6px;margin-top:8px;padding:4px 10px;border:1px solid var(--line);font-size:11px;color:var(--mute)}
.vtrend.up{border-color:rgba(61,255,154,.45);color:var(--ok)}
.vtrend.down{border-color:rgba(127,192,255,.45);color:var(--glow)}
#heroNormal{position:relative}
@media(max-width:760px){.hero-alt{position:static;text-align:left;margin-top:26px}}

.alertc{color:var(--alert)}
#heroLost h1{color:var(--alert);animation:blinkSoft 1.2s ease-in-out infinite}
@keyframes blinkSoft{50%{opacity:.55}}
.tplus{font-weight:200;font-size:clamp(28px,4vw,52px);letter-spacing:.08em;margin:8px 0 6px}
.lgrid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));border-top:1px solid var(--line);border-left:1px solid var(--line);margin:26px 0;max-width:1100px;background:rgba(0,0,0,.45);backdrop-filter:blur(4px)}
.lgrid div{padding:14px 16px;border-right:1px solid var(--line);border-bottom:1px solid var(--line)}
.lgrid span{display:block;color:var(--mute)}
.lgrid b{display:block;font-weight:300;font-size:22px;margin-top:2px;word-break:break-word}
.row{display:flex;gap:12px;flex-wrap:wrap}
#strip{position:fixed;left:0;right:0;bottom:0;z-index:70;background:var(--alert);color:#000;text-align:center;padding:11px 16px;text-decoration:none;animation:stripPulse 1s steps(2) infinite}
@keyframes stripPulse{50%{background:#b9281b;color:#fff}}
#toast{position:fixed;top:84px;left:50%;transform:translateX(-50%);z-index:80;background:#000;border:1px solid var(--ok);color:var(--ok);padding:12px 22px}
.notice{position:fixed;top:78px;left:50%;transform:translateX(-50%);z-index:60;background:#000;border:1px solid #fff;padding:12px 22px;font-size:14px}

section.page{position:relative;padding:12vh 4vw;border-top:1px solid var(--line)}
section.page > *{position:relative;z-index:1}

/* Section background images with dark overlay (replace filenames as needed) */
#telemetry{
  background:
    linear-gradient(180deg,rgba(0,0,0,.95) 0%,rgba(2,6,14,.80) 50%,rgba(0,0,0,.65) 100%),
    url('images/9.jpg') center/cover no-repeat;
}
#graphs{
  background:
    linear-gradient(180deg,rgba(0,0,0,.75) 0%,rgba(4,9,18,.82) 50%,rgba(0,0,0,.75) 100%),
    url('images/5.jpg') center/cover no-repeat;
}
#map-sec{
  background:
    linear-gradient(180deg,rgba(0,0,0,.75) 0%,rgba(2,7,14,.82) 50%,rgba(0,0,0,.75) 100%),
    url('images/7.jpg') center/cover no-repeat;
}
#log{
  background:
    linear-gradient(180deg,rgba(0,0,0,.75) 0%,rgba(3,6,12,.84) 50%,rgba(0,0,0,.93) 100%),
    url() center/cover no-repeat;
}

.sh{display:flex;justify-content:space-between;align-items:flex-end;gap:20px;flex-wrap:wrap;margin-bottom:46px}
.sh h2{margin:0;font-weight:300;font-size:clamp(30px,4.4vw,58px);letter-spacing:.12em;text-transform:uppercase;line-height:1.1}
.sh .caps{color:var(--mute)}

/* Mission summary strip */
.mstrip{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));border-top:1px solid var(--line);border-left:1px solid var(--line);margin-bottom:46px;background:rgba(0,0,0,.48);backdrop-filter:blur(4px)}
.mstrip div{padding:16px 20px;border-right:1px solid var(--line);border-bottom:1px solid var(--line)}
.mstrip span{display:block;color:var(--mute);margin-bottom:4px}
.mstrip b{font-weight:400;font-size:18px;letter-spacing:.04em}

.wx{border-left:1px solid #fff;padding:4px 0 4px 26px;max-width:760px}
.wx.alert{border-color:var(--alert)}
.wx h3{margin:6px 0 8px;font-weight:300;font-size:clamp(26px,3.4vw,42px);letter-spacing:.1em;text-transform:uppercase}
.wx.alert h3{color:var(--alert)}
.wx p{margin:0;color:var(--mute)}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));border-top:1px solid var(--line);border-left:1px solid var(--line);margin-top:54px;background:rgba(0,0,0,.48);backdrop-filter:blur(4px)}
.cell{padding:34px 26px 38px;border-right:1px solid var(--line);border-bottom:1px solid var(--line);transition:background .25s}
.cell:hover{background:rgba(255,255,255,.045)}
.cell-top{display:flex;align-items:center;justify-content:space-between;gap:8px;color:var(--mute)}
.cell strong{display:block;font-weight:200;font-size:clamp(38px,4.4vw,60px);line-height:1.1;margin:14px 0 6px}
.cell strong small{font-size:.32em;color:var(--mute);margin-left:6px;letter-spacing:.1em}
.cell em{font-style:normal;color:var(--mute);font-size:14px;display:block}
.cell .minmax{margin-top:8px;font-size:11px;color:rgba(255,255,255,.45)}
.cell.alert{background:rgba(255,77,61,.12)}
.cell.alert strong{color:var(--alert)}
.tabs{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:26px}
.tab{background:rgba(0,0,0,.45);border:1px solid var(--line);color:var(--mute);padding:10px 22px;font:500 12px Barlow,sans-serif;letter-spacing:.2em;text-transform:uppercase;cursor:pointer;display:inline-flex;align-items:center;gap:7px;transition:color .2s,border-color .2s,background .2s}
.tab:hover{color:#fff;border-color:#fff}
.tab[aria-selected=true]{background:#fff;color:#000;border-color:#fff}
.chart{position:relative;height:min(58vh,460px);background:rgba(0,0,0,.35);padding:12px;border:1px solid var(--line)}
#map{height:min(66vh,560px);background:#05080d;z-index:1;border:1px solid var(--line)}
.leaflet-tile-pane{filter:invert(1) hue-rotate(200deg) brightness(.85) contrast(.9) saturate(.5)}
.leaflet-popup-content-wrapper,.leaflet-popup-tip{background:#000;color:#fff;border-radius:0;border:1px solid var(--line)}
.coords{margin-top:18px;color:var(--mute);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px}
.map-actions{display:flex;gap:10px;flex-wrap:wrap}
.tw{overflow-x:auto;background:rgba(0,0,0,.48);backdrop-filter:blur(4px);border:1px solid var(--line)}
table{width:100%;border-collapse:collapse;font-size:14px}
th,td{text-align:left;padding:15px 16px;border-bottom:1px solid var(--line);white-space:nowrap}
th{font-weight:500;font-size:11px;letter-spacing:.18em;text-transform:uppercase;color:var(--mute)}
td a{text-decoration:none;border-bottom:1px dotted var(--mute)}
.bad{color:var(--alert);font-weight:500}
footer{
  position:relative;
  border-top:1px solid var(--line);
  padding:50px 4vw 80px;
  display:flex;
  justify-content:space-between;
  align-items:center;
  flex-wrap:wrap;
  gap:20px;
  color:var(--mute);
  background:
    linear-gradient(180deg,rgba(0,0,0,.88) 0%,rgba(0,0,0,.95) 100%),
    url('footer-bg.jpg') center/cover no-repeat;
}
footer > *{position:relative;z-index:1}
.foot-actions{display:flex;gap:12px;align-items:center;flex-wrap:wrap}

/* Login modal */
.modal-backdrop{position:fixed;inset:0;z-index:100;background:rgba(0,0,0,.78);backdrop-filter:blur(6px);display:flex;align-items:center;justify-content:center;padding:20px}
.modal-box{width:min(420px,100%);background:#05070a;border:1px solid var(--line);padding:32px;position:relative}
.modal-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:22px}
.modal-head h3{margin:0;font-weight:400;font-size:20px;letter-spacing:.18em;text-transform:uppercase;display:inline-flex;align-items:center;gap:8px}
.close-btn{background:none;border:0;color:var(--mute);cursor:pointer;padding:4px}
.close-btn:hover{color:#fff}
.field{margin-bottom:18px}
.field label{display:block;margin-bottom:8px;color:var(--mute)}
.field input{width:100%;background:#000;border:1px solid var(--line);color:#fff;padding:12px 14px;font:400 15px Barlow,sans-serif}
.field input:focus{outline:none;border-color:#fff}
.err-text{color:var(--alert);font-size:13px;margin-bottom:14px}

@media(prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important;scroll-behavior:auto!important}.reveal{opacity:1;transform:none}}
</style>
</head>
<body>
<nav id="nav">
  <a class="brand" href="#top"><i data-lucide="satellite" class="ico"></i><span>Hello Sat</span></a>
  <div class="links caps">
    <a href="#telemetry"><i data-lucide="activity" class="ico"></i><span>Telemetry</span></a>
    <a href="#graphs"><i data-lucide="line-chart" class="ico"></i><span>Graphs</span></a>
    <a href="#map-sec"><i data-lucide="map-pin" class="ico"></i><span>Flight path</span></a>
    <a href="#log"><i data-lucide="list" class="ico"></i><span>Log</span></a>
    <span class="mute" id="clock"></span>
    <a class="keep" href="?action=export_csv"><i data-lucide="download" class="ico"></i><span>CSV</span></a>
    <a class="keep" href="?action=export_gpx"><i data-lucide="route" class="ico"></i><span>GPX</span></a>
    <a class="keep" href="?action=export_kml"><i data-lucide="globe" class="ico"></i><span>KML</span></a>
    <?php if ($authed): ?>
      <form method="post" action="?action=logout" style="margin:0;display:inline">
        <button class="nav-btn keep" type="submit"><i data-lucide="log-out" class="ico"></i><span>Logout</span></button>
      </form>
    <?php else: ?>
      <button class="nav-btn keep" id="openLoginBtn" type="button"><i data-lucide="lock" class="ico"></i><span>Login</span></button>
    <?php endif; ?>
  </div>
</nav>
<?php if ($notice): ?><div class="notice" id="notice"><?php echo htmlspecialchars($notice); ?></div><?php endif; ?>
<div id="toast" class="caps" hidden>Link restored · telemetry is flowing again</div>
<a id="strip" class="caps" href="#top" hidden></a>

<div class="modal-backdrop" id="loginModal" <?php echo $loginError ? '' : 'hidden'; ?>>
  <div class="modal-box" role="dialog" aria-modal="true" aria-labelledby="loginTitle">
    <div class="modal-head">
      <h3 id="loginTitle"><i data-lucide="shield-check" class="ico"></i>Operator Login</h3>
      <button class="close-btn" id="closeLoginBtn" type="button" aria-label="Close"><i data-lucide="x" class="ico"></i></button>
    </div>
    <?php if ($loginError): ?><div class="err-text"><?php echo htmlspecialchars($loginError); ?></div><?php endif; ?>
    <form method="post" action="?action=login">
      <div class="field">
        <label class="caps" for="loginUser">Username</label>
        <input id="loginUser" name="username" type="text" required autocomplete="username" value="<?php echo htmlspecialchars($_POST['username'] ?? ''); ?>">
      </div>
      <div class="field">
        <label class="caps" for="loginPass">Password</label>
        <input id="loginPass" name="password" type="password" required autocomplete="current-password">
      </div>
      <button class="btn" type="submit" style="width:100%;justify-content:center"><i data-lucide="log-in" class="ico"></i>Sign in</button>
    </form>
  </div>
</div>

<header class="hero" id="top">
  <div class="stars" aria-hidden="true"></div>
  <svg class="orbit" id="orbit" viewBox="0 0 1600 900" preserveAspectRatio="xMidYMid slice" aria-hidden="true">
    <path id="orb" class="path" d="M-120 560 C 300 120, 1100 60, 1720 380"/>
    <g>
      <animateMotion dur="46s" repeatCount="indefinite"><mpath href="#orb"/></animateMotion>
      <circle class="ring" r="12"><animate attributeName="r" values="12;90" dur="2.6s" repeatCount="indefinite"/><animate attributeName="opacity" values=".8;0" dur="2.6s" repeatCount="indefinite"/></circle>
      <circle class="ring" r="12"><animate attributeName="r" values="12;90" dur="2.6s" begin="1.3s" repeatCount="indefinite"/><animate attributeName="opacity" values=".8;0" dur="2.6s" begin="1.3s" repeatCount="indefinite"/></circle>
      <g transform="scale(1.6)"><g class="tilt">
        <path class="dish" d="M-26 -9L-40 -21M26 9L40 21"/><circle class="tip" cx="-40" cy="-21" r="1.6"/><circle class="tip" cx="40" cy="21" r="1.6"/>
        <rect class="body" x="-26" y="-9" width="52" height="18" rx="1.5"/>
        <path class="seam" d="M-8.7 -9V9M8.7 -9V9"/>
        <rect class="panel" x="-24" y="-6.5" width="13.5" height="13"/><rect class="panel" x="-6.7" y="-6.5" width="13.4" height="13"/><rect class="panel" x="10.5" y="-6.5" width="13.5" height="13"/>
        <path class="grid" d="M-17.2 -6.5V6.5M0 -6.5V6.5M17.2 -6.5V6.5"/>
      </g></g>
      <path class="x" d="M-22 -22L22 22M22 -22L-22 22"/>
    </g>
  </svg>

  <div class="pane" id="heroNormal">
    <div class="live caps">
      <span class="live-badge" id="live"><span class="dot"></span><span id="liveText">Standby</span></span>
      <span class="age-pill num" id="agePill" hidden>Last packet 0s ago</span>
    </div>
    <h1>Hello Sat</h1>
    <p class="lead">ESP32 balloon telemetry. GPS, pressure, temperature and humidity are streamed over Wi-Fi and plotted live. Developed by Hello World.</p>
    <a class="btn" href="#telemetry"><i data-lucide="arrow-down-right" class="ico"></i>View telemetry</a>
    <div class="hero-alt">
      <span class="caps mute">Altitude</span>
      <b class="num"><span id="altBig">0</span><small>m</small></b>
      <div class="vtrend caps" id="vtrend"><i data-lucide="minus" class="ico"></i><span id="vtrendText">Hovering / Ground</span></div>
    </div>
  </div>

  <div class="pane" id="heroLost" hidden>
    <div class="live caps alertc"><span class="dot" style="background:var(--alert)"></span><span id="lostTag">Emergency mode</span></div>
    <h1>Signal lost</h1>
    <div class="tplus num">No contact for <span id="tplus">00:00</span></div>
    <p class="lead" id="lostMsg" style="margin-bottom:0"></p>
    <div class="lgrid caps" id="lgrid"></div>
    <div class="row">
      <a class="btn danger" id="lostMap" href="#" target="_blank" rel="noopener"><i data-lucide="navigation" class="ico"></i>Open last position</a>
      <button class="btn" id="copyBtn" type="button"><i data-lucide="copy" class="ico"></i><span>Copy coordinates</span></button>
      <button class="btn" id="alarmBtn" type="button"><i data-lucide="volume-2" class="ico"></i><span id="alarmLabel">Sound alarm: off</span></button>
    </div>
  </div>
</header>

<section class="page reveal" id="telemetry">
  <div class="sh"><h2><i data-lucide="radio" class="ico"></i>Telemetry</h2><span class="caps" id="sub">Waiting for data</span></div>

  <div class="mstrip caps" id="mstrip">
    <div><span>Peak altitude</span><b class="num" id="mPeak">—</b></div>
    <div><span>From launch</span><b class="num" id="mRange">—</b></div>
    <div><span>GPS lock rate</span><b class="num" id="mGpsRate">—</b></div>
    <div><span>Latest coordinates</span><b class="num" id="mCoords">No fix</b></div>
  </div>

  <div class="wx" id="wx">
    <span class="caps mute"><i data-lucide="cloud-sun" class="ico"></i> Weather trend</span>
    <h3 id="wxState">Loading</h3>
    <p id="wxDesc"></p>
    <p class="num" id="wxDelta" style="margin-top:10px"></p>
  </div>
  <div class="grid" id="grid"></div>
</section>

<section class="page reveal" id="graphs">
  <div class="sh"><h2><i data-lucide="trending-up" class="ico"></i>Graphs</h2><span class="caps" id="chartSub"></span></div>
  <div class="tabs" role="tablist" id="tabs">
    <button class="tab" role="tab" aria-selected="true" data-k="pressure"><i data-lucide="gauge" class="ico"></i>Pressure</button>
    <button class="tab" role="tab" aria-selected="false" data-k="temperature"><i data-lucide="thermometer" class="ico"></i>Temperature</button>
    <button class="tab" role="tab" aria-selected="false" data-k="humidity"><i data-lucide="droplets" class="ico"></i>Humidity</button>
    <button class="tab" role="tab" aria-selected="false" data-k="altitude"><i data-lucide="mountain" class="ico"></i>Altitude</button>
  </div>
  <div class="chart"><canvas id="chart"></canvas></div>
</section>

<section class="page reveal" id="map-sec">
  <div class="sh"><h2><i data-lucide="compass" class="ico"></i>Flight path</h2><span class="caps" id="mapSub"></span></div>
  <div id="map"></div>
  <div class="coords">
    <span id="coords"></span>
    <div class="map-actions">
      <a class="btn sm" href="?action=export_kml"><i data-lucide="globe" class="ico"></i>Google Earth (KML)</a>
      <a class="btn sm" href="?action=export_gpx"><i data-lucide="route" class="ico"></i>Download GPX</a>
      <button class="btn sm" id="recenterBtn" type="button" hidden><i data-lucide="crosshair" class="ico"></i>Center balloon</button>
    </div>
  </div>
</section>

<section class="page reveal" id="log">
  <div class="sh"><h2><i data-lucide="terminal" class="ico"></i>Packet log</h2><span class="caps">Newest 30 · Sri Lanka time</span></div>
  <div class="tabs" role="tablist" id="logTabs">
    <button class="tab" role="tab" aria-selected="true" data-f="all"><i data-lucide="layers" class="ico"></i>All packets</button>
    <button class="tab" role="tab" aria-selected="false" data-f="gps"><i data-lucide="navigation" class="ico"></i>GPS fix only</button>
    <button class="tab" role="tab" aria-selected="false" data-f="alert"><i data-lucide="bell-ring" class="ico"></i>Buzzer alerts</button>
  </div>
  <div class="tw"><table>
    <thead><tr><th>Time</th><th>GPS</th><th>Position</th><th>Alt (m)</th><th>Pressure</th><th>Temp (°C)</th><th>Humidity</th><th>Buzzer</th></tr></thead>
    <tbody id="rows"></tbody>
  </table></div>
</section>

<footer class="reveal">
  <span class="caps">Hello Sat · Developed by Hello World</span>
  <div class="foot-actions">
    <?php if ($authed): ?>
      <form method="post" action="?action=clear_data" style="margin:0" onsubmit="return confirm('Delete all saved telemetry data?')">
        <button class="btn sm danger" type="submit"><i data-lucide="trash-2" class="ico"></i>Clear data</button>
      </form>
    <?php else: ?>
      <button class="btn sm" id="footerLoginBtn" type="button"><i data-lucide="lock" class="ico"></i>Operator login</button>
    <?php endif; ?>
  </div>
</footer>

<script>
let data = <?php echo payloadJson($file); ?>;
let chart=null,chartTab=null,map=null,line=null,marker=null,launchMarker=null,centered=false,tab='pressure',logFilter='all';
let sync='',lastRx=performance.now(),lastPacketStamp='',serverDown=false,lost=false,alarmOn=false,alarmTimer=null,audio=null,autoAlarmTriggered=false;
const $=id=>document.getElementById(id);
const esc=s=>String(s??'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
const hasPos=()=>data.map_url&&data.map_url!=='#';
const mmss=s=>{s=Math.max(0,Math.floor(s));const h=Math.floor(s/3600),m=Math.floor(s%3600/60),x=s%60,p=n=>String(n).padStart(2,'0');return (h?h+':':'')+p(m)+':'+p(x)};
const age=()=>Math.max(0,(Number(data.age)||0)+(performance.now()-lastRx)/1000);

function refreshIcons(){
  if(window.lucide&&typeof window.lucide.createIcons==='function'){
    window.lucide.createIcons();
  }
}

/* Smooth scroll reveal */
(function initScrollReveal(){
  const els=[...document.querySelectorAll('.reveal')];
  if(matchMedia('(prefers-reduced-motion:reduce)').matches||!('IntersectionObserver' in window)){
    els.forEach(el=>el.classList.add('in'));
    return;
  }
  const io=new IntersectionObserver((entries)=>{
    entries.forEach(ent=>{
      if(ent.isIntersecting){
        ent.target.classList.add('in');
        io.unobserve(ent.target);
      }
    });
  },{threshold:0.12,rootMargin:'0px 0px -40px 0px'});
  els.forEach(el=>io.observe(el));
})();

/* Login modal controls */
const loginModal=$('loginModal');
function openLogin(){if(loginModal){loginModal.hidden=false;$('loginUser')?.focus()}}
function closeLogin(){if(loginModal)loginModal.hidden=true}
$('openLoginBtn')?.addEventListener('click',openLogin);
$('footerLoginBtn')?.addEventListener('click',openLogin);
$('closeLoginBtn')?.addEventListener('click',closeLogin);
loginModal?.addEventListener('click',e=>{if(e.target===loginModal)closeLogin()});
addEventListener('keydown',e=>{if(e.key==='Escape'&&loginModal&&!loginModal.hidden)closeLogin()});

addEventListener('scroll',()=>$('nav').classList.toggle('solid',scrollY>40),{passive:true});
const nt=$('notice');if(nt)setTimeout(()=>nt.remove(),5000);
if(matchMedia('(prefers-reduced-motion:reduce)').matches)$('orbit').pauseAnimations();

function renderTop(d){
  $('altBig').textContent=d.has_data?d.altitude:'0';
  const isLive=Boolean(d.has_data&&!lost);
  $('live').classList.toggle('is-live',isLive);
  $('liveText').textContent=d.has_data?(isLive?'Live · '+d.total_packets+' packets':'Stale · '+d.total_packets+' packets'):'Standby · waiting for first packet';
  $('agePill').hidden=!d.has_data;

  // Ascent / Descent / Hovering indicator
  const vt=$('vtrend'),vs=d.vspeed;
  vt.classList.remove('up','down');
  if(!d.has_data||vs===null){
    vt.innerHTML='<i data-lucide="minus" class="ico"></i><span>Hovering / Ground</span>';
  }else if(vs>0.3){
    vt.classList.add('up');
    vt.innerHTML='<i data-lucide="arrow-up-right" class="ico"></i><span>Climbing · +'+vs.toFixed(1)+' m/s</span>';
  }else if(vs<-0.3){
    vt.classList.add('down');
    vt.innerHTML='<i data-lucide="arrow-down-right" class="ico"></i><span>Descending · '+vs.toFixed(1)+' m/s</span>';
  }else{
    vt.innerHTML='<i data-lucide="minus" class="ico"></i><span>Steady · '+vs.toFixed(1)+' m/s</span>';
  }

  // Highlight flash when a brand-new packet arrives
  const sub=$('sub');
  const newStamp=(d.last_update||'')+'|'+d.total_packets;
  sub.textContent=d.has_data?'Last update '+d.last_update:'Waiting for data';
  if(d.has_data&&lastPacketStamp&&lastPacketStamp!==newStamp){
    sub.classList.remove('rx-flash');
    void sub.offsetWidth;
    sub.classList.add('rx-flash');
  }
  lastPacketStamp=newStamp;

  // Mission summary strip
  $('mPeak').textContent=d.max_alt!==null?d.max_alt.toFixed(1)+' m':'—';
  $('mRange').textContent=d.range_km!==null?(d.range_km+' km'+(d.range_bearing?' · '+d.range_bearing:'')):'—';
  $('mGpsRate').textContent=d.total_packets?Math.round((d.gps_lock_count/d.total_packets)*100)+'%':'—';
  $('mCoords').textContent=hasPos()?(Number(d.lat).toFixed(4)+', '+Number(d.lng).toFixed(4)):'No fix';

  const w=d.weather||{};
  $('wx').classList.toggle('alert',w.level==='alert');
  $('wxState').textContent=w.condition||'N/A';
  $('wxDesc').textContent=w.summary||'';
  $('wxDelta').textContent='ΔP '+(w.pressure_delta||'N/A');
  refreshIcons();
}

function renderGrid(d){
  if(!d.has_data){$('grid').innerHTML='<div class="cell" style="grid-column:1/-1"><span class="caps mute">No data</span><em style="display:block;margin-top:10px">Readings will appear here once telemetry_data.json receives its first packet.</em></div>';refreshIcons();return}
  const a=d.buzzer_alert,mm=d.minmax||{};
  const c=(t,icon,v,u,n,subMm='',x='')=>`<div class="cell ${x}"><div class="cell-top"><span class="caps mute">${t}</span><i data-lucide="${icon}" class="ico"></i></div><strong class="num">${v}${u?'<small>'+u+'</small>':''}</strong><em>${n}</em>${subMm?`<span class="minmax num">${esc(subMm)}</span>`:''}</div>`;
  $('grid').innerHTML=
    c('GPS','navigation',d.gps_fix?'Fixed':'No fix','','NEO-6M receiver')+
    c('Pressure','gauge',esc(d.pressure),'hPa','BMP280 barometer',mm.pressure||'')+
    c('Temperature','thermometer',esc(d.temperature),'°C','DHT11',mm.temperature||'')+
    c('Humidity','droplets',esc(d.humidity),'%','DHT11',mm.humidity||'')+
    c('Buzzer','bell-ring',a?'Alert':'Normal','',a?'Threshold exceeded (GPIO 5)':'No active alert',mm.altitude||'',a?'alert':'');
  refreshIcons();
}

const S={pressure:['Pressure (hPa)','pressures'],temperature:['Temperature (°C)','temps'],humidity:['Humidity (%)','humidity_series'],altitude:['Altitude (m)','alts']};
function drawChart(){
  if(typeof Chart==='undefined')return;
  const [label,key]=S[tab];
  if(chart&&chartTab===tab){
    chart.data.labels=data.labels;chart.data.datasets[0].data=data[key];
    chart.data.datasets[0].borderColor=lost?'#ff4d3d':'#fff';chart.update('none');
  }else{
    if(chart)chart.destroy();
    chart=new Chart($('chart').getContext('2d'),{type:'line',
      data:{labels:data.labels,datasets:[{label,data:data[key],borderColor:lost?'#ff4d3d':'#fff',backgroundColor:'rgba(255,255,255,.07)',fill:true,tension:.3,pointRadius:0,pointHoverRadius:4,borderWidth:1.5,spanGaps:true}]},
      options:{responsive:true,maintainAspectRatio:false,animation:false,interaction:{mode:'index',intersect:false},plugins:{legend:{display:false}},
        scales:{x:{ticks:{color:'#8a8f98',maxTicksLimit:8},grid:{display:false}},y:{ticks:{color:'#8a8f98'},grid:{color:'rgba(255,255,255,.08)'}}}}});
    chartTab=tab;
  }
  $('chartSub').textContent=label+' · last '+data.chart_count+' packets';
}
$('tabs').addEventListener('click',e=>{
  const b=e.target.closest('.tab');if(!b)return;
  tab=b.dataset.k;
  document.querySelectorAll('#tabs .tab').forEach(t=>t.setAttribute('aria-selected',t===b));
  drawChart();
});

function renderMap(d){
  const pts=d.track_points||[];
  $('mapSub').textContent=pts.length+' GPS points';
  $('coords').innerHTML=hasPos()?`Last position <a href="${esc(d.map_url)}" target="_blank" rel="noopener">${esc(d.lat)}, ${esc(d.lng)}</a> — open in Google Maps`:'Waiting for a GPS lock.';
  $('recenterBtn').hidden=!pts.length;
  if(typeof L==='undefined')return;
  if(!map){
    map=L.map('map').setView(pts.length?[pts.at(-1).lat,pts.at(-1).lng]:[6.1688,80.1823],pts.length?15:11);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,attribution:'&copy; OpenStreetMap contributors'}).addTo(map);
  }
  if(line){map.removeLayer(line);line=null}
  if(marker){map.removeLayer(marker);marker=null}
  if(launchMarker){map.removeLayer(launchMarker);launchMarker=null}
  if(!pts.length)return;
  if(pts.length>1){
    line=L.polyline(pts.map(p=>[p.lat,p.lng]),{color:lost?'#ff4d3d':'#7fc0ff',weight:3,opacity:.9}).addTo(map);
    const start=pts[0];
    launchMarker=L.circleMarker([start.lat,start.lng],{radius:5,color:'#fff',weight:1.5,fillColor:'#3dff9a',fillOpacity:1}).addTo(map)
      .bindPopup(`Launch / First Fix<br>Alt ${start.alt.toFixed(1)} m<br>${esc(start.time)}`);
  }
  const p=pts.at(-1);
  marker=L.circleMarker([p.lat,p.lng],{radius:7,color:'#fff',weight:2,fillColor:lost?'#ff4d3d':'#3d9bff',fillOpacity:1}).addTo(map)
    .bindPopup(`${lost?'Last known position':'Hello Sat'}<br>Alt ${p.alt.toFixed(1)} m<br>${esc(p.time)}`);
  if(!centered){map.setView([p.lat,p.lng],15);centered=true}
}
$('recenterBtn').onclick=()=>{
  const pts=data.track_points||[];
  if(map&&pts.length){const p=pts.at(-1);map.setView([p.lat,p.lng],15)}
};

function renderRows(rows){
  let list=rows||[];
  if(logFilter==='gps')list=list.filter(r=>r.gps_fix);
  else if(logFilter==='alert')list=list.filter(r=>r.buzzer_alert);
  $('rows').innerHTML=list.length?list.map(r=>{
    const pos=(r.map_url&&r.map_url!=='#')?`<a href="${esc(r.map_url)}" target="_blank" rel="noopener">${esc(r.lat)}, ${esc(r.lng)}</a>`:'—';
    return `<tr><td class="num">${esc(r.received_at)}</td><td class="${r.gps_fix?'':'mute'}">${r.gps_fix?'Fix':'No fix'}</td>
      <td class="num">${pos}</td><td class="num">${esc(r.altitude_m)}</td><td class="num">${esc(r.pressure_hpa)}</td>
      <td class="num">${esc(r.temperature_c)}</td><td class="num">${esc(r.humidity_pct)}</td>
      <td class="${r.buzzer_alert?'bad':'mute'}">${r.buzzer_alert?'Alert':'OK'}</td></tr>`}).join('')
    :'<tr><td colspan="8" class="mute" style="text-align:center">No matching packets</td></tr>';
}
$('logTabs').addEventListener('click',e=>{
  const b=e.target.closest('.tab');if(!b)return;
  logFilter=b.dataset.f;
  document.querySelectorAll('#logTabs .tab').forEach(t=>t.setAttribute('aria-selected',t===b));
  renderRows(data.recent);
});

/* ---------- Emergency mode + Auto Alarm ---------- */
function ensureAudio(){
  if(!audio){
    const Ctx=window.AudioContext||window.webkitAudioContext;
    if(Ctx)audio=new Ctx();
  }
  return audio;
}
async function beep(){
  try{
    const ctx=ensureAudio();
    if(!ctx)return;
    if(ctx.state==='suspended')await ctx.resume();
    if(ctx.state!=='running')return;
    const now=ctx.currentTime;
    const o=ctx.createOscillator(),g=ctx.createGain();
    o.type='square';
    o.frequency.setValueAtTime(880,now);
    g.gain.setValueAtTime(0.001,now);
    g.gain.exponentialRampToValueAtTime(0.08,now+0.02);
    g.gain.exponentialRampToValueAtTime(0.001,now+0.26);
    o.connect(g).connect(ctx.destination);
    o.start(now);
    o.stop(now+0.27);
  }catch(e){}
}
function syncAlarm(){
  clearInterval(alarmTimer);alarmTimer=null;
  if(alarmOn&&lost){beep();alarmTimer=setInterval(beep,1200)}
  if($('alarmLabel'))$('alarmLabel').textContent='Sound alarm: '+(alarmOn?'on':'off');
}
$('alarmBtn').onclick=()=>{
  alarmOn=!alarmOn;
  syncAlarm();
  if(alarmOn&&!lost)beep();
};
addEventListener('pointerdown',()=>{
  if(alarmOn&&lost){
    const ctx=ensureAudio();
    if(ctx&&ctx.state==='suspended')ctx.resume().then(()=>beep()).catch(()=>{});
  }
},{passive:true});

$('copyBtn').onclick=async()=>{
  const t=data.lat+', '+data.lng;
  const lbl=$('copyBtn').querySelector('span');
  try{await navigator.clipboard.writeText(t);if(lbl)lbl.textContent='Copied'}catch(e){if(lbl)lbl.textContent=t}
  setTimeout(()=>{if(lbl)lbl.textContent='Copy coordinates'},2500);
};

function renderLost(){
  const a=age(),d=data,vs=d.vspeed;
  $('tplus').textContent=mmss(a);
  $('strip').textContent='Signal lost · '+mmss(a)+' since last packet · tap for last known data';
  let trend='Steady',eta='—';
  if(vs!==null&&vs<-0.3){
    trend='Descending';
    const left=(d.altitude_raw||0)/(-vs)-a;
    eta=left>0?'~'+mmss(left):'Probably landed';
  }else if(vs!==null&&vs>0.3){trend='Ascending';eta='Still climbing'}
  const cell=(t,v)=>`<div><span>${t}</span><b class="num" style="text-transform:none;letter-spacing:0">${v}</b></div>`;
  $('lgrid').innerHTML=
    cell('Last contact',esc(d.last_update))+cell('Last altitude',esc(d.altitude)+' m')+
    cell('Vertical speed',vs===null?'—':(vs>=0?'+':'')+vs.toFixed(1)+' m/s · '+trend)+cell('Est. time to ground',eta)+
    cell('Last position',hasPos()?esc(d.lat)+', '+esc(d.lng):'No GPS fix')+cell('Pressure',esc(d.pressure)+' hPa')+
    cell('Temperature',esc(d.temperature)+' °C')+cell('Humidity',esc(d.humidity)+' %')+
    cell('Buzzer',d.buzzer_alert?'ALERT was on':'Normal')+cell('Peak altitude',d.max_alt===null?'—':d.max_alt.toFixed(1)+' m');
  $('lostMsg').textContent=serverDown
    ?'This page cannot reach the server either, so it is showing the last data it received. Check your internet connection and the server.'
    :'No packet has reached the server within '+d.link_timeout+' seconds. Check the ESP32 power, Wi-Fi and antenna. The last known data is shown below.';
  const m=$('lostMap');m.href=hasPos()?d.map_url:'#';m.hidden=!hasPos();
  $('copyBtn').hidden=!hasPos();
}
function setLost(v){
  if(v===lost)return;
  lost=v;
  chartTab=null;
  if(v&&!autoAlarmTriggered){
    alarmOn=true;
    autoAlarmTriggered=true;
  }else if(!v){
    autoAlarmTriggered=false;
    alarmOn=false;
  }
  document.body.classList.toggle('lost',v);
  $('top').classList.toggle('lost',v);
  $('heroNormal').hidden=v;$('heroLost').hidden=!v;$('strip').hidden=!v;
  document.title=v?'⚠ SIGNAL LOST — Hello Sat':'Hello Sat';
  if(!v&&data.has_data){$('toast').hidden=false;setTimeout(()=>$('toast').hidden=true,4500)}
  syncAlarm();
  renderTop(data);renderMap(data);drawChart();
}
function checkLink(){
  if(data.has_data){
    $('agePill').textContent='Last packet '+Math.floor(age())+'s ago';
  }
  setLost(data.has_data&&age()>data.link_timeout);
  if(lost)renderLost();
}

function apply(d){
  data=d;lastRx=performance.now();
  [checkLink,()=>renderTop(d),()=>renderGrid(d),()=>renderMap(d),()=>renderRows(d.recent),drawChart].forEach(f=>{try{f()}catch(e){console.error(e)}});
}
async function poll(){
  try{
    const r=await fetch('?action=live_json&_='+Date.now(),{cache:'no-store'});
    if(!r.ok){sync='HTTP '+r.status;throw 0}
    const d=await r.json();serverDown=false;sync='sync ok';apply(d);
  }catch(e){if(sync==='sync ok'||!sync)sync='no connection';serverDown=true;checkLink()}
}
function tick(){try{$('clock').textContent=new Date().toLocaleTimeString('en-GB',{timeZone:data.tz||'Asia/Colombo',hour12:false})+' '+(data.tz||'').split('/').pop().replace('_',' ')+(sync?' · '+sync:'')}catch(e){}}
setInterval(tick,1000);tick();
refreshIcons();
try{apply(data)}catch(e){console.error(e)}
poll();
setInterval(poll,3000);
setInterval(checkLink,1000);
</script>
</body>
</html>