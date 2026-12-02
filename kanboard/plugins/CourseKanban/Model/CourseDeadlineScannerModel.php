<?php

namespace Kanboard\Plugin\CourseKanban\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Model\ColumnModel;
use Kanboard\Model\ProjectModel;
use Kanboard\Model\ProjectUserRoleModel;
use Kanboard\Model\TaskModel;
use Kanboard\Model\UserModel;
use Kanboard\Model\UserUnreadNotificationModel;
use Kanboard\Plugin\CourseKanban\EventBuilder\CourseEventBuilder;

/**
 * 截止日期主动预警扫描模型（支持临期/逾期判定、task_has_metadata 防重与双触发节流）
 */
class CourseDeadlineScannerModel extends Base
{
    const DUE_SOON_WINDOW_SECONDS = 172800; // 48 小时
    const META_DUE_SOON_SENT = 'course_alert_due_soon_due';
    const META_OVERDUE_SENT = 'course_alert_overdue_due';
    const SETTING_LAST_SCAN = 'course_last_deadline_scan';
    const LAZY_SCAN_INTERVAL = 300; // 前端懒触发最小间隔 5 分钟

    /**
     * 判定单条任务在指定时间点的预警类型（纯计算逻辑，便于单元测试）
     *
     * @param  array    $task
     * @param  int|null $now
     * @return string   'none' | 'due_soon' | 'overdue'
     */
    public static function evaluateTaskDeadline(array $task, $now = null)
    {
        $now = $now === null ? time() : (int) $now;

        if (isset($task['is_active']) && (int) $task['is_active'] === TaskModel::STATUS_CLOSED) {
            return 'none';
        }

        if (! empty($task['date_completed']) && (int) $task['date_completed'] > 0) {
            return 'none';
        }

        if (! empty($task['column_title']) && CourseColumnSyncModel::isDoneColumnTitle($task['column_title'])) {
            return 'none';
        }

        $dueTs = isset($task['date_due']) ? (int) $task['date_due'] : 0;
        if ($dueTs <= 0) {
            return 'none';
        }

        if ($dueTs < $now) {
            return 'overdue';
        }

        if (($dueTs - $now) <= self::DUE_SOON_WINDOW_SECONDS) {
            return 'due_soon';
        }

        return 'none';
    }

    /**
     * 检查是否需要推送预警（复用 task_has_metadata 中的截止时间戳做防重）
     *
     * @param  string $alertType    'due_soon' | 'overdue'
     * @param  int    $dueTimestamp 当前任务 date_due
     * @param  array  $metadata     task_has_metadata 键值数组
     * @return bool
     */
    public static function shouldSendAlert($alertType, $dueTimestamp, array $metadata)
    {
        if ($alertType !== 'due_soon' && $alertType !== 'overdue') {
            return false;
        }

        $metaKey = $alertType === 'overdue' ? self::META_OVERDUE_SENT : self::META_DUE_SOON_SENT;
        $sentDue = isset($metadata[$metaKey]) ? (string) $metadata[$metaKey] : '';

        return $sentDue !== (string) ((int) $dueTimestamp);
    }

    /**
     * 懒触发扫描：距上次扫描超过间隔时自动执行一次，避免未配置 crontab 时演示失效
     *
     * @param  int      $projectId
     * @param  int|null $now
     * @return array|null
     */
    public function scanIfDue($projectId = 0, $now = null)
    {
        $now = $now === null ? time() : (int) $now;
        $lastScan = (int) $this->configModel->get(self::SETTING_LAST_SCAN, 0);

        if (($now - $lastScan) < self::LAZY_SCAN_INTERVAL) {
            return null;
        }

        return $this->scan($projectId, $now);
    }

    /**
     * 清理指定任务在站内未读表中的临期/逾期提醒
     *
     * @param  int      $taskId
     * @param  string[] $eventNames
     * @return void
     */
    public function clearUnreadDeadlineNotifications($taskId, array $eventNames = array())
    {
        $taskId = (int) $taskId;
        if ($taskId <= 0) {
            return;
        }

        if (empty($eventNames)) {
            $eventNames = array(
                CourseEventBuilder::EVENT_TASK_DUE_SOON,
                CourseEventBuilder::EVENT_TASK_OVERDUE,
            );
        }

        $rows = $this->db->table(UserUnreadNotificationModel::TABLE)
            ->columns('id', 'event_data')
            ->in('event_name', $eventNames)
            ->findAll();

        $idsToDelete = array();
        foreach ($rows as $row) {
            $data = json_decode((string) $row['event_data'], true);
            if (isset($data['task']['id']) && (int) $data['task']['id'] === $taskId) {
                $idsToDelete[] = (int) $row['id'];
            }
        }

        if (! empty($idsToDelete)) {
            $this->db->table(UserUnreadNotificationModel::TABLE)
                ->in('id', $idsToDelete)
                ->remove();
        }
    }

    /**
     * 彻底清除指定任务的预警未读通知及防重元数据（例如拖入【完成】列或改期后重新评估）
     *
     * @param  int $taskId
     * @return void
     */
    public function clearTaskAlerts($taskId)
    {
        $taskId = (int) $taskId;
        if ($taskId <= 0) {
            return;
        }

        $this->clearUnreadDeadlineNotifications($taskId);
        $this->taskMetadataModel->remove($taskId, self::META_DUE_SOON_SENT);
        $this->taskMetadataModel->remove($taskId, self::META_OVERDUE_SENT);
    }

    /**
     * 针对单个任务立即同步预警状态（移动列/修改截止时间/修改负责人时实时生效）
     *
     * @param  int      $taskId
     * @param  int|null $now
     * @return string   'cleared' | 'sent' | 'skipped'
     */
    public function syncTaskAlert($taskId, $now = null)
    {
        $taskId = (int) $taskId;
        $now = $now === null ? time() : (int) $now;
        if ($taskId <= 0) {
            return 'skipped';
        }

        $task = $this->db->table(TaskModel::TABLE)
            ->columns(
                TaskModel::TABLE . '.*',
                ProjectModel::TABLE . '.name AS project_name',
                ProjectModel::TABLE . '.is_active AS project_is_active',
                ColumnModel::TABLE . '.title AS column_title'
            )
            ->join(ProjectModel::TABLE, 'id', 'project_id')
            ->join(ColumnModel::TABLE, 'id', 'column_id', TaskModel::TABLE)
            ->eq(TaskModel::TABLE . '.id', $taskId)
            ->findOne();

        if (empty($task) || (int) $task['project_is_active'] !== ProjectModel::ACTIVE) {
            $this->clearTaskAlerts($taskId);
            return 'cleared';
        }

        $alertType = self::evaluateTaskDeadline($task, $now);
        if ($alertType === 'none') {
            $this->clearTaskAlerts($taskId);
            return 'cleared';
        }

        $dueTs = (int) $task['date_due'];
        $metadata = $this->taskMetadataModel->getAll($taskId);

        // 若任务从临期转为逾期（或反之），清理旧状态通知避免同一任务挂着两条相反预警
        $oppositeEvent = $alertType === 'overdue'
            ? CourseEventBuilder::EVENT_TASK_DUE_SOON
            : CourseEventBuilder::EVENT_TASK_OVERDUE;
        $this->clearUnreadDeadlineNotifications($taskId, array($oppositeEvent));

        if (! self::shouldSendAlert($alertType, $dueTs, $metadata)) {
            return 'skipped';
        }

        $recipients = $this->resolveRecipients($task);
        if (empty($recipients)) {
            return 'skipped';
        }

        $eventName = $alertType === 'overdue'
            ? CourseEventBuilder::EVENT_TASK_OVERDUE
            : CourseEventBuilder::EVENT_TASK_DUE_SOON;

        $eventData = array(
            'task' => $task,
            'tasks' => array($task),
            'alert_type' => $alertType,
            'detected_at' => $now,
        );

        foreach ($recipients as $userId) {
            $this->userUnreadNotificationModel->create($userId, $eventName, $eventData);
        }

        $metaKey = $alertType === 'overdue' ? self::META_OVERDUE_SENT : self::META_DUE_SOON_SENT;
        $this->taskMetadataModel->save($taskId, array(
            $metaKey => (string) $dueTs,
        ));

        return 'sent';
    }

    /**
     * 执行全量或指定项目的临期/逾期任务扫描并写入站内未读通知
     *
     * @param  int      $projectId 0 表示扫描全部活跃项目
     * @param  int|null $now
     * @return array    统计结果：scanned, due_soon_sent, overdue_sent, skipped_duplicate
     */
    public function scan($projectId = 0, $now = null)
    {
        $now = $now === null ? time() : (int) $now;
        $stats = array(
            'scanned' => 0,
            'due_soon_sent' => 0,
            'overdue_sent' => 0,
            'skipped_duplicate' => 0,
        );

        $this->pruneStaleDeadlineNotifications((int) $projectId, $now);

        $query = $this->db->table(TaskModel::TABLE)
            ->columns(
                TaskModel::TABLE . '.*',
                ProjectModel::TABLE . '.name AS project_name',
                ColumnModel::TABLE . '.title AS column_title'
            )
            ->join(ProjectModel::TABLE, 'id', 'project_id')
            ->join(ColumnModel::TABLE, 'id', 'column_id', TaskModel::TABLE)
            ->eq(TaskModel::TABLE . '.is_active', TaskModel::STATUS_OPEN)
            ->eq(ProjectModel::TABLE . '.is_active', ProjectModel::ACTIVE)
            ->gt(TaskModel::TABLE . '.date_due', 0);

        if ((int) $projectId > 0) {
            $query->eq(TaskModel::TABLE . '.project_id', (int) $projectId);
        }

        $tasks = $query->findAll();

        foreach ($tasks as $task) {
            $stats['scanned']++;
            $taskId = (int) $task['id'];
            $alertType = self::evaluateTaskDeadline($task, $now);
            if ($alertType === 'none') {
                $this->clearTaskAlerts($taskId);
                continue;
            }

            $dueTs = (int) $task['date_due'];
            $metadata = $this->taskMetadataModel->getAll($taskId);

            if (! self::shouldSendAlert($alertType, $dueTs, $metadata)) {
                $stats['skipped_duplicate']++;
                continue;
            }

            $recipients = $this->resolveRecipients($task);
            if (empty($recipients)) {
                continue;
            }

            $eventName = $alertType === 'overdue'
                ? CourseEventBuilder::EVENT_TASK_OVERDUE
                : CourseEventBuilder::EVENT_TASK_DUE_SOON;

            $oppositeEvent = $alertType === 'overdue'
                ? CourseEventBuilder::EVENT_TASK_DUE_SOON
                : CourseEventBuilder::EVENT_TASK_OVERDUE;
            $this->clearUnreadDeadlineNotifications($taskId, array($oppositeEvent));

            $eventData = array(
                'task' => $task,
                'tasks' => array($task),
                'alert_type' => $alertType,
                'detected_at' => $now,
            );

            foreach ($recipients as $userId) {
                $this->userUnreadNotificationModel->create($userId, $eventName, $eventData);
            }

            $metaKey = $alertType === 'overdue' ? self::META_OVERDUE_SENT : self::META_DUE_SOON_SENT;
            $this->taskMetadataModel->save($taskId, array(
                $metaKey => (string) $dueTs,
            ));

            if ($alertType === 'overdue') {
                $stats['overdue_sent']++;
            } else {
                $stats['due_soon_sent']++;
            }
        }

        $this->configModel->save(array(self::SETTING_LAST_SCAN => (string) $now));

        return $stats;
    }

    /**
     * 清理已失效的过期站内预警（任务已完成、已归档、取消截止日期或已变更预警状态）
     *
     * @param  int $projectId
     * @param  int $now
     * @return void
     */
    private function pruneStaleDeadlineNotifications($projectId, $now)
    {
        $rows = $this->db->table(UserUnreadNotificationModel::TABLE)
            ->columns('id', 'event_name', 'event_data')
            ->in('event_name', array(
                CourseEventBuilder::EVENT_TASK_DUE_SOON,
                CourseEventBuilder::EVENT_TASK_OVERDUE,
            ))
            ->findAll();

        if (empty($rows)) {
            return;
        }

        $taskIds = array();
        $rowTaskMap = array();
        foreach ($rows as $row) {
            $data = json_decode((string) $row['event_data'], true);
            $tid = isset($data['task']['id']) ? (int) $data['task']['id'] : 0;
            if ($tid > 0) {
                $taskIds[$tid] = $tid;
                $rowTaskMap[(int) $row['id']] = array(
                    'task_id' => $tid,
                    'event_name' => $row['event_name'],
                );
            } else {
                $rowTaskMap[(int) $row['id']] = array(
                    'task_id' => 0,
                    'event_name' => $row['event_name'],
                );
            }
        }

        $tasksById = array();
        if (! empty($taskIds)) {
            $taskRows = $this->db->table(TaskModel::TABLE)
                ->columns(
                    TaskModel::TABLE . '.*',
                    ProjectModel::TABLE . '.is_active AS project_is_active',
                    ColumnModel::TABLE . '.title AS column_title'
                )
                ->join(ProjectModel::TABLE, 'id', 'project_id')
                ->join(ColumnModel::TABLE, 'id', 'column_id', TaskModel::TABLE)
                ->in(TaskModel::TABLE . '.id', array_values($taskIds))
                ->findAll();
            foreach ($taskRows as $t) {
                $tasksById[(int) $t['id']] = $t;
            }
        }

        $staleNotifIds = array();
        foreach ($rowTaskMap as $notifId => $meta) {
            $tid = $meta['task_id'];
            if ($tid <= 0 || ! isset($tasksById[$tid])) {
                $staleNotifIds[] = $notifId;
                continue;
            }

            $task = $tasksById[$tid];
            if ($projectId > 0 && (int) $task['project_id'] !== $projectId) {
                continue;
            }

            if ((int) $task['project_is_active'] !== ProjectModel::ACTIVE) {
                $staleNotifIds[] = $notifId;
                continue;
            }

            $expectedType = self::evaluateTaskDeadline($task, $now);
            $expectedEvent = $expectedType === 'overdue'
                ? CourseEventBuilder::EVENT_TASK_OVERDUE
                : ($expectedType === 'due_soon' ? CourseEventBuilder::EVENT_TASK_DUE_SOON : '');

            if ($expectedEvent === '' || $expectedEvent !== $meta['event_name']) {
                $staleNotifIds[] = $notifId;
                if ($expectedType === 'none') {
                    $this->taskMetadataModel->remove($tid, self::META_DUE_SOON_SENT);
                    $this->taskMetadataModel->remove($tid, self::META_OVERDUE_SENT);
                }
            }
        }

        if (! empty($staleNotifIds)) {
            $this->db->table(UserUnreadNotificationModel::TABLE)
                ->in('id', $staleNotifIds)
                ->remove();
        }
    }

    /**
     * 解析通知接收人（任务负责人/创建人 + 项目管理员，确保组长也能同步感知成员任务临期/逾期）
     *
     * @param  array $task
     * @return int[]
     */
    private function resolveRecipients(array $task)
    {
        $candidateIds = array();
        if (! empty($task['owner_id']) && (int) $task['owner_id'] > 0) {
            $candidateIds[] = (int) $task['owner_id'];
        } elseif (! empty($task['creator_id']) && (int) $task['creator_id'] > 0) {
            $candidateIds[] = (int) $task['creator_id'];
        }

        if (! empty($task['project_id'])) {
            $managerIds = $this->db->table(ProjectUserRoleModel::TABLE)
                ->eq('project_id', (int) $task['project_id'])
                ->eq('role', Role::PROJECT_MANAGER)
                ->findAllByColumn('user_id');
            foreach ($managerIds as $mid) {
                $candidateIds[] = (int) $mid;
            }
        }

        $candidateIds = array_values(array_unique(array_filter($candidateIds)));
        if (empty($candidateIds)) {
            return array();
        }

        return $this->db->table(UserModel::TABLE)
            ->eq('is_active', 1)
            ->in('id', $candidateIds)
            ->findAllByColumn('id');
    }
}
