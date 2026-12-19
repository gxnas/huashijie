<?php
$_SERVER['HTTPS'] = 'off';
$_SERVER['HTTP_HOST'] = 'vps.example.com';
$_SERVER['SCRIPT_NAME'] = '/iptv/lib.php';

require '/lib.php';

function t($name, $got, $want)
{
    $ok = $got === $want;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$ok) {
        echo "  got : " . var_export($got, true) . "\n";
        echo "  want: " . var_export($want, true) . "\n";
    }
}

echo "self_base: " . self_base() . "\n";
t('self_base', self_base(), 'http://vps.example.com/iptv');

$base = 'http://s3.haotv.store/stream/s_9fH_LYqw7fRYPeMZKkBIcADIZu2IobZav5RVv89olNw/index.m3u8';
$dir  = 'http://s3.haotv.store/stream/s_9fH_LYqw7fRYPeMZKkBIcADIZu2IobZav5RVv89olNw/';

t('rel', abs_url('hls-seg-1.ts', $base), $dir . 'hls-seg-1.ts');
t('root', abs_url('/a/b.ts', $base), 'http://s3.haotv.store/a/b.ts');
t('abs', abs_url('https://x.haotv.store/y.ts', $base), 'https://x.haotv.store/y.ts');
t('dotdot', abs_url('../up.ts', $base), 'http://s3.haotv.store/stream/up.ts');
t('proto', abs_url('//cdn.haotv.store/z.ts', $base), 'http://cdn.haotv.store/z.ts');
t('data-uri', abs_url('data:text/plain,hi', $base), '');

t('b64 roundtrip', b64u_dec(b64u_enc('http://s3.haotv.store/x')), 'http://s3.haotv.store/x');

/* safe_url 防护 */
t('safe http', safe_url('http://s3.haotv.store/a.ts'), true);
t('safe https', safe_url('https://example.com/a.m3u8'), true);
t('block localhost', safe_url('http://localhost/x'), false);
t('block 127', safe_url('http://127.0.0.1/x'), false);
t('block 10.x', safe_url('http://10.0.0.5/x'), false);
t('block 192.168', safe_url('http://192.168.1.1/x'), false);
t('block file', safe_url('file:///etc/passwd'), false);

$src = "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-KEY:METHOD=AES-128,URI=\"key.bin\",IV=0x01\n"
     . "#EXTINF:4.000,\nhls-seg-100.ts\n#EXTINF:2.000,\n/stream/abs/hls-seg-101.ts\n"
     . "#EXTINF:2.000,\nhttp://s3.haotv.store/stream/x/hls-seg-102.ts\n";

$out = rewrite_playlist($src, $base);
echo "---- rewritten ----\n" . $out . "-------------------\n";

$lines = array_values(array_filter(explode("\n", trim($out))));
$p     = self_base() . '/proxy.php?u=';
$want  = [
    '#EXTM3U',
    '#EXT-X-VERSION:3',
    '#EXT-X-KEY:METHOD=AES-128,URI="' . $p . b64u_enc($dir . 'key.bin') . '",IV=0x01',
    '#EXTINF:4.000,',
    $p . b64u_enc($dir . 'hls-seg-100.ts'),
    '#EXTINF:2.000,',
    $p . b64u_enc('http://s3.haotv.store/stream/abs/hls-seg-101.ts'),
    '#EXTINF:2.000,',
    $p . b64u_enc('http://s3.haotv.store/stream/x/hls-seg-102.ts'),
];

$allOk = count($lines) === count($want);
foreach ($want as $i => $w) {
    if (($lines[$i] ?? '') !== $w) {
        $allOk = false;
        echo "FAIL line $i\n  got : " . ($lines[$i] ?? '(missing)') . "\n  want: $w\n";
    }
}
echo ($allOk ? "PASS rewrite_playlist (line-exact)\n" : "FAIL rewrite_playlist\n");

$ch = channels();
t('channel count', count($ch), 353);
foreach (['mv001', 'tw001', 'hk001', 'mv053', 'tw230', 'hk070'] as $s) {
    t('has ' . $s, isset($ch[$s]), true);
}
t('group 電影頻道', ($ch['mv001']['group'] ?? ''), '電影頻道');
t('group 台灣頻道', ($ch['tw001']['group'] ?? ''), '台灣頻道');
t('group 港澳頻道', ($ch['hk001']['group'] ?? ''), '港澳頻道');
t('host ok', host_allowed('http://s3.haotv.store/stream/a/index.m3u8'), true);
t('host ok 23', host_allowed('http://23.237.228.134/stream/a/index.m3u8'), true);
t('host bad', host_allowed('http://evil.example.com/x'), false);

echo "DONE\n";
