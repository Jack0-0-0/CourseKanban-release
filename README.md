# 课程项目协作看板与进度管理系统（CourseKanban 交付包）

本目录为整理好的完整项目交付包，包含基于 Kanboard 零核心侵入二次开发的 `CourseKanban` 插件源码、全部项目文档、初始化演示脚本与自动化测试工具，可直接上传 GitHub 或发送给团队成员联调使用。

---

## 一、目录结构说明

```text
CourseKanban-release/
├── .gitignore                        # 防止提交本地 SQLite 数据库、缓存与测试残留
├── README.md                         # 本快速上手说明
├── phpunit.phar                      # PHPUnit 11 测试运行包（开箱直接跑单测）
├── docs/                             # 核心说明与交接文档（与 kanboard/docs/ 同步）
│   ├── module-summary.md             # 个人模块开发总结（实现了什么、文件与数据表清单）
│   ├── team-handoff-guide.md         # 团队集成与交接文档（给小李、小姚、小王的对接说明）
│   └── module-plan.md                # 原模块开发规划方案
└── kanboard/                         # 完整可运行的 Kanboard 项目（app/ 核心源码 0 改动）
    ├── plugins/CourseKanban/         # 课程看板与进度管理独立插件（含测试与演示脚本）
    └── data/                         # 运行时数据目录（仓库中不包含本地 db.sqlite）
```

---

## 二、快速启动（本地预览）

确保本机已安装 PHP 8.x（含 `pdo_sqlite`、`mbstring`、`json` 扩展）。

为避免上传本地会话与实例密钥，仓库中未附带 `kanboard/data/db.sqlite`。首次运行前请先执行演示初始化脚本生成全新本地数据库与示例数据：

```powershell
# 1. 初始化干净的本地演示数据库（含 1 个演示项目、7 张任务、历史燃尽快照与预警通知）
php kanboard/plugins/CourseKanban/Scripts/seed_course_demo.php

# 2. 启动本地服务
cd kanboard
php -S 127.0.0.1:8000
```

浏览器访问 `http://127.0.0.1:8000`，使用内置演示账号登录：
- **项目管理员（组长）**：`admin`（初次安装默认密码为 `admin`）
- **普通员工（组员）**：`teammate` / 密码 `123456`

---

## 三、运行自动化单元测试

```powershell
cd kanboard
$env:DB_FILENAME = ':memory:'
php ..\phpunit.phar --bootstrap plugins/CourseKanban/Test/bootstrap.php plugins/CourseKanban/Test
```

说明：设置 `DB_FILENAME=':memory:'` 可在内存数据库中执行全部 19 项插件测试（198 个断言），不会在本地生成或污染 `kanboard/data/db.sqlite`。

---

## 四、团队对接必读

- **汇报 / 查阅模块功能**：查看 [docs/module-summary.md](docs/module-summary.md)
- **队友合并代码 / 联调接口**：务必先阅读 [docs/team-handoff-guide.md](docs/team-handoff-guide.md)
