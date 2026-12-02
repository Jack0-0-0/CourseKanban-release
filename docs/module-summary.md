# 课程项目协作看板与进度管理系统 —— 个人模块开发总结文档（小武）

> **模块范围**：要求 2（任务看板：待办/进行中/完成、优先级、截止日期）+ 要求 3（任务评论、附件、通知与燃尽图）  
> **插件路径**：`kanboard/plugins/CourseKanban/`  
> **核心原则**：零核心源码侵入（`kanboard/app/` 零改动）、零新建私有数据表（全部复用原生表与元数据表）、全界面简体中文。

---

## 一、模块定位与实现总览

本模块基于 Kanboard 插件机制（容器服务覆盖、事件监听、Template Hook、模板覆写与自定义 Controller/Helper/Model）实现课程项目协作看板与进度可视化全流程，主要解决原生 Kanboard 在课程团队协作场景下的六大痛点：

1. **看板列与状态割裂**：默认英文四列改造为中文三列（`待办 / 进行中 / 完成`），并将“任务完成”与“归档关闭”解耦——拖入【完成】列写入完成时间但保持看板可见（`is_active = 1`），拖出自动恢复未完成。
2. **优先级与截止信息不直观**：全系统锁定 `1(低) ~ 3(高)` 优先级，卡片改造为中文彩色徽章与动态截止状态标签，并提供 5 个一键快捷筛选按钮。
3. **角色权限边界不严谨**：补齐观察者只读隔离、员工/观察者可查看燃尽图（员工可刷新当日统计），以及**普通员工不可改变项目启闭状态或任务完成状态（仅项目管理员/系统管理员可操作）**的完整前后端权限控制。
4. **缺乏主动截止预警**：新用户默认开启站内通知；提供 48 小时临期与已逾期扫描（CLI + 懒触发 + 手动检测）、`task_has_metadata` 防重、顶部红点角标与已读历史归档。
5. **评论 `@` 与中文附件体验问题**：补充中文文案与 `@用户名` 高亮，修复中文文件名下载乱码（RFC 5987 UTF-8 `Content-Disposition`），补充课程常用格式与大小上限提示。
6. **燃尽图无任务时空白且未剔除完成列**：复用 `project_daily_column_stats` 实现“按任务数量 / 按复杂度”双口径切换，显式剔除【完成】列，支持理想参考线、无日期自动兜底、中文偏差结论与当日快照实时刷新。

---

## 二、核心功能模块详解

### 1. 课程看板定制、状态解耦与交互优化
- **默认三列与项目周期**：
  - [Plugin.php](../kanboard/plugins/CourseKanban/Plugin.php) 在 `onStartup()` 中初始化 `application_language = zh_CN`、`board_columns = 待办,进行中,完成`、`notifications_enabled = 1`。
  - [CourseProjectModel.php](../kanboard/plugins/CourseKanban/Model/CourseProjectModel.php) 覆写 `create()`，强制锁定 `priority_start = 1`、`priority_end = 3`、`priority_default = 1`，并兼容保存 `start_date` / `end_date`。
- **拖拽完成态解耦**：
  - [CourseColumnSyncModel.php](../kanboard/plugins/CourseKanban/Model/CourseColumnSyncModel.php) 监听 `TaskModel::EVENT_MOVE_COLUMN` 与 `TaskModel::EVENT_CREATE`。
  - 拖入【完成】列（支持标题 `完成`、`已完成`、`Done/done`）时写入 `date_completed` 并保持 `is_active = 1`，同时清理该任务未读预警与防重标记；拖出时清空 `date_completed` 并重新同步预警。
- **轻量拖拽同步控制器与前端乐观更新**：
  - [CourseBoardController.php](../kanboard/plugins/CourseKanban/Controller/CourseBoardController.php) 提供 `moveTask()` 轻量 JSON 接口，避免整页重绘。
  - [course-kanban.js](../kanboard/plugins/CourseKanban/Asset/js/course-kanban.js) 实现列配色/计数乐观更新、按优先级与临近截止时间列内排序、失败精准回滚及轻量提示条。
- **卡片信息重构与快捷筛选**：
  - [CourseTaskHelper.php](../kanboard/plugins/CourseKanban/Helper/CourseTaskHelper.php) 统一优先级映射（`1=低`、`2=中`、`3=高`，`0` 兜底为低）与 `getDueBadgeInfo()` 动态截止状态计算。
  - [CourseTaskDueFilter.php](../kanboard/plugins/CourseKanban/Filter/CourseTaskDueFilter.php) 扩展 `course_due:due_soon` 与 `course_due:overdue` 词法筛选，自动排除已完成与已归档任务。
  - [quick_filters.php](../kanboard/plugins/CourseKanban/Template/board/quick_filters.php) 提供【全部 / 只看我的 / 高优先级 / 即将逾期 / 已逾期】快捷筛选与【新建任务】入口。

### 2. 多角色权限边界控制
- **ACL 映射（[Plugin.php](../kanboard/plugins/CourseKanban/Plugin.php)）**：
  - `CourseBoardController::*` → `Role::PROJECT_MEMBER`（阻止观察者直调拖拽接口）。
  - `CourseAnalyticController::burndown` → `Role::PROJECT_VIEWER`（普通员工与观察者均可查看燃尽图）。
  - `CourseAnalyticController::refreshStats` → `Role::PROJECT_MEMBER`（员工与管理员可刷新当日统计，观察者不可操作）。
- **完成态与项目状态边界（[CourseProjectRoleHelper.php](../kanboard/plugins/CourseKanban/Helper/CourseProjectRoleHelper.php)）**：
  - 仅系统管理员（`isAdmin()`）或项目管理员（`Role::PROJECT_MANAGER`）可执行完成态变更：
    - 普通员工（`Role::PROJECT_MEMBER`）**不可**将任务拖入/拖出【完成】列、**不可**拖动【完成】列内卡片、**不可**直接在【完成】列新建任务（[CourseTaskHelper.php](../kanboard/plugins/CourseKanban/Helper/CourseTaskHelper.php) 自动从下拉选项隐藏【完成】列）、**不可**关闭/重开任务（`TaskStatusController` / `BoardPopoverController`）、**不可**删除已完成/已归档任务、**不可**开启/关闭整个项目（`ProjectStatusController`）。
    - 普通员工仍可在【待办】↔【进行中】之间自由拖拽、新建任务、评论 `@`、上传下载附件及查看/刷新燃尽图。
  - 对应视图层 [burndown_tab.php](../kanboard/plugins/CourseKanban/Template/project_header/burndown_tab.php)、[burndown.php](../kanboard/plugins/CourseKanban/Template/analytic/burndown.php)、[sidebar.php](../kanboard/plugins/CourseKanban/Template/analytic/sidebar.php) 与后端权限保持一致。

### 3. 截止日期主动预警与站内通知中心
- **新用户默认开启通知**：[CourseUserModel.php](../kanboard/plugins/CourseKanban/Model/CourseUserModel.php) 在用户创建时自动设置 `notifications_enabled = 1` 并启用 `WebNotification` / `MailNotification`。
- **扫描与防重逻辑（[CourseDeadlineScannerModel.php](../kanboard/plugins/CourseKanban/Model/CourseDeadlineScannerModel.php)）**：
  - 扫描未关闭且未完成的任务：截止剩余 `<= 48 小时` 触发 `course.task.due_soon`，超过截止时间触发 `course.task.overdue`。
  - 推送对象为任务负责人（无负责人时给创建人）及项目管理员（`Role::PROJECT_MANAGER`），自动跳过已禁用用户。
  - 防重键 `course_alert_due_soon_due` / `course_alert_overdue_due` 存入原生 `task_has_metadata`，绑定任务的 `date_due` 时间戳，修改截止日期后自动允许重新预警。
- **双/三触发保障**：
  - CLI 定时命令：[CheckDeadlinesCommand.php](../kanboard/plugins/CourseKanban/Console/CheckDeadlinesCommand.php)（`./cli course:check-deadlines`）。
  - 前端节流懒触发与手动检测：[CourseNotificationController.php](../kanboard/plugins/CourseKanban/Controller/CourseNotificationController.php)（`lazySync` 5 分钟节流、`checkNow` 手动扫描）。
- **通知渲染与防误触历史归档**：
  - [CourseEventBuilder.php](../kanboard/plugins/CourseKanban/EventBuilder/CourseEventBuilder.php) + [CourseNotificationModel.php](../kanboard/plugins/CourseKanban/Model/CourseNotificationModel.php) 解析中文预警标题与跳转任务 ID，杜绝空白通知。
  - [CourseUserUnreadNotificationModel.php](../kanboard/plugins/CourseKanban/Model/CourseUserUnreadNotificationModel.php) 在单条已读/一键全部已读时将记录归档至原生 `user_has_metadata`（最多保留 30 条），支持弹窗查看与清空历史。

### 4. 评论优化、中文附件防乱码与表单精简
- **评论**：[task_comments/show.php](../kanboard/plugins/CourseKanban/Template/task_comments/show.php) 补全中文空状态与 `@用户名` 提醒提示，前端脚本对评论中的 `@提及` 做视觉高亮。
- **附件**：[CourseResponse.php](../kanboard/plugins/CourseKanban/Http/CourseResponse.php) 覆写 `withFileDownload()`，输出 ASCII 回退名 + `filename*=UTF-8''...`（RFC 5987）；[task_file/create.php](../kanboard/plugins/CourseKanban/Template/task_file/create.php) 补充常用课程文件格式与单文件大小上限提示。
- **精简任务表单**：[task_form/simplified.php](../kanboard/plugins/CourseKanban/Template/task_form/simplified.php) 将高频成对字段置于首屏，低频字段折叠进高级选项，并保留原生 `template:task:form:*` Hook。

### 5. 双口径燃尽图算法与可视化
- **算法模型（[CourseBurndownModel.php](../kanboard/plugins/CourseKanban/Model/CourseBurndownModel.php)）**：
  - **双口径**：复用 `project_daily_column_stats` 的 `total`（任务数量，默认）与 `score`（复杂度）。
  - **显式剔除【完成】列**：聚合历史快照时跳过【完成】列 ID；计算当日实时剩余工作量时同时剔除 `is_active = 0`、`date_completed > 0` 与处于【完成】列的任务。
  - **理想参考线与兜底**：优先取项目 `start_date` ~ `end_date`；未填写时自动降级取“首个任务创建日期”至“最晚截止日期或今日”。
  - **中文偏差结论**：自动输出“超前 / 滞后 / 基本一致”量化提示。
- **控制器与前端图表**：[CourseAnalyticController.php](../kanboard/plugins/CourseKanban/Controller/CourseAnalyticController.php) + [burndown.php](../kanboard/plugins/CourseKanban/Template/analytic/burndown.php) + [course-kanban.js](../kanboard/plugins/CourseKanban/Asset/js/course-kanban.js) 注册 `course-project-burndown` C3 组件，支持口径一键切换、日期重算与实时刷新当日快照。

---

## 三、插件文件与扩展清单

### 1. 插件目录文件（共 43 个文件，不含 `.phpunit.result.cache`）
- **入口与语言**：`Plugin.php`、`Locale/zh_CN/translations.php`
- **模型（Model）**：`CourseBurndownModel.php`、`CourseColumnSyncModel.php`、`CourseDeadlineScannerModel.php`、`CourseNotificationModel.php`、`CourseProjectModel.php`、`CourseUserModel.php`、`CourseUserUnreadNotificationModel.php`
- **控制器与命令**：`Controller/CourseAnalyticController.php`、`Controller/CourseBoardController.php`、`Controller/CourseNotificationController.php`、`Console/CheckDeadlinesCommand.php`
- **辅助类、过滤器、事件与 HTTP**：`Helper/CourseProjectRoleHelper.php`、`Helper/CourseTaskHelper.php`、`Helper/CourseNotificationHelper.php`、`Filter/CourseTaskDueFilter.php`、`EventBuilder/CourseEventBuilder.php`、`Http/CourseResponse.php`
- **视图模板（Template）**：`analytic/burndown.php`、`analytic/sidebar.php`、`board/quick_filters.php`、`board/task_status_badges.php`、`header/notification_dropdown.php`、`header/notification_history.php`、`header/user_notifications.php`、`project_creation/create.php`、`project_header/burndown_tab.php`、`task/details.php`、`task_comments/show.php`、`task_creation/show.php`、`task_file/create.php`、`task_form/simplified.php`、`task_modification/show.php`
- **前端资源（Asset）**：`Asset/css/course-kanban.css`、`Asset/js/course-kanban.js`
- **演示脚本与单测**：`Scripts/seed_course_demo.php`、`phpunit.xml`、`Test/bootstrap.php`、`Test/CourseAcceptanceIntegrationTest.php`、`Test/CourseBurndownTest.php`、`Test/CourseDeadlineAlertTest.php`、`Test/CoursePermissionTest.php`

### 2. 复用的原生数据表（零新建表）
- `projects`（含 `start_date`、`end_date`、`priority_start`、`priority_end`、`priority_default`）
- `columns`（默认生成 `待办 / 进行中 / 完成`）
- `tasks`（使用 `is_active` 区分在看板/归档，使用 `date_completed` 标记完成态）
- `task_has_metadata`（记录 `course_alert_due_soon_due`、`course_alert_overdue_due` 防重标记）
- `user_has_unread_notifications`（写入未读通知）与 `user_has_metadata`（归档已读通知历史 `course_notification_history`）
- `project_daily_column_stats`（燃尽图按列每日 `total` 与 `score` 快照）
- `settings`（`course_kanban_initialized`、`course_last_deadline_scan` 等）

---

## 四、运行、演示与测试验证方式

```powershell
# 1. 重置干净的演示数据（保留 admin 管理员 与 teammate / 123456 普通员工）
php kanboard/plugins/CourseKanban/Scripts/seed_course_demo.php

# 2. 手动执行截止日期预警 CLI 扫描
php kanboard/cli course:check-deadlines

# 3. 仅运行本插件 PHPUnit 自动化测试（使用内存数据库避免污染演示库）
cd kanboard
$env:DB_FILENAME = ':memory:'
php ..\phpunit.phar --bootstrap plugins/CourseKanban/Test/bootstrap.php plugins/CourseKanban/Test
```

当前最新回归结果：**19 个测试用例、198 个断言全部 PASSED**（覆盖默认三列与优先级、拖拽解耦、快捷筛选、主动预警与防重、评论 `@` 与中文附件响应头、燃尽图双口径与兜底、多角色权限隔离）。
