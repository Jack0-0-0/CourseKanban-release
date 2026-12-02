<?php
use Kanboard\Plugin\CourseKanban\Helper\CourseTaskHelper;

$dueBadge = CourseTaskHelper::getDueBadgeInfo($task);
$dueTs = isset($task['date_due']) ? (int) $task['date_due'] : 0;
$priorityVal = isset($task['priority']) ? (int) $task['priority'] : 1;
$dueTitle = $dueTs > 0 ? ('截止时间：' . $this->dt->datetime($dueTs)) : '';
$isHidden = ($dueBadge['state'] === 'none');
?>
<div class="ck-card-status-row"
     data-ck-state="<?= $this->text->e($dueBadge['state']) ?>"
     data-priority="<?= $priorityVal ?>"
     data-due-ts="<?= $dueTs ?>"
     data-due-title="<?= $this->text->e($dueTitle) ?>"
     style="<?= $isHidden ? 'display:none;' : '' ?>">
    <span class="ck-due-badge <?= $this->text->e($dueBadge['class']) ?>"<?= $dueTitle !== '' ? ' title="' . $this->text->e($dueTitle) . '"' : '' ?>>
        <?php if ($dueBadge['state'] === 'completed'): ?>
            <i class="fa fa-check-circle"></i>
        <?php elseif ($dueBadge['state'] === 'overdue'): ?>
            <i class="fa fa-exclamation-triangle"></i>
        <?php elseif ($dueBadge['state'] === 'due_soon'): ?>
            <i class="fa fa-clock-o"></i>
        <?php elseif ($dueBadge['state'] === 'normal'): ?>
            <i class="fa fa-calendar-o"></i>
        <?php endif ?>
        <?= $this->text->e($dueBadge['label']) ?>
    </span>
</div>
