#!/usr/bin/env bash
# 运行离线校验测试（几何内核、地块台账、四块地端到端规划、口语 Agent）。
set -euo pipefail
cd "$(dirname "$0")/.."
exec php tests/run_tests.php "$@"
