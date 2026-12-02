<?php
// 仅在看板视图下渲染任务操作（新建任务）与一键快捷筛选栏（燃尽图作为同级页面在上方视图切换栏中展示）
if (! isset($project['id']) || $this->app->checkMenuSelection('BoardViewController') === '') {
    return;
}

$projectId = (int) $project['id'];
$currentSearch = trim((string) (isset($_GET['search']) ? $_GET['search'] : ''));
if ($currentSearch === '' && isset($_SESSION['filters'][$projectId])) {
    $currentSearch = trim((string) $_SESSION['filters'][$projectId]);
}
if ($currentSearch === '') {
    $currentSearch = 'status:open';
}

$quickFilters = array(
    array('label' => '全部', 'filter' => 'status:open', 'icon' => 'fa-th-large', 'tone' => 'default'),
    array('label' => '只看我的', 'filter' => 'status:open assignee:me', 'icon' => 'fa-user', 'tone' => 'info'),
    array('label' => '高优先级', 'filter' => 'status:open priority:3', 'icon' => 'fa-exclamation-circle', 'tone' => 'danger'),
    array('label' => '即将逾期', 'filter' => 'status:open course_due:due_soon', 'icon' => 'fa-clock-o', 'tone' => 'warning'),
    array('label' => '已逾期', 'filter' => 'status:open course_due:overdue', 'icon' => 'fa-calendar-times-o', 'tone' => 'overdue'),
);

$canCreateTask = $this->user->hasProjectAccess('TaskCreationController', 'show', $projectId);
$canMoveBoard = $this->user->hasProjectAccess('CourseBoardController', 'moveTask', $projectId);
$canManageDone = $this->projectRole->canManageCompletion($projectId);
$moveTaskUrl = $canMoveBoard ? $this->url->href('CourseBoardController', 'moveTask', array(
    'plugin' => 'CourseKanban',
    'project_id' => $projectId,
    'csrf_token' => $this->app->getToken()->getReusableCSRFToken(),
)) : '';
?>
<div class="ck-quick-filters"
     data-project-id="<?= $projectId ?>"
     data-move-url="<?= $moveTaskUrl ?>"
     data-can-move="<?= $canMoveBoard ? '1' : '0' ?>"
     data-can-manage-done="<?= $canManageDone ? '1' : '0' ?>">
    <div class="ck-toolbar-actions">
        <?php if ($canCreateTask): ?>
            <?= $this->url->link(
                '<i class="fa fa-plus fa-fw js-modal-large" aria-hidden="true"></i> 新建任务',
                'TaskCreationController',
                'show',
                array('project_id' => $projectId),
                false,
                'js-modal-large ck-action-btn ck-create-btn'
            ) ?>
        <?php endif ?>
    </div>

    <div class="ck-toolbar-filters">
        <span class="ck-quick-filters-label"><i class="fa fa-bolt"></i> 快捷筛选：</span>
        <?php foreach ($quickFilters as $item): ?>
            <?php $isActive = ($currentSearch === $item['filter']); ?>
            <a href="#"
               class="ck-quick-filter-btn ck-tone-<?= $item['tone'] ?> filter-helper <?= $isActive ? 'is-active' : '' ?>"
               data-filter="<?= $this->text->e($item['filter']) ?>">
                <i class="fa <?= $item['icon'] ?>"></i> <?= $this->text->e($item['label']) ?>
            </a>
        <?php endforeach ?>
    </div>
</div>
