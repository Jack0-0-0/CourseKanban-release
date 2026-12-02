<?php
// 首屏渲染仅读取当前未读数，预警懒扫描改为页面加载后由 JS 延迟异步触发
$unreadCount = $this->courseNotification->getUnreadCount();
$dropdownUrl = $this->url->href('CourseNotificationController', 'dropdown', array('plugin' => 'CourseKanban'));
$lazySyncUrl = $this->url->href('CourseNotificationController', 'lazySync', array(
    'plugin' => 'CourseKanban',
    'project_id' => isset($project['id']) ? (int) $project['id'] : 0,
));
$checkNowUrl = $this->url->href('CourseNotificationController', 'checkNow', array(
    'plugin' => 'CourseKanban',
    'csrf_token' => $this->app->getToken()->getReusableCSRFToken(),
));
$markAllUrl = $this->url->href('CourseNotificationController', 'markAllRead', array(
    'plugin' => 'CourseKanban',
    'csrf_token' => $this->app->getToken()->getReusableCSRFToken(),
));
?>
<span class="notification ck-notif-wrapper"
      data-dropdown-url="<?= $dropdownUrl ?>"
      data-lazy-sync-url="<?= $lazySyncUrl ?>"
      data-check-now-url="<?= $checkNowUrl ?>"
      data-mark-all-url="<?= $markAllUrl ?>">
    <a href="#" class="ck-notif-bell <?= $unreadCount > 0 ? 'has-unread' : '' ?>"
       title="站内通知与截止预警"
       aria-label="站内通知与截止预警">
        <i class="fa fa-bell <?= $unreadCount > 0 ? 'web-notification-icon' : '' ?>"></i>
        <span class="ck-notif-badge" style="<?= $unreadCount > 0 ? '' : 'display:none;' ?>"><?= $unreadCount > 99 ? '99+' : $unreadCount ?></span>
    </a>
    <div class="ck-notif-panel" style="display:none;">
        <div class="ck-notif-loading">正在加载通知...</div>
    </div>
</span>
