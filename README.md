# 华视界中国频道订阅服务

把 huashijie.tv 的「中国 / China」分组频道整理成可直接导入播放器的订阅源，并以 HTTP 服务方式持续提供。程序仅依赖 Python 标准库，镜像无需安装任何第三方包。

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
  ghcr.io/gxnas/huashijie:latest
```

启动后访问 `http://127.0.0.1:19928/` 查看首页，`http://127.0.0.1:19928/all.m3u` 获取订阅。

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
    restart: unless-stopped
```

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
| `PORT` / `SERVER_PORT` | 监听端口，优先级低于 `--port` | 19928 |
| `TZ` | 日志时区 | Asia/Shanghai |

示例：改成 30 分钟刷新一次、端口 20000：

```bash
docker run -d --name huashijie \
  -p 20000:20000 \
  -e PORT=20000 \
  -v "$(pwd)/data:/data" \
  ghcr.io/gxnas/huashijie:latest \
  python3 /app/huashijie.py --bind 0.0.0.0 --port 20000 --interval 1800 --data-dir /data
```

> 变更端口时请同时设置 `PORT`，使容器内置健康检查使用相同的端口。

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

## 本地运行与自行构建

源码只有一个文件，本地运行不需要安装依赖：

```bash
python3 huashijie.py --port 19928 --bind 0.0.0.0
```

自行构建镜像：

```bash
docker build -t huashijie:local .
```

## 镜像是怎么发布的

仓库中的 `.github/workflows/docker-publish.yml` 会在 `main` 分支收到推送、打 `v*` 标签或手动触发时执行构建，并把镜像推送到 `ghcr.io/gxnas/huashijie:latest`。拉取请求只做构建验证，不推送镜像。

如果首次发布遇到权限错误（403 / denied），到仓库 Settings → Actions → General → Workflow permissions 勾选 `Read and write permissions` 后重新运行即可。

## 说明与免责

频道数据来自第三方公开接口，上游结构或地址变化可能导致抓取失败。源码中未附带开源许可证声明，使用前请自行确认授权；请仅用于个人学习与研究，并遵守相关网站条款及所在地法律法规。
