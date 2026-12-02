<details class="accordion-section" open>
    <summary class="accordion-title"><?= t('Comments') ?>（支持 Markdown 与 @成员 提醒）</summary>
    <div class="accordion-content comments" id="comments">
        <?php if (!isset($is_public) || !$is_public): ?>
            <div class="comment-sorting">
                <small>
                    <?php if ($editable): ?>
                        <?= $this->modal->medium('comment', '添加评论', 'CommentController', 'create', array('task_id' => $task['id'])) ?>
                    <?php endif ?>
                    <?= $this->url->icon('sort', '切换排序', 'CommentController', 'toggleSorting', array('task_id' => $task['id'], 'csrf_token' => $this->app->getToken()->getReusableCSRFToken())) ?>
                    <?php if ($editable): ?>
                        <?= $this->modal->medium('paper-plane', t('Send by email'), 'CommentMailController', 'create', array('task_id' => $task['id'])) ?>
                    <?php endif ?>
                </small>
            </div>
        <?php endif ?>

        <?php if (empty($comments)): ?>
            <p class="alert ck-comment-empty">暂无任务评论。小提示：在评论中输入 <code>@用户名</code> 可向对应成员发送站内红点提醒。</p>
        <?php endif ?>

        <?php foreach ($comments as $comment): ?>
            <?= $this->render('comment/show', array(
                'comment'   => $comment,
                'task'      => $task,
                'project'   => $project,
                'editable'  => $editable,
                'is_public' => isset($is_public) && $is_public,
            )) ?>
        <?php endforeach ?>

        <?php if ($editable): ?>
            <?= $this->render('task_comments/create', array(
                'values'   => array(
                    'user_id' => $this->user->getId(),
                    'task_id' => $task['id'],
                    'project_id' => $task['project_id'],
                ),
                'errors'   => array(),
                'task'     => $task,
            )) ?>
        <?php endif ?>
    </div>
</details>
