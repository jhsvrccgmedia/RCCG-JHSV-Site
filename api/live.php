<?php
/**
 * /api/live.php: is the church's YouTube channel live right now?
 *
 * The Live page (live.html, see hydrateChannel in scripts.js) calls this
 * to decide what to show:
 *   - live:     the live stream, labelled "Live"
 *   - upcoming: the scheduled stream (YouTube shows a countdown)
 *   - offline:  the most recent broadcast, labelled "Recent service"
 * It also returns the latest uploads for the "Recent broadcasts" grid.
 *
 * Why server-side: browsers can't read YouTube pages directly (CORS), and
 * the free relay services the page used before are slow, rate-limited,
 * and often get YouTube's consent or bot-check page instead. Checking
 * from our own server is faster and far more reliable.
 *
 * Two ways to detect "live", best first:
 *
 * 1. Official YouTube Data API (when a key is configured, see
 *    ytl_api_key() below). Each check reads the channel's public RSS feed
 *    (free) and asks videos.list which of those videos is live or
 *    scheduled (1 quota unit; under 2,000 a day at most, of 10,000 free).
 *    The key is sent in the X-Goog-Api-Key header, never in a URL.
 *
 * 2. Fallback, if no key or the API errors: read the channel's /live page.
 *    From https://www.youtube.com/channel/<ID>/live:
 *   - live:     "isLive":true / "isLiveNow":true / "Started streaming"
 *   - upcoming: "isUpcoming":true / "upcomingEventData"
 *   - the video id comes from the page itself (several fallbacks), so the
 *     player shows the stream that is live right now, not just the newest
 *     upload in the feed.
 *
 * Safety design (same as events.php):
 * - Takes no input; only ever fetches fixed YouTube URLs over HTTPS.
 * - Read-only, no database, no secrets.
 * - Answers our own pages only (Sec-Fetch-Site / Origin), no CORS.
 * - Per-IP rate limit; YouTube is contacted at most once per LIVE_TTL
 *   (status) / FEED_TTL (recent uploads), however many people visit.
 * - On a YouTube error the last good copy is served, marked "stale".
 * - Errors are logged, never shown.
 */

// ---- Settings -------------------------------------------------------
const YT_CHANNEL    = 'UCvZLhedaDrY625uYKRDcrig';
const LIVE_TTL      = 45;     // seconds between live-status checks
const FEED_TTL      = 900;    // seconds between recent-uploads refreshes
const FAIL_COOLDOWN = 60;     // after a failed check, wait this long
const HTTP_TIMEOUT  = 8;
const MAX_BODY      = 4194304; // YouTube pages run 1-2 MB; refuse anything over 4 MB
const MAX_VIDEOS    = 6;
const RATE_LIMIT    = 120;    // requests per IP ...
const RATE_WINDOW   = 60;     // ... per this many seconds
const ALLOWED_ORIGINS = array('https://rccgjhsv.org', 'https://www.rccgjhsv.org');
const API_CANDIDATES  = 6;    // newest feed videos to ask the API about

// ---- Hardening ------------------------------------------------------
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');
@set_time_limit(25);
umask(0077);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');
header('Cross-Origin-Resource-Policy: same-origin');
header('Referrer-Policy: no-referrer');

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    ytl_fail(405, 'method_not_allowed');
}
if (!ytl_request_is_from_our_site()) {
    ytl_fail(403, 'forbidden');
}

$dir = ytl_cache_dir();
if (!ytl_rate_limit_ok($dir)) {
    header('Retry-After: ' . RATE_WINDOW);
    ytl_fail(429, 'too_many_requests');
}

$statusFile = $dir . '/yt-live.json';
$feedFile   = $dir . '/yt-feed.json';
$failFile   = $dir . '/yt-last-failure';

$status = ytl_read_json($statusFile);
$feed   = ytl_read_json($feedFile);
$stale  = false;

$coolingDown = is_file($failFile) && (time() - (int) @filemtime($failFile)) < FAIL_COOLDOWN;

// Refresh the live status if it is older than LIVE_TTL. One request at a
// time; others keep serving the previous answer instead of waiting.
if (!ytl_fresh($status, LIVE_TTL) && !$coolingDown) {
    $lock = @fopen($dir . '/yt-live.lock', 'c');
    if ($lock && @flock($lock, LOCK_EX | LOCK_NB)) {
        try {
            $status = ytl_check_live($status, $feed, $feedFile);
            $status['fetched_at'] = time();
            ytl_write_json($statusFile, $status);
            @unlink($failFile);
        } catch (Exception $e) {
            @touch($failFile);
            error_log('[api/live.php] live check failed: ' . $e->getMessage());
            $stale = true;
        }
        @flock($lock, LOCK_UN);
    } else {
        $stale = !ytl_fresh($status, LIVE_TTL * 3);
    }
    if ($lock) { @fclose($lock); }
} elseif (!ytl_fresh($status, LIVE_TTL)) {
    $stale = true;
}

// Recent uploads change rarely; refresh every FEED_TTL.
if (!ytl_fresh($feed, FEED_TTL) && !$coolingDown) {
    try {
        $feed = array('videos' => ytl_fetch_feed(), 'fetched_at' => time());
        ytl_write_json($feedFile, $feed);
    } catch (Exception $e) {
        error_log('[api/live.php] feed refresh failed: ' . $e->getMessage());
    }
}

if (!$status && !$feed) {
    ytl_fail(503, 'unavailable', 30);
}

$state = $status ? $status : array('status' => 'offline');
// A "live" answer that is getting old is not trustworthy: the stream
// may have ended. Fall back to offline after 10 minutes without a check.
if (isset($state['status']) && $state['status'] === 'live' && !ytl_fresh($state, 600)) {
    $state = array('status' => 'offline');
}

$feed   = ytl_read_json($feedFile) ?: $feed;   // the API path may have refreshed it
$videos = ($feed && isset($feed['videos'])) ? $feed['videos'] : array();

header('Cache-Control: private, max-age=' . ($stale ? 15 : 30));
echo json_encode(array(
    'channel'    => YT_CHANNEL,
    'status'     => isset($state['status']) ? $state['status'] : 'offline',
    'video'      => isset($state['video']) ? $state['video'] : null,
    'title'      => isset($state['title']) ? $state['title'] : '',
    'startsAt'   => isset($state['startsAt']) ? $state['startsAt'] : null,
    'checkedAt'  => isset($state['fetched_at']) ? (int) $state['fetched_at'] : null,
    'source'     => isset($state['source']) ? $state['source'] : null,
    'stale'      => $stale,
    'videos'     => $videos,
), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
exit;

// =====================================================================

function ytl_check_live($previous, $feed, $feedFile)
{
    $key = ytl_api_key();
    if ($key !== '') {
        try {
            return ytl_check_live_api($key, $previous, $feedFile);
        } catch (Exception $e) {
            error_log('[api/live.php] YouTube API check failed, using page check: ' . $e->getMessage());
        }
    }
    $out = ytl_check_live_page();
    $out['source'] = 'youtube-page';
    return $out;
}

/**
 * The API key, from (first match wins):
 *   1. the JHSV_YT_API_KEY environment variable, or
 *   2. a file OUTSIDE the public website folder:
 *        <hosting home>/jhsv-secrets/youtube-api-key.txt
 *      i.e. two levels above this file (public_html/api/live.php ->
 *      ~/jhsv-secrets/), so it can never be downloaded, or
 *   3. api/cache/youtube-api-key.txt as a fallback for hosts that only
 *      allow files inside the website folder. api/cache/ is blocked by
 *      api/cache/.htaccess and ignored by Git.
 * The file holds just the key on one line.
 */
function ytl_api_key()
{
    $candidates = array();
    $env = getenv('JHSV_YT_API_KEY');
    if (is_string($env) && $env !== '') { $candidates[] = $env; }
    foreach (array(dirname(__DIR__, 2) . '/jhsv-secrets/youtube-api-key.txt', __DIR__ . '/cache/youtube-api-key.txt') as $file) {
        if (is_file($file) && is_readable($file)) {
            $raw = @file_get_contents($file, false, null, 0, 512);
            if ($raw !== false) { $candidates[] = $raw; }
        }
    }
    foreach ($candidates as $c) {
        $c = trim($c);
        if (preg_match('/^[A-Za-z0-9_-]{30,100}$/', $c)) { return $c; }
    }
    return '';
}

/**
 * Official API check: newest feed videos (+ the last known live video)
 * -> videos.list -> liveBroadcastContent "live" / "upcoming" / "none".
 * Also refreshes the recent-uploads cache from the same feed read.
 */
function ytl_check_live_api($key, $previous, $feedFile)
{
    $videos = ytl_fetch_feed_all();
    ytl_write_json($feedFile, array('videos' => array_slice($videos, 0, MAX_VIDEOS), 'fetched_at' => time()));

    $ids = array();
    foreach (array_slice($videos, 0, API_CANDIDATES) as $v) { $ids[] = $v['id']; }
    if (is_array($previous) && !empty($previous['video']) && preg_match('/^[A-Za-z0-9_-]{11}$/', $previous['video'])) {
        $ids[] = $previous['video'];
    }
    $ids = array_values(array_unique($ids));
    if (!$ids) { return array('status' => 'offline', 'source' => 'youtube-api'); }

    $url = 'https://www.googleapis.com/youtube/v3/videos?' . http_build_query(array(
        'part'   => 'snippet,liveStreamingDetails',
        'id'     => implode(',', $ids),
        'fields' => 'items(id,snippet(title,channelId,liveBroadcastContent),liveStreamingDetails(actualStartTime,actualEndTime,scheduledStartTime))',
    ));
    $data = json_decode(ytl_http($url, array('X-Goog-Api-Key: ' . $key)), true);
    if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) {
        throw new Exception('api: unexpected response');
    }
    return ytl_pick_live($data['items']);
}

/** Choose live > soonest upcoming > offline from videos.list items. */
function ytl_pick_live($items)
{
    $live = null; $upcoming = null; $upStart = PHP_INT_MAX;
    foreach ($items as $it) {
        $sn = isset($it['snippet']) ? $it['snippet'] : array();
        if (!isset($it['id']) || !preg_match('/^[A-Za-z0-9_-]{11}$/', $it['id'])) { continue; }
        if (isset($sn['channelId']) && $sn['channelId'] !== YT_CHANNEL) { continue; }
        $lbc = isset($sn['liveBroadcastContent']) ? $sn['liveBroadcastContent'] : 'none';
        $ld  = isset($it['liveStreamingDetails']) ? $it['liveStreamingDetails'] : array();
        if ($lbc === 'live' && empty($ld['actualEndTime'])) {
            $live = $it; break;
        }
        if ($lbc === 'upcoming') {
            $t = !empty($ld['scheduledStartTime']) ? strtotime($ld['scheduledStartTime']) : false;
            // Ignore stale "upcoming" placeholders scheduled long in the past.
            if ($t !== false && $t < time() - 6 * 3600) { continue; }
            $t = $t === false ? PHP_INT_MAX - 1 : $t;
            if ($t < $upStart) { $upStart = $t; $upcoming = $it; }
        }
    }
    if ($live) {
        return array('status' => 'live', 'video' => $live['id'], 'title' => trim($live['snippet']['title']), 'source' => 'youtube-api');
    }
    if ($upcoming) {
        $out = array('status' => 'upcoming', 'video' => $upcoming['id'], 'title' => trim($upcoming['snippet']['title']), 'source' => 'youtube-api');
        if ($upStart < PHP_INT_MAX - 1) { $out['startsAt'] = $upStart; }
        return $out;
    }
    return array('status' => 'offline', 'source' => 'youtube-api');
}

function ytl_check_live_page()
{
    $html = ytl_http('https://www.youtube.com/channel/' . YT_CHANNEL . '/live');

    $isLive = (bool) preg_match('/"isLiveNow"\s*:\s*true|"isLive"\s*:\s*true|"text":"Started streaming /', $html);
    $isUpcoming = !$isLive && (bool) preg_match('/"isUpcoming"\s*:\s*true|"upcomingEventData"\s*:/', $html);

    $out = array('status' => $isLive ? 'live' : ($isUpcoming ? 'upcoming' : 'offline'));
    if (!$isLive && !$isUpcoming) {
        return $out;
    }

    $video = ytl_find_video_id($html);
    if ($video !== '') { $out['video'] = $video; }

    if (preg_match('/"videoPrimaryInfoRenderer":\{"title":\{"runs":\[\{"text":"((?:[^"\\\\]|\\\\.){1,300})"/', $html, $m)
        || preg_match('/"videoDetails":\{"videoId":"[A-Za-z0-9_-]{11}","title":"((?:[^"\\\\]|\\\\.){1,300})"/', $html, $m)) {
        $title = json_decode('"' . $m[1] . '"');
        if (is_string($title)) { $out['title'] = trim($title); }
    }

    if ($isUpcoming && preg_match('/"upcomingEventData":\{"startTime":"(\d{9,11})"/', $html, $m)) {
        $out['startsAt'] = (int) $m[1];
    }
    return $out;
}

/** The live/upcoming video's id, trying the most specific markers first. */
function ytl_find_video_id($html)
{
    $patterns = array(
        '/"videoDetails":\{"videoId":"([A-Za-z0-9_-]{11})"/',
        '/"updatedMetadataEndpoint":\{"videoId":"([A-Za-z0-9_-]{11})"/',
        '/<link rel="canonical" href="https:\/\/www\.youtube\.com\/watch\?v=([A-Za-z0-9_-]{11})"/',
        '/"currentVideoEndpoint":\{.{0,400}?"videoId":"([A-Za-z0-9_-]{11})"/s',
    );
    foreach ($patterns as $p) {
        if (preg_match($p, $html, $m)) { return $m[1]; }
    }
    return '';
}

/** Latest uploads from the channel's public RSS feed. */
function ytl_fetch_feed()
{
    return array_slice(ytl_fetch_feed_all(), 0, MAX_VIDEOS);
}

function ytl_fetch_feed_all()
{
    $xml = ytl_http('https://www.youtube.com/feeds/videos.xml?channel_id=' . YT_CHANNEL);
    $prev = libxml_use_internal_errors(true);
    $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
    libxml_use_internal_errors($prev);
    if ($doc === false) { throw new Exception('feed: not XML'); }

    $out = array();
    foreach ($doc->entry as $entry) {
        $yt = $entry->children('http://www.youtube.com/xml/schemas/2015');
        $id = trim((string) $yt->videoId);
        if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $id)) { continue; }
        $out[] = array(
            'id'        => $id,
            'title'     => trim((string) $entry->title),
            'published' => trim((string) $entry->published),
        );
    }
    // Newest first by publish date.
    usort($out, function ($a, $b) { return strcmp($b['published'], $a['published']); });
    return $out;
}

function ytl_http($url, $extraHeaders = array())
{
    $isApi = strpos($url, 'https://www.googleapis.com/youtube/v3/') === 0;
    if (!$isApi && strpos($url, 'https://www.youtube.com/') !== 0) {
        throw new Exception('http: refusing non-YouTube URL');
    }
    $headers = $isApi ? array_merge(array('Accept: application/json'), $extraHeaders) : array(
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
        'Accept-Language: en-US,en;q=0.9',
        // Skip the EU-style cookie consent interstitial.
        'Cookie: CONSENT=YES+cb; SOCS=CAI',
    );
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = array(
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_CONNECTTIMEOUT => HTTP_TIMEOUT,
            CURLOPT_TIMEOUT        => HTTP_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING       => '',
        );
        if (defined('CURLOPT_PROTOCOLS')) { $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS; }
        if (defined('CURLOPT_REDIR_PROTOCOLS')) { $opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS; }
        curl_setopt_array($ch, $opts);
        $body   = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $final  = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $err    = curl_error($ch);
        curl_close($ch);
        if ($body === false) { throw new Exception('curl: ' . $err); }
        if (strpos($final, $isApi ? 'https://www.googleapis.com/' : 'https://www.youtube.com/') !== 0) {
            throw new Exception('http: redirected off YouTube (' . parse_url($final, PHP_URL_HOST) . ')');
        }
    } else {
        $ctx = stream_context_create(array(
            'http' => array('header' => implode("\r\n", $headers), 'timeout' => HTTP_TIMEOUT, 'ignore_errors' => true, 'follow_location' => 1, 'max_redirects' => 3),
            'ssl'  => array('verify_peer' => true, 'verify_peer_name' => true),
        ));
        $body = @file_get_contents($url, false, $ctx, 0, MAX_BODY + 1);
        if ($body === false) { throw new Exception('http: request failed'); }
        $status = 0;
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) { $status = (int) $m[1]; }
            }
        }
    }
    if ($status !== 200) {
        // For API errors, log Google's reason (e.g. quotaExceeded, keyInvalid,
        // API_KEY_IP_ADDRESS_BLOCKED). Never log the key or request headers.
        $reason = '';
        if ($isApi) {
            $err = json_decode((string) $body, true);
            if (isset($err['error']['errors'][0]['reason'])) { $reason = ' ' . $err['error']['errors'][0]['reason']; }
            if (isset($err['error']['details'][0]['reason'])) { $reason .= ' ' . $err['error']['details'][0]['reason']; }
        }
        throw new Exception('http ' . $status . preg_replace('/[^A-Za-z0-9_ ]/', '', $reason));
    }
    if (strlen($body) > MAX_BODY) { throw new Exception('http: response too large'); }
    return $body;
}

function ytl_request_is_from_our_site()
{
    $site = isset($_SERVER['HTTP_SEC_FETCH_SITE']) ? strtolower($_SERVER['HTTP_SEC_FETCH_SITE']) : '';
    if ($site === 'same-site') {
        $origin = isset($_SERVER['HTTP_ORIGIN']) ? strtolower(rtrim($_SERVER['HTTP_ORIGIN'], '/')) : '';
        return in_array($origin, ALLOWED_ORIGINS, true);
    }
    if ($site !== '' && $site !== 'same-origin' && $site !== 'none') {
        return false;
    }
    if (!empty($_SERVER['HTTP_ORIGIN'])) {
        $origin = strtolower(rtrim($_SERVER['HTTP_ORIGIN'], '/'));
        $host   = isset($_SERVER['HTTP_HOST']) ? strtolower($_SERVER['HTTP_HOST']) : '';
        if (!in_array($origin, ALLOWED_ORIGINS, true) && !in_array($origin, array('https://' . $host, 'http://' . $host), true)) {
            return false;
        }
    }
    return true;
}

function ytl_rate_limit_ok($cacheDir)
{
    $ip  = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'unknown';
    $dir = $cacheDir . '/ratelimit-live';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) { return true; }
    if (mt_rand(1, 200) === 1) {
        foreach ((array) @glob($dir . '/*.cnt') as $f) {
            if (is_file($f) && time() - (int) @filemtime($f) > 3600) { @unlink($f); }
        }
    }
    $fh = @fopen($dir . '/' . hash('sha256', $ip . '|' . __FILE__) . '.cnt', 'c+');
    if (!$fh) { return true; }
    @flock($fh, LOCK_EX);
    $parts = explode(' ', trim((string) stream_get_contents($fh)));
    $start = isset($parts[0]) ? (int) $parts[0] : 0;
    $count = isset($parts[1]) ? (int) $parts[1] : 0;
    if (time() - $start >= RATE_WINDOW) { $start = time(); $count = 0; }
    $count++;
    ftruncate($fh, 0); rewind($fh); fwrite($fh, $start . ' ' . $count);
    @flock($fh, LOCK_UN); fclose($fh);
    return $count <= RATE_LIMIT;
}

function ytl_cache_dir()
{
    $dir = __DIR__ . '/cache';
    if ((is_dir($dir) || @mkdir($dir, 0700, true)) && is_writable($dir)) { return $dir; }
    $tmp = rtrim(sys_get_temp_dir(), '/\\') . '/rccgjhsv-events-' . substr(hash('sha256', __DIR__), 0, 12);
    if (!is_dir($tmp)) { @mkdir($tmp, 0700, true); }
    return $tmp;
}

function ytl_fresh($data, $ttl)
{
    return is_array($data) && isset($data['fetched_at']) && (time() - (int) $data['fetched_at']) < $ttl;
}

function ytl_read_json($file)
{
    if (!is_file($file)) { return null; }
    $raw = @file_get_contents($file, false, null, 0, 1048576);
    $val = $raw === false ? null : json_decode($raw, true);
    return is_array($val) ? $val : null;
}

function ytl_write_json($file, $value)
{
    $tmp = $file . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
        @rename($tmp, $file);
    } else {
        @unlink($tmp);
    }
}

function ytl_fail($status, $code, $retryAfter = 0)
{
    http_response_code($status);
    header('Cache-Control: no-store');
    if ($retryAfter) { header('Retry-After: ' . $retryAfter); }
    echo json_encode(array('status' => 'unknown', 'error' => $code, 'videos' => array()));
    exit;
}
