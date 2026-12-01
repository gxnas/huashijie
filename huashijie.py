#!/usr/bin/env python3
# -*- coding: utf-8 -*-
# 作者：Passwd Word
"""
华某某 —— 只抓「China」分组，定时刷新服务（仅标准库）

定时刷新 / 变更检测：
  后台线程每 --interval 秒（默认 3600）重新拉一遍列表+全部详情，
  只比较 live_resolve.php 地址字符串是否变了；变了就自动更新内存、
  磁盘上的 huashijie-china.m3u / huashijie-china.json，并记入
  /status 与变更历史（新增 / 删除 / 地址变化，带时间戳）。
  不跟到最终 m3u8 去验活：那是每次播放才签发的临时地址，刷新时
  去跟它既浪费又会误判。

用法：
  python3 huashijie.py                        # 服务，默认 127.0.0.1:19928，每小时刷新
  python3 huashijie.py --port 19928 --bind 0.0.0.0 --interval 1800
  python3 huashijie.py --dump                 # 只抓一次，写 m3u+json 到数据目录后退出
  python3 huashijie.py --dump --out-dir /path/to/dir

服务路由：
  /                 首页（分组、频道数、上次/下次刷新、最近变更）
  /all.m3u          订阅（直链 live_resolve.php，可直接给 APTV/播放器）
  /all.m3u?local=1  订阅（条目为本机 /live/<id>.m3u8，解析地址变了也不用重导订阅）
  /huashijie.m3u /china.m3u  同 /all.m3u
  /channels.json    全部频道 JSON（含 live_resolve 地址）
  /live/<id>.m3u8   302 到该台当前 live_resolve.php 地址
  /status           JSON：频道数、上次/下次刷新、刷新次数、最近变更、错误
  /refresh          立即刷新一次（GET/POST 均可），返回本次变更
"""
import argparse
import html
import json
import os
import signal
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
from concurrent.futures import ThreadPoolExecutor
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

VERSION = "1.0.0"
BASE = "https://huashijie.tv"
CATE_ID = 8
GROUP_NAME = "中国/China"
DEFAULT_PORT = 19928
DEFAULT_BIND = "127.0.0.1"
DEFAULT_INTERVAL = 3600  # 秒，每小时刷新一次
UA = ("Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 "
      "(KHTML, like Gecko) Chrome/120.0 Safari/537.36")
REFERER = BASE + "/index.php/live/play/id/381.html"
DETAIL_WORKERS = 8
DETAIL_DELAY = 0.05

_lock = threading.Lock()
_stop = threading.Event()
_state = {
    "group": GROUP_NAME,
    "cate_id": CATE_ID,
    "channels": [],          # [{live_id, name, url, lines}]
    "last_refresh": 0,       # epoch
    "last_refresh_ok": False,
    "last_error": "",
    "refresh_count": 0,
    "next_refresh": 0,
    "changes": [],           # [{time, type, live_id, name, old, new}] 最新在前，最多 100 条
}
_data_dir = ""
_interval = DEFAULT_INTERVAL


def log(*a):
    print("[huashijie]", time.strftime("%Y-%m-%d %H:%M:%S"), *a, flush=True)


def _get_json(path):
    req = urllib.request.Request(
        BASE + path, headers={"User-Agent": UA, "Referer": REFERER})
    with urllib.request.urlopen(req, timeout=20) as r:
        return json.loads(r.read().decode("utf-8"))


def fetch_channels():
    """只拉 cate_id=8 的列表，再逐台拉详情取 live_url_list。返回按列表顺序的频道。"""
    lst = _get_json("/api.php/live/get_list?cate_id=%d&limit=200&offset=0"
                    "&orderby=sort" % CATE_ID)
    if int(lst.get("code", 0)) != 1:
        raise RuntimeError("get_list code=%r msg=%r" % (lst.get("code"), lst.get("msg")))
    items = lst.get("list") or []
    items = [c for c in items if int(c.get("cate_id", CATE_ID)) == CATE_ID]

    def detail(c):
        lid = int(c["live_id"])
        time.sleep(DETAIL_DELAY)
        d = _get_json("/api.php/live/get_detail?live_id=%d" % lid)
        info = d.get("info") or {}
        urls = info.get("live_url_list") or []
        return {
            "live_id": lid,
            "name": info.get("live_name") or c.get("live_name") or "",
            "url": urls[0]["url"] if urls else "",
            "lines": urls,
        }

    with ThreadPoolExecutor(max_workers=DETAIL_WORKERS) as ex:
        channels = list(ex.map(detail, items))
    channels.sort(key=lambda x: x["live_id"])
    missing = [c for c in channels if not c["url"]]
    if missing:
        raise RuntimeError("以下频道无流地址: %s"
                           % ", ".join("%s(%s)" % (c["name"], c["live_id"]) for c in missing))
    return channels


def build_m3u(channels, local=False, host=""):
    lines = ["#EXTM3U"]
    for c in channels:
        url = ("%s/live/%d.m3u8" % (host, c["live_id"])) if local else c["url"]
        lines.append('#EXTINF:-1 group-title="%s" tvg-name="%s",%s'
                     % (GROUP_NAME, c["name"], c["name"]))
        lines.append(url)
    return "\n".join(lines) + "\n"


def _save_files():
    if not _data_dir:
        return
    os.makedirs(_data_dir, exist_ok=True)
    m3u_path = os.path.join(_data_dir, "huashijie-china.m3u")
    json_path = os.path.join(_data_dir, "huashijie-china.json")
    with open(m3u_path, "w", encoding="utf-8") as f:
        f.write(build_m3u(_state["channels"]))
    with open(json_path, "w", encoding="utf-8") as f:
        json.dump({"group": GROUP_NAME, "cate_id": CATE_ID,
                   "source": BASE + "/api.php/live/get_list?cate_id=8",
                   "count": len(_state["channels"]),
                   "last_refresh": _state["last_refresh"],
                   "channels": _state["channels"]},
                  f, ensure_ascii=False, indent=2)


def _load_files():
    """启动时先读磁盘缓存，服务立刻有数据可用，再由后台线程刷新。"""
    if not _data_dir:
        return False
    json_path = os.path.join(_data_dir, "huashijie-china.json")
    if not os.path.exists(json_path):
        return False
    try:
        with open(json_path, encoding="utf-8") as f:
            d = json.load(f)
        chans = [c for c in (d.get("channels") or []) if c.get("url")]
        if not chans:
            return False
        _state["channels"] = chans
        _state["last_refresh"] = d.get("last_refresh") or 0
        _state["last_refresh_ok"] = True
        return True
    except Exception as e:
        log("读缓存失败:", e)
        return False


def refresh(reason="定时"):
    """拉一次全量，比较地址变化，变了才更新+落盘。返回 (ok, changes, error)。"""
    now = time.time()
    try:
        channels = fetch_channels()
    except Exception as e:
        with _lock:
            _state["last_error"] = str(e)
            _state["refresh_count"] += 1
        log("刷新失败(%s): %s" % (reason, e))
        return False, [], str(e)
    with _lock:
        old = {c["live_id"]: c for c in _state["channels"]}
        new = {c["live_id"]: c for c in channels}
        changes = []
        for lid, c in new.items():
            if lid not in old:
                changes.append({"time": now, "type": "新增",
                                "live_id": lid, "name": c["name"],
                                "old": "", "new": c["url"]})
            elif old[lid]["url"] != c["url"]:
                changes.append({"time": now, "type": "地址变化",
                                "live_id": lid, "name": c["name"],
                                "old": old[lid]["url"], "new": c["url"]})
        for lid, c in old.items():
            if lid not in new:
                changes.append({"time": now, "type": "删除",
                                "live_id": lid, "name": c["name"],
                                "old": c["url"], "new": ""})
        _state["channels"] = channels
        _state["last_refresh"] = now
        _state["last_refresh_ok"] = True
        _state["last_error"] = ""
        _state["refresh_count"] += 1
        _state["next_refresh"] = now + _interval
        if changes:
            _state["changes"] = (changes + _state["changes"])[:100]
        _save_files()
    if changes:
        log("刷新(%s): %d 台，%d 处变化" % (reason, len(channels), len(changes)))
        for ch in changes:
            log("  %s %s(%s)" % (ch["type"], ch["name"], ch["live_id"]))
    else:
        log("刷新(%s): %d 台，无变化" % (reason, len(channels)))
    return True, changes, ""


def _refresher():
    while not _stop.wait(_interval):
        refresh("定时")


def status_dict():
    with _lock:
        return {
            "version": VERSION,
            "group": GROUP_NAME,
            "cate_id": CATE_ID,
            "count": len(_state["channels"]),
            "last_refresh": _state["last_refresh"],
            "last_refresh_time": (time.strftime("%Y-%m-%d %H:%M:%S", time.localtime(_state["last_refresh"]))
                                  if _state["last_refresh"] else ""),
            "last_refresh_ok": _state["last_refresh_ok"],
            "last_error": _state["last_error"],
            "refresh_count": _state["refresh_count"],
            "next_refresh": _state["next_refresh"],
            "interval_seconds": _interval,
            "recent_changes": _state["changes"][:20],
        }


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, *a):
        pass

    def _send(self, code, body, ctype, extra=None):
        data = body.encode("utf-8") if isinstance(body, str) else body
        self.send_response(code)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(data)))
        for k, v in (extra or {}).items():
            self.send_header(k, v)
        self.end_headers()
        if self.command != "HEAD":
            self.wfile.write(data)

    def _host(self):
        return "http://%s" % self.headers.get("Host", "127.0.0.1:%d" % DEFAULT_PORT)

    def do_GET(self):
        self._handle()

    def do_HEAD(self):
        self._handle()

    def do_POST(self):
        self._handle()

    def _handle(self):
        u = urllib.parse.urlparse(self.path)
        path, qs = u.path, urllib.parse.parse_qs(u.query)
        try:
            if path in ("/", "/index.html"):
                self._index()
            elif path in ("/all.m3u", "/huashijie.m3u", "/china.m3u"):
                with _lock:
                    chans = list(_state["channels"])
                if not chans:
                    self._send(503, "暂无数据，正在刷新\n", "text/plain; charset=utf-8")
                    return
                local = qs.get("local", ["0"])[0] == "1"
                self._send(200, build_m3u(chans, local=local,
                                          host=self._host() if local else ""),
                           "application/vnd.apple.mpegurl; charset=utf-8")
            elif path == "/channels.json":
                with _lock:
                    body = json.dumps({"group": GROUP_NAME, "cate_id": CATE_ID,
                                       "count": len(_state["channels"]),
                                       "last_refresh": _state["last_refresh"],
                                       "channels": _state["channels"]},
                                      ensure_ascii=False, indent=2)
                self._send(200, body, "application/json; charset=utf-8")
            elif path == "/status":
                self._send(200, json.dumps(status_dict(), ensure_ascii=False, indent=2),
                           "application/json; charset=utf-8")
            elif path == "/refresh":
                ok, changes, err = refresh("手动")
                self._send(200 if ok else 502,
                           json.dumps({"ok": ok, "changes": changes, "error": err,
                                       "count": len(_state["channels"])},
                                      ensure_ascii=False, indent=2),
                           "application/json; charset=utf-8")
            elif path.startswith("/live/") and path.endswith(".m3u8"):
                try:
                    lid = int(path[len("/live/"):-len(".m3u8")])
                except ValueError:
                    self._send(404, "频道不存在\n", "text/plain; charset=utf-8")
                    return
                with _lock:
                    hit = next((c for c in _state["channels"] if c["live_id"] == lid), None)
                if not hit:
                    self._send(404, "频道不存在（仅中国组 381-431）\n",
                               "text/plain; charset=utf-8")
                    return
                self._send(302, "", "text/plain; charset=utf-8",
                           {"Location": hit["url"]})
            else:
                self._send(404, "404\n", "text/plain; charset=utf-8")
        except (BrokenPipeError, ConnectionResetError):
            pass
        except Exception as e:
            log("请求失败", path, e)
            try:
                self._send(500, "500 %s\n" % e, "text/plain; charset=utf-8")
            except Exception:
                pass

    def _index(self):
        st = status_dict()
        with _lock:
            chans = list(_state["channels"])
        rows = "".join(
            "<tr><td>%d</td><td>%s</td><td><a href=\"/live/%d.m3u8\">播放</a></td></tr>"
            % (c["live_id"], html.escape(c["name"]), c["live_id"]) for c in chans)
        chg = "".join(
            "<li>%s %s %s(%s)</li>" % (
                time.strftime("%m-%d %H:%M", time.localtime(c["time"])),
                html.escape(c["type"]), html.escape(c["name"]), c["live_id"])
            for c in st["recent_changes"][:10]) or "<li>无</li>"
        body = """<!doctype html><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>华视界 · 中国/China</title>
<h1>华视界 · 中国/China（cate_id=8）</h1>
<p>%d 台 · 上次刷新：%s · 下次：%s · 刷新次数：%d</p>
<p><a href="/all.m3u">订阅 /all.m3u</a> · <a href="/all.m3u?local=1">本机地址版</a> ·
<a href="/channels.json">JSON</a> · <a href="/status">状态</a> ·
<a href="/refresh">立即刷新</a></p>
<h2>最近变更</h2><ul>%s</ul>
<table border="1" cellpadding="4"><tr><th>id</th><th>频道</th><th></th></tr>%s</table>
""" % (st["count"], st["last_refresh_time"] or "未刷新",
       time.strftime("%Y-%m-%d %H:%M:%S", time.localtime(st["next_refresh"]))
       if st["next_refresh"] else "-", st["refresh_count"], chg, rows)
        self._send(200, body, "text/html; charset=utf-8")


def main():
    global _data_dir, _interval
    ap = argparse.ArgumentParser(description="华视界 中国组定时刷新服务（仅标准库）")
    ap.add_argument("--port", type=int, default=None)
    ap.add_argument("--bind", default=DEFAULT_BIND)
    ap.add_argument("--interval", type=int, default=DEFAULT_INTERVAL,
                    help="刷新间隔秒数（默认 3600）")
    ap.add_argument("--data-dir", default="",
                    help="m3u/json 落盘目录（默认脚本旁 huashijie/）")
    ap.add_argument("--out-dir", default="", help="--dump 的输出目录（默认同 --data-dir）")
    ap.add_argument("--dump", action="store_true", help="只抓一次写文件后退出")
    args = ap.parse_args()
    port = args.port or int(os.environ.get("PORT") or os.environ.get("SERVER_PORT")
                            or DEFAULT_PORT)
    _interval = args.interval
    script_dir = os.path.dirname(os.path.abspath(__file__))
    _data_dir = (args.data_dir or args.out_dir
                 or os.path.join(script_dir, "huashijie"))
    if args.dump:
        _data_dir = args.out_dir or _data_dir
        ok, changes, err = refresh("手动抓取")
        if not ok:
            print("抓取失败:", err, file=sys.stderr)
            return 1
        print("已写入 %s：%d 台，%d 处变化" % (_data_dir, len(_state["channels"]), len(changes)))
        return 0

    loaded = _load_files()
    log("启动 v%s，端口 %d，刷新间隔 %d 秒，数据目录 %s（缓存 %s）"
        % (VERSION, port, _interval, _data_dir, "已载入 %d 台" % len(_state["channels"]) if loaded else "无"))
    log("订阅: http://%s:%d/all.m3u  状态: http://%s:%d/status" % (args.bind, port, args.bind, port))
    threading.Thread(target=_refresher, daemon=True).start()
    if not loaded:
        threading.Thread(target=lambda: refresh("启动"), daemon=True).start()
    else:
        _state["next_refresh"] = time.time() + _interval
    srv = ThreadingHTTPServer((args.bind, port), Handler)

    def _request_stop(*a):
        # shutdown 必须在 serve_forever 之外的线程调，否则死锁；
        # 只置 _stop 不够，serve_forever 不会因此退出（2026-12-01 实测）。
        _stop.set()
        threading.Thread(target=srv.shutdown, daemon=True).start()

    try:
        # APTV 把脚本跑在 worker 线程（非主线程），裸 signal.signal 会抛
        # ValueError: signal only works in main thread
        try:
            signal.signal(signal.SIGINT, _request_stop)
            signal.signal(signal.SIGTERM, _request_stop)
        except Exception:
            pass
        srv.serve_forever()
    finally:
        _stop.set()
        srv.server_close()
        log("已停止")


if __name__ == "__main__":
    sys.exit(main())
