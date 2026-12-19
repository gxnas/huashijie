import { PhpNode } from '../../node_modules/php-wasm/PhpNode.mjs';
import fs from 'node:fs';
import path from 'node:path';

const here = path.dirname(new URL(import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1'));
const root = path.resolve(here, '../..');
const iptv = path.join(root, 'iptv');

function mk() {
  const php = new PhpNode({ version: '8.2' });
  php.chunks = [];
  php.onoutput = (e) => {
    for (const c of e.detail) php.chunks.push(c);
  };
  php.writeFile('/channels.php', fs.readFileSync(path.join(iptv, 'channels.php'), 'utf8'));
  php.writeFile('/lib.php', fs.readFileSync(path.join(iptv, 'lib.php'), 'utf8'));
  php.writeFile('/index.php', fs.readFileSync(path.join(iptv, 'index.php'), 'utf8'));
  return php;
}

let fails = 0;
function check(name, cond, extra = '') {
  console.log((cond ? 'PASS ' : 'FAIL ') + name + (cond ? '' : '  ' + extra));
  if (!cond) fails++;
}

/* ---- 1. lib 单元测试 ---- */
{
  const php = mk();
  const code = fs.readFileSync(path.join(iptv, 'tests/test_lib.php'), 'utf8');
  await php.run(code);
  const out = php.chunks.join('');
  console.log(out.split('\n').filter((l) => l.startsWith('PASS') || l.startsWith('FAIL')).join('\n'));
  if (/FAIL/.test(out)) fails++;
}

/* ---- 2. index.php 输出 m3u ---- */
for (const mode of ['proxy', 'direct']) {
  const php = mk();
  const driver = `<?php
$_SERVER['HTTPS']='off';
$_SERVER['HTTP_HOST']='vps.example.com';
$_SERVER['SCRIPT_NAME']='/iptv/index.php';
$_GET['m3u']='${mode}';
require '/index.php';
`;
  await php.run(driver);
  const out = php.chunks.join('');
  const lines = out.trim().split('\n');
  console.log(`\n---- index.php?m3u=${mode} ----`);
  console.log(out.trim());
  check(`m3u/${mode} header`, lines[0] === '#EXTM3U', lines[0]);
  check(`m3u/${mode} 353 channels`, lines.filter((l) => l.startsWith('#EXTINF')).length === 353,
    String(lines.filter((l) => l.startsWith('#EXTINF')).length));
  check(`m3u/${mode} 3 groups`,
    ['電影頻道', '台灣頻道', '港澳頻道'].every((g) => out.includes('group-title="' + g + '"')));
  check(
    `m3u/${mode} url form`,
    lines.filter((l) => l.startsWith('http')).every((l) =>
      mode === 'proxy' ? l.includes('/proxy.php?ch=') : l.includes('/play.php?ch=')
    )
  );
}

/* ---- 3. proxy.php 非法频道 => 404 文本 ---- */
{
  const php = mk();
  php.writeFile('/proxy.php', fs.readFileSync(path.join(iptv, 'proxy.php'), 'utf8'));
  await php.run(`<?php $_GET['ch']='nope'; $_SERVER['HTTP_HOST']='v'; $_SERVER['SCRIPT_NAME']='/proxy.php'; require '/proxy.php';`);
  const out = php.chunks.join('');
  check('proxy unknown channel', out.includes('unknown channel'), JSON.stringify(out));
}

/* ---- 4. proxy.php 非法 u 目标 => 403 ---- */
for (const [name, target] of [
  ['file://', 'file:///etc/passwd'],
  ['localhost', 'http://localhost/x'],
  ['127.0.0.1', 'http://127.0.0.1/x'],
]) {
  const php = mk();
  php.writeFile('/proxy.php', fs.readFileSync(path.join(iptv, 'proxy.php'), 'utf8'));
  const enc = Buffer.from(target).toString('base64url');
  await php.run(`<?php $_GET['u']='${enc}'; $_SERVER['HTTP_HOST']='v'; $_SERVER['SCRIPT_NAME']='/proxy.php'; require '/proxy.php';`);
  const out = php.chunks.join('');
  check('proxy reject ' + name, out.includes('bad target'), JSON.stringify(out));
}

/* ---- 5. index.php src 表单 ---- */
{
  const php = mk();
  await php.run(`<?php
$_SERVER['HTTPS']='off';
$_SERVER['HTTP_HOST']='vps.example.com';
$_SERVER['SCRIPT_NAME']='/iptv/index.php';
$_GET['src']='http://cdn.example.com/live/index.m3u8';
require '/index.php';
`);
  const out = php.chunks.join('');
  check('index src ok -> proxy link', out.includes('/proxy.php?src='), 'no link');
  check('index src ok -> no error', !out.includes('只接受 http/https'), 'showed error');

  const php2 = mk();
  await php2.run(`<?php
$_SERVER['HTTPS']='off';
$_SERVER['HTTP_HOST']='vps.example.com';
$_SERVER['SCRIPT_NAME']='/iptv/index.php';
$_GET['src']='file:///etc/passwd';
require '/index.php';
`);
  const out2 = php2.chunks.join('');
  check('index src rejected', out2.includes('只接受 http/https'), 'no error shown');
}

console.log(fails === 0 ? '\nALL GREEN' : `\n${fails} FAILURE(S)`);
process.exit(fails === 0 ? 0 : 1);
