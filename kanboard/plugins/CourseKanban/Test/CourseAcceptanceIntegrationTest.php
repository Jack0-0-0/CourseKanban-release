<?php

namespace Kanboard\Plugin\CourseKanban\Test;

use Kanboard\Core\Security\Role;
use Kanboard\Model\CommentModel;
use Kanboard\Model\TaskModel;
use Kanboard\Model\UserModel;
use Kanboard\Notification\WebNotification;
use Kanboard\Plugin\CourseKanban\EventBuilder\CourseEventBuilder;
use Kanboard\Plugin\CourseKanban\Http\CourseResponse;
use Kanboard\Plugin\CourseKanban\Model\CourseBurndownModel;
use Kanboard\Plugin\CourseKanban\Model\CourseDeadlineScannerModel;
use Kanboard\Plugin\CourseKanban\Plugin;
use Kanboard\ServiceProvider\ActionProvider;
use Kanboard\ServiceProvider\AuthenticationProvider;
use Kanboard\ServiceProvider\AvatarProvider;
use Kanboard\ServiceProvider\CacheProvider;
use Kanboard\ServiceProvider\ClassProvider;
use Kanboard\ServiceProvider\DatabaseProvider;
use Kanboard\ServiceProvider\EventDispatcherProvider;
use Kanboard\ServiceProvider\ExternalTaskProvider;
use Kanboard\ServiceProvider\FilterProvider;
use Kanboard\ServiceProvider\FormatterProvider;
use Kanboard\ServiceProvider\GroupProvider;
use Kanboard\ServiceProvider\HelperProvider;
use Kanboard\ServiceProvider\JobProvider;
use Kanboard\ServiceProvider\LoggingProvider;
use Kanboard\ServiceProvider\NotificationProvider;
use Kanboard\ServiceProvider\QueueProvider;
use Kanboard\ServiceProvider\RouteProvider;
use Kanboard\ServiceProvider\UserProvider;
use Kanboard\Subscriber\NotificationSubscriber;
use PHPUnit\Framework\TestCase;
use Pimple\Container;
use Symfony\Component\Console\Application;

/**
 * 全链路自动化验收集成测试：覆盖 7 大核心场景
 */
class CourseAcceptanceIntegrationTest extends TestCase
{
    /** @var Container */
    private $container;

    /** @var Plugin */
    private $plugin;

    protected function setUp(): void
    {
        date_default_timezone_set('Asia/Shanghai');
        $_SESSION = array();

        $c = new Container();
        $c->register(new CacheProvider());
        $c->register(new HelperProvider());
        $c->register(new AuthenticationProvider());
        $c->register(new DatabaseProvider());
        $c->register(new ClassProvider());
        $c->register(new NotificationProvider());
        $c->register(new RouteProvider());
        $c->register(new AvatarProvider());
        $c->register(new FilterProvider());
        $c->register(new FormatterProvider());
        $c->register(new JobProvider());
        $c->register(new QueueProvider());
        $c->register(new LoggingProvider());
        $c->register(new ExternalTaskProvider());
        $c->register(new EventDispatcherProvider());
        $c->register(new GroupProvider());
        $c->register(new UserProvider());
        $c->register(new ActionProvider());
        $c['cli'] = new Application('Kanboard', 'test');
        $c['httpClient'] = $this->createStub('\Kanboard\Core\Http\Client');
        $c['emailClient'] = $this->createStub('\Kanboard\Core\Mail\Client');
        $c['objectStorage'] = $this->createStub('\Kanboard\Core\ObjectStorage\FileStorage');

        $this->plugin = new Plugin($c);
        $this->plugin->initialize();
        $this->plugin->onStartup();

        $this->container = $c;
    }

    /**
     * 场景 1：默认三列（待办 / 进行中 / 完成）与优先级锁定 1~3
     */
    public function testScenario1DefaultColumnsAndLockedPriorityRange()
    {
        $projectId = (int) $this->container['projectModel']->create(array(
            'name' => '验收课程项目',
            'priority_start' => 0,
            'priority_end' => 5,
            'priority_default' => 9,
        ));
        $this->assertGreaterThan(0, $projectId);

        $columns = $this->container['columnModel']->getAll($projectId);
        $this->assertCount(3, $columns);
        $this->assertSame(array('待办', '进行中', '完成'), array_column($columns, 'title'));

        $project = $this->container['projectModel']->getById($projectId);
        $this->assertSame(1, (int) $project['priority_start']);
        $this->assertSame(3, (int) $project['priority_end']);
        $this->assertSame(1, (int) $project['priority_default']);

        $priorityFieldHtml = $this->container['helper']->task->renderPriorityField($project, array());
        $this->assertStringContainsString('value="1"', $priorityFieldHtml);
        $this->assertStringContainsString('value="2"', $priorityFieldHtml);
        $this->assertStringContainsString('value="3"', $priorityFieldHtml);
        $this->assertStringNotContainsString('value="0"', $priorityFieldHtml);
        $this->assertStringNotContainsString('value="4"', $priorityFieldHtml);
    }

    /**
     * 场景 2：拖拽状态解耦（拖入【完成】列保持 is_active=1 且 date_completed>0；拖回【进行中】清空 date_completed）
     */
    public function testScenario2DragCompletionDecoupling()
    {
        $projectId = (int) $this->container['projectModel']->create(array('name' => '拖拽解耦项目'));
        $columns = $this->container['columnModel']->getAll($projectId);
        $todoId = (int) $columns[0]['id'];
        $wipId = (int) $columns[1]['id'];
        $doneId = (int) $columns[2]['id'];

        $taskId = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $projectId,
            'column_id' => $todoId,
            'title' => '拖拽测试任务',
        ));
        $this->assertGreaterThan(0, $taskId);

        // 拖入【完成】列
        $movedToDone = $this->container['taskPositionModel']->movePosition($projectId, $taskId, $doneId, 1, 0, true);
        $this->assertTrue($movedToDone);

        $taskInDone = $this->container['taskFinderModel']->getById($taskId);
        $this->assertSame(1, (int) $taskInDone['is_active']);
        $this->assertGreaterThan(0, (int) $taskInDone['date_completed']);
        $this->assertSame($doneId, (int) $taskInDone['column_id']);

        // 移回【进行中】列
        $movedToWip = $this->container['taskPositionModel']->movePosition($projectId, $taskId, $wipId, 1, 0, true);
        $this->assertTrue($movedToWip);

        $taskInWip = $this->container['taskFinderModel']->getById($taskId);
        $this->assertSame(1, (int) $taskInWip['is_active']);
        $this->assertSame(0, (int) $taskInWip['date_completed']);
        $this->assertSame($wipId, (int) $taskInWip['column_id']);
    }

    /**
     * 场景 3：顶部 5 个快捷筛选准确性及【完成】列不再算逾期
     */
    public function testScenario3QuickFiltersAccuracy()
    {
        $admin = $this->container['userModel']->getByUsername('admin');
        $adminId = (int) $admin['id'];
        $teammateId = (int) $this->container['userModel']->create(array(
            'username' => 'teammate_qa',
            'password' => '123456',
            'name' => '协作队友',
        ));

        $projectId = (int) $this->container['projectModel']->create(array('name' => '快捷筛选测试项目'), $adminId, true);
        $this->container['projectUserRoleModel']->addUser($projectId, $teammateId, Role::PROJECT_MEMBER);

        $columns = $this->container['columnModel']->getAll($projectId);
        $todoId = (int) $columns[0]['id'];
        $wipId = (int) $columns[1]['id'];
        $doneId = (int) $columns[2]['id'];

        $now = time();

        // T1: admin, 高优先级(3), 已逾期(-2天), 待办
        $t1 = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $projectId,
            'column_id' => $todoId,
            'owner_id' => $adminId,
            'priority' => 3,
            'title' => '已逾期高优任务',
            'date_due' => date('Y-m-d H:i', $now - 2 * 86400),
        ));

        // T2: admin, 中优先级(2), 临期(+20h), 进行中
        $t2 = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $projectId,
            'column_id' => $wipId,
            'owner_id' => $adminId,
            'priority' => 2,
            'title' => '即将逾期任务',
            'date_due' => date('Y-m-d H:i', $now + 20 * 3600),
        ));

        // T3: teammate, 低优先级(1), 正常(+5天), 待办
        $t3 = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $projectId,
            'column_id' => $todoId,
            'owner_id' => $teammateId,
            'priority' => 1,
            'title' => '队友普通任务',
            'date_due' => date('Y-m-d H:i', $now + 5 * 86400),
        ));

        // T4: admin, 高优先级(3), 截止时间在过去(-3天), 但已在【完成】列
        $t4 = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $projectId,
            'column_id' => $doneId,
            'owner_id' => $adminId,
            'priority' => 3,
            'title' => '完成列任务',
            'date_due' => date('Y-m-d H:i', $now - 3 * 86400),
        ));

        $_SESSION['user'] = $admin;

        $runFilter = function ($filter) use ($projectId) {
            $query = $this->container['taskFinderModel']->getExtendedQuery()
                ->eq(TaskModel::TABLE . '.project_id', $projectId);
            $rows = $this->container['taskLexer']->withQuery($query)->build($filter)->toArray();
            $ids = array_map('intval', array_column($rows, 'id'));
            sort($ids);
            return $ids;
        };

        $this->assertSame(array($t1, $t2, $t3, $t4), $runFilter('status:open'));
        $this->assertSame(array($t1, $t2, $t4), $runFilter('status:open assignee:me'));
        $this->assertSame(array($t1, $t4), $runFilter('status:open priority:3'));
        $this->assertSame(array($t2), $runFilter('status:open course_due:due_soon'));
        $this->assertSame(array($t1), $runFilter('status:open course_due:overdue'));
    }

    /**
     * 场景 4：主动预警与通知闭环（新用户默认开启通知、预警写入、标题与跳转不为空、防重生效、完成列免预警）
     */
    public function testScenario4ProactiveAlertsAndDeduplication()
    {
        $uid = (int) $this->container['userModel']->create(array(
            'username' => 'qa_student',
            'password' => '123456',
            'name' => '测试同学',
        ));
        $user = $this->container['userModel']->getById($uid);
        $this->assertSame(1, (int) $user['notifications_enabled']);
        $this->assertContains(WebNotification::TYPE, $this->container['userNotificationTypeModel']->getSelectedTypes($uid));

        $projectId = (int) $this->container['projectModel']->create(array('name' => '预警闭环项目'), $uid, true);
        $columns = $this->container['columnModel']->getAll($projectId);
        $todoId = (int) $columns[0]['id'];
        $doneId = (int) $columns[2]['id'];

        $now = time();
        $dueSoonId = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $projectId,
            'column_id' => $todoId,
            'owner_id' => $uid,
            'title' => '48h临期任务',
            'date_due' => date('Y-m-d H:i', $now + 10 * 3600),
        ));
        $overdueId = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $projectId,
            'column_id' => $todoId,
            'owner_id' => $uid,
            'title' => '已逾期任务',
            'date_due' => date('Y-m-d H:i', $now - 2 * 86400),
        ));
        $doneIdTask = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $projectId,
            'column_id' => $doneId,
            'owner_id' => $uid,
            'title' => '已完成任务不预警',
            'date_due' => date('Y-m-d H:i', $now - 5 * 86400),
        ));

        // 清除任务创建本身的常规通知，聚焦验证主动预警扫描写入
        $this->container['userUnreadNotificationModel']->markAllAsRead($uid);

        $scan1 = $this->container['courseDeadlineScannerModel']->scan($projectId, $now);
        $this->assertSame(1, $scan1['due_soon_sent']);
        $this->assertSame(1, $scan1['overdue_sent']);

        $unread = $this->container['userUnreadNotificationModel']->getAll($uid);
        $this->assertCount(2, $unread);

        foreach ($unread as $item) {
            $this->assertNotEmpty($item['title']);
            $this->assertNotSame('Notification', $item['title']);
            $jumpTaskId = $this->container['notificationModel']->getTaskIdFromEvent($item['event_name'], $item['event_data']);
            $this->assertContains($jumpTaskId, array($dueSoonId, $overdueId));
            $this->assertNotSame($doneIdTask, $jumpTaskId);

            $redirectUrl = $this->container['helper']->url->to('TaskViewController', 'show', array('task_id' => $jumpTaskId));
            $this->assertNotEmpty($redirectUrl);
        }

        // 防重元数据验证 & 二次扫描不重复推送
        $dueSoonMeta = $this->container['taskMetadataModel']->getAll($dueSoonId);
        $overdueMeta = $this->container['taskMetadataModel']->getAll($overdueId);
        $this->assertArrayHasKey(CourseDeadlineScannerModel::META_DUE_SOON_SENT, $dueSoonMeta);
        $this->assertArrayHasKey(CourseDeadlineScannerModel::META_OVERDUE_SENT, $overdueMeta);

        $scan2 = $this->container['courseDeadlineScannerModel']->scan($projectId, $now + 60);
        $this->assertSame(0, $scan2['due_soon_sent']);
        $this->assertSame(0, $scan2['overdue_sent']);
        $this->assertSame(2, $scan2['skipped_duplicate']);
        $this->assertCount(2, $this->container['userUnreadNotificationModel']->getAll($uid));

        $filterCourseAlerts = function (array $items) {
            return array_values(array_filter($items, function ($n) {
                return strpos($n['event_name'], 'course.task.') === 0;
            }));
        };

        // 将已预警任务移入【完成】列：立即清除该任务的未读预警与防重元数据
        $wipId = (int) $columns[1]['id'];
        $this->container['taskPositionModel']->movePosition($projectId, $dueSoonId, $doneId, 1, 0, true);
        $unreadAfterDone = $filterCourseAlerts($this->container['userUnreadNotificationModel']->getAll($uid));
        $this->assertCount(1, $unreadAfterDone);
        $this->assertSame($overdueId, $this->container['notificationModel']->getTaskIdFromEvent($unreadAfterDone[0]['event_name'], $unreadAfterDone[0]['event_data']));

        // 将任务从【完成】移回【进行中】列：立即重新同步预警并写入未读通知
        $this->container['taskPositionModel']->movePosition($projectId, $dueSoonId, $wipId, 1, 0, true);
        $unreadAfterWip = $filterCourseAlerts($this->container['userUnreadNotificationModel']->getAll($uid));
        $this->assertCount(2, $unreadAfterWip);

        // 队友名下的任务移出【完成】后，项目管理员也应同步收到预警
        $memberId = (int) $this->container['userModel']->create(array(
            'username' => 'qa_member_alert',
            'password' => '123456',
            'name' => '队友成员',
        ));
        $this->container['projectUserRoleModel']->addUser($projectId, $memberId, Role::PROJECT_MEMBER);
        $memberTaskId = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $projectId,
            'column_id' => $doneId,
            'owner_id' => $memberId,
            'creator_id' => $uid,
            'title' => '队友已完成任务',
            'date_due' => date('Y-m-d H:i', $now - 86400),
        ));
        $this->container['userUnreadNotificationModel']->markAllAsRead($uid);
        $this->container['userUnreadNotificationModel']->markAllAsRead($memberId);

        $this->container['taskPositionModel']->movePosition($projectId, $memberTaskId, $todoId, 1, 0, true);
        $this->assertCount(1, $filterCourseAlerts($this->container['userUnreadNotificationModel']->getAll($memberId)));
        $this->assertCount(1, $filterCourseAlerts($this->container['userUnreadNotificationModel']->getAll($uid)));

        // 一键全部已读后自动归档至过往通知历史（防手滑误触），并支持清空
        $this->container['userUnreadNotificationModel']->markAllAsRead($uid);
        $this->assertCount(0, $this->container['userUnreadNotificationModel']->getAll($uid));
        $history = $this->container['userUnreadNotificationModel']->getHistory($uid);
        $this->assertNotEmpty($history);
        $this->assertSame($memberTaskId, (int) $history[0]['task_id']);

        $this->container['userUnreadNotificationModel']->clearHistory($uid);
        $this->assertCount(0, $this->container['userUnreadNotificationModel']->getHistory($uid));
    }

    /**
     * 场景 5：评论 @ 通知链路 + 中文文件名附件下载响应头无乱码
     */
    public function testScenario5CommentMentionAndChineseAttachmentHeader()
    {
        $admin = $this->container['userModel']->getByUsername('admin');
        $adminId = (int) $admin['id'];
        $teammateId = (int) $this->container['userModel']->create(array(
            'username' => 'teammate',
            'password' => '123456',
            'name' => '队友小王',
        ));

        $projectId = (int) $this->container['projectModel']->create(array('name' => '评论与附件测试项目'), $adminId, true);
        $this->container['projectUserRoleModel']->addUser($projectId, $teammateId, Role::PROJECT_MEMBER);
        $columns = $this->container['columnModel']->getAll($projectId);

        $taskId = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $projectId,
            'column_id' => (int) $columns[0]['id'],
            'owner_id' => $adminId,
            'creator_id' => $adminId,
            'title' => '评论与中文附件任务',
        ));

        // 模拟 admin 发表 @teammate 评论
        $_SESSION['user'] = $admin;
        $this->container['userUnreadNotificationModel']->markAllAsRead($teammateId);

        $commentId = (int) $this->container['commentModel']->create(array(
            'task_id' => $taskId,
            'user_id' => $adminId,
            'comment' => '@teammate 请核对中文附件与接口设计',
        ));
        $this->assertGreaterThan(0, $commentId);

        $teammateUnread = $this->container['userUnreadNotificationModel']->getAll($teammateId);
        $mentionEvents = array_values(array_filter($teammateUnread, function ($n) {
            return $n['event_name'] === CommentModel::EVENT_USER_MENTION;
        }));
        $this->assertCount(1, $mentionEvents);
        $this->assertNotEmpty($mentionEvents[0]['title']);
        $this->assertSame($taskId, $this->container['notificationModel']->getTaskIdFromEvent($mentionEvents[0]['event_name'], $mentionEvents[0]['event_data']));

        // 中文附件存储与 RFC 5987 Content-Disposition 响应头验证
        $fileId1 = $this->container['taskFileModel']->create($taskId, '需求说明书.pdf', 'tasks/1/doc1', 1024);
        $fileId2 = $this->container['taskFileModel']->create($taskId, '架构图.png', 'tasks/1/img1', 2048);
        $this->assertGreaterThan(0, (int) $fileId1);
        $this->assertGreaterThan(0, (int) $fileId2);

        $this->assertInstanceOf(CourseResponse::class, $this->container['response']);
        $this->assertTrue(method_exists($this->container['response'], 'withFileDownload'));

        $refHeaders = new \ReflectionProperty(\Kanboard\Core\Http\Response::class, 'httpHeaders');
        $refHeaders->setAccessible(true);

        foreach (array('需求说明书.pdf', '架构图.png') as $chineseName) {
            $resp = new CourseResponse($this->container);
            $resp->withFileDownload($chineseName);
            $headers = $refHeaders->getValue($resp);
            $cd = $headers['Content-Disposition'];
            $this->assertStringContainsString("filename*=UTF-8''" . rawurlencode($chineseName), $cd);
            $this->assertMatchesRegularExpression('/^attachment; filename="[^"]+"; filename\*=UTF-8\'\'%[0-9A-F%]+/', $cd);
        }
    }

    /**
     * 场景 6：燃尽图核心算法（双口径、完成下降、无日期兜底、偏差中文结论）
     */
    public function testScenario6BurndownAlgorithmAndFallback()
    {
        $now = time();
        $today = date('Y-m-d', $now);
        $yesterday = date('Y-m-d', strtotime('-1 day', $now));
        $start = date('Y-m-d', strtotime('-3 days', $now));
        $end = date('Y-m-d', strtotime('+3 days', $now));

        $projectId = (int) $this->container['projectModel']->create(array(
            'name' => '燃尽图验收项目',
            'start_date' => $start,
            'end_date' => $end,
        ));
        $columns = $this->container['columnModel']->getAll($projectId);
        $todoId = (int) $columns[0]['id'];
        $doneId = (int) $columns[2]['id'];

        $t1 = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $projectId,
            'column_id' => $todoId,
            'title' => '任务1',
            'score' => 3,
        ));
        $t2 = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $projectId,
            'column_id' => $todoId,
            'title' => '任务2',
            'score' => 2,
        ));

        /** @var CourseBurndownModel $burndown */
        $burndown = $this->container['courseBurndownModel'];
        $burndown->refreshTodaySnapshot($projectId, $yesterday);

        // 拖入完成列前
        $beforeCount = $burndown->build($projectId, '', '', CourseBurndownModel::MODE_COUNT, $now);
        $beforeScore = $burndown->build($projectId, '', '', CourseBurndownModel::MODE_SCORE, $now);
        $this->assertTrue($beforeCount['display_graph']);
        $this->assertSame(2, $beforeCount['current_remaining']);
        $this->assertSame(5, $beforeScore['current_remaining']);

        // 拖入【完成】列并刷新当日统计
        $this->container['taskPositionModel']->movePosition($projectId, $t1, $doneId, 1, 0, true);
        $burndown->refreshTodaySnapshot($projectId, $today);

        $afterCount = $burndown->build($projectId, '', '', CourseBurndownModel::MODE_COUNT, $now);
        $afterScore = $burndown->build($projectId, '', '', CourseBurndownModel::MODE_SCORE, $now);
        $this->assertSame(1, $afterCount['current_remaining']);
        $this->assertSame(2, $afterScore['current_remaining']);
        $this->assertLessThan($beforeCount['current_remaining'], $afterCount['current_remaining']);
        $this->assertLessThan($beforeScore['current_remaining'], $afterScore['current_remaining']);
        $this->assertNotEmpty($afterCount['deviation']['message']);
        $this->assertNotEmpty($afterScore['deviation']['message']);

        // 无起止日期项目自动兜底不报错
        $noDateProjId = (int) $this->container['projectModel']->create(array('name' => '无起止日期项目'));
        $noDateCols = $this->container['columnModel']->getAll($noDateProjId);
        $this->container['taskCreationModel']->create(array(
            'project_id' => $noDateProjId,
            'column_id' => (int) $noDateCols[0]['id'],
            'title' => '兜底任务',
            'score' => 2,
        ));
        $fallbackGraph = $burndown->build($noDateProjId, '', '', CourseBurndownModel::MODE_COUNT, $now);
        $this->assertTrue($fallbackGraph['used_fallback']);
        $this->assertTrue($fallbackGraph['display_graph']);
        $this->assertNotEmpty($fallbackGraph['categories']);
    }
}
