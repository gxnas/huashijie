<?php
/**
 * 出口自检：确认本机 IP 能否真的把分片拉回来
 *   浏览器打开 /iptv/check.php   或   php check.php
 */
declare(strict_types=1);
require __DIR__ . '/channels.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
@set_time_limit(180);

function line(string $s = ''): void
{
    echo $s, "\n";
    @flush();
}

function probe(string $url, bool $head = false, int $timeout = 20): array
{
    $st = ['code' => 0, 'loc' => '', 'type' => ''];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => !$head,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_USERAGENT      => PROXY_UA,
        CURLOPT_NOBODY         => $head,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_ENCODING       => '',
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
    $t0   = microtime(true);
    $body = curl_exec($ch);
    $ms   = (int) round((microtime(true) - $t0) * 1000);
    $err  = curl_errno($ch);
    $errs = curl_error($ch);
    curl_close($ch);
    $st['ms']   = $ms;
    $st['err']  = $err;
    $st['errs'] = $errs;
    $st['body'] = is_string($body) ? $body : '';
    $st['len']  = strlen($st['body']);
    return $st;
}

function absolutize(string $seg, string $playlist): string
{
    if (preg_match('~^https?://~i', $seg)) {
        return $seg;
    }
    $p  = parse_url($playlist);
    $dy = preg_replace('~/[^/]*$~', '/', $p['path'] ?? '/');
    return ($p['scheme'] ?? 'http') . '://' . ($p['host'] ?? '') .
        (isset($p['port']) ? ':' . $p['port'] : '') .
        ($seg[0] === '/' ? $seg : $dy . $seg);
}

line('=== 环境 ===');
line('PHP      : ' . PHP_VERSION);
line('curl     : ' . (function_exists('curl_init') ? 'ok' : '缺失'));
$dd = __DIR__ . '/data';
if (!is_dir($dd)) {
    @mkdir($dd, 0775, true);
}
line('data 目录: ' . (is_dir($dd) && is_writable($dd) ? '可写' : '不可写 -> chmod -R 775 iptv'));
line('出口 IP  : ' . trim((string) @file_get_contents('http://api.ipify.org')));
line();

// 353 个频道全测太慢：默认只测前 3 个，或用参数指定
//   php check.php            前 3 个
//   php check.php mv031      指定频道
//   php check.php all        全部（很慢）
$arg  = $argv[1] ?? ($_GET['ch'] ?? '');
$list = [];
if ($arg === 'all') {
    $list = channels();
} elseif ($arg !== '' && isset(channels()[$arg])) {
    $list = [$arg => channels()[$arg]];
} else {
    $list = array_slice(channels(), 0, 3, true);
    line('（只测前 3 路；php check.php all 全测，php check.php <slug> 测单个）');
    line();
}

foreach ($list as $slug => $c) {
    line('=== ' . $c['name'] . '  [' . $slug . '] ===');

    $api = probe(UP_API . '?id=' . $c['guid'] . '&uid=' . UP_UID, false, 10);
    $fake = $api['loc'] !== '' && stripos($api['loc'], 'jsy.mp4') !== false;
    line('  p3.php  : ' . ($api['code'] ?: 'ERR') .
        ($api['loc'] !== '' ? '  -> ' . $api['loc'] : '  (无 Location)') .
        ($fake ? '   <- 假链/占位视频' : ''));

    $pl = $c['dir'] !== '' ? UP_CDN . '/stream/' . $c['dir'] . '/index.m3u8'
        : ($api['loc'] !== '' && !$fake ? $api['loc'] : '');
    if ($pl === '') {
        line('  m3u8    : 无可用地址');
        line();
        continue;
    }

    $r = probe($pl, false, 15);
    line('  m3u8    : ' . ($r['code'] ?: 'ERR') . '  ' . $r['ms'] . 'ms  ' . $r['len'] . 'B  ' . $r['type'] .
        ($r['err'] ? '  curl# ' . $r['err'] . ' ' . $r['errs'] : ''));
    if ($r['code'] != 200 || strpos($r['body'], '#EXTM3U') === false) {
        line('            清单读取失败');
        line();
        continue;
    }

    $segs = [];
    foreach (preg_split('/\r\n|\r|\n/', $r['body']) as $l) {
        $l = trim($l);
        if ($l !== '' && $l[0] !== '#') {
            $segs[] = $l;
        }
    }
    if (!$segs) {
        line('  分片    : 清单里没有分片');
        line();
        continue;
    }
    $seg = absolutize($segs[count($segs) - 1], $pl);

    $h = probe($seg, true, 15);
    $g = probe($seg, false, 25);
    line('  分片HEAD: ' . ($h['code'] ?: 'ERR') . '  ' . $h['ms'] . 'ms');
    line('  分片GET : ' . ($g['code'] ?: 'ERR') . '  ' . $g['ms'] . 'ms  ' . $g['len'] . 'B' .
        ($g['err'] ? '  curl# ' . $g['err'] . ' ' . $g['errs'] : ''));
    line('  判定    : ' . ($g['code'] == 200 && $g['len'] > 0 ? 'OK，本机出口可取流' : '异常，本机出口拉不到分片'));
    line();
}

line('=== 结束 ===');
