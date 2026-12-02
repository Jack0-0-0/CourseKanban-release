<?php

namespace Kanboard\Plugin\CourseKanban\Controller;

use Exception;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Model\TaskModel;

/**
 * 轻量级看板拖拽同步控制器：仅更新位置与完成状态并返回极简 JSON，避免整页重载看板 DOM
 */
class CourseBoardController extends BaseController
{
    /**
     * 异步保存拖拽后的任务列、泳道与排序位置
     */
    public function moveTask()
    {
        $this->checkReusableGETCSRFParam();
        $projectId = $this->request->getIntegerParam('project_id');

        if (! $projectId || ! $this->request->isAjax()) {
            throw new AccessForbiddenException();
        }

        if (! $this->helper->user->hasProjectAccess('BoardAjaxController', 'save', $projectId)) {
            throw new AccessForbiddenException(e("You don't have the permission to move this task"));
        }

        $values = $this->request->getJson();
        $taskId = isset($values['task_id']) ? (int) $values['task_id'] : 0;
        $dstColumnId = isset($values['dst_column_id']) ? (int) $values['dst_column_id'] : 0;
        $position = isset($values['position']) ? (int) $values['position'] : 0;
        $swimlaneId = isset($values['swimlane_id']) ? (int) $values['swimlane_id'] : 0;

        $task = $this->db->table(TaskModel::TABLE)
            ->columns('id', 'project_id', 'column_id')
            ->eq('id', $taskId)
            ->findOne();

        if (empty($task) || (int) $task['project_id'] !== $projectId) {
            throw new AccessForbiddenException(e("You don't have the permission to move this task"));
        }

        if (! $this->helper->projectRole->canMoveTask($projectId, $task['column_id'], $dstColumnId)) {
            if (! $this->helper->projectRole->canManageCompletion($projectId)
                && ($this->courseColumnSyncModel->isDoneColumn($projectId, $task['column_id'])
                    || $this->courseColumnSyncModel->isDoneColumn($projectId, $dstColumnId))) {
                throw new AccessForbiddenException('仅项目管理员可将任务移入或移出【完成】列');
            }

            throw new AccessForbiddenException(e("You don't have the permission to move this task"));
        }

        try {
            $result = $this->taskPositionModel->movePosition(
                $projectId,
                $taskId,
                $dstColumnId,
                $position,
                $swimlaneId
            );

            if (! $result) {
                $this->response->json(array(
                    'ok' => false,
                    'message' => '任务位置更新失败，已自动恢复原位。',
                ), 400);
                return;
            }

            $this->response->json(array(
                'ok' => true,
                'task_id' => $taskId,
                'dst_column_id' => $dstColumnId,
                'position' => $position,
                'unread' => $this->helper->courseNotification->getUnreadCount(),
                'timestamp' => time(),
            ));
        } catch (Exception $e) {
            $this->response->json(array(
                'ok' => false,
                'message' => $e->getMessage(),
            ), 500);
        }
    }
}
