<?php
/**
 * 302 跳板：客户端直接连上游 CDN，不经过本机转发（省服务器带宽）
 *   /play.php?ch=<slug>
 */
declare(strict_types=1);
require __DIR__ . '/lib.php';

$slug = $_GET['ch'] ?? '';
if (!isset(channels()[$slug])) {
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

$target = upstream_playlist((string) $slug);
if ($target === null) {
    http_response_code(502);
    header('Content-Type: text/plain; charset=utf-8');
    echo "upstream unavailable\n";
    exit;
}

header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');
header('Location: ' . $target, true, 302);
