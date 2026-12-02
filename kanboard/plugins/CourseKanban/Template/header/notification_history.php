<div class="page-header">
    <h2>过往通知记录（已读归档）</h2>
</div>

<div class="ck-history-toolbar">
    <span class="ck-history-tip">
        <i class="fa fa-history"></i> 最近 <?= count($history) ?> 条已读通知（支持点击整行直接跳转至对应任务）
    </span>
    <?php if (! empty($history)): ?>
        <?= $this->url->link(
            '<i class="fa fa-trash-o"></i> 清空历史',
            'CourseNotificationController',
            'clearHistory',
            array(
                'plugin' => 'CourseKanban',
                'csrf_token' => $this->app->getToken()->getReusableCSRFToken(),
            ),
            false,
            'btn js-modal-replace ck-history-clear-btn'
        ) ?>
    <?php endif ?>
</div>

<?php if (empty($history)): ?>
    <div class="ck-notif-empty ck-history-empty">
        <i class="fa fa-inbox"></i> 暂无过往已读通知记录。点击通知或“一键全部已读”后，记录会自动保存在这里，防止误触遗漏。
    </div>
<?php else: ?>
    <div class="ck-history-list">
        <?php foreach ($history as $item): ?>
            <?php
                $eventName = isset($item['event_name']) ? (string) $item['event_name'] : '';
                $taskId = isset($item['task_id']) ? (int) $item['task_id'] : 0;
                $commentId = isset($item['comment_id']) ? (int) $item['comment_id'] : 0;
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

                $targetUrl = $taskId > 0
                    ? $this->url->href('TaskViewController', 'show', array('task_id' => $taskId), $commentId > 0 ? 'comment-' . $commentId : '')
                    : '';
            ?>
            <?php if ($targetUrl !== ''): ?>
                <a class="ck-notif-item ck-notif-item-link ck-history-item" href="<?= $targetUrl ?>">
                    <div class="ck-notif-item-meta">
                        <span class="ck-notif-tag ck-notif-tag-<?= $tagClass ?>"><i class="fa <?= $icon ?>"></i> <?= $tag ?></span>
                        <span class="ck-notif-time">
                            通知于 <?= $this->dt->datetime($item['date_creation']) ?>
                            <?php if (! empty($item['read_at'])): ?> · 已读于 <?= $this->dt->datetime($item['read_at']) ?><?php endif ?>
                        </span>
                    </div>
                    <div class="ck-notif-item-title"><?= $this->text->e($item['title']) ?></div>
                </a>
            <?php else: ?>
                <div class="ck-notif-item ck-history-item">
                    <div class="ck-notif-item-meta">
                        <span class="ck-notif-tag ck-notif-tag-<?= $tagClass ?>"><i class="fa <?= $icon ?>"></i> <?= $tag ?></span>
                        <span class="ck-notif-time">通知于 <?= $this->dt->datetime($item['date_creation']) ?></span>
                    </div>
                    <div class="ck-notif-item-title"><?= $this->text->e($item['title']) ?></div>
                </div>
            <?php endif ?>
        <?php endforeach ?>
    </div>
<?php endif ?>
