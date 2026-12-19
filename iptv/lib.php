<?php
/**
 * 公共库：编码、URL 归一、m3u8 重写、单次 HTTP 请求
 */
declare(strict_types=1);
require_once __DIR__ . '/channels.php';

/* ------------------------------------------------------------------ 编码 */

function b64u_enc(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function b64u_dec(string $s): string
{
    $s = strtr($s, '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad) {
        $s .= str_repeat('=', 4 - $pad);
    }
    $out = base64_decode($s, true);
    return $out === false ? '' : $out;
}

/* ------------------------------------------------------------------ 路径 */

function data_dir(): string
{
    $d = (string) (getenv('IPTV_DATA_DIR') ?: __DIR__ . '/data');
    if (!is_dir($d)) {
        @mkdir($d, 0775, true);
    }
    return $d;
}

function self_base(): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
    $dir    = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return $scheme . '://' . $host . $dir;
}

function host_allowed(string $url): bool
{
    $h = parse_url($url, PHP_URL_HOST);
    if (!$h) {
        return false;
    }
    $h = strtolower($h);
    foreach (ALLOW_HOSTS as $a) {
        if ($h === strtolower($a)) {
            return true;
        }
    }
    // 动态白名单：upstream_playlist 成功时把实际节点写进 data/hosts.txt，
    // 源站换 CDN 节点后不用改代码也能继续代理
    $f = data_dir() . '/hosts.txt';
    if (is_file($f)) {
        $lines = @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($lines)) {
            foreach (array_slice($lines, -50) as $x) {
                if (strtolower(trim($x)) === $h) {
                    return true;
                }
            }
        }
    }
    return false;
}

/* ------------------------------------------------------------------ URL */

function abs_url(string $ref, string $base): string
{
    $ref = trim($ref);
    if ($ref === '') {
        return '';
    }
    if (preg_match('~^[a-zA-Z][a-zA-Z0-9+.\-]*://~', $ref)) {
        return $ref;                        // 已是绝对地址
    }
    if (preg_match('~^[a-zA-Z][a-zA-Z0-9+.\-]*:~', $ref)) {
        return '';                          // data:/urn: 之类，不代理
    }
    $p      = parse_url($base);
    $scheme = $p['scheme'] ?? 'http';
    $host   = $p['host'] ?? '';
    $port   = isset($p['port']) ? ':' . $p['port'] : '';
    if (substr($ref, 0, 2) === '//') {
        return $scheme . ':' . $ref;
    }
    if ($ref[0] === '/') {
        return $scheme . '://' . $host . $port . $ref;
    }
    $dir = isset($p['path']) ? preg_replace('~/[^/]*$~', '/', $p['path']) : '/';
    while (strpos($ref, '../') === 0) {
        $ref = substr($ref, 3);
        $dir = preg_replace('~[^/]+/$~', '', $dir);
    }
    return $scheme . '://' . $host . $port . $dir . $ref;
}

function proxy_url(string $abs): string
{
    if ($abs === '') {
        return '';
    }
    return self_base() . '/proxy.php?u=' . b64u_enc($abs);
}

/** 只放行 http/https 公网地址，挡掉内网/本机（防 SSRF） */
function safe_url(string $url): bool
{
    if (!preg_match('~^https?://~i', $url)) {
        return false;
    }
    $h = strtolower((string) parse_url($url, PHP_URL_HOST));
    if ($h === '' || $h === 'localhost') {
        return false;
    }
    if (filter_var($h, FILTER_VALIDATE_IP)) {
        if (!filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
    }
    return true;
}

/** 把 m3u8 里所有资源行改写到本机代理 */
function rewrite_playlist(string $body, string $base): string
{
    $lines = preg_split('/\r\n|\r|\n/', $body);
    $out   = [];
    foreach ($lines as $line) {
        $t = trim($line);
        if ($t === '') {
            $out[] = $line;
            continue;
        }
        if ($t[0] === '#') {
            // #EXT-X-KEY / #EXT-X-MAP / #EXT-X-MEDIA / #EXT-X-I-FRAME-STREAM-INF
            $out[] = preg_replace_callback('/URI="([^"]*)"/i', function ($m) use ($base) {
                $u = proxy_url(abs_url($m[1], $base));
                return $u === '' ? $m[0] : 'URI="' . $u . '"';
            }, $line);
            continue;
        }
        $u = proxy_url(abs_url($t, $base));
        $out[] = $u === '' ? $line : $u;
    }
    return implode("\n", $out) . "\n";
}

/* ------------------------------------------------------------ HTTP（小体） */

function http_get(string $url, array $o = []): array
{
    $resp = ['code' => 0, 'headers' => [], 'body' => '', 'err' => 0, 'final' => $url];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => $o['follow'] ?? true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => $o['timeout'] ?? 20,
        CURLOPT_USERAGENT      => PROXY_UA,
        CURLOPT_ENCODING       => '',
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$resp) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $resp['code'] = (int) $m[1];
                $resp['headers'] = [];
            } elseif (strpos($h, ':') !== false) {
                [$k, $v] = explode(':', $h, 2);
                $resp['headers'][strtolower(trim($k))] = trim($v);
            }
            return strlen($h);
        },
    ]);
    if (!empty($o['headers'])) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $o['headers']);
    }
    if (!empty($o['nobody'])) {
        curl_setopt($ch, CURLOPT_NOBODY, true);
    }
    $body = curl_exec($ch);
    $resp['err']   = curl_errno($ch);
    $resp['body']  = is_string($body) ? $body : '';
    $resp['final'] = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);
    return $resp;
}

/** 解析频道真实 m3u8 地址：先直连目录，再回源 p3.php（跳过假链） */
function upstream_playlist(string $slug, bool $force = false): ?string
{
    $channels = channels();
    if (!isset($channels[$slug])) {
        return null;
    }
    $c = $channels[$slug];
    if (UP_UID === '') {
        return null; // 未配置 IPTV_UP_UID，proxy/play 会给出明确报错
    }

    $cache = data_dir() . '/pl_' . $slug . '.txt';
    if (!$force && is_file($cache) && time() - filemtime($cache) < 1800) {
        $u = trim((string) @file_get_contents($cache));
        if ($u !== '') {
            return $u;
        }
    }

    $cands = [];
    if ($c['dir'] !== '') {
        foreach (UP_CDN_LIST as $node) {
            $cands[] = $node . '/stream/' . $c['dir'] . '/index.m3u8';
        }
    }
    for ($i = 0; $i < 8; $i++) {
        $r = http_get(UP_API . '?id=' . $c['guid'] . '&uid=' . UP_UID, ['follow' => false, 'timeout' => 8]);
        $loc = $r['headers']['location'] ?? '';
        if ($loc !== '' && preg_match('~^https?://~i', $loc) && stripos($loc, '.m3u8') !== false) {
            $cands[] = $loc;
            break;
        }
        usleep(250000);
    }

    foreach (array_unique($cands) as $u) {
        $t = http_get($u, ['timeout' => 10]);
        if ($t['code'] == 200 && strpos($t['body'], '#EXTM3U') !== false) {
            // 记下实际能用的节点，供 u 分支白名单参考（去重）
            $h = (string) parse_url($u, PHP_URL_HOST);
            if ($h !== '') {
                $hf = data_dir() . '/hosts.txt';
                $cur = is_file($hf) ? (string) @file_get_contents($hf) : '';
                if (strpos($cur, $h . "\n") === false) {
                    @file_put_contents($hf, $h . "\n", FILE_APPEND);
                }
            }
            @file_put_contents($cache, $u);
            return $u;
        }
    }
    return null;
}
