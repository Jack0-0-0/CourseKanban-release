<?php

namespace Kanboard\Plugin\CourseKanban\Model;

use Kanboard\Model\UserUnreadNotificationModel;

/**
 * 扩展站内未读通知模型：
 * 在单条已读或一键全部已读时，将通知摘要归档到原生 user_has_metadata，支持随时查看过往通知防误触。
 */
class CourseUserUnreadNotificationModel extends UserUnreadNotificationModel
{
    const META_HISTORY_KEY = 'course_notification_history';
    const HISTORY_LIMIT = 30;

    /**
     * 标记单条通知已读前先写入过往历史
     *
     * @param  int $user_id
     * @param  int $notification_id
     * @return bool
     */
    public function markAsRead($user_id, $notification_id)
    {
        $item = $this->getByIdAndUser($notification_id, $user_id);
        if (! empty($item)) {
            $this->archiveNotifications((int) $user_id, array($item));
        }

        return parent::markAsRead($user_id, $notification_id);
    }

    /**
     * 一键全部已读前将当前全部未读通知归档至过往历史
     *
     * @param  int $user_id
     * @return bool
     */
    public function markAllAsRead($user_id)
    {
        $items = $this->getAll($user_id);
        if (! empty($items)) {
            $this->archiveNotifications((int) $user_id, $items);
        }

        return parent::markAllAsRead($user_id);
    }

    /**
     * 获取当前用户的过往已读通知列表（按已读/产生时间倒序）
     *
     * @param  int $user_id
     * @return array
     */
    public function getHistory($user_id)
    {
        $raw = (string) $this->userMetadataModel->get((int) $user_id, self::META_HISTORY_KEY, '[]');
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : array();
    }

    /**
     * 清空指定用户的过往已读通知记录
     *
     * @param  int $user_id
     * @return bool
     */
    public function clearHistory($user_id)
    {
        return (bool) $this->userMetadataModel->remove((int) $user_id, self::META_HISTORY_KEY);
    }

    /**
     * 归档通知摘要至 user_has_metadata（不新建任何数据库表）
     *
     * @param  int   $userId
     * @param  array $items
     * @return void
     */
    private function archiveNotifications($userId, array $items)
    {
        if ($userId <= 0 || empty($items)) {
            return;
        }

        $now = time();
        $newEntries = array();
        foreach (array_reverse($items) as $item) {
            $eventName = isset($item['event_name']) ? (string) $item['event_name'] : '';
            $eventData = isset($item['event_data']) && is_array($item['event_data']) ? $item['event_data'] : array();
            $title = isset($item['title']) && $item['title'] !== ''
                ? (string) $item['title']
                : (string) $this->notificationModel->getTitleWithoutAuthor($eventName, $eventData);

            if ($title === '') {
                continue;
            }

            $taskId = (int) $this->notificationModel->getTaskIdFromEvent($eventName, $eventData);
            $commentId = isset($eventData['comment']['id']) ? (int) $eventData['comment']['id'] : 0;
            $dateCreation = isset($item['date_creation']) ? (int) $item['date_creation'] : $now;

            $newEntries[] = array(
                'event_name' => $eventName,
                'title' => $title,
                'task_id' => $taskId,
                'comment_id' => $commentId,
                'date_creation' => $dateCreation,
                'read_at' => $now,
            );
        }

        if (empty($newEntries)) {
            return;
        }

        $existing = $this->getHistory($userId);
        $merged = array_merge($newEntries, $existing);

        // 去重并限制最大保留条数
        $deduped = array();
        $seen = array();
        foreach ($merged as $entry) {
            $key = ($entry['event_name'] ?? '') . '|' . ($entry['task_id'] ?? 0) . '|' . ($entry['date_creation'] ?? 0) . '|' . ($entry['title'] ?? '');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $deduped[] = $entry;
            if (count($deduped) >= self::HISTORY_LIMIT) {
                break;
            }
        }

        $this->userMetadataModel->save(
            $userId,
            array(self::META_HISTORY_KEY => json_encode($deduped, JSON_UNESCAPED_UNICODE))
        );
    }
}
