<?php

namespace Kanboard\Plugin\CourseKanban\Helper;

use Kanboard\Core\Base;

/**
 * 站内通知辅助类：统计未读数与执行节流懒扫描
 */
class CourseNotificationHelper extends Base
{
    /**
     * 获取当前登录用户的未读通知数量
     *
     * @return int
     */
    public function getUnreadCount()
    {
        $userId = (int) $this->userSession->getId();
        if ($userId <= 0) {
            return 0;
        }

        return (int) $this->db->table('user_has_unread_notifications')
            ->eq('user_id', $userId)
            ->count();
    }

    /**
     * 获取当前用户最近的未读通知列表
     *
     * @param  int $limit
     * @return array
     */
    public function getRecentUnread($limit = 8)
    {
        $userId = (int) $this->userSession->getId();
        if ($userId <= 0) {
            return array();
        }

        $items = $this->userUnreadNotificationModel->getAll($userId);
        if (count($items) > $limit) {
            $items = array_slice(array_reverse($items), 0, $limit);
        } else {
            $items = array_reverse($items);
        }

        return $items;
    }

    /**
     * 触发轻量级懒扫描（已内置 5 分钟节流保护）
     *
     * @param int $projectId
     */
    public function triggerLazyScan($projectId = 0)
    {
        if ($this->userSession->isLogged()) {
            $this->courseDeadlineScannerModel->scanIfDue((int) $projectId);
        }
    }
}
