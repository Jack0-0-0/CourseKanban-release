# 课程项目协作看板与进度管理系统 —— 团队集成与交接对接文档

> **对接适用对象**：小李（项目创建/角色/邀请）、小姚（Git 提交记录/成员贡献）、小王（项目周报/进度统计）  
> **插件目录**：`kanboard/plugins/CourseKanban/`（分支：`feat/course-kanban`）  
> **总原则**：`CourseKanban` 已实现 **0 修改 `kanboard/app/` 核心源码、0 新建私有表**。其他模块开发与联调时，请尽量同样以独立插件 + Hook / 原生表的方式接入，避免合并冲突。

---

## 一、全局约定与合并防冲突红线

### 1. 容器与模板覆写占用清单（⚠️ 请勿重复覆写）
`CourseKanban` 在 [Plugin.php](../kanboard/plugins/CourseKanban/Plugin.php) 中已注册/覆写了以下容器键与模板。**如果其他插件再次直接覆写同一键名，后加载的插件会覆盖前一个插件的逻辑**：

- **容器 Model / 服务覆写**：
  - `$container['projectModel']` → `CourseProjectModel`
  - `$container['userModel']` → `CourseUserModel`
  - `$container['notificationModel']` → `CourseNotificationModel`
  - `$container['userUnreadNotificationModel']` → `CourseUserUnreadNotificationModel`
  - `$container['response']` → `CourseResponse`
- **Helper 覆写**：
  - `$this->helper->register('task', ...)` → `CourseTaskHelper`
  - `$this->helper->register('projectRole', ...)` → `CourseProjectRoleHelper`
- **模板覆写（`setTemplateOverride`）**：
  - `project_creation/create`
  - `analytic/sidebar`、`analytic/burndown`
  - `header/user_notifications`
  - `task/details`、`task_creation/show`、`task_modification/show`、`task_comments/show`、`task_file/create`

> **建议**：其他模块如需在以上页面加字段或区块，请优先使用 Kanboard 的 **Template Hook**（`$this->template->hook->attach(...)`），不要再用 `setTemplateOverride` 整页覆盖。

### 2. 新增文件 Git 提交提醒
`kanboard/plugins/.gitignore` 默认规则可能忽略插件目录下的新文件。新增插件文件或后续合并代码时，若 `git status` 未追踪到新文件，请使用 `git add -f plugins/CourseKanban/...` 或检查插件目录追踪状态。

---

## 二、分角色对接指南

### 1. 对接 小李（要求 1：创建课程项目、成员角色与邀请机制）

#### 已为你自动衔接的能力
- **新建项目自动初始化**：只要走原生 `$this->projectModel->create(...)`，[CourseProjectModel.php](../kanboard/plugins/CourseKanban/Model/CourseProjectModel.php) 会自动生成中文三列（`待办 / 进行中 / 完成`）、锁定优先级 `1~3`，并保存 `start_date` / `end_date`。
- **新用户/邀请成员自动开启通知**：只要走原生 `$this->userModel->create(...)`，[CourseUserModel.php](../kanboard/plugins/CourseKanban/Model/CourseUserModel.php) 会自动写入 `notifications_enabled = 1` 并启用 Web/Mail 通知类型。
- **角色权限体系已锁定**：[CourseProjectRoleHelper.php](../kanboard/plugins/CourseKanban/Helper/CourseProjectRoleHelper.php) 已落地以下权限边界：
  - **系统管理员（`APP_ADMIN`）/ 项目管理员（`Role::PROJECT_MANAGER`）**：全权限（含拖入/拖出【完成】列、关闭/重开任务、开启/关闭项目、查看与刷新燃尽图）。
  - **普通员工（`Role::PROJECT_MEMBER`）**：可拖拽【待办】↔【进行中】、新建/编辑任务、评论 `@`、上传下载附件、查看并刷新燃尽图；**不可**将任务移入/移出【完成】列、不可直接建在【完成】列、不可关闭/重开任务、不可开启/关闭项目。
  - **观察者（`Role::PROJECT_VIEWER`）**：仅可只读浏览看板、任务详情与燃尽图（无“刷新当日统计”权限，不可拖拽或写操作）。

#### ⚠️ 需要与小李确认/注意的点
1. **项目创建表单扩展**：[project_creation/create.php](../kanboard/plugins/CourseKanban/Template/project_creation/create.php) 已保留原生 `template:project:creation:form` Hook，如需追加课程字段请直接挂该 Hook，不要另行覆写 `project_creation/create`。
2. **若新增自定义项目角色**：Kanboard 默认把所有“非内置三角色”的自定义项目角色按 `Role::PROJECT_MEMBER` 处理。如果你新增了诸如“助教/组长”等自定义角色且需要赋予其“标记任务完成”权限，请联系同步修改 `CourseProjectRoleHelper::canManageCompletion()`。
3. **测试普通成员创建项目权限**：注意 Kanboard 原生限制仅 `APP_MANAGER` 及以上全站角色可创建团队项目（普通 `APP_USER` 仅能建个人项目或作为 `PROJECT_MEMBER` 被拉入团队项目）。

---

### 2. 对接 小姚（要求 4：与 Git 提交记录关联，展示成员贡献）

#### 已预留的干净挂载点
- **任务详情页底部 Hook**：`CourseKanban` **未覆写** `task/show` 主模板，[kanboard/app/Template/task/show.php#L53](../kanboard/app/Template/task/show.php#L53) 末尾的 `template:task:show:bottom` 保持完全原样，可直接挂载“关联 Git 提交记录”展示区块。
- **任务摘要细节 Hook**：[details.php](../kanboard/plugins/CourseKanban/Template/task/details.php) 完整保留了 `template:task:details:top`、`first-column`、`second-column`、`third-column`、`fourth-column`、`bottom`。
- **项目顶部视图标签 Hook**：如需增加“成员贡献 / Git 统计”独立页面，可挂载 `template:project-header:view-switcher`，与 `CourseKanban` 的 `burndown_tab.php` 同 Hook 并列显示，互不冲突。

#### 推荐接入示例
```php
// 在你的插件 initialize() 中直接挂载，无需改动任何模板覆写
$this->template->hook->attach('template:task:show:bottom', 'YourPlugin:task/git_commits');
$this->template->hook->attach('template:project-header:view-switcher', 'YourPlugin:project_header/git_tab');
```

#### ⚠️ 注意事项
- 请**不要**覆写 `task/details` 或 `task/comments/show`，否则会覆盖课程状态标签与 `@` 高亮样式。
- 若你需要在任务创建/编辑表单增加 Git 分支/Issue 关联输入框，可使用 [simplified.php](../kanboard/plugins/CourseKanban/Template/task_form/simplified.php#L87-L111) 中预留的 `template:task:form:first-column` ~ `third-column` 或 `template:task:form:bottom-before-buttons`。

---

### 3. 对接 小王（要求 5：项目周报与进度统计）

#### ⚠️ 最关键约定：统一“任务已完成”数据口径
为了防止任务拖入【完成】列后在看板上消失，`CourseKanban` 将**完成**与**归档**解耦：
- 任务被管理员拖入【完成】列时：**`is_active = 1` 且 `date_completed > 0`**；
- 任务被管理员真正归档关闭时：**`is_active = 0`**。

因此，你在编写**项目周报 / 完成率 / 进度统计**查询时，**严禁只用 `is_active = 0` 判断已完成**，否则看板【完成】列里的任务会全部漏统计！请统一采用以下口径：

- **已完成任务判定**：
  `is_active = 0 OR (date_completed IS NOT NULL AND date_completed > 0)`
  （或结合所在列是否为完成列：`CourseColumnSyncModel::isDoneColumnTitle($columnTitle)`）
- **未完成（进行中/待办）任务判定**：
  `is_active = 1 AND (date_completed IS NULL OR date_completed = 0)` 且不在【完成】列。
- **已逾期未完成任务判定**：
  满足“未完成”条件且 `date_due > 0 AND date_due < time()`（即与看板顶部“已逾期”筛选及预警扫描口径 100% 一致）。

#### 可直接复用的服务与数据表
1. **完成列识别与 ID 获取**：
   - `Kanboard\Plugin\CourseKanban\Model\CourseColumnSyncModel::isDoneColumnTitle($title)`（支持 `完成`、`已完成`、`Done`、`done`）
   - `$container['courseColumnSyncModel']->getDoneColumnIds($projectId)`
2. **每日历史统计与实时剩余计算**：
   - 原生表 `project_daily_column_stats` 按 `(day, project_id, column_id)` 存储了每日 `total`（任务数）与 `score`（复杂度之和）。
   - `$container['courseBurndownModel']->build($projectId, $from, $to, $mode)` 可直接获取按日序列、理想线与进度偏差结论；
   - `$container['courseBurndownModel']->refreshTodaySnapshot($projectId)` 可即时刷新当日快照；
   - `CourseBurndownModel::computeCurrentRemaining($tasks, $doneColIds, $mode)` 可直接复用实时剩余工作量计算逻辑。
3. **周报入口挂载建议**：
   - 同理建议挂到 `template:project-header:view-switcher` 或 `template:analytic:sidebar`，与燃尽图平级共存，且注意对 `PROJECT_MEMBER` / `PROJECT_VIEWER` 的权限限制需与 [Plugin.php](../kanboard/plugins/CourseKanban/Plugin.php#L69-L71) 保持一致。

---

## 三、联调环境与验收测试参考

### 1. 默认演示环境与测试账号
运行初始化脚本后即可获得统一可复现的演示项目《软件工程课程设计：协作看板》：
```powershell
php kanboard/plugins/CourseKanban/Scripts/seed_course_demo.php
```
- **管理员账号**：`admin`（全站 `APP_ADMIN` + 项目 `PROJECT_MANAGER`）
- **普通员工账号**：`teammate` / 密码 `123456`（全站 `APP_USER` + 项目 `PROJECT_MEMBER`）

### 2. 联调回归检查清单
- [ ] 全组代码合并后，`kanboard/app/` 无非计划冲突改动；各插件无互相覆盖容器模型或模板。
- [ ] 新建项目自动生成【待办 / 进行中 / 完成】三列，新邀请成员默认能收到站内红点通知。
- [ ] 管理员将任务拖入【完成】列后：燃尽图剩余工作量下降、小王周报完成数同步增加、该任务停止临期/逾期预警。
- [ ] 普通员工无法把任务拖入/拖出【完成】列，无法关闭任务或关闭项目，但可以正常查看并刷新燃尽图。
- [ ] 任务详情页底部正常显示小姚挂载的 Git 提交记录，且与任务评论、中文附件下载互不干扰。
- [ ] 运行插件回归测试全通过：
  ```powershell
  cd kanboard
  $env:DB_FILENAME = ':memory:'
  php ..\phpunit.phar --bootstrap plugins/CourseKanban/Test/bootstrap.php plugins/CourseKanban/Test
  ```
