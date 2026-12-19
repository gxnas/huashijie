#!/bin/sh
# 单容器三进程：php-fpm（/iptv/）+ huashijie.py（原订阅）+ nginx（统一入口）
# 带参数运行时直接执行参数，兼容旧用法：
#   docker run --rm ghcr.io/gxnas/huashijie:latest python3 /app/huashijie.py --dump --out-dir /data
set -e

if [ "$#" -gt 0 ]; then
    exec "$@"
fi

PORT="${PORT:-19928}"
export PORT IPTV_DATA_DIR="${IPTV_DATA_DIR:-/data/iptv}"

mkdir -p /data "$IPTV_DATA_DIR" /run/nginx
chown -R www-data:www-data "$IPTV_DATA_DIR" 2>/dev/null || true
chmod 775 "$IPTV_DATA_DIR" 2>/dev/null || true

if [ -z "${IPTV_UP_UID:-}" ]; then
    echo "[entrypoint] 警告: 未设置 IPTV_UP_UID，/iptv/ 频道列表可用但点播会返回 500" >&2
    echo "[entrypoint] 把原 channels.php 里的 UP_UID 填到容器环境变量 IPTV_UP_UID 后重建容器" >&2
fi

# nginx 监听端口跟随 PORT（旧 compose 不设 PORT 时就是 19928，映射不用改）
sed "s/__PORT__/${PORT}/g" /etc/nginx/nginx.conf.template > /etc/nginx/nginx.conf
nginx -t

php-fpm -D
FPM_PID="$(cat /run/php-fpm.pid 2>/dev/null || echo '')"

python3 /app/huashijie.py --bind 127.0.0.1 --port 19929 \
    --interval "${HUASHIJIE_INTERVAL:-3600}" --data-dir /data &
PY_PID=$!

nginx -g 'daemon off;' &
NGINX_PID=$!

echo "[entrypoint] nginx :${PORT}  / -> huashijie.py:19929  /iptv/ -> php-fpm:9000"

shutdown() {
    kill "$NGINX_PID" "$PY_PID" 2>/dev/null || true
    [ -n "$FPM_PID" ] && kill "$FPM_PID" 2>/dev/null || true
    exit 0
}
trap shutdown TERM INT

# 任一进程退出就整容器退出，让 restart 策略接管，而不是半死不活
while kill -0 "$NGINX_PID" 2>/dev/null && kill -0 "$PY_PID" 2>/dev/null \
    && { [ -z "$FPM_PID" ] || kill -0 "$FPM_PID" 2>/dev/null; }; do
    sleep 2
done
echo "[entrypoint] 有进程已退出，容器停止" >&2
kill "$NGINX_PID" "$PY_PID" 2>/dev/null || true
[ -n "$FPM_PID" ] && kill "$FPM_PID" 2>/dev/null || true
exit 1
