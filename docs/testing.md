# 测试与构建

本项目维护当前版本的全新安装和日常使用。从旧版迁移、数据转换和兼容性验证由站点管理员自行处理。

在源码仓库使用 PHP 8.3（含 `mbstring` 和 `pdo_sqlite`）、Composer、Node.js 22、Python 3 和 Git。与 GitHub Actions 相同的检查可在 Linux 下执行。

```bash
composer install
npm ci
composer format:check
npm run format:check
python3 tools/build.py --check
composer test
npm test
python3 -m unittest discover -s tests -p 'test_publish.py' -v
npx playwright install --with-deps chromium
npm run test:browser
python3 tools/build.py --check --package
```

修改控制台的 JS 或 CSS 后，先执行 `python3 tools/build.py` 更新页面中的文件摘要。打包结果位于 `dist/<版本>/`，包括插件 ZIP、源码 ZIP 和 `SHA256SUMS`。

## 验证范围

- GitHub Actions 先核对控制台资源摘要并构建安装包，随后从安装 ZIP 解压 `FriendInvite/`，用包内的插件运行下面的测试。在空 SQLite 库中验证建表与启用后，可以沿用同一安装检查邀请创建、注册领取和领取通知。[Tests 工作流](../.github/workflows/test.yml)
- PHPUnit 在 Laravel 12 与 SQLite 上加载固定版本的 XBoard 注册服务、用户观察者和管理中间件，验证一次性领取、事务回滚、并发注册、权限、套餐期限和邀请备注。原生接口的测试样本见[来源说明](../tests/upstream/README.md)。
- 机器人测试用模拟的 Telegram 响应验证绑定、私聊发邀、快捷复用、重复投递和断线恢复。DOM 与 Chromium 测试加载实际控制台，检查页面、邀请状态筛选和设置交互。
- 本地原生注册样本对应 `4f48e61`，本版 XBoard 构建基线为 `d826a3b`。发布测试使用临时 Git 仓库及模拟的 GitHub API，验证发布基准、身份、重试和附件校验。
- 在目标站点检查真实数据库、常驻进程、注册链接主题和 Telegram Webhook，步骤见[运行与验收](operations.md)。
