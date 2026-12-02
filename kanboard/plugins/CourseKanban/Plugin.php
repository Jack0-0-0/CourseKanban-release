<?php

namespace Kanboard\Plugin\CourseKanban;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Core\Translator;
use Kanboard\Model\TaskModel;
use Kanboard\Notification\MailNotification;
use Kanboard\Notification\WebNotification;
use Kanboard\Plugin\CourseKanban\Console\CheckDeadlinesCommand;
use Kanboard\Plugin\CourseKanban\Filter\CourseTaskDueFilter;
use Kanboard\Plugin\CourseKanban\Http\CourseResponse;
use Kanboard\Plugin\CourseKanban\Model\CourseBurndownModel;
use Kanboard\Plugin\CourseKanban\Model\CourseColumnSyncModel;
use Kanboard\Plugin\CourseKanban\Model\CourseDeadlineScannerModel;
use Kanboard\Plugin\CourseKanban\Model\CourseNotificationModel;
use Kanboard\Plugin\CourseKanban\Model\CourseProjectModel;
use Kanboard\Plugin\CourseKanban\Model\CourseUserModel;
use Kanboard\Plugin\CourseKanban\Model\CourseUserUnreadNotificationModel;

/**
 * 课程项目协作看板与进度管理系统核心插件（零侵入二次开发）
 */
class Plugin extends Base
{
    public function initialize()
    {
        // 1. 注册核心模型与服务到容器
        $this->container['courseColumnSyncModel'] = function ($c) {
            return new CourseColumnSyncModel($c);
        };
        $this->container['courseDeadlineScannerModel'] = function ($c) {
            return new CourseDeadlineScannerModel($c);
        };
        $this->container['courseBurndownModel'] = function ($c) {
            return new CourseBurndownModel($c);
        };

        // 覆盖 ProjectModel / UserModel / NotificationModel / Response 以实现零核心源码侵入扩展
        $this->container['projectModel'] = function ($c) {
            return new CourseProjectModel($c);
        };
        $this->container['userModel'] = function ($c) {
            return new CourseUserModel($c);
        };
        $this->container['notificationModel'] = function ($c) {
            return new CourseNotificationModel($c);
        };
        $this->container['userUnreadNotificationModel'] = function ($c) {
            return new CourseUserUnreadNotificationModel($c);
        };
        $this->container['response'] = function ($c) {
            return new CourseResponse($c);
        };

        // 2. 扩展任务搜索词法解析器（支持 course_due:due_soon 与 course_due:overdue）
        $this->container->extend('taskLexer', function ($builder, $c) {
            return $builder->withFilter(new CourseTaskDueFilter());
        });

        // 3. 注册自定义 Helper（锁定 1~3 优先级口径、项目角色完成态权限边界、站内通知与燃尽图 Helper）
        $this->helper->register('task', '\Kanboard\Plugin\CourseKanban\Helper\CourseTaskHelper');
        $this->helper->register('projectRole', '\Kanboard\Plugin\CourseKanban\Helper\CourseProjectRoleHelper');
        $this->helper->register('courseNotification', '\Kanboard\Plugin\CourseKanban\Helper\CourseNotificationHelper');
        $this->helper->register('courseBurndown', '\Kanboard\Plugin\CourseKanban\Model\CourseBurndownModel');

        // 3.5 注册插件控制器的项目级权限映射（阻止观察者拖拽/刷新快照，允许员工与观察者只读查看燃尽图）
        if (isset($this->container['projectAccessMap'])) {
            $this->container['projectAccessMap']->add('CourseBoardController', '*', Role::PROJECT_MEMBER);
            $this->container['projectAccessMap']->add('CourseAnalyticController', 'burndown', Role::PROJECT_VIEWER);
            $this->container['projectAccessMap']->add('CourseAnalyticController', 'refreshStats', Role::PROJECT_MEMBER);
        }

        // 4. 挂载静态资源（CSS / JS）
        $this->hook->on('template:layout:css', array('template' => 'plugins/CourseKanban/Asset/css/course-kanban.css'));
        $this->hook->on('template:layout:js', array('template' => 'plugins/CourseKanban/Asset/js/course-kanban.js'));

        // 5. 挂载看板卡片动态截止状态、顶部同级视图切换（燃尽图分析）与看板操作/快捷筛选栏
        $this->template->hook->attach('template:board:private:task:after-title', 'CourseKanban:board/task_status_badges');
        $this->template->hook->attach('template:board:public:task:after-title', 'CourseKanban:board/task_status_badges');
        $this->template->hook->attach('template:project-header:view-switcher', 'CourseKanban:project_header/burndown_tab');
        $this->template->hook->attach('template:project:header:after', 'CourseKanban:board/quick_filters');

        // 6. 覆写相关视图模板（零核心侵入）
        $this->template->setTemplateOverride('header/user_notifications', 'CourseKanban:header/user_notifications');
        $this->template->setTemplateOverride('analytic/sidebar', 'CourseKanban:analytic/sidebar');
        $this->template->setTemplateOverride('analytic/burndown', 'CourseKanban:analytic/burndown');
        $this->template->setTemplateOverride('project_creation/create', 'CourseKanban:project_creation/create');
        $this->template->setTemplateOverride('task/details', 'CourseKanban:task/details');
        $this->template->setTemplateOverride('task_creation/show', 'CourseKanban:task_creation/show');
        $this->template->setTemplateOverride('task_modification/show', 'CourseKanban:task_modification/show');
        $this->template->setTemplateOverride('task_comments/show', 'CourseKanban:task_comments/show');
        $this->template->setTemplateOverride('task_file/create', 'CourseKanban:task_file/create');

        // 7. 监听任务跨列拖拽与创建事件，实现“完成与归档解耦”联动
        $container = $this->container;
        $this->dispatcher->addListener(TaskModel::EVENT_MOVE_COLUMN, function ($event) use ($container) {
            if (is_object($event) && method_exists($event, 'getAll')) {
                $container['courseColumnSyncModel']->handleTaskMoveColumn($event->getAll());
            }
        });
        $this->dispatcher->addListener(TaskModel::EVENT_CREATE, function ($event) use ($container) {
            if (is_object($event) && method_exists($event, 'getAll')) {
                $container['courseColumnSyncModel']->handleTaskCreate($event->getAll());
            }
        });
        $this->dispatcher->addListener(TaskModel::EVENT_UPDATE, function ($event) use ($container) {
            if (is_object($event) && method_exists($event, 'getAll')) {
                $data = $event->getAll();
                if (! empty($data['task_id'])) {
                    $container['courseDeadlineScannerModel']->syncTaskAlert((int) $data['task_id']);
                } elseif (! empty($data['task']['id'])) {
                    $container['courseDeadlineScannerModel']->syncTaskAlert((int) $data['task']['id']);
                }
            }
        });
        $this->dispatcher->addListener(TaskModel::EVENT_CLOSE, function ($event) use ($container) {
            if (is_object($event) && method_exists($event, 'getAll')) {
                $data = $event->getAll();
                $tid = ! empty($data['task_id']) ? (int) $data['task_id'] : (! empty($data['task']['id']) ? (int) $data['task']['id'] : 0);
                if ($tid > 0) {
                    $container['courseDeadlineScannerModel']->clearTaskAlerts($tid);
                }
            }
        });
        $this->dispatcher->addListener(TaskModel::EVENT_OPEN, function ($event) use ($container) {
            if (is_object($event) && method_exists($event, 'getAll')) {
                $data = $event->getAll();
                $tid = ! empty($data['task_id']) ? (int) $data['task_id'] : (! empty($data['task']['id']) ? (int) $data['task']['id'] : 0);
                if ($tid > 0) {
                    $container['courseDeadlineScannerModel']->syncTaskAlert($tid);
                }
            }
        });

        // 8. 注册 CLI 截止日期主动扫描命令 ./cli course:check-deadlines
        if (isset($this->container['cli'])) {
            $this->container['cli']->add(new CheckDeadlinesCommand($this->container));
        }
    }

    /**
     * 应用启动时执行一次性课程系统默认配置初始化与中文语言加载
     */
    public function onStartup()
    {
        Translator::load($this->languageModel->getCurrentLanguage(), __DIR__ . DIRECTORY_SEPARATOR . 'Locale');

        if ($this->configModel->get('course_kanban_initialized', '') === '') {
            $this->configModel->save(array(
                'application_language' => 'zh_CN',
                'board_columns' => '待办,进行中,完成',
                'notifications_enabled' => '1',
                'course_kanban_initialized' => '1',
            ));
            // 刷新内存配置缓存，避免同请求内仍读取到旧的英文默认列
            $this->memoryCache->flush();

            // 确保已有账号（含默认 admin）同样默认开启 Web 站内通知
            $userIds = $this->db->table('users')->findAllByColumn('id');
            foreach ($userIds as $uid) {
                $this->db->table('users')->eq('id', $uid)->update(array('notifications_enabled' => 1));
                $types = $this->userNotificationTypeModel->getSelectedTypes($uid);
                if (empty($types)) {
                    $this->userNotificationTypeModel->saveSelectedTypes($uid, array(WebNotification::TYPE, MailNotification::TYPE));
                }
            }

            Translator::load('zh_CN');
            Translator::load('zh_CN', __DIR__ . DIRECTORY_SEPARATOR . 'Locale');
        }
    }

    public function getPluginName()
    {
        return 'CourseKanban';
    }

    public function getPluginDescription()
    {
        return '课程项目协作看板与进度管理系统核心模块（默认三列、拖拽完成联动、截止预警、双口径燃尽图）';
    }

    public function getPluginAuthor()
    {
        return '小武';
    }

    public function getPluginVersion()
    {
        return '1.0.0';
    }

    public function getCompatibleVersion()
    {
        return '>=1.2.0';
    }
}
