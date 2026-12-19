# 华视界（中国频道）+ IPTV 港台频道代理 —— 单容器镜像
#   nginx :19928 ─┬─ /        -> huashijie.py（127.0.0.1:19929，原订阅服务，路径不变）
#                 └─ /iptv/   -> PHP-FPM（iptv/*.php，353 路港台/电影频道反向代理）
FROM php:8.3-fpm-alpine

ENV TZ=Asia/Shanghai \
    PYTHONUNBUFFERED=1 \
    PYTHONDONTWRITEBYTECODE=1 \
    PORT=19928 \
    IPTV_DATA_DIR=/data/iptv

# nginx 做统一入口，python3 跑原华视界服务；php 镜像自带 curl 扩展时不重复编译
RUN apk add --no-cache nginx python3 tzdata ca-certificates \
    && cp /usr/share/zoneinfo/Asia/Shanghai /etc/localtime \
    && echo "Asia/Shanghai" > /etc/timezone \
    && if ! php -m | grep -qx curl; then \
         apk add --no-cache --virtual .build-deps $PHPIZE_DEPS curl-dev \
         && docker-php-ext-install curl \
         && apk del .build-deps; \
       fi \
    && php -m | grep -qx curl

WORKDIR /app
COPY huashijie.py /app/huashijie.py
COPY iptv/ /var/www/html/iptv/
COPY docker/nginx.conf.template /etc/nginx/nginx.conf.template
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-huashijie.ini
COPY docker/php-fpm-pool.conf /usr/local/etc/php-fpm.d/zz-huashijie.conf
COPY docker/php-fpm-global.conf /usr/local/etc/php-fpm.d/zz-global.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh

# /data：华视界缓存（huashijie-china.*，与旧版位置一致）+ iptv/ 子目录（清单/分片缓存）
RUN chmod +x /usr/local/bin/entrypoint.sh \
    && mkdir -p /data/iptv /run/nginx \
    && chown -R www-data:www-data /data /var/www/html

VOLUME ["/data"]
EXPOSE 19928

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD wget -Y off -q -O /dev/null "http://127.0.0.1:${PORT:-19928}/healthz" \
        && wget -Y off -q -O - "http://127.0.0.1:${PORT:-19928}/iptv/?m3u=proxy" | grep -q '#EXTINF' \
        || exit 1

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
