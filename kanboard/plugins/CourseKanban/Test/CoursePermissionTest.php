<?php

namespace Kanboard\Plugin\CourseKanban\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Security\Role;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\CourseKanban\Controller\CourseAnalyticController;
use Kanboard\Plugin\CourseKanban\Controller\CourseBoardController;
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
 * 多角色权限边界测试：覆盖观察者 / 普通员工 / 项目管理员在看板拖拽、燃尽图、任务完成态与项目启闭上的隔离
 */
class CoursePermissionTest extends TestCase
{
    /** @var Container */
    private $container;

    /** @var int */
    private $projectId;

    /** @var int */
    private $todoColId;

    /** @var int */
    private $wipColId;

    /** @var int */
    private $doneColId;

    /** @var array */
    private $managerUser;

    /** @var array */
    private $memberUser;

    /** @var array */
    private $viewerUser;

    /** @var object */
    private $testRequest;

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

        $plugin = new Plugin($c);
        $plugin->initialize();
        $plugin->onStartup();

        $this->container = $c;

        $this->testRequest = new class($c) extends Request {
            public $mockBody = '';

            public function setTestData(array $server, array $get, $body = '')
            {
                $ref = new \ReflectionClass(Request::class);
                foreach (array('server' => $server, 'get' => $get, 'post' => array(), 'files' => array(), 'cookies' => array()) as $prop => $val) {
                    $p = $ref->getProperty($prop);
                    $p->setAccessible(true);
                    $p->setValue($this, $val);
                }
                $this->mockBody = $body;
            }

            public function getBody()
            {
                return $this->mockBody;
            }
        };
        $this->container['request'] = $this->testRequest;

        // 创建非 APP_ADMIN 的项目管理员、普通员工与观察者，精确验证项目级角色边界
        $managerId = (int) $c['userModel']->create(array(
            'username' => 'pm_lead',
            'password' => '123456',
            'name' => '项目组长',
            'role' => Role::APP_MANAGER,
        ));
        $memberId = (int) $c['userModel']->create(array(
            'username' => 'emp_member',
            'password' => '123456',
            'name' => '普通员工',
            'role' => Role::APP_USER,
        ));
        $viewerId = (int) $c['userModel']->create(array(
            'username' => 'ta_viewer',
            'password' => '123456',
            'name' => '观察助教',
            'role' => Role::APP_USER,
        ));

        $this->managerUser = $c['userModel']->getById($managerId);
        $this->memberUser = $c['userModel']->getById($memberId);
        $this->viewerUser = $c['userModel']->getById($viewerId);

        $this->projectId = (int) $c['projectModel']->create(array('name' => '权限边界测试项目'), $managerId, true);
        $c['projectUserRoleModel']->addUser($this->projectId, $memberId, Role::PROJECT_MEMBER);
        $c['projectUserRoleModel']->addUser($this->projectId, $viewerId, Role::PROJECT_VIEWER);

        $columns = $c['columnModel']->getAll($this->projectId);
        $this->todoColId = (int) $columns[0]['id'];
        $this->wipColId = (int) $columns[1]['id'];
        $this->doneColId = (int) $columns[2]['id'];
    }

    private function actAs(array $user)
    {
        $_SESSION['user'] = $user;
        $this->container['memoryCache']->flush();
    }

    private function makeMoveRequest($taskId, $dstColumnId, $position = 1)
    {
        $csrf = $this->container['token']->getReusableCSRFToken();
        $body = json_encode(array(
            'task_id' => $taskId,
            'dst_column_id' => $dstColumnId,
            'position' => $position,
            'swimlane_id' => 0,
        ));

        $this->testRequest->setTestData(
            array(
                'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
                'REQUEST_METHOD' => 'POST',
                'CONTENT_TYPE' => 'application/json',
            ),
            array('project_id' => $this->projectId, 'csrf_token' => $csrf),
            $body
        );
    }

    public function testViewerCannotMoveTasksAndCanOnlyReadBurndown()
    {
        $taskId = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $this->projectId,
            'column_id' => $this->todoColId,
            'title' => '待办任务',
        ));

        $this->actAs($this->viewerUser);

        // 1. 观察者禁止访问 CourseBoardController::moveTask / BoardAjaxController::save
        $this->assertFalse($this->container['helper']->user->hasProjectAccess('CourseBoardController', 'moveTask', $this->projectId));
        $this->assertFalse($this->container['helper']->user->hasProjectAccess('BoardAjaxController', 'save', $this->projectId));
        $this->assertFalse($this->container['helper']->projectRole->isSortableColumn($this->projectId, $this->todoColId));
        $this->assertFalse($this->container['helper']->projectRole->canMoveTask($this->projectId, $this->todoColId, $this->wipColId));
        $this->assertFalse($this->container['helper']->projectRole->canCreateTaskInColumn($this->projectId, $this->todoColId));
        $this->assertFalse($this->container['helper']->projectRole->canChangeTaskStatusInColumn($this->projectId, $this->todoColId));
        $this->assertFalse($this->container['helper']->user->hasProjectAccess('ProjectStatusController', 'confirmDisable', $this->projectId));

        // 2. 观察者可查看燃尽图，但不能刷新当日统计
        $this->assertTrue($this->container['helper']->user->hasProjectAccess('CourseAnalyticController', 'burndown', $this->projectId));
        $this->assertFalse($this->container['helper']->user->hasProjectAccess('CourseAnalyticController', 'refreshStats', $this->projectId));

        // 3. 观察者直接调用 moveTask 必须抛出 AccessForbiddenException
        $this->makeMoveRequest($taskId, $this->wipColId);
        $boardCtrl = new CourseBoardController($this->container);
        $thrownMove = false;
        try {
            $boardCtrl->moveTask();
        } catch (AccessForbiddenException $e) {
            $thrownMove = true;
        }
        $this->assertTrue($thrownMove);

        // 4. 观察者直接调用 refreshStats 必须抛出 AccessForbiddenException
        $csrf = $this->container['token']->getReusableCSRFToken();
        $this->testRequest->setTestData(
            array('REQUEST_METHOD' => 'GET'),
            array('project_id' => $this->projectId, 'csrf_token' => $csrf),
            ''
        );
        $analyticCtrl = new CourseAnalyticController($this->container);
        $thrownRefresh = false;
        try {
            $analyticCtrl->refreshStats();
        } catch (AccessForbiddenException $e) {
            $thrownRefresh = true;
        }
        $this->assertTrue($thrownRefresh);
    }

    public function testMemberCanViewAndRefreshBurndownButCannotChangeProjectOrTaskCompletion()
    {
        $memberTaskId = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $this->projectId,
            'column_id' => $this->todoColId,
            'creator_id' => (int) $this->memberUser['id'],
            'title' => '员工待办任务',
        ));
        $doneTaskId = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $this->projectId,
            'column_id' => $this->doneColId,
            'creator_id' => (int) $this->memberUser['id'],
            'title' => '已完成任务',
        ));

        $this->actAs($this->memberUser);

        // 1. 员工可以查看和刷新燃尽图，且顶部燃尽图标签可见
        $this->assertTrue($this->container['helper']->user->hasProjectAccess('CourseAnalyticController', 'burndown', $this->projectId));
        $this->assertTrue($this->container['helper']->user->hasProjectAccess('CourseAnalyticController', 'refreshStats', $this->projectId));
        $this->assertFalse($this->container['helper']->user->hasProjectAccess('AnalyticController', 'taskDistribution', $this->projectId));

        $tabHtml = $this->container['template']->render('CourseKanban:project_header/burndown_tab', array(
            'project' => $this->container['projectModel']->getById($this->projectId),
        ));
        $this->assertStringContainsString('燃尽图分析', $tabHtml);

        $burndownHtml = $this->container['template']->render('CourseKanban:analytic/burndown', array(
            'project' => $this->container['projectModel']->getById($this->projectId),
            'is_ajax' => false,
            'values' => array(),
        ));
        $this->assertStringContainsString('刷新当日统计', $burndownHtml);

        $sidebarHtml = $this->container['template']->render('CourseKanban:analytic/sidebar', array(
            'project' => $this->container['projectModel']->getById($this->projectId),
        ));
        $this->assertStringContainsString('燃尽图（双口径/理想线）', $sidebarHtml);
        $this->assertStringNotContainsString('controller=AnalyticController', $sidebarHtml);

        // 2. 员工可以在 待办 <-> 进行中 之间自由拖拽与新建
        $this->assertTrue($this->container['helper']->projectRole->isSortableColumn($this->projectId, $this->todoColId));
        $this->assertTrue($this->container['helper']->projectRole->canMoveTask($this->projectId, $this->todoColId, $this->wipColId));
        $this->assertTrue($this->container['helper']->projectRole->canCreateTaskInColumn($this->projectId, $this->todoColId));
        $this->assertTrue($this->container['helper']->projectRole->canCreateTaskInColumn($this->projectId, $this->wipColId));

        $this->makeMoveRequest($memberTaskId, $this->wipColId);
        $boardCtrl = new CourseBoardController($this->container);
        ob_start();
        $boardCtrl->moveTask();
        $moveOutput = json_decode((string) ob_get_clean(), true);
        $this->assertTrue(! empty($moveOutput['ok']));
        $movedTask = $this->container['taskFinderModel']->getById($memberTaskId);
        $this->assertSame($this->wipColId, (int) $movedTask['column_id']);

        // 3. 员工不得将任务移入或移出【完成】列，也不得直接在【完成】列新建、关闭/重开或删除已完成任务
        $this->assertFalse($this->container['helper']->projectRole->isSortableColumn($this->projectId, $this->doneColId));
        $this->assertFalse($this->container['helper']->projectRole->canMoveTask($this->projectId, $this->wipColId, $this->doneColId));
        $this->assertFalse($this->container['helper']->projectRole->canMoveTask($this->projectId, $this->doneColId, $this->wipColId));
        $this->assertFalse($this->container['helper']->projectRole->canCreateTaskInColumn($this->projectId, $this->doneColId));
        $this->assertFalse($this->container['helper']->projectRole->canChangeTaskStatusInColumn($this->projectId, $this->wipColId));
        $this->assertFalse($this->container['helper']->projectRole->canChangeTaskStatusInColumn($this->projectId, $this->doneColId));

        $doneTaskRow = $this->container['taskFinderModel']->getById($doneTaskId);
        $this->assertFalse($this->container['helper']->projectRole->canRemoveTask($doneTaskRow));
        $this->assertTrue($this->container['helper']->projectRole->canRemoveTask($movedTask));

        // 表单列下拉框对普通员工自动过滤掉【完成】列
        $columnsList = $this->container['columnModel']->getList($this->projectId);
        $colFieldHtml = $this->container['helper']->task->renderColumnField($columnsList, array('project_id' => $this->projectId));
        $this->assertStringContainsString('待办', $colFieldHtml);
        $this->assertStringContainsString('进行中', $colFieldHtml);
        $this->assertStringNotContainsString('完成', $colFieldHtml);

        // 直接调用接口尝试把任务拖入【完成】列应被拦截
        $this->makeMoveRequest($memberTaskId, $this->doneColId);
        $thrownToDone = false;
        try {
            $boardCtrl->moveTask();
        } catch (AccessForbiddenException $e) {
            $thrownToDone = true;
        }
        $this->assertTrue($thrownToDone);
        $this->assertSame($this->wipColId, (int) $this->container['taskFinderModel']->getById($memberTaskId)['column_id']);

        // 直接调用接口尝试把【完成】列任务拖出应被拦截
        $this->makeMoveRequest($doneTaskId, $this->wipColId);
        $thrownFromDone = false;
        try {
            $boardCtrl->moveTask();
        } catch (AccessForbiddenException $e) {
            $thrownFromDone = true;
        }
        $this->assertTrue($thrownFromDone);
        $this->assertSame($this->doneColId, (int) $this->container['taskFinderModel']->getById($doneTaskId)['column_id']);

        // 4. 员工不得改变整个项目的开启/关闭状态
        $this->assertFalse($this->container['helper']->user->hasProjectAccess('ProjectStatusController', 'confirmDisable', $this->projectId));
        $this->assertFalse($this->container['helper']->user->hasProjectAccess('ProjectStatusController', 'disable', $this->projectId));
        $this->assertFalse($this->container['helper']->user->hasProjectAccess('ProjectStatusController', 'confirmEnable', $this->projectId));
        $this->assertFalse($this->container['helper']->user->hasProjectAccess('ProjectStatusController', 'enable', $this->projectId));
    }

    public function testManagerAndAdminCanManageTaskAndProjectCompletionStatus()
    {
        $taskId = (int) $this->container['taskCreationModel']->create(array(
            'project_id' => $this->projectId,
            'column_id' => $this->wipColId,
            'title' => '待验收任务',
        ));

        $adminUser = $this->container['userModel']->getByUsername('admin');
        foreach (array($this->managerUser, $adminUser) as $actor) {
            $this->actAs($actor);

            $this->assertTrue($this->container['helper']->projectRole->canMoveTask($this->projectId, $this->wipColId, $this->doneColId));
            $this->assertTrue($this->container['helper']->projectRole->canMoveTask($this->projectId, $this->doneColId, $this->wipColId));
            $this->assertTrue($this->container['helper']->projectRole->isSortableColumn($this->projectId, $this->doneColId));
            $this->assertTrue($this->container['helper']->projectRole->canCreateTaskInColumn($this->projectId, $this->doneColId));
            $this->assertTrue($this->container['helper']->projectRole->canChangeTaskStatusInColumn($this->projectId, $this->doneColId));
            $this->assertTrue($this->container['helper']->user->hasProjectAccess('ProjectStatusController', 'disable', $this->projectId));
            $this->assertTrue($this->container['helper']->user->hasProjectAccess('ProjectStatusController', 'enable', $this->projectId));
        }

        // 管理员通过 CourseBoardController 将任务移入【完成】列后应同步写入 date_completed 且保留 is_active=1
        $this->actAs($this->managerUser);
        $this->makeMoveRequest($taskId, $this->doneColId);
        $boardCtrl = new CourseBoardController($this->container);
        ob_start();
        $boardCtrl->moveTask();
        $managerMoveOutput = json_decode((string) ob_get_clean(), true);
        $this->assertTrue(! empty($managerMoveOutput['ok']));

        $task = $this->container['taskFinderModel']->getById($taskId);
        $this->assertSame($this->doneColId, (int) $task['column_id']);
        $this->assertSame(1, (int) $task['is_active']);
        $this->assertGreaterThan(0, (int) $task['date_completed']);

        // 观察者渲染燃尽图模板时，不显示“刷新当日统计”按钮
        $this->actAs($this->viewerUser);
        $viewerBurndownHtml = $this->container['template']->render('CourseKanban:analytic/burndown', array(
            'project' => $this->container['projectModel']->getById($this->projectId),
            'is_ajax' => false,
            'values' => array(),
        ));
        $this->assertStringNotContainsString('刷新当日统计', $viewerBurndownHtml);
    }
}
