# 华视界 + IPTV 港台频道代理

单容器、单端口（19928）同时提供两套服务，镜像由 GitHub Actions 构建发布到 `ghcr.io/gxnas/huashijie:latest`（amd64 + arm64）：

| 路径 | 服务 |
| --- | --- |
| `/`、`/all.m3u`、`/live/<id>.m3u8`、`/status` | 原华视界「中国 / China」订阅（huashijie.py，路径与旧版一致） |
| `/iptv/`、`/iptv/?m3u=proxy` | IPTV 港台/电影频道 353 路 HLS 反向代理（iptv/*.php，原 VPS 部署包容器化） |

把 huashijie.tv 的「中国 / China」分组频道整理成可直接导入播放器的订阅源，并以 HTTP 服务方式持续提供。

## 它能做什么

- **定时抓取**：后台线程按设定间隔重新拉取频道列表与详情，默认每小时一次。
- **变更跟踪**：只比较播放地址字符串，记录新增、删除、地址变化，保留最近 100 条历史；不追踪每次播放临时签发的最终地址。
- **双模式订阅**：直链模式给出上游播放地址；本机模式给出自身的 `/live/<id>.m3u8` 跳转地址，上游地址变动后无需重新导入订阅。
- **缓存兜底**：抓取结果写入数据目录，服务启动时先读缓存，重启后立即可用。
- **状态可观测**：`/status` 返回频道数量、上次/下次刷新时间、刷新次数、最近变更与错误信息。

## 快速开始

### 直接运行镜像

```bash
docker run -d \
  --name huashijie \
  -p 19928:19928 \
  -v "$(pwd)/data:/data" \
  -e IPTV_UP_UID="<原 channels.php 里的 UP_UID>" \
  ghcr.io/gxnas/huashijie:latest
```

启动后访问 `http://127.0.0.1:19928/` 查看华视界首页，`http://127.0.0.1:19928/all.m3u` 获取中国频道订阅；
`http://127.0.0.1:19928/iptv/?m3u=proxy` 获取港台/电影 353 路代理列表（推荐填进播放器），
`http://127.0.0.1:19928/iptv/?m3u=direct` 为 302 直连列表。

> **IPTV_UP_UID 必填**：它是上游凭据，仓库和镜像都是公开的，所以代码里不再写死，只能通过环境变量注入。
> 不填时 `/iptv/` 列表能看、点播返回 500，面板首页也会提示。

> 首次启动需要联网抓取上游数据；抓到结果之前，订阅接口返回 503。

### Docker Compose

```yaml
services:
  huashijie:
    image: ghcr.io/gxnas/huashijie:latest
    container_name: huashijie
    ports:
      - "19928:19928"
    volumes:
      - ./data:/data
    environment:
      TZ: Asia/Shanghai
      IPTV_UP_UID: "在这里填原 UP_UID"
      IPTV_ALLOW_ANY: "false"
    restart: unless-stopped
```

仓库根目录的 `docker-compose.yml` 就是这份配置。NAS 上旧版升级：compose 里加上 `IPTV_UP_UID`，
然后 `docker compose pull && docker compose up -d`，端口映射和 `/data` 卷都不用改，
旧订阅地址不变，新列表用 `http://NAS_IP:19928/iptv/?m3u=proxy`。

### 一次性导出订阅文件

```bash
docker run --rm \
  -v "$(pwd)/data:/data" \
  ghcr.io/gxnas/huashijie:latest \
  python3 /app/huashijie.py --dump --out-dir /data
```

输出文件为 `data/huashijie-china.m3u` 和 `data/huashijie-china.json`。

## 配置说明

容器内默认绑定 `0.0.0.0`，数据目录为 `/data`，监听端口 `19928`，刷新间隔 `3600` 秒。

| 命令行参数 | 作用 | 默认值 |
| --- | --- | --- |
| `--port` | 监听端口 | 19928 |
| `--bind` | 监听地址 | 容器内为 0.0.0.0 |
| `--interval` | 刷新间隔（秒） | 3600 |
| `--data-dir` | 缓存写出目录 | /data |
| `--out-dir` | `--dump` 的输出目录 | 同数据目录 |
| `--dump` | 只抓一次并写文件后退出 | 关闭 |

| 环境变量 | 作用 | 默认值 |
| --- | --- | --- |
| `IPTV_UP_UID` | IPTV 上游 UID（原 channels.php 的 UP_UID），点播必填 | 无 |
| `IPTV_ALLOW_ANY` | `1` 时允许代理任意公网 m3u8；默认只放行白名单/动态节点 | `false` |
| `IPTV_UP_API` | 上游 p3.php 地址（原 channels.php 的 UP_API），一般不用填 | 原包地址 |
| `IPTV_PROXY_UA` | 回源 User-Agent（原 PROXY_UA），一般不用填 | `okhttp/3.14.9` |
| `PORT` | 容器内 nginx 监听端口（映射端口随之改） | 19928 |
| `HUASHIJIE_INTERVAL` | 华视界刷新间隔（秒） | 3600 |
| `TZ` | 日志时区 | Asia/Shanghai |

示例：改成 30 分钟刷新一次、端口 20000：

```bash
docker run -d --name huashijie \
  -p 20000:20000 \
  -e PORT=20000 \
  -e HUASHIJIE_INTERVAL=1800 \
  -e IPTV_UP_UID="<原 UP_UID>" \
  -v "$(pwd)/data:/data" \
  ghcr.io/gxnas/huashijie:latest
```

> 不要把 19928 直接暴露到公网：`/iptv/proxy.php` 是反向代理，公网开放会被人当跳板蹭流量。
> 只在内网用，或前面加带鉴权的反向代理。

## HTTP 接口

| 路径 | 返回 |
| --- | --- |
| `/`、`/index.html` | 首页：频道列表、刷新时间、最近变更 |
| `/all.m3u` | 订阅文件，条目为上游直链 |
| `/all.m3u?local=1` | 订阅文件，条目为本机跳转地址 |
| `/huashijie.m3u`、`/china.m3u` | 与 `/all.m3u` 相同 |
| `/channels.json` | 全部频道 JSON 数据 |
| `/live/<id>.m3u8` | 302 跳转到该频道当前播放地址 |
| `/status` | 运行状态 JSON |
| `/refresh` | 立即刷新（GET/POST 均可），返回本次变更 |
| `/iptv/` | IPTV 频道面板（353 路） |
| `/iptv/?m3u=proxy` | 353 路代理列表，m3u8 与分片都经本机 |
| `/iptv/?m3u=direct` | 353 路直连列表（302 到上游） |
| `/iptv/proxy.php?ch=<slug>` | 单路代理，返回重写后的 m3u8 |
| `/healthz` | 健康检查 |

IPTV 诊断脚本不在 Web 上开放（防被当跳板），在容器里跑：

```bash
docker exec huashijie php /var/www/html/iptv/diag.php        # 单路链路诊断
docker exec huashijie php /var/www/html/iptv/check.php       # 出口自检
docker exec huashijie php /var/www/html/iptv/warmup.php 50   # 预热前 50 路清单缓存
```

缓存都在 `/data` 卷里：华视界的 `huashijie-china.*` 在根目录，IPTV 清单/分片缓存在 `iptv/` 子目录。

## 本地运行与自行构建

华视界源码只有一个文件，本地运行不需要安装依赖：

```bash
python3 huashijie.py --port 19928 --bind 0.0.0.0
```

自行构建镜像：

```bash
docker build -t huashijie:local .
```

## 镜像是怎么发布的

仓库中的 `.github/workflows/docker-publish.yml` 会在 `main` 分支收到推送、打 `v*` 标签或手动触发时执行构建：先单架构构建并跑冒烟测试（`/status`、`/iptv/?m3u=proxy` 353 路、诊断脚本 404），通过后再把 amd64 + arm64 多架构镜像推送到 `ghcr.io/gxnas/huashijie:latest`。拉取请求只做构建与冒烟验证，不推送镜像。

如果首次发布遇到权限错误（403 / denied），到仓库 Settings → Actions → General → Workflow permissions 勾选 `Read and write permissions` 后重新运行即可。

## 说明与免责

频道数据来自第三方公开接口，上游结构或地址变化可能导致抓取失败。源码中未附带开源许可证声明，使用前请自行确认授权；请仅用于个人学习与研究，并遵守相关网站条款及所在地法律法规。
