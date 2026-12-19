<?php
/**
 * 链路诊断：把每个环节的状态、curl 错误码、字节数一次打出来
 *   php diag.php        或浏览器 /iptv/diag.php
 *
 * 判定逻辑很简单：m3u8 能拿、分片 GET 拿不到 => 源站封的是"取流出口 IP"，
 * 跟 PHP 代码无关。
 */
declare(strict_types=1);
require __DIR__ . '/channels.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
@set_time_limit(180);

function out(string $s = ''): void
{
    echo $s, "\n";
    @flush();
}

function hit(string $url, array $o = []): array
{
    $st = ['code' => 0, 'loc' => '', 'type' => '', 'len' => 0];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => $o['follow'] ?? false,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => $o['t'] ?? 15,
        CURLOPT_USERAGENT      => $o['ua'] ?? PROXY_UA,
        CURLOPT_NOBODY         => !empty($o['head']),
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$st) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $st['code'] = (int) $m[1];
                $st['loc']  = '';
                $st['type'] = '';
            } elseif (stripos($h, 'location:') === 0) {
                $st['loc'] = trim(substr($h, 9));
            } elseif (stripos($h, 'content-type:') === 0) {
                $st['type'] = trim(substr($h, 13));
            }
            return strlen($h);
        },
    ]);
    if (!empty($o['headers'])) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $o['headers']);
    }
    $body = curl_exec($ch);
    $st['err']  = curl_errno($ch);
    $st['errs'] = curl_error($ch);
    curl_close($ch);
    $st['body'] = is_string($body) ? $body : '';
    $st['len']  = strlen($st['body']);
    return $st;
}

function fmt(array $r): string
{
    $s = ($r['code'] ?: 'ERR') . '  ' . $r['len'] . 'B';
    if (!empty($r['err'])) {
        $s .= '  curl#' . $r['err'] . ' ' . $r['errs'];
    }
    if ($r['loc'] !== '') {
        $s .= '  -> ' . $r['loc'];
    }
    return $s;
}

function absolutize(string $ref, string $base): string
{
    if (preg_match('~^https?://~i', $ref)) {
        return $ref;
    }
    $p = parse_url($base);
    return ($p['scheme'] ?? 'http') . '://' . ($p['host'] ?? '') .
        (isset($p['port']) ? ':' . $p['port'] : '') .
        ($ref[0] === '/' ? $ref : preg_replace('~/[^/]*$~', '/', $p['path'] ?? '/') . $ref);
}

out('===== 0. 环境 =====');
out('PHP         : ' . PHP_VERSION . '  (' . PHP_SAPI . ')');
out('ext-curl    : ' . (function_exists('curl_init') ? 'ok' : '缺失'));
out('curl 版本   : ' . (function_exists('curl_version') ? curl_version()['version'] : '-'));
out('出口 IP     : ' . trim((string) @file_get_contents('http://api.ipify.org')));
out('data 可写   : ' . (is_dir(getenv('IPTV_DATA_DIR') ?: __DIR__ . '/data') && is_writable(getenv('IPTV_DATA_DIR') ?: __DIR__ . '/data') ? 'yes' : 'no'));
out();

$all  = channels();
$pick = $argv[1] ?? ($_GET['ch'] ?? '');
if ($pick !== '' && isset($all[$pick])) {
    $probeSlug = $pick;
} else {
    $probeSlug = array_key_first($all);
}
$c = $all[$probeSlug];
out('测的频道    : ' . $c['name'] . '  [' . $probeSlug . ']');
out();
out('===== 1. 取真链：p3.php =====');
$r = hit(UP_API . '?id=' . $c['guid'] . '&uid=' . UP_UID);
out('GET p3.php  : ' . fmt($r));
$fake = $r['loc'] !== '' && stripos($r['loc'], 'jsy.mp4') !== false;
if ($fake) {
    out('   ^ 这是广告/占位视频（付费墙），不是流');
}

out();
out('===== 2. 取清单（多节点依次试）=====');
$pl = '';
$m  = ['code' => 0, 'body' => '', 'len' => 0];
foreach (UP_CDN_LIST as $node) {
    $try = $node . '/stream/' . $c['dir'] . '/index.m3u8';
    $t   = hit($try, ['follow' => true, 't' => 15]);
    out(sprintf('  %-28s %s', $node, fmt($t)));
    if ($pl === '' && $t['code'] == 200 && strpos($t['body'], '#EXTM3U') !== false) {
        $pl = $try;
        $m  = $t;
    }
}
// p3.php 这次给的节点
if ($pl === '' && $r['loc'] !== '' && stripos($r['loc'], '.m3u8') !== false) {
    $t = hit($r['loc'], ['follow' => true, 't' => 15]);
    out(sprintf('  %-28s %s', 'p3 给的节点', fmt($t)));
    if ($t['code'] == 200 && strpos($t['body'], '#EXTM3U') !== false) {
        $pl = $r['loc'];
        $m  = $t;
    }
}
if ($pl === '') {
    out('清单都拿不到，后面不用测了。');
    out('（目录可能已轮换，靠 proxy.php 的回源逻辑自动重解析）');
    exit;
}
out('用这个清单   : ' . $pl);
$lines = preg_split('/\r\n|\r|\n/', trim($m['body']));
out('清单行数    : ' . count($lines));
foreach (array_slice($lines, 0, 6) as $l) {
    out('   | ' . $l);
}

$segs = array_values(array_filter($lines, function ($l) {
    return $l !== '' && $l[0] !== '#';
}));
if (!$segs) {
    out('清单里没有分片。');
    exit;
}
$segUrl = absolutize($segs[count($segs) - 1], $pl);
out('取最后分片  : ' . $segUrl);
out();

out('===== 3. 分片能否拉下来（关键）=====');
$h = hit($segUrl, ['head' => true, 't' => 15]);
out('HEAD        : ' . fmt($h));
$g = hit($segUrl, ['follow' => true, 't' => 25]);
out('GET         : ' . fmt($g));
$gr = hit($segUrl, ['follow' => true, 't' => 25, 'headers' => ['Range: bytes=0-']]);
out('GET+Range   : ' . fmt($gr));
$gq = hit($segUrl . '?v=1', ['follow' => true, 't' => 25]);
out('GET+?v=1    : ' . fmt($gq));
$gv = hit($segUrl, ['follow' => true, 't' => 25, 'ua' => 'VLC/3.0.20 LibVLC/3.0.20']);
out('GET (VLC UA): ' . fmt($gv));
out();

out('===== 判定 =====');
if ($g['code'] == 200 && $g['len'] > 1000) {
    out('OK：这台机器的出口能取流，代理模式可以播。');
} elseif ($h['code'] == 200 && $g['code'] === 0) {
    out('源站封出口：HEAD 放行、GET 直接被断开（curl errno 52 = Empty reply）。');
    out('这是源站的防盗链/白名单，不是 PHP 代码问题。');
    out('换机房的 VPS 或改用直连模式让客户端自己拉，才可能通。');
} elseif ($g['code'] == 404) {
    out('分片 404：带参数的路径走了另一个 location，说明有 URI 级拦截。');
} else {
    out('异常，把上面完整输出留着看。');
}
