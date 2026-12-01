# 华视界中国频道订阅服务 —— 轻量运行镜像
FROM python:3.13-alpine

# 程序内部使用 time.localtime 输出日志，统一为北京时间；
# 关闭 .pyc 写入并让日志不缓冲，便于容器直接查看输出。
ENV TZ=Asia/Shanghai \
    PYTHONUNBUFFERED=1 \
    PYTHONDONTWRITEBYTECODE=1

RUN apk add --no-cache tzdata \
    && cp /usr/share/zoneinfo/Asia/Shanghai /etc/localtime \
    && echo "Asia/Shanghai" > /etc/timezone

WORKDIR /app
COPY huashijie.py /app/huashijie.py

# 缓存落盘目录：挂载卷后重启可立即提供数据，无需等待首次抓取
RUN mkdir -p /data
VOLUME ["/data"]

# 容器内监听 0.0.0.0，外部才能通过端口映射访问
EXPOSE 19928

HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
    CMD wget -q -O /dev/null "http://127.0.0.1:${PORT:-19928}/status" || exit 1

CMD ["python3", "/app/huashijie.py", "--bind", "0.0.0.0", "--data-dir", "/data"]
