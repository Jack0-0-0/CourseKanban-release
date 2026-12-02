<?php

namespace Kanboard\Plugin\CourseKanban\Test;

use Kanboard\Model\ColumnModel;
use Kanboard\Model\ProjectDailyColumnStatsModel;
use Kanboard\Model\TaskCreationModel;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\CourseKanban\Model\CourseBurndownModel;
use Kanboard\Plugin\CourseKanban\Model\CourseColumnSyncModel;
use Kanboard\Plugin\CourseKanban\Model\CourseProjectModel;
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
 * 用例组 A：燃尽图双口径计算（含剔除完成列校验）、理想线插值、无起止日期兜底及偏差判定
 */
class CourseBurndownTest extends TestCase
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

    public function testDualMetricAggregationExcludesDoneColumn()
    {
        // 待办=10, 进行中=11, 完成=12（需在计算剩余工作量时被剔除）
        $dailyRows = array(
            array('day' => '2026-12-01', 'column_id' => 10, 'total' => 4, 'score' => 12),
            array('day' => '2026-12-01', 'column_id' => 11, 'total' => 2, 'score' => 8),
            array('day' => '2026-12-01', 'column_id' => 12, 'total' => 3, 'score' => 9),
            array('day' => '2026-12-02', 'column_id' => 10, 'total' => 2, 'score' => 5),
            array('day' => '2026-12-02', 'column_id' => 11, 'total' => 2, 'score' => 6),
            array('day' => '2026-12-02', 'column_id' => 12, 'total' => 5, 'score' => 18),
        );

        $countSeries = CourseBurndownModel::aggregateDailyRemaining($dailyRows, array(12), CourseBurndownModel::MODE_COUNT);
        $this->assertSame(array('2026-12-01' => 6, '2026-12-02' => 4), $countSeries);

        $scoreSeries = CourseBurndownModel::aggregateDailyRemaining($dailyRows, array(12), CourseBurndownModel::MODE_SCORE);
        $this->assertSame(array('2026-12-01' => 20, '2026-12-02' => 11), $scoreSeries);
    }

    public function testComputeCurrentRemainingExcludesCompletedAndClosedTasks()
    {
        $tasks = array(
            array('id' => 1, 'is_active' => 1, 'date_completed' => 0, 'column_id' => 10, 'score' => 5),
            array('id' => 2, 'is_active' => 1, 'date_completed' => 0, 'column_id' => 11, 'score' => 3),
            // 在完成列且保持 is_active=1，也必须被剔除
            array('id' => 3, 'is_active' => 1, 'date_completed' => 1700000000, 'column_id' => 12, 'score' => 8),
            // 即使列尚未更新，只要 date_completed > 0 也视为已完成
            array('id' => 4, 'is_active' => 1, 'date_completed' => 1700000001, 'column_id' => 11, 'score' => 4),
            // 已归档关闭任务
            array('id' => 5, 'is_active' => 0, 'date_completed' => 0, 'column_id' => 10, 'score' => 6),
        );

        $this->assertSame(2, CourseBurndownModel::computeCurrentRemaining($tasks, array(12), CourseBurndownModel::MODE_COUNT));
        $this->assertSame(8, CourseBurndownModel::computeCurrentRemaining($tasks, array(12), CourseBurndownModel::MODE_SCORE));
    }

    public function testIdealSeriesLinearInterpolation()
    {
        $ideal = CourseBurndownModel::computeIdealSeries('2026-12-01', '2026-12-05', 12);

        $this->assertSame(array(
            '2026-12-01' => 12.0,
            '2026-12-02' => 9.0,
            '2026-12-03' => 6.0,
            '2026-12-04' => 3.0,
            '2026-12-05' => 0.0,
        ), $ideal);
    }

    public function testDateRangeFallbackWhenProjectDatesMissing()
    {
        $now = strtotime('2026-12-05 12:00:00');
        $project = array('start_date' => '', 'end_date' => '');
        $tasks = array(
            array('date_creation' => strtotime('2026-12-02 09:00:00'), 'date_due' => strtotime('2026-12-08 18:00:00')),
            array('date_creation' => strtotime('2026-12-04 10:00:00'), 'date_due' => strtotime('2026-12-12 18:00:00')),
        );

        $range = CourseBurndownModel::resolveDateRange($project, $tasks, '', '', $now);

        $this->assertTrue($range['used_fallback']);
        $this->assertSame('2026-12-02', $range['from']);
        $this->assertSame('2026-12-12', $range['to']);
    }

    public function testEvaluateDeviationMessages()
    {
        $behind = CourseBurndownModel::evaluateDeviation(6, 4.5, CourseBurndownModel::MODE_COUNT);
        $this->assertSame('behind', $behind['status']);
        $this->assertStringContainsString('滞后理想计划 1.5 个任务', $behind['message']);

        $ahead = CourseBurndownModel::evaluateDeviation(3, 5, CourseBurndownModel::MODE_SCORE);
        $this->assertSame('ahead', $ahead['status']);
        $this->assertStringContainsString('超前理想计划 2 复杂度分', $ahead['message']);

        $onTrack = CourseBurndownModel::evaluateDeviation(4, 4, CourseBurndownModel::MODE_COUNT);
        $this->assertSame('on_track', $onTrack['status']);
    }

    public function testEndToEndColumnMoveSyncUpdatesBurndownRemaining()
    {
        $this->container['configModel']->save(array('board_columns' => '待办,进行中,完成'));

        /** @var CourseProjectModel $projectModel */
        $projectModel = $this->container['projectModel'];
        $projectId = $projectModel->create(array(
            'name' => '燃尽单测项目',
            'start_date' => '2026-11-30',
            'end_date' => '2026-12-04',
        ));
        $this->assertGreaterThan(0, $projectId);

        $columns = $this->container['columnModel']->getAll($projectId);
        $this->assertCount(3, $columns);
        $todoId = (int) $columns[0]['id'];
        $doneId = (int) $columns[2]['id'];

        /** @var TaskCreationModel $taskCreation */
        $taskCreation = $this->container['taskCreationModel'];
        $t1 = $taskCreation->create(array('project_id' => $projectId, 'column_id' => $todoId, 'title' => '任务A', 'score' => 5, 'priority' => 3));
        $t2 = $taskCreation->create(array('project_id' => $projectId, 'column_id' => $todoId, 'title' => '任务B', 'score' => 3, 'priority' => 2));

        // 模拟 Day 1 (2026-11-30) 快照（2个任务，总复杂度 8）
        /** @var CourseBurndownModel $burndown */
        $burndown = $this->container['courseBurndownModel'];
        $burndown->refreshTodaySnapshot($projectId, '2026-11-30');

        // 将任务A 拖入【完成】列：必须保持 is_active=1 且写入 date_completed
        $this->container['taskPositionModel']->movePosition($projectId, $t1, $doneId, 1, 0, true);
        /** @var CourseColumnSyncModel $sync */
        $sync = $this->container['courseColumnSyncModel'];
        $sync->syncTaskCompletionByColumn($t1, $projectId, $doneId);

        $movedTask = $this->container['taskFinderModel']->getById($t1);
        $this->assertSame(1, (int) $movedTask['is_active']);
        $this->assertGreaterThan(0, (int) $movedTask['date_completed']);

        // 刷新 Day 2 (2026-12-01) 快照，验证剩余工作量在两种口径下均正确下降
        $nowDay2 = strtotime('2026-12-01 10:00:00');
        $burndown->refreshTodaySnapshot($projectId, '2026-12-01');

        $countResult = $burndown->build($projectId, '2026-11-30', '2026-12-04', CourseBurndownModel::MODE_COUNT, $nowDay2);
        $this->assertSame(1, $countResult['current_remaining']);
        $this->assertSame(2, $countResult['actual_series'][0]);
        $this->assertSame(1, $countResult['actual_series'][1]);

        $scoreResult = $burndown->build($projectId, '2026-11-30', '2026-12-04', CourseBurndownModel::MODE_SCORE, $nowDay2);
        $this->assertSame(3, $scoreResult['current_remaining']);
        $this->assertSame(8, $scoreResult['actual_series'][0]);
        $this->assertSame(3, $scoreResult['actual_series'][1]);

        // 拖出【完成】列：清空 date_completed 恢复未完成
        $sync->syncTaskCompletionByColumn($t1, $projectId, $todoId);
        $reopenedTask = $this->container['taskFinderModel']->getById($t1);
        $this->assertSame(0, (int) $reopenedTask['date_completed']);
        $this->assertSame(1, (int) $reopenedTask['is_active']);
    }
}
