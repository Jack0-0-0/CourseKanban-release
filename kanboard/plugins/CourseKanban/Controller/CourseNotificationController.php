<?php

namespace Kanboard\Plugin\CourseKanban\Controller;

use Kanboard\Controller\BaseController;

/**
 * 站内通知与预警手动触发控制器
 */
class CourseNotificationController extends BaseController
{
    /**
     * 返回顶部铃铛下拉预览 HTML（每次打开/刷新实时同步最新预警）
     */
    public function dropdown()
    {
        $user = $this->getUser();
        $this->courseDeadlineScannerModel->scan();
        $notifications = array_reverse($this->userUnreadNotificationModel->getAll($user['id']));
        $historyCount = count($this->userUnreadNotificationModel->getHistory($user['id']));

        $this->response->html($this->template->render('CourseKanban:header/notification_dropdown', array(
            'user' => $user,
            'notifications' => array_slice($notifications, 0, 10),
            'total_unread' => count($notifications),
            'history_count' => $historyCount,
        )));
    }

    /**
     * 手动点击“立即检测预警”，强制执行一次扫描并刷新下拉面板
     */
    public function checkNow()
    {
        $this->checkReusableGETCSRFParam();
        $user = $this->getUser();
        $stats = $this->courseDeadlineScannerModel->scan();
        $notifications = array_reverse($this->userUnreadNotificationModel->getAll($user['id']));
        $historyCount = count($this->userUnreadNotificationModel->getHistory($user['id']));

        $this->response->html($this->template->render('CourseKanban:header/notification_dropdown', array(
            'user' => $user,
            'notifications' => array_slice($notifications, 0, 10),
            'total_unread' => count($notifications),
            'history_count' => $historyCount,
            'scan_stats' => $stats,
        )));
    }

    /**
     * 展示过往已读通知历史弹窗（防手滑误点一键已读）
     */
    public function history()
    {
        $user = $this->getUser();
        $history = $this->userUnreadNotificationModel->getHistory($user['id']);

        $this->response->html($this->template->render('CourseKanban:header/notification_history', array(
            'user' => $user,
            'history' => $history,
        )));
    }

    /**
     * 清空当前用户的过往通知历史记录
     */
    public function clearHistory()
    {
        $this->checkReusableGETCSRFParam();
        $user = $this->getUser();
        $this->userUnreadNotificationModel->clearHistory($user['id']);

        $this->history();
    }

    /**
     * 一键全部已读（AJAX 返回更新后的未读数）
     */
    public function markAllRead()
    {
        $this->checkReusableGETCSRFParam();
        $user = $this->getUser();
        $this->userUnreadNotificationModel->markAllAsRead($user['id']);

        $this->response->json(array('unread' => 0));
    }

    /**
     * 页面加载后延迟异步触发：执行节流截止扫描并返回最新未读通知数，避免阻塞首屏与拖拽请求
     */
    public function lazySync()
    {
        $user = $this->getUser();
        $projectId = $this->request->getIntegerParam('project_id', 0);

        $this->courseDeadlineScannerModel->scanIfDue($projectId);
        $unread = (int) $this->db->table('user_has_unread_notifications')
            ->eq('user_id', (int) $user['id'])
            ->count();

        $this->response->json(array('unread' => $unread));
    }
}
