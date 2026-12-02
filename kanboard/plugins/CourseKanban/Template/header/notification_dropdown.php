<div class="ck-notif-panel-header">
    <strong>站内通知中心 <?php if ($total_unread > 0): ?>(<?= (int) $total_unread ?> 条未读)<?php endif ?></strong>
    <div class="ck-notif-actions">
        <button type="button" class="ck-notif-btn js-ck-check-deadlines" title="立即扫描临期（≤48小时）与已逾期任务">
            <i class="fa fa-refresh"></i> 立即检测预警
        </button>
        <?php if ($total_unread > 0): ?>
            <button type="button" class="ck-notif-btn js-ck-mark-all-read">
                <i class="fa fa-check-square-o"></i> 一键全部已读
            </button>
        <?php endif ?>
    </div>
</div>

<?php if (isset($scan_stats)): ?>
    <div class="ck-notif-scan-result">
        已扫描 <?= (int) $scan_stats['scanned'] ?> 个活跃任务：新增临期 <?= (int) $scan_stats['due_soon_sent'] ?> 条、逾期 <?= (int) $scan_stats['overdue_sent'] ?> 条（防重跳过 <?= (int) $scan_stats['skipped_duplicate'] ?> 条）
    </div>
<?php endif ?>

<div class="ck-notif-list" data-unread-count="<?= (int) $total_unread ?>">
    <?php if (empty($notifications)): ?>
        <div class="ck-notif-empty">
            <?php if (isset($scan_stats) && (int) $scan_stats['skipped_duplicate'] > 0): ?>
                <i class="fa fa-info-circle"></i> 暂无未读通知（看板仍有 <?= (int) $scan_stats['skipped_duplicate'] ?> 个临期/逾期任务已预警并被标为已读，可通过看板快捷筛选查看）。
            <?php else: ?>
                <i class="fa fa-bell-slash-o"></i> 暂无未读通知，课程任务进度一切正常。
            <?php endif ?>
        </div>
    <?php else: ?>
        <?php foreach ($notifications as $notification): ?>
            <?php
                $eventName = $notification['event_name'];
                $icon = 'fa-newspaper-o';
                $tag = '通知';
                $tagClass = 'normal';
                if (strpos($eventName, 'due_soon') !== false) {
                    $icon = 'fa-clock-o';
                    $tag = '临期预警';
                    $tagClass = 'warning';
                } elseif (strpos($eventName, 'overdue') !== false) {
                    $icon = 'fa-exclamation-triangle';
                    $tag = '逾期预警';
                    $tagClass = 'danger';
                } elseif (strpos($eventName, 'comment.user.mention') !== false || strpos($eventName, 'task.user.mention') !== false) {
                    $icon = 'fa-at';
                    $tag = '@提及';
                    $tagClass = 'mention';
                } elseif (strpos($eventName, 'comment') !== false) {
                    $icon = 'fa-comments-o';
                    $tag = '评论回复';
                    $tagClass = 'info';
                } elseif (strpos($eventName, 'assignee') !== false) {
                    $icon = 'fa-user-plus';
                    $tag = '任务指派';
                    $tagClass = 'info';
                }
            ?>
            <?php
                $redirectUrl = $this->url->href(
                    'WebNotificationController',
                    'redirect',
                    array('notification_id' => $notification['id'], 'user_id' => $user['id'])
                );
            ?>
            <a class="ck-notif-item ck-notif-item-link" href="<?= $redirectUrl ?>">
                <div class="ck-notif-item-meta">
                    <span class="ck-notif-tag ck-notif-tag-<?= $tagClass ?>"><i class="fa <?= $icon ?>"></i> <?= $tag ?></span>
                    <span class="ck-notif-time"><?= $this->dt->datetime($notification['date_creation']) ?></span>
                </div>
                <div class="ck-notif-item-title">
                    <?= $this->text->e($notification['title']) ?>
                </div>
            </a>
        <?php endforeach ?>
    <?php endif ?>
</div>

<div class="ck-notif-panel-footer">
    <?php
        $historyLabel = '查看过往通知' . (! empty($history_count) ? ' (' . (int) $history_count . ')' : '');
    ?>
    <?= $this->modal->medium('history', $historyLabel, 'CourseNotificationController', 'history', array('plugin' => 'CourseKanban')) ?>
    <?= $this->modal->medium('list', '全部未读弹窗', 'WebNotificationController', 'show', array('user_id' => $user['id'])) ?>
</div>
