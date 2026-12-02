<?php
/**
 * 课程演示项目种子数据脚本（清空旧项目/旧任务/旧通知/测试残留，重置为干净可观测演示环境）
 * 用法：php plugins/CourseKanban/Scripts/seed_course_demo.php
 */

use Kanboard\Core\Security\Role;
use Kanboard\Model\ColumnModel;
use Kanboard\Model\ProjectDailyColumnStatsModel;
use Kanboard\Model\ProjectModel;
use Kanboard\Model\TaskModel;
use Kanboard\Model\UserModel;
use Kanboard\Model\UserUnreadNotificationModel;
use Kanboard\Notification\MailNotification;
use Kanboard\Notification\WebNotification;
use Symfony\Contracts\EventDispatcher\Event;

require __DIR__ . '/../../../app/common.php';

$container['dispatcher']->dispatch(new Event(), 'app.bootstrap');

$now = time();
$startDate = date('Y-m-d', strtotime('-7 days', $now));
$endDate = date('Y-m-d', strtotime('+7 days', $now));
$projectName = '软件工程课程设计：协作看板';

echo "正在清空旧数据并初始化干净课程演示环境...\n";

// 0. 强制确保中文三列与通知配置生效
$container['configModel']->save(array(
    'application_language' => 'zh_CN',
    'board_columns' => '待办,进行中,完成',
    'notifications_enabled' => '1',
    'course_kanban_initialized' => '1',
));
$container['memoryCache']->flush();

// 1. 清空原有全部项目、任务、附件、通知与残留测试账号（仅保留 admin 与 teammate）
foreach ($container['projectModel']->getAllIds() as $oldPid) {
    $container['projectModel']->remove((int) $oldPid);
}
$container['db']->table(UserUnreadNotificationModel::TABLE)->remove();
$container['db']->table('user_has_metadata')->eq('name', 'course_notification_history')->remove();
$container['db']->table(ProjectDailyColumnStatsModel::TABLE)->remove();
$container['db']->table('project_activities')->remove();
$container['db']->table('task_has_metadata')->remove();
$container['db']->table('task_has_files')->remove();
$container['db']->table('comments')->remove();
$container['db']->table('tasks')->remove();

// 清理可能残留的本地附件目录（重建空目录）
if (defined('FILES_DIR') && is_dir(FILES_DIR . DIRECTORY_SEPARATOR . 'tasks')) {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(FILES_DIR . DIRECTORY_SEPARATOR . 'tasks', RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $fileInfo) {
        if ($fileInfo->isDir()) {
            @rmdir($fileInfo->getRealPath());
        } else {
            @unlink($fileInfo->getRealPath());
        }
    }
}

// 2. 维护默认管理员 admin 与 1 个普通成员 teammate
$admin = $container['userModel']->getByUsername('admin');
if (empty($admin)) {
    $adminId = (int) $container['userModel']->create(array(
        'username' => 'admin',
        'password' => 'admin',
        'name' => '管理员',
        'email' => 'admin@course.edu.cn',
        'role' => Role::APP_ADMIN,
        'language' => 'zh_CN',
        'notifications_enabled' => 1,
    ));
    $admin = $container['userModel']->getById($adminId);
} else {
    $adminId = (int) $admin['id'];
    $container['db']->table(UserModel::TABLE)->eq('id', $adminId)->update(array(
        'name' => $admin['name'] ?: '管理员',
        'language' => 'zh_CN',
        'notifications_enabled' => 1,
        'is_active' => 1,
    ));
}
$container['userNotificationTypeModel']->saveSelectedTypes($adminId, array(WebNotification::TYPE, MailNotification::TYPE));

$teammate = $container['userModel']->getByUsername('teammate');
if (empty($teammate)) {
    $teammateId = (int) $container['userModel']->create(array(
        'username' => 'teammate',
        'password' => '123456',
        'name' => '协作队友',
        'email' => 'teammate@course.edu.cn',
        'role' => Role::APP_USER,
        'language' => 'zh_CN',
        'notifications_enabled' => 1,
    ));
    $teammate = $container['userModel']->getById($teammateId);
} else {
    $teammateId = (int) $teammate['id'];
    $container['db']->table(UserModel::TABLE)->eq('id', $teammateId)->update(array(
        'name' => '协作队友',
        'role' => Role::APP_USER,
        'language' => 'zh_CN',
        'notifications_enabled' => 1,
        'is_active' => 1,
    ));
}
$container['userNotificationTypeModel']->saveSelectedTypes($teammateId, array(WebNotification::TYPE, MailNotification::TYPE));

// 移除除 admin 和 teammate 以外的所有历史/测试用户
$allUsers = $container['db']->table(UserModel::TABLE)->columns('id', 'username')->findAll();
foreach ($allUsers as $u) {
    $uid = (int) $u['id'];
    if ($uid !== $adminId && $uid !== $teammateId) {
        $container['userModel']->remove($uid);
    }
}

// 3. 创建唯一演示项目：《软件工程课程设计：协作看板》
$projectId = (int) $container['projectModel']->create(array(
    'name' => $projectName,
    'identifier' => 'SE2026',
    'description' => '基于 Kanboard 二次开发的课程项目协作看板与进度管理系统演示项目',
    'start_date' => $startDate,
    'end_date' => $endDate,
    'priority_start' => 1,
    'priority_end' => 3,
    'priority_default' => 1,
), $adminId, true);

if ($projectId <= 0) {
    fwrite(STDERR, "创建演示项目失败。\n");
    exit(1);
}

$container['projectUserRoleModel']->addUser($projectId, $teammateId, Role::PROJECT_MEMBER);

// 4. 获取三列 ID（待办 / 进行中 / 完成）
$columns = $container['columnModel']->getAll($projectId);
$colMap = array();
foreach ($columns as $col) {
    $colMap[$col['title']] = (int) $col['id'];
}
$todoColId = isset($colMap['待办']) ? $colMap['待办'] : (int) $columns[0]['id'];
$wipColId = isset($colMap['进行中']) ? $colMap['进行中'] : (int) $columns[min(1, count($columns) - 1)]['id'];
$doneColId = isset($colMap['完成']) ? $colMap['完成'] : (int) end($columns)['id'];

// 5. 创建 7 张特征鲜明的演示卡片（未完成 5 张 / 12 点复杂度，已完成 2 张 / 4 点复杂度）
$demoTasks = array(
    // 【待办】列（3 张）
    array(
        'title' => '【逾期红标】编写系统接口说明文档',
        'description' => '补充所有 REST/控制器接口参数与返回示例，已超过原定截止时间（演示逾期红标与预警）。',
        'column_id' => $todoColId,
        'owner_id' => $adminId,
        'creator_id' => $adminId,
        'priority' => 3,
        'score' => 3,
        'color_id' => 'red',
        'date_due' => date('Y-m-d H:i', strtotime('-1 day', $now)),
    ),
    array(
        'title' => '【临期橙标】补充燃尽图边界测试用例',
        'description' => '覆盖无起止日期兜底、完成列剔除与双口径统计断言（演示 48h 内临期橙标与预警）。',
        'column_id' => $todoColId,
        'owner_id' => $adminId,
        'creator_id' => $adminId,
        'priority' => 2,
        'score' => 2,
        'color_id' => 'orange',
        'date_due' => date('Y-m-d H:i', strtotime('+1 day', $now)),
    ),
    array(
        'title' => '【队友任务】对接 Git 提交记录展示区',
        'description' => '利用预留的 task:details:bottom 扩展钩子展示关联仓库提交记录，用于验证“只看我的”快捷筛选。',
        'column_id' => $todoColId,
        'owner_id' => $teammateId,
        'creator_id' => $adminId,
        'priority' => 1,
        'score' => 2,
        'color_id' => 'blue',
        'date_due' => date('Y-m-d H:i', strtotime('+5 days', $now)),
    ),
    // 【进行中】列（2 张）
    array(
        'title' => '【评论@示例】优化看板拖拽交互流畅度',
        'description' => '优化跨列拖拽乐观更新与失败回滚体验，下方附带 @admin 协作评论示例。',
        'column_id' => $wipColId,
        'owner_id' => $adminId,
        'creator_id' => $adminId,
        'priority' => 3,
        'score' => 3,
        'color_id' => 'amber',
        'date_due' => date('Y-m-d H:i', strtotime('+3 days', $now)),
    ),
    array(
        'title' => '【中文附件示例】整理系统需求规格说明书',
        'description' => '归档课程设计需求说明书文档，已挂载中文文件名附件用于验证 UTF-8 下载响应头无乱码。',
        'column_id' => $wipColId,
        'owner_id' => $adminId,
        'creator_id' => $adminId,
        'priority' => 2,
        'score' => 2,
        'color_id' => 'purple',
        'date_due' => date('Y-m-d H:i', strtotime('+6 days', $now)),
    ),
    // 【完成】列（2 张，保持 is_active = 1 且已写入 date_completed）
    array(
        'title' => '【已完成】搭建课程看板插件基础架构',
        'description' => '完成 plugins/CourseKanban 零侵入插件目录、容器注册与测试骨架搭建。',
        'column_id' => $doneColId,
        'owner_id' => $adminId,
        'creator_id' => $adminId,
        'priority' => 3,
        'score' => 3,
        'color_id' => 'green',
        'date_due' => date('Y-m-d H:i', strtotime('-3 days', $now)),
        'completed_offset' => -3 * 86400,
    ),
    array(
        'title' => '【已完成】配置中文三列工作流与权限',
        'description' => '默认启用【待办 / 进行中 / 完成】三列与 1~3 优先级口径。',
        'column_id' => $doneColId,
        'owner_id' => $teammateId,
        'creator_id' => $adminId,
        'priority' => 1,
        'score' => 1,
        'color_id' => 'green',
        'date_due' => date('Y-m-d H:i', strtotime('-1 day', $now)),
        'completed_offset' => -1 * 86400,
    ),
);

$createdTaskIds = array();
foreach ($demoTasks as $item) {
    $completedOffset = isset($item['completed_offset']) ? $item['completed_offset'] : null;
    unset($item['completed_offset']);

    $item['project_id'] = $projectId;
    $taskId = (int) $container['taskCreationModel']->create($item);

    $updates = array(
        'is_active' => TaskModel::STATUS_OPEN,
        'date_creation' => strtotime('-7 days', $now),
    );
    if ($completedOffset !== null) {
        $updates['date_completed'] = $now + $completedOffset;
    }
    $container['db']->table(TaskModel::TABLE)->eq('id', $taskId)->update($updates);
    $createdTaskIds[] = $taskId;
}

// 清理建任务过程中触发的常规创建通知，只保留清晰直观的 @提及 与 临期/逾期预警
$container['db']->table(UserUnreadNotificationModel::TABLE)->remove();

// 6. 为第 4 张任务添加包含 @admin 的演示评论（由 teammate 发起，触发站内 @ 提醒）
$commentTaskId = $createdTaskIds[3];
$_SESSION['user'] = $teammate;
$container['commentModel']->create(array(
    'task_id' => $commentTaskId,
    'user_id' => $teammateId,
    'comment' => '@admin 拖拽流畅度与完成态解耦已经联调顺畅，请确认最终验收结果！',
));
unset($_SESSION['user']);

// 7. 为第 5 张任务挂载中文名演示附件
$attachmentTaskId = $createdTaskIds[4];
$demoDocContent = "《软件工程课程设计：协作看板》需求规格说明书（演示附件）\n"
    . "1. 支持默认中文三列（待办 / 进行中 / 完成）与 1~3 优先级。\n"
    . "2. 拖入完成列保持看板可见（is_active=1）并记录完成时间。\n"
    . "3. 支持中文文件名 UTF-8 下载响应头（RFC 5987）。\n";
$container['taskFileModel']->uploadContent(
    $attachmentTaskId,
    '需求规格说明书_演示.txt',
    $demoDocContent,
    false,
    $adminId
);

// 8. 写入过去 7 天平滑递减的历史快照（与当前剩余 5 个未完成任务 / 12 点复杂度自然衔接）
$container['db']->table(ProjectDailyColumnStatsModel::TABLE)->eq('project_id', $projectId)->remove();

$historySnapshots = array(
    // [dayOffset, todoTotal, todoScore, wipTotal, wipScore, doneTotal, doneScore]
    array(-7, 7, 16, 0, 0, 0, 0), // 剩余 7 任务 / 16 复杂度
    array(-6, 6, 14, 1, 2, 0, 0), // 剩余 7 任务 / 16 复杂度
    array(-5, 5, 11, 2, 5, 0, 0), // 剩余 7 任务 / 16 复杂度
    array(-4, 5, 11, 1, 2, 1, 3), // 剩余 6 任务 / 13 复杂度
    array(-3, 4, 9,  2, 4, 1, 3), // 剩余 6 任务 / 13 复杂度
    array(-2, 4, 9,  1, 3, 2, 4), // 剩余 5 任务 / 12 复杂度
    array(-1, 3, 7,  2, 5, 2, 4), // 剩余 5 任务 / 12 复杂度
);

foreach ($historySnapshots as $snap) {
    $day = date('Y-m-d', strtotime($snap[0] . ' days', $now));
    $rows = array(
        array('day' => $day, 'project_id' => $projectId, 'column_id' => $todoColId, 'total' => $snap[1], 'score' => $snap[2]),
        array('day' => $day, 'project_id' => $projectId, 'column_id' => $wipColId,  'total' => $snap[3], 'score' => $snap[4]),
        array('day' => $day, 'project_id' => $projectId, 'column_id' => $doneColId, 'total' => $snap[5], 'score' => $snap[6]),
    );
    foreach ($rows as $row) {
        $container['db']->table(ProjectDailyColumnStatsModel::TABLE)->insert($row);
    }
}

// 刷新当日统计快照
$container['courseBurndownModel']->refreshTodaySnapshot($projectId, date('Y-m-d', $now));

// 9. 触发一次截止日期预警扫描，生成临期与逾期通知
$scanStats = $container['courseDeadlineScannerModel']->scan($projectId, $now);

$adminUnreadCount = count($container['userUnreadNotificationModel']->getAll($adminId));

echo sprintf(
    "演示项目 [%s] (ID=%d) 重置完成！\n"
    . "周期: %s ~ %s | 任务总数: %d (待办3 / 进行中2 / 完成2，未完成剩余 5 个任务 / 12 点复杂度)\n"
    . "预警扫描: 临期 %d 条, 逾期 %d 条 | admin 未读通知总数: %d 条（含 @提及 + 临期 + 逾期）\n"
    . "保留账号: admin (管理员) / teammate (普通成员，密码 123456)\n",
    $projectName,
    $projectId,
    $startDate,
    $endDate,
    count($createdTaskIds),
    $scanStats['due_soon_sent'],
    $scanStats['overdue_sent'],
    $adminUnreadCount
);
