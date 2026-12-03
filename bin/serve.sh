#!/usr/bin/env bash
# 启动植保无人机作业助手（PHP 内置服务器，零依赖，适合内网/离线演示）。
# 用法：bin/serve.sh [端口]   默认 8917
set -euo pipefail
cd "$(dirname "$0")/.."
PORT="${1:-8917}"
echo "WAM 植保无人机作业助手 → http://127.0.0.1:${PORT}/"
echo "按 Ctrl+C 停止。"
exec php -S "127.0.0.1:${PORT}" -t public public/index.php
