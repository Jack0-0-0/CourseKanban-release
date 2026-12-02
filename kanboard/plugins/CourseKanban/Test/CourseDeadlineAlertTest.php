<?php

namespace Kanboard\Plugin\CourseKanban\Test;

use Kanboard\Notification\WebNotification;
use Kanboard\Plugin\CourseKanban\EventBuilder\CourseEventBuilder;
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
use PHPUnit\Framework\TestCase;
use Pimple\Container;
use Symfony\Component\Console\Application;

/**
 * 用例组 B：临期/逾期边界判定、已完成任务免预警、防重复推送逻辑
 */
class CourseDeadlineAlertTest extends TestCase
{
    /** @var Container */
    private $container;

    protected function setUp(): void
    {
        date_default_timezone_set('UTC');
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

        $plugin = new Plugin($c);
        $plugin->initialize();
        $this->container = $c;
    }

    public function testDeadlineBoundaryEvaluation()
    {
        $now = 1700000000;

        // 超过截止 1 秒 -> overdue
        $this->assertSame('overdue', CourseDeadlineScannerModel::evaluateTaskDeadline(array(
            'is_active' => 1,
            'date_completed' => 0,
            'date_due' => $now - 1,
        ), $now));

        // 恰好到截止时间或 48 小时整边界 -> due_soon
        $this->assertSame('due_soon', CourseDeadlineScannerModel::evaluateTaskDeadline(array(
            'is_active' => 1,
            'date_completed' => 0,
            'date_due' => $now,
        ), $now));

        $this->assertSame('due_soon', CourseDeadlineScannerModel::evaluateTaskDeadline(array(
            'is_active' => 1,
            'date_completed' => 0,
            'date_due' => $now + 48 * 3600,
        ), $now));

        // 48 小时 + 1 秒 -> 暂不预警
        $this->assertSame('none', CourseDeadlineScannerModel::evaluateTaskDeadline(array(
            'is_active' => 1,
            'date_completed' => 0,
            'date_due' => $now + 48 * 3600 + 1,
        ), $now));

        // 未设置截止时间 -> none
        $this->assertSame('none', CourseDeadlineScannerModel::evaluateTaskDeadline(array(
            'is_active' => 1,
            'date_completed' => 0,
            'date_due' => 0,
        ), $now));
    }

    public function testCompletedAndArchivedTasksExemptFromAlerts()
    {
        $now = 1700000000;

        // 拖入完成列（is_active=1 但有 date_completed）免预警
        $this->assertSame('none', CourseDeadlineScannerModel::evaluateTaskDeadline(array(
            'is_active' => 1,
            'date_completed' => $now - 100,
            'date_due' => $now - 500,
        ), $now));

        // 处于【完成】列免预警
        $this->assertSame('none', CourseDeadlineScannerModel::evaluateTaskDeadline(array(
            'is_active' => 1,
            'date_completed' => 0,
            'column_title' => '完成',
            'date_due' => $now - 500,
        ), $now));

        // 已归档关闭免预警
        $this->assertSame('none', CourseDeadlineScannerModel::evaluateTaskDeadline(array(
            'is_active' => 0,
            'date_completed' => 0,
            'date_due' => $now - 500,
        ), $now));
    }

    public function testDeduplicationMetadataAndDueDateChangeReAlert()
    {
        $due = 1700010000;
        $meta = array();

        $this->assertTrue(CourseDeadlineScannerModel::shouldSendAlert('due_soon', $due, $meta));

        // 写入防重标记后同截止时间不再重复推送
        $meta[CourseDeadlineScannerModel::META_DUE_SOON_SENT] = (string) $due;
        $this->assertFalse(CourseDeadlineScannerModel::shouldSendAlert('due_soon', $due, $meta));

        // 状态升级为逾期时，允许发送 overdue 预警
        $this->assertTrue(CourseDeadlineScannerModel::shouldSendAlert('overdue', $due, $meta));
        $meta[CourseDeadlineScannerModel::META_OVERDUE_SENT] = (string) $due;
        $this->assertFalse(CourseDeadlineScannerModel::shouldSendAlert('overdue', $due, $meta));

        // 修改任务截止日期后允许重新触发预警
        $newDue = $due + 86400;
        $this->assertTrue(CourseDeadlineScannerModel::shouldSendAlert('due_soon', $newDue, $meta));
    }

    public function testEndToEndScannerWritesUnreadNotificationAndDeduplicates()
    {
        $this->container['configModel']->save(array('board_columns' => '待办,进行中,完成'));

        // 创建测试用户（验证自动开启站内通知）
        $uid = (int) $this->container['userModel']->create(array(
            'username' => 'student1',
            'password' => 'secret123',
            'name' => '测试同学',
        ));
        $this->assertGreaterThan(0, $uid);
        $user = $this->container['userModel']->getById($uid);
        $this->assertSame(1, (int) $user['notifications_enabled']);
        $this->assertContains(WebNotification::TYPE, $this->container['userNotificationTypeModel']->getSelectedTypes($uid));

        $projectId = (int) $this->container['projectModel']->create(array('name' => '预警测试项目'));
        $columns = $this->container['columnModel']->getAll($projectId);
        $todoId = (int) $columns[0]['id'];
        $doneId = (int) $columns[2]['id'];

        $now = strtotime('2026-12-01 12:00:00');

        // 1. 临期任务（12小时后截止）
        $dueSoonId = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $projectId,
            'column_id' => $todoId,
            'owner_id' => $uid,
            'title' => '临期任务',
            'date_due' => date('Y-m-d H:i', $now + 12 * 3600),
        ));

        // 2. 逾期任务（2天前截止）
        $overdueId = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $projectId,
            'column_id' => $todoId,
            'owner_id' => $uid,
            'title' => '逾期任务',
            'date_due' => date('Y-m-d H:i', $now - 2 * 86400),
        ));

        // 3. 已完成但原定日期已过（应免预警）
        $doneTaskId = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $projectId,
            'column_id' => $doneId,
            'owner_id' => $uid,
            'title' => '已完成任务',
            'date_due' => date('Y-m-d H:i', $now - 5 * 86400),
        ));
        $this->container['courseColumnSyncModel']->syncTaskCompletionByColumn($doneTaskId, $projectId, $doneId);

        /** @var CourseDeadlineScannerModel $scanner */
        $scanner = $this->container['courseDeadlineScannerModel'];
        $firstStats = $scanner->scan($projectId, $now);

        $this->assertSame(1, $firstStats['due_soon_sent']);
        $this->assertSame(1, $firstStats['overdue_sent']);
        $this->assertSame(0, $firstStats['skipped_duplicate']);

        // 验证写入 user_has_unread_notifications 且标题、任务跳转 ID 解析非空
        $unread = $this->container['userUnreadNotificationModel']->getAll($uid);
        $this->assertCount(2, $unread);
        foreach ($unread as $item) {
            $this->assertNotEmpty($item['title']);
            $this->assertNotSame('Notification', $item['title']);
            $targetTaskId = $this->container['notificationModel']->getTaskIdFromEvent($item['event_name'], $item['event_data']);
            $this->assertContains($targetTaskId, array($dueSoonId, $overdueId));
            $this->assertContains($item['event_name'], array(CourseEventBuilder::EVENT_TASK_DUE_SOON, CourseEventBuilder::EVENT_TASK_OVERDUE));
        }

        // 第二次扫描：必须全部防重跳过，不重复刷屏
        $secondStats = $scanner->scan($projectId, $now + 60);
        $this->assertSame(0, $secondStats['due_soon_sent']);
        $this->assertSame(0, $secondStats['overdue_sent']);
        $this->assertSame(2, $secondStats['skipped_duplicate']);
        $this->assertCount(2, $this->container['userUnreadNotificationModel']->getAll($uid));
    }
}
