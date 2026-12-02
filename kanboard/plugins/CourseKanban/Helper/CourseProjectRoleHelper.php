<?php

namespace Kanboard\Plugin\CourseKanban\Helper;

use Kanboard\Core\Security\Role;
use Kanboard\Helper\ProjectRoleHelper;

/**
 * 扩展项目角色权限辅助类：
 * 1. 禁止观察者（PROJECT_VIEWER）移动任务
 * 2. 禁止普通员工（PROJECT_MEMBER）将任务移入/移出【完成】列、在【完成】列新建任务或关闭/重开任务
 * 3. 限制项目开启/关闭状态（ProjectStatusController）仅项目管理员或系统管理员可操作
 */
class CourseProjectRoleHelper extends ProjectRoleHelper
{
    /**
     * 判断当前登录用户是否为系统管理员或该项目的管理员（组长）
     *
     * @param  int $projectId
     * @return bool
     */
    public function canManageCompletion($projectId)
    {
        if (! $this->userSession->isLogged()) {
            return false;
        }

        if ($this->userSession->isAdmin()) {
            return true;
        }

        return $this->getProjectUserRole((int) $projectId) === Role::PROJECT_MANAGER;
    }

    /**
     * 判断任务在当前列是否可拖拽/移动排序
     *
     * @param  int      $projectId
     * @param  int      $columnId
     * @param  int|null $assigneeId
     * @return bool
     */
    public function isSortableColumn($projectId, $columnId, $assigneeId = null)
    {
        if (! $this->helper->user->hasProjectAccess('BoardAjaxController', 'save', $projectId)) {
            return false;
        }

        if ($this->courseColumnSyncModel->isDoneColumn((int) $projectId, (int) $columnId) && ! $this->canManageCompletion($projectId)) {
            return false;
        }

        return parent::isSortableColumn($projectId, $columnId, $assigneeId);
    }

    /**
     * 校验用户是否可以将任务从源列移动到目标列
     *
     * @param  int $projectId
     * @param  int $srcColumnId
     * @param  int $dstColumnId
     * @return bool|int
     */
    public function canMoveTask($projectId, $srcColumnId, $dstColumnId)
    {
        if (! $this->helper->user->hasProjectAccess('BoardAjaxController', 'save', $projectId)) {
            return false;
        }

        if (! $this->canManageCompletion($projectId)) {
            if ($this->courseColumnSyncModel->isDoneColumn((int) $projectId, (int) $srcColumnId)
                || $this->courseColumnSyncModel->isDoneColumn((int) $projectId, (int) $dstColumnId)) {
                return false;
            }
        }

        return parent::canMoveTask($projectId, $srcColumnId, $dstColumnId);
    }

    /**
     * 校验用户是否可以在指定列新建任务（普通员工不可直接在【完成】列新建）
     *
     * @param  int $projectId
     * @param  int $columnId
     * @return bool
     */
    public function canCreateTaskInColumn($projectId, $columnId)
    {
        if ($this->courseColumnSyncModel->isDoneColumn((int) $projectId, (int) $columnId) && ! $this->canManageCompletion($projectId)) {
            return false;
        }

        return parent::canCreateTaskInColumn($projectId, $columnId);
    }

    /**
     * 校验用户是否可以关闭/重开任务（仅项目管理员或系统管理员可操作）
     *
     * @param  int $projectId
     * @param  int $columnId
     * @return bool
     */
    public function canChangeTaskStatusInColumn($projectId, $columnId)
    {
        if (! $this->canManageCompletion($projectId)) {
            return false;
        }

        return parent::canChangeTaskStatusInColumn($projectId, $columnId);
    }

    /**
     * 普通员工不可删除已完成或已关闭归档的任务
     *
     * @param  array $task
     * @return bool
     */
    public function canRemoveTask(array $task)
    {
        if (! $this->canManageCompletion($task['project_id'])) {
            if ((isset($task['is_active']) && (int) $task['is_active'] === 0)
                || (! empty($task['date_completed']) && (int) $task['date_completed'] > 0)
                || (! empty($task['column_id']) && $this->courseColumnSyncModel->isDoneColumn((int) $task['project_id'], (int) $task['column_id']))) {
                return false;
            }
        }

        return parent::canRemoveTask($task);
    }

    /**
     * 校验项目控制器访问权限（兜底确保 ProjectStatusController 仅管理员可操作）
     *
     * @param  string $controller
     * @param  string $action
     * @param  int    $projectId
     * @return bool
     */
    public function checkProjectAccess($controller, $action, $projectId)
    {
        if (strcasecmp((string) $controller, 'ProjectStatusController') === 0 && ! $this->canManageCompletion($projectId)) {
            return false;
        }

        return parent::checkProjectAccess($controller, $action, $projectId);
    }
}
