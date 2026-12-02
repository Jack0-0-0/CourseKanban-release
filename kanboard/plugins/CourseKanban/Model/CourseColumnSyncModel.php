<?php

namespace Kanboard\Plugin\CourseKanban\Model;

use Kanboard\Core\Base;
use Kanboard\Model\ColumnModel;
use Kanboard\Model\TaskModel;

/**
 * 看板列联动模型：实现【完成】列拖入/拖出时 date_completed 与 is_active 解耦联动
 */
class CourseColumnSyncModel extends Base
{
    /**
     * 判断列标题是否为“完成”列
     *
     * @param  string $title
     * @return bool
     */
    public static function isDoneColumnTitle($title)
    {
        $normalized = trim((string) $title);
        if ($normalized === '') {
            return false;
        }

        return $normalized === '完成'
            || $normalized === '已完成'
            || mb_strtolower($normalized, 'UTF-8') === 'done';
    }

    /**
     * 获取指定项目的所有“完成”列 ID
     *
     * @param  int $projectId
     * @return int[]
     */
    public function getDoneColumnIds($projectId)
    {
        $columns = $this->columnModel->getAll($projectId);
        $doneIds = array();

        foreach ($columns as $column) {
            if (self::isDoneColumnTitle($column['title'])) {
                $doneIds[] = (int) $column['id'];
            }
        }

        return $doneIds;
    }

    /**
     * 判断任务是否处于“完成”列（单列主键查询，避免拉取全项目列列表）
     *
     * @param  int $projectId
     * @param  int $columnId
     * @return bool
     */
    public function isDoneColumn($projectId, $columnId)
    {
        $title = $this->db->table(ColumnModel::TABLE)
            ->eq('id', (int) $columnId)
            ->eq('project_id', (int) $projectId)
            ->findOneColumn('title');

        return self::isDoneColumnTitle($title);
    }

    /**
     * 处理任务跨列移动事件（拖入【完成】列写入 date_completed，拖出清空 date_completed，保持 is_active = 1）
     *
     * @param  array $eventData
     * @return bool
     */
    public function handleTaskMoveColumn(array $eventData)
    {
        $task = isset($eventData['task']) ? $eventData['task'] : array();
        if (empty($task['id']) || empty($task['project_id'])) {
            return false;
        }

        $taskId = (int) $task['id'];
        $projectId = (int) $task['project_id'];
        $dstColumnId = isset($eventData['dst_column_id'])
            ? (int) $eventData['dst_column_id']
            : (int) $task['column_id'];

        return $this->syncTaskCompletionByColumn($taskId, $projectId, $dstColumnId, $task);
    }

    /**
     * 处理任务创建事件（若直接创建在【完成】列则自动记录完成时间）
     *
     * @param  array $eventData
     * @return bool
     */
    public function handleTaskCreate(array $eventData)
    {
        $task = isset($eventData['task']) ? $eventData['task'] : array();
        if (empty($task['id']) || empty($task['project_id']) || empty($task['column_id'])) {
            return false;
        }

        if ($this->isDoneColumn((int) $task['project_id'], (int) $task['column_id'])) {
            return $this->syncTaskCompletionByColumn((int) $task['id'], (int) $task['project_id'], (int) $task['column_id'], $task);
        }

        return true;
    }

    /**
     * 根据目标列同步任务完成状态（保持 is_active = 1 不消失；仅状态变化时写库）
     *
     * @param  int   $taskId
     * @param  int   $projectId
     * @param  int   $columnId
     * @param  array $knownTask 可选已知任务字段，避免重复多表 JOIN 查询
     * @return bool
     */
    public function syncTaskCompletionByColumn($taskId, $projectId, $columnId, array $knownTask = array())
    {
        if (! empty($knownTask) && isset($knownTask['is_active']) && array_key_exists('date_completed', $knownTask)) {
            $task = $knownTask;
        } else {
            $task = $this->db->table(TaskModel::TABLE)
                ->columns('id', 'is_active', 'date_completed')
                ->eq('id', (int) $taskId)
                ->findOne();
        }

        if (empty($task) || (int) $task['is_active'] === TaskModel::STATUS_CLOSED) {
            return false;
        }

        $isDone = $this->isDoneColumn($projectId, $columnId);
        $hasCompletedAt = ! empty($task['date_completed']) && (int) $task['date_completed'] > 0;
        $now = time();

        if ($isDone) {
            $ok = true;
            if (! $hasCompletedAt) {
                $ok = (bool) $this->db->table(TaskModel::TABLE)
                    ->eq('id', (int) $taskId)
                    ->update(array(
                        'is_active' => TaskModel::STATUS_OPEN,
                        'date_completed' => $now,
                        'date_modification' => $now,
                    ));
            }
            // 拖入【完成】列后立即撤销其未读预警并清理防重标记，保证拖出时可重新触发预警
            $this->courseDeadlineScannerModel->clearTaskAlerts((int) $taskId);
            return $ok;
        }

        $ok = true;
        if ($hasCompletedAt) {
            $ok = (bool) $this->db->table(TaskModel::TABLE)
                ->eq('id', (int) $taskId)
                ->update(array(
                    'is_active' => TaskModel::STATUS_OPEN,
                    'date_completed' => 0,
                    'date_modification' => $now,
                ));
        }

        // 拖出【完成】列或移入【待办】/【进行中】时，实时同步该卡片预警状态
        $this->courseDeadlineScannerModel->syncTaskAlert((int) $taskId);

        return $ok;
    }
}
