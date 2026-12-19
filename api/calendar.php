<?php
/**
 * GET api/calendar.php — Kalender Ekonomi Forex Factory untuk sidebar homepage.
 *
 * Sumber data (feed publik Forex Factory / faireconomy):
 *   https://nfs.faireconomy.media/ff_calendar_thisweek.json  (event minggu ini)
 *   https://nfs.faireconomy.media/ff_calendar_nextweek.json  (minggu depan;
 *        kadang 404 sebelum diterbitkan — ditangani dengan anggun)
 *   https://nfs.faireconomy.media/ff_calendar_thisweek.xml   (URL event)
 *
 * Update: cache file cache/calendar.json TTL 1 jam, jadi data selalu segar
 * (jauh lebih sering dari harian). Event yang sudah lewat > 2 jam dibuang,
 * sehingga daftar otomatis tergeser ke event berikutnya. Feed minggu ini
 * DAN minggu depan selalu digabung (permintaan user 19 Des 2026: tampilkan
 * ~2 minggu ke depan, bukan hari ini saja), didedupe, lalu diurutkan
 * kronologis (dampak hanya penentu urutan pada jam yang sama). Semua event
 * sampai akhir minggu depan dikembalikan, tanpa potongan jumlah.
 *
 * Balasan JSON: {ok, updated_at, events:[{title,country,impact,date_iso,
 * forecast,previous,url}]}. Bila feed gagal dan cache ada, cache disajikan.
 * Bila tidak ada apa-apa, {ok:false, events:[]} — frontend menampilkan
 * pesan kosong yang sopan. Endpoint ini mandiri (tanpa database/config).
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=300');

$TTL = 3600;                 /* cache 1 jam */
$TTL_EMPTY = 900;            /* hasil kosong (akhir pekan): cek lagi 15 menit */
$CACHE_VERSION = 2; /* v2: gabungan 2 minggu kronologis (cache v1 = 8 event urut dampak, jangan dipakai) */
$GRACE_SECONDS = 2 * 3600;   /* event yang baru lewat < 2 jam tetap tampil */
$cacheDir = __DIR__ . '/cache';
$cacheFile = $cacheDir . '/calendar.json';

function cal_json(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function cal_fetch(string $url): ?string
{
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 8,
            'ignore_errors' => true,
            'header' => "User-Agent: KretekFX/1.0 (+https://kretekfx.com)\r\nAccept: application/json, application/xml, text/xml\r\n",
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false || $body === '') {
        return null;
    }
    /* Tolak halaman error HTML (mis. 404 nextweek) */
    $head = ltrim(substr($body, 0, 200));
    if ($head !== '' && $head[0] === '<' && stripos($head, '<?xml') !== 0 && stripos($head, '<weeklyevents') === false) {
        return null;
    }
    return $body;
}

function cal_impact_rank(string $impact): int
{
    switch (strtolower(trim($impact))) {
        case 'high': return 0;
        case 'medium': return 1;
        case 'low': return 2;
        default: return 3; /* Holiday / lainnya */
    }
}

function cal_parse_json_feed(?string $body): array
{
    if ($body === null) {
        return [];
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        return [];
    }
    $out = [];
    foreach ($data as $e) {
        if (!is_array($e) || empty($e['title']) || empty($e['date'])) {
            continue;
        }
        $ts = strtotime((string) $e['date']);
        if ($ts === false) {
            continue;
        }
        $out[] = [
            'title' => trim((string) $e['title']),
            'country' => trim((string) ($e['country'] ?? '')),
            'impact' => trim((string) ($e['impact'] ?? '')),
            'ts' => $ts,
            'date_iso' => gmdate('c', $ts),
            'forecast' => trim((string) ($e['forecast'] ?? '')),
            'previous' => trim((string) ($e['previous'] ?? '')),
            'url' => 'https://www.forexfactory.com/calendar',
        ];
    }
    return $out;
}

function cal_attach_urls(array $events, ?string $xmlBody): array
{
    if ($xmlBody === null || $events === []) {
        return $events;
    }
    /* Pasangkan URL event dari XML berdasarkan judul + mata uang.
       XML feed yang sama urutannya dengan JSON, tapi pencocokan
       judul lebih aman bila salah satu feed berubah. */
    $urls = [];
    if (preg_match_all('/<event>(.*?)<\/event>/s', $xmlBody, $blocks)) {
        foreach ($blocks[1] as $block) {
            $title = '';
            $country = '';
            $url = '';
            if (preg_match('/<title>(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?<\/title>/s', $block, $m)) {
                $title = trim(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'));
            }
            if (preg_match('/<country>(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?<\/country>/s', $block, $m)) {
                $country = trim($m[1]);
            }
            if (preg_match('/<url>(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?<\/url>/s', $block, $m)) {
                $url = trim($m[1]);
            }
            if ($title !== '' && $url !== '' && strpos($url, 'https://www.forexfactory.com/') === 0) {
                $key = strtolower($country . '|' . $title);
                if (!isset($urls[$key])) {
                    $urls[$key] = $url;
                }
            }
        }
    }
    foreach ($events as $i => $e) {
        $key = strtolower($e['country'] . '|' . $e['title']);
        if (isset($urls[$key])) {
            $events[$i]['url'] = $urls[$key];
        }
    }
    return $events;
}

/* Saring event cache yang sudah lewat > grace — cache lama TIDAK PERNAH
   menyajikan event basi (bug akhir pekan 19 Des 2026). */
function cal_filter_fresh(array $events, int $cutoff): array
{
    return array_values(array_filter($events, function ($e) use ($cutoff) {
        if (!is_array($e) || empty($e['date_iso'])) {
            return false;
        }
        $ts = strtotime((string) $e['date_iso']);
        return $ts !== false && $ts >= $cutoff;
    }));
}

/* ---------- sajikan cache bila masih segar ---------- */
$now = time();
$cached = null;
if (is_file($cacheFile)) {
    $raw = @file_get_contents($cacheFile);
    if ($raw !== false && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && isset($decoded['events']) && is_array($decoded['events'])
            && (int) ($decoded['v'] ?? 0) === $CACHE_VERSION) {
            $cached = $decoded; /* cache kosong pun valid (akhir pekan) */
        }
    }
}
$cutoff = $now - $GRACE_SECONDS;
if ($cached !== null && isset($cached['fetched_at'])) {
    $age = $now - (int) $cached['fetched_at'];
    $freshEvents = cal_filter_fresh($cached['events'], $cutoff);
    $ttl = $freshEvents === [] ? $TTL_EMPTY : $TTL;
    if ($age < $ttl && ($freshEvents !== [] || $cached['events'] === [])) {
        cal_json([
            'ok' => true,
            'updated_at' => $cached['updated_at'] ?? gmdate('c', (int) $cached['fetched_at']),
            'events' => $freshEvents,
        ]);
    }
    /* Cache berisi event yang semuanya sudah lewat: jangan sajikan,
       lanjut ambil feed segar (termasuk minggu depan). */
}

/* ---------- ambil feed segar: minggu ini + minggu depan selalu ----------
   URL event dipasangkan per feed (XML minggu yang sama) supaya event
   berjudul sama di minggu berbeda tidak tertukar URL-nya. Feed nextweek
   kadang 404 sebelum diterbitkan (biasa di Sabtu) — bila gagal, sajikan
   minggu ini saja; begitu terbit, cache kosong/1 jam menangkapnya. */
$events = cal_attach_urls(
    cal_parse_json_feed(cal_fetch('https://nfs.faireconomy.media/ff_calendar_thisweek.json')),
    cal_fetch('https://nfs.faireconomy.media/ff_calendar_thisweek.xml')
);
$next = cal_attach_urls(
    cal_parse_json_feed(cal_fetch('https://nfs.faireconomy.media/ff_calendar_nextweek.json')),
    cal_fetch('https://nfs.faireconomy.media/ff_calendar_nextweek.xml')
);

/* Gabung + dedupe (mata uang + judul + waktu) + saring event yang sudah
   lewat > 2 jam — daftar tergeser otomatis, tidak pernah basi. */
$seen = [];
$merged = [];
foreach (array_merge($events, $next) as $e) {
    $key = strtolower($e['country'] . '|' . $e['title'] . '|' . $e['ts']);
    if ($e['ts'] >= $cutoff && !isset($seen[$key])) {
        $merged[] = $e;
        $seen[$key] = true;
    }
}
$events = $merged;

if ($events === []) {
    /* Tidak ada event mendatang: minggu ini habis dan feed minggu depan
       belum terbit (biasa di Sabtu), atau feed gagal. Sajikan cache HANYA
       bila isinya masih mendatang; event basi tidak pernah ditampilkan.
       Hasil kosong di-cache 15 menit supaya feed minggu depan cepat
       tertangkap begitu terbit, tanpa menghantam feed tiap request. */
    if ($cached !== null) {
        $freshEvents = cal_filter_fresh($cached['events'], $cutoff);
        if ($freshEvents !== []) {
            cal_json([
                'ok' => true,
                'updated_at' => $cached['updated_at'] ?? null,
                'events' => $freshEvents,
            ]);
        }
    }
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0775, true);
    }
    if (is_dir($cacheDir) && is_writable($cacheDir)) {
        @file_put_contents($cacheFile, json_encode([
            'v' => $CACHE_VERSION,
            'ok' => true, 'updated_at' => gmdate('c', $now),
            'fetched_at' => $now, 'events' => [],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
    cal_json(['ok' => true, 'updated_at' => gmdate('c', $now), 'events' => []]);
}

/* Urutan kronologis untuk tampilan per hari; pada jam yang sama dampak
   lebih besar tampil dulu (High > Medium > Low > Holiday). */
usort($events, function ($a, $b) {
    if ($a['ts'] !== $b['ts']) {
        return $a['ts'] <=> $b['ts'];
    }
    return cal_impact_rank($a['impact']) <=> cal_impact_rank($b['impact']);
});

$outEvents = [];
foreach ($events as $e) {
    $outEvents[] = [
        'title' => $e['title'],
        'country' => $e['country'],
        'impact' => $e['impact'],
        'date_iso' => $e['date_iso'],
        'forecast' => $e['forecast'],
        'previous' => $e['previous'],
        'url' => $e['url'],
    ];
}

$payload = [
    'v' => $CACHE_VERSION,
    'ok' => true,
    'updated_at' => gmdate('c', $now),
    'fetched_at' => $now,
    'events' => $outEvents,
];

/* Tulis cache; gagal tulis tidak menggagalkan respons */
if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0775, true);
}
if (is_dir($cacheDir) && is_writable($cacheDir)) {
    @file_put_contents($cacheFile, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

cal_json([
    'ok' => true,
    'updated_at' => $payload['updated_at'],
    'events' => $outEvents,
]);
