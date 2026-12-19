<?php
/**
 * 预热：把 353 个频道的上游地址先解析好写进 data/，之后播放器点开就秒出清单
 *
 *   php warmup.php               全部频道
 *   php warmup.php 50            只跑前 50 个（试水用）
 *   php warmup.php all 200       全部，每个之间停 200ms
 *
 * 可重复执行，已缓存且未过期的会跳过。
 */
declare(strict_types=1);
require __DIR__ . '/lib.php';

if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
}
@set_time_limit(0);

$limit = $argv[1] ?? 'all';
$sleep = (int) ($argv[2] ?? 150);

$all  = channels();
$list = ($limit === 'all') ? $all : array_slice($all, 0, max(1, (int) $limit), true);

$t0 = microtime(true);
$ok = 0;
$fail = 0;
$skip = 0;
$n  = 0;

printf("预热 %d 个频道，间隔 %dms\n\n", count($list), $sleep);

foreach ($list as $slug => $c) {
    $n++;
    $cache = data_dir() . '/pl_' . $slug . '.txt';
    if (is_file($cache) && time() - filemtime($cache) < 1800) {
        $skip++;
        continue;
    }
    $u = upstream_playlist($slug, true);
    if ($u !== null) {
        $ok++;
        printf("[%3d/%3d] OK   %-8s %-22s %s\n", $n, count($list), $slug, $c['name'], $u);
    } else {
        $fail++;
        printf("[%3d/%3d] FAIL %-8s %-22s p3.php 没给可用清单\n", $n, count($list), $slug, $c['name']);
    }
    @flush();
    if ($sleep > 0) {
        usleep($sleep * 1000);
    }
}

printf("\n完成：成功 %d，失败 %d，跳过(已缓存) %d，用时 %.1fs\n", $ok, $fail, $skip, microtime(true) - $t0);
if ($fail > 0) {
    echo "失败的多半是 p3.php 正在发广告假链，过几分钟重跑即可。\n";
}
