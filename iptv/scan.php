<?php
/**
 * 源扫描器：从任意频道表里筛出「能播」的条目
 *
 *   php scan.php source.m3u
 *   php scan.php "http://example.com/list.txt"
 *   php scan.php source.txt "天映,美亞,CHC"
 *   /iptv/scan.php?src=http://example.com/list.txt&kw=天映,CHC&limit=80
 *
 * 判定：m3u8 能取到，且清单里最后一个分片能 GET 到 >=1KB 数据。
 * 输出可用列表并写 usable.m3u。
 */
declare(strict_types=1);
require __DIR__ . '/channels.php';

$isCli = PHP_SAPI === 'cli';
if (!$isCli) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    @set_time_limit(600);
}

$src    = $isCli ? ($argv[1] ?? '') : ($_GET['src'] ?? '');
$kwRaw  = $isCli ? ($argv[2] ?? '天映,美亞,美亚,CHC') : ($_GET['kw'] ?? '天映,美亞,美亚,CHC');
$limit  = (int) ($isCli ? ($argv[3] ?? 200) : ($_GET['limit'] ?? 200));
$kws    = array_values(array_filter(array_map('trim', explode(',', $kwRaw))));

function say(string $s = ''): void
{
    echo $s, "\n";
    @flush();
}

if ($src === '') {
    say('用法: php scan.php <频道表URL或文件> [关键词,逗号分隔] [最多条数]');
    exit(1);
}

function fetchText(string $src): string
{
    if (preg_match('~^https?://~i', $src)) {
        $ch = curl_init($src);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 40,
            CURLOPT_USERAGENT      => PROXY_UA,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $b = curl_exec($ch);
        curl_close($ch);
        return is_string($b) ? $b : '';
    }
    return is_file($src) ? (string) @file_get_contents($src) : '';
}

function parseChannels(string $txt): array
{
    $out = [];
    $pending = '';
    foreach (preg_split('/\r\n|\r|\n/', $txt) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        if (strncmp($line, '#EXTINF', 7) === 0) {
            $pos = strrpos($line, ',');
            $pending = $pos !== false ? trim(substr($line, $pos + 1)) : '';
            continue;
        }
        if ($line[0] === '#') {
            continue;
        }
        if (preg_match('~^https?://~i', $line)) {
            $out[] = ['name' => $pending !== '' ? $pending : $line, 'url' => $line];
            $pending = '';
            continue;
        }
        $p = explode(',', $line, 2);
        if (count($p) === 2 && preg_match('~^https?://~i', trim($p[1]))) {
            $out[] = ['name' => trim($p[0]), 'url' => trim($p[1])];
        }
        $pending = '';
    }
    return $out;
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

function grab(string $url, array $o = []): array
{
    $st = ['code' => 0, 'final' => $url];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => $o['t'] ?? 15,
        CURLOPT_USERAGENT      => PROXY_UA,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_RANGE          => $o['range'] ?? null,
    ]);
    if (isset($o['range'])) {
        curl_setopt($ch, CURLOPT_RANGE, $o['range']);
    }
    $body = curl_exec($ch);
    $st['code']  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $st['final'] = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    $st['err']   = curl_errno($ch);
    $st['errs']  = curl_error($ch);
    curl_close($ch);
    $st['body'] = is_string($body) ? $body : '';
    $st['len']  = strlen($st['body']);
    return $st;
}

/** 返回 [ok, 说明, 实际地址] */
function testChannel(string $url): array
{
    $r = grab($url, ['t' => 15]);
    if ($r['code'] !== 200) {
        return [false, '清单 HTTP ' . ($r['code'] ?: 'ERR#' . $r['err']), ''];
    }
    if (strpos($r['body'], '#EXTM3U') === false) {
        return [false, '不是 m3u8（可能是广告/网页）', ''];
    }
    $segs = array_values(array_filter(preg_split('/\r\n|\r|\n/', $r['body']), function ($l) {
        return $l !== '' && $l[0] !== '#';
    }));
    if (!$segs) {
        return [false, '清单无分片', ''];
    }
    $seg = absolutize(trim($segs[count($segs) - 1]), $r['final']);
    $g   = grab($seg, ['t' => 20, 'range' => '0-65535']);
    if (($g['code'] === 200 || $g['code'] === 206) && $g['len'] > 1024) {
        return [true, 'OK ' . $g['len'] . 'B', $r['final']];
    }
    $why = $g['code'] ? '分片 HTTP ' . $g['code'] : '分片 ERR#' . $g['err'] . ' ' . $g['errs'];
    return [false, $why, ''];
}

say('===== 扫描 =====');
say('来源   : ' . $src);
say('关键词 : ' . implode(' / ', $kws));
say();

$txt = fetchText($src);
if ($txt === '') {
    say('读不到内容。');
    exit(1);
}
$all = parseChannels($txt);
say('总条目 : ' . count($all));

$hitList = [];
foreach ($all as $it) {
    foreach ($kws as $k) {
        if ($k !== '' && mb_stripos($it['name'], $k) !== false) {
            $hitList[] = $it;
            break;
        }
    }
}
say('命中   : ' . count($hitList));
say();

$ok = [];
$n  = 0;
foreach ($hitList as $it) {
    if ($n++ >= $limit) {
        say('... 达到上限 ' . $limit . ' 条，停止');
        break;
    }
    [$good, $why, $final] = testChannel($it['url']);
    printf("[%s] %-22s %s\n", $good ? 'OK  ' : 'FAIL', $it['name'], $why);
    if ($good) {
        $ok[] = ['name' => $it['name'], 'url' => $final];
    }
}

say();
say('===== 结果：' . count($ok) . ' 个可用 =====');
if ($ok) {
    $m3u = "#EXTM3U\n";
    foreach ($ok as $i => $o) {
        $m3u .= '#EXTINF:-1 tvg-name="' . $o['name'] . '" group-title="电影频道",' . $o['name'] . "\n";
        $m3u .= $o['url'] . "\n";
        say(($i + 1) . '. ' . $o['name'] . '  ' . $o['url']);
    }
    $out = __DIR__ . '/usable.m3u';
    @file_put_contents($out, $m3u);
    say();
    say('已写出 ' . $out);
}
