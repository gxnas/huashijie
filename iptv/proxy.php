<?php
/**
 * HLS 反向代理  —— 播放器只连本机，分片由本机出口拉取
 *
 *   GET /proxy.php?ch=ty-sg              频道模式（读 channels.php）
 *   GET /proxy.php?src=<b64url>          任意 m3u8（换源不用改代码）
 *   GET /proxy.php?u=<b64url>            分片 / key / 子清单（清单重写时自动生成）
 *   GET /proxy.php?ch=xxx&r=1            跳过清单缓存
 *
 * 依赖: PHP >= 7.4, ext-curl, ./data 可写
 */
declare(strict_types=1);
require __DIR__ . '/lib.php';

const SEG_TTL       = 45;        // 分片缓存秒数
const SEG_MAX_BYTES = 12582912;  // 单分片缓存上限 12MB
const SEG_CACHE     = true;

/* -------------------------------------------------------------- 分片缓存 */

function seg_cache_path(string $key): string
{
    return data_dir() . '/seg_' . $key . '.bin';
}

function seg_cache_get(string $key): ?string
{
    if (!SEG_CACHE) {
        return null;
    }
    $f = seg_cache_path($key);
    if (!is_file($f)) {
        return null;
    }
    if (time() - filemtime($f) > SEG_TTL || filesize($f) > SEG_MAX_BYTES) {
        @unlink($f);
        return null;
    }
    $d = @file_get_contents($f);
    return ($d === false || $d === '') ? null : $d;
}

function seg_cache_put(string $key, string $data): void
{
    if (!SEG_CACHE || $data === '' || strlen($data) > SEG_MAX_BYTES) {
        return;
    }
    @file_put_contents(seg_cache_path($key), $data, LOCK_EX);
    if (random_int(1, 50) === 1) {
        foreach ((array) glob(data_dir() . '/seg_*.bin') as $old) {
            if (time() - (int) @filemtime($old) > 180) {
                @unlink($old);
            }
        }
    }
}

/* ---------------------------------------------------------------- 输出 */

/** 成功才输出，失败静默返回 false，交给调用方决定重试或报错 */
function send_playlist_from(string $url): bool
{
    $r = http_get($url, ['timeout' => 12]);
    if ($r['code'] != 200 || strpos($r['body'], '#EXTM3U') === false) {
        return false;
    }
    header('Content-Type: application/vnd.apple.mpegurl; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Access-Control-Allow-Origin: *');
    header('X-Accel-Buffering: no');
    echo rewrite_playlist($r['body'], $r['final'] !== '' ? $r['final'] : $url);
    return true;
}

function send_segment(string $url, string $range): void
{
    $range = trim($range);
    $key   = md5($url . '|' . $range);

    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: *');
    header('Access-Control-Expose-Headers: Content-Length, Content-Range');
    header('X-Accel-Buffering: no');

    $cached = $range === '' ? seg_cache_get($key) : null;
    if ($cached !== null) {
        header('Content-Type: video/mp2t');
        header('Content-Length: ' . strlen($cached));
        header('Accept-Ranges: bytes');
        header('X-Proxy-Cache: HIT');
        echo $cached;
        return;
    }

    $collect = ($range === '' && SEG_CACHE);
    $up      = ['code' => 0, 'h' => []];
    $sent    = false;
    $buf     = '';

    for ($try = 0; $try < 2; $try++) {
        $up   = ['code' => 0, 'h' => []];
        $sent = false;
        $buf  = '';

        $headers = ['Accept: */*', 'Expect:'];
        if ($range !== '') {
            $headers[] = 'Range: ' . $range;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_USERAGENT      => PROXY_UA,
            CURLOPT_ENCODING       => '',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_BUFFERSIZE     => 131072,
            CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$up) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                    $up['code'] = (int) $m[1];
                    $up['h']    = [];
                } elseif (strpos($h, ':') !== false) {
                    [$k, $v] = explode(':', $h, 2);
                    $up['h'][strtolower(trim($k))] = trim($v);
                }
                return strlen($h);
            },
            CURLOPT_WRITEFUNCTION => function ($c, $data) use (&$sent, &$up, $collect, &$buf) {
                if (!$sent) {
                    http_response_code($up['code'] ?: 200);
                    header('Content-Type: ' . ($up['h']['content-type'] ?? 'video/mp2t'));
                    if (isset($up['h']['content-length'])) {
                        header('Content-Length: ' . $up['h']['content-length']);
                    }
                    if (isset($up['h']['content-range'])) {
                        header('Content-Range: ' . $up['h']['content-range']);
                    }
                    header('Accept-Ranges: bytes');
                    header('X-Proxy-Cache: MISS');
                    $sent = true;
                }
                if ($collect && strlen($buf) < SEG_MAX_BYTES) {
                    $buf .= $data;
                }
                echo $data;
                flush();
                return strlen($data);
            },
        ]);
        curl_exec($ch);
        $err  = curl_errno($ch);
        $code = $up['code'];
        curl_close($ch);

        if ($code === 200 || $code === 206) {
            if ($collect && $buf !== '') {
                seg_cache_put($key, $buf);
            }
            return;
        }
        if (!$sent && in_array($err, [0, 28, 52, 56], true)) {
            usleep(400000);             // 未发出任何字节，可安全重试一次
            continue;
        }
        break;
    }

    if (!$sent) {
        http_response_code(502);
        header('Content-Type: text/plain; charset=utf-8');
        echo "upstream segment failed (code=" . ($up['code'] ?: 0) . ")\n";
    }
}

/* ---------------------------------------------------------------- 入口 */

@ini_set('zlib.output_compression', '0');
while (ob_get_level() > 0) {
    @ob_end_clean();
}

$uParam   = (string) ($_GET['u'] ?? '');
$chParam  = (string) ($_GET['ch'] ?? '');
$srcParam = (string) ($_GET['src'] ?? '');

/* 1) 分片 / key / 子清单 */
if ($uParam !== '') {
    $url = b64u_dec($uParam);
    if (!safe_url($url) || (!ALLOW_ANY && !host_allowed($url))) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "bad target\n";
        exit;
    }
    send_segment($url, $_SERVER['HTTP_RANGE'] ?? '');
    exit;
}

/* 2) 频道模式 */
if ($chParam !== '') {
    if (!isset(channels()[$chParam])) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo "unknown channel\n";
        exit;
    }
    if (UP_UID === '') {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo "IPTV_UP_UID not configured\n";
        exit;
    }
    $cacheFile = data_dir() . '/pl_' . preg_replace('~[^a-zA-Z0-9_-]~', '', $chParam) . '.txt';
    $pl = upstream_playlist($chParam, isset($_GET['r']));
    if ($pl !== null && send_playlist_from($pl)) {
        exit;
    }
    // 缓存的地址已失效（源站换目录），清掉重解析一次
    @unlink($cacheFile);
    $pl2 = upstream_playlist($chParam, true);
    if ($pl2 !== null && send_playlist_from($pl2)) {
        exit;
    }
    http_response_code(502);
    header('Content-Type: text/plain; charset=utf-8');
    echo "upstream playlist unavailable\n";
    exit;
}

/* 3) 任意 m3u8 */
if ($srcParam !== '') {
    $url = b64u_dec($srcParam);
    if (!safe_url($url) || (!ALLOW_ANY && !host_allowed($url))) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "bad target\n";
        exit;
    }
    if (!send_playlist_from($url)) {
        http_response_code(502);
        header('Content-Type: text/plain; charset=utf-8');
        echo "playlist fetch failed\n";
    }
    exit;
}

http_response_code(400);
header('Content-Type: text/plain; charset=utf-8');
echo "need ?ch= / ?src= / ?u=\n";
