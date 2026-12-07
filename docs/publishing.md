# 发布指南

目标仓库为 `crowveil/xboard-friend-invite`。插件版本来自 `FriendInvite/config.json`。本项目维护当前版本的全新安装和日常使用，旧版升级和数据迁移由站点管理员自行处理。

## 准备待审版本

开发前对齐本仓库的远端 `main`，将开发所基于的完整提交 SHA 写入 `RELEASE_BASE`。在已有克隆中可用 `git fetch origin main` 和 `git rev-parse origin/main` 核对基准。

同步更新项目首页、使用手册、CHANGELOG 和 `docs/releases/v<版本>.md`。版本说明记录目标 XBoard 的完整提交号和本版维护范围，发布时作为 GitHub Release 正文。在仓库根目录完成[测试与构建](testing.md)，再核对实际改动。

```sh
git status --short --branch
git diff --stat
git ls-files --others --exclude-standard
python3 tools/check_identity.py
python3 tools/build.py --check --package
```

逐项审阅修改、删除和新文件。暂存拟发布内容后，用 `git diff --cached` 检查完整差异。提交使用仓库级的 `crowveil` 署名和 GitHub noreply 邮箱。运行 `python3 tools/check_identity.py --history` 还可核对现有提交的作者与提交者。

## 从已审阅的提交发布

1. 维护者确认后提交并推送到 `main`。在 GitHub 的 Actions 打开该提交的 **Tests**。工作流先校验源码与控制台资源，构建安装 ZIP，再从 ZIP 解压插件，运行 PHP、前端、浏览器及发布工具测试。
2. 该提交的 Tests 成功后，以 `crowveil` 账号打开 **Actions → Release → Run workflow**，选择 `main`。以下是本版的输入。

   | 字段              | 填写内容                                    |
   | ----------------- | ------------------------------------------- |
   | `version`         | `0.2.0`                                     |
   | `confirmation`    | `PUBLISH v0.2.0`                            |
   | `expected_commit` | 已通过 Tests 的 `main` 提交的完整 40 位 SHA |

3. Release 核对提交、版本、提交人及该提交最近一次 `main` 推送测试的结果，构建并校验附件。工作流创建标签和草稿，上传并重新下载附件核对 SHA-256，随后公开发布。管理员下载 `FriendInvite-<版本>.zip`，开发者下载 `xboard-friend-invite-<版本>-source.zip`，两个 ZIP 共用一份 `SHA256SUMS`。

## 使用发布脚本

维护者也可以在含 Git、Python 3.9+ 和 GitHub CLI 的机器上使用发布脚本。先用 `gh auth status` 核对当前账号为 `crowveil`，并确认有推送工作流的权限。

```sh
bash publish.sh --check
```

本版说明可直接阅读 [v0.2.0](releases/v0.2.0.md)。`--check` 在临时仓库中把源码白名单应用到发布基准，展示将要提交的差异，并检查账号、远端和版本。审阅后执行 `bash publish.sh` 并输入对应的 `PUBLISH v<版本>`，脚本才提交并推送，等待 Tests 成功后触发 Release。

## 中断与重试

Tests 失败时打开该提交的 Actions 日志。临时故障可重跑该次 Tests。若 `main` 已有其他提交，先整合并重新审阅。草稿附件上传中断时，对同一提交重新运行 Release，工作流会核对已有标签与附件，补全缺失的草稿附件。已经公开的版本如需修订，递增版本号并创建新版本说明。
