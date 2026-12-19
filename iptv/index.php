<?php
/**
 * 入口页 / 播放列表输出
 *
 *   /iptv/                     频道面板（按分类折叠）
 *   /iptv/?m3u=proxy           m3u 列表，全部经本机代理，走 VPS 流量
 *   /iptv/?m3u=direct          m3u 列表，302 直连上游
 */
declare(strict_types=1);
require __DIR__ . '/lib.php';

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host   = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
$base   = $scheme . '://' . $host . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');

$mode = $_GET['m3u'] ?? '';
if ($mode === 'proxy' || $mode === 'direct') {
    header('Content-Type: application/vnd.apple.mpegurl; charset=utf-8');
    header('Content-Disposition: inline; filename="channels_' . $mode . '.m3u"');
    echo "#EXTM3U\n";
    foreach (channels() as $slug => $c) {
        $g = $c['group'] ?? '频道';
        echo '#EXTINF:-1 tvg-name="' . $c['name'] . '" group-title="' . $g . '",' . $c['name'] . "\n";
        echo ($mode === 'proxy'
                ? $base . '/proxy.php?ch=' . rawurlencode($slug)
                : $base . '/play.php?ch=' . rawurlencode($slug)) . "\n";
    }
    exit;
}

$rawSrc   = trim((string) ($_GET['src'] ?? ''));
$srcProxy = '';
$srcError = '';
if ($rawSrc !== '') {
    if (safe_url($rawSrc)) {
        $srcProxy = $base . '/proxy.php?src=' . b64u_enc($rawSrc);
    } else {
        $srcError = '只接受 http/https 公网地址（内网、file: 一律不代理）';
    }
}

$groups = [];
foreach (channels() as $slug => $c) {
    $groups[$c['group'] ?? '其他'][$slug] = $c;
}
$total = array_sum(array_map('count', $groups));
?><!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>IPTV 频道代理 · <?= $total ?> 个频道</title>
<style>
  :root{color-scheme:dark}
  body{margin:0;padding:24px;background:#0f1115;color:#e6e8ee;font:14px/1.6 -apple-system,"Segoe UI",Roboto,"Microsoft YaHei",sans-serif}
  h1{font-size:20px;margin:0 0 4px}
  .sub{color:#8b93a7;margin-bottom:20px}
  .bar{display:flex;gap:10px;margin:18px 0 24px;flex-wrap:wrap}
  .btn{background:#1d64d8;color:#fff;padding:8px 14px;border-radius:8px;font-size:13px}
  .btn.alt{background:#2a3140}
  a{color:#6fb4ff;text-decoration:none}
  .card{background:#171a21;border:1px solid #242a36;border-radius:10px;padding:14px 16px;margin-bottom:12px}
  .name{font-size:15px;font-weight:600;margin-bottom:8px}
  .row{display:flex;gap:8px;align-items:center;margin:4px 0;flex-wrap:wrap}
  .tag{flex:0 0 62px;color:#8b93a7;font-size:12px}
  code{background:#0c0e13;border:1px solid #242a36;border-radius:6px;padding:5px 8px;font-size:12px;word-break:break-all;flex:1;min-width:240px}
  details{background:#141821;border:1px solid #242a36;border-radius:10px;margin-bottom:12px}
  summary{cursor:pointer;padding:12px 16px;font-weight:600;font-size:15px}
  summary span{color:#8b93a7;font-weight:400;font-size:13px}
  details .inner{padding:0 12px 12px}
  input{background:#0c0e13;border:1px solid #242a36;border-radius:6px;color:#e6e8ee;padding:8px 10px;font-size:13px}
  .hint{color:#8b93a7;font-size:12px;margin-top:6px}
</style>
</head>
<body>
<h1>IPTV 频道代理</h1>
<div class="sub"><?= $total ?> 个频道 · HLS 反向代理 · 播放器只连本机 · 分片由服务器出口拉取</div>
<?php if (UP_UID === ''): ?>
<div class="card" style="border-color:#7a3b3b"><div class="name">未配置 IPTV_UP_UID</div>
<div class="hint">频道列表能看，但点播会返回 500。把原 channels.php 里的 UP_UID 填到容器环境变量 IPTV_UP_UID 后重建容器。</div></div>
<?php endif; ?>

<div class="bar">
  <a class="btn" href="?m3u=proxy">下载 m3u（代理模式）</a>
  <a class="btn alt" href="?m3u=direct">下载 m3u（直连模式）</a>
  </div>

<div class="card">
  <div class="name">任意 m3u8 转代理（src 模式）</div>
  <form method="get" action="" style="display:flex;gap:8px;flex-wrap:wrap">
    <input name="src" value="<?= htmlspecialchars($rawSrc) ?>" placeholder="https://.../index.m3u8" style="flex:1;min-width:280px">
    <button class="btn" type="submit" style="border:0;cursor:pointer">生成代理地址</button>
  </form>
  <?php if ($srcError !== ''): ?>
    <div class="hint" style="color:#ff8080"><?= htmlspecialchars($srcError) ?></div>
  <?php elseif ($srcProxy !== ''): ?>
    <div class="row"><span class="tag">代理</span><code><?= htmlspecialchars($srcProxy) ?></code></div>
    <div class="row"><span class="tag">试播</span><a href="<?= htmlspecialchars($srcProxy) ?>?r=1" target="_blank">打开看返回的 m3u8</a></div>
  <?php else: ?>
    <div class="hint">扫到能用的源以后，把 m3u8 地址粘进来就能过代理，不用改 channels.php。</div>
  <?php endif; ?>
</div>

<?php $first = true; foreach ($groups as $gname => $items): ?>
<details<?= $first ? ' open' : '' ?>>
  <summary><?= htmlspecialchars($gname) ?> <span>· <?= count($items) ?> 个</span></summary>
  <div class="inner">
    <?php foreach ($items as $slug => $c): ?>
    <div class="card">
      <div class="name"><?= htmlspecialchars($c['name']) ?> <span class="tag" style="display:inline"><?= htmlspecialchars($slug) ?></span></div>
      <div class="row"><span class="tag">代理</span><code><?= htmlspecialchars($base . '/proxy.php?ch=' . $slug) ?></code></div>
      <div class="row"><span class="tag">直连</span><code><?= htmlspecialchars($base . '/play.php?ch=' . $slug) ?></code></div>
    </div>
    <?php endforeach; ?>
  </div>
</details>
<?php $first = false; endforeach; ?>

<div class="hint">代理模式把 m3u8 与全部分片重写到本机；直连模式只做 302 跳转，省服务器带宽。</div>
</body>
</html>
