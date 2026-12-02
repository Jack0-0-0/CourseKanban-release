<?php
use Kanboard\Plugin\CourseKanban\Model\CourseBurndownModel;

if (! isset($burndown)) {
    $modeParam = isset($_REQUEST['mode']) ? $_REQUEST['mode'] : CourseBurndownModel::MODE_COUNT;
    $fromParam = isset($values['from']) ? $values['from'] : '';
    $toParam = isset($values['to']) ? $values['to'] : '';
    $burndown = $this->courseBurndown->build($project['id'], $fromParam, $toParam, $modeParam);
}

$mode = isset($burndown['mode']) ? $burndown['mode'] : CourseBurndownModel::MODE_COUNT;
$fromVal = isset($burndown['from']) ? $burndown['from'] : (isset($values['from']) ? $values['from'] : '');
$toVal = isset($burndown['to']) ? $burndown['to'] : (isset($values['to']) ? $values['to'] : '');
$deviation = isset($burndown['deviation']) ? $burndown['deviation'] : array('status' => 'on_track', 'message' => '');
$unitLabel = $mode === CourseBurndownModel::MODE_SCORE ? '复杂度分' : '任务数量';
$canRefreshStats = isset($project['id']) && $this->user->hasProjectAccess('CourseAnalyticController', 'refreshStats', $project['id']);
?>

<?php if (! $is_ajax): ?>
    <div class="page-header">
        <h2>课程项目燃尽图</h2>
    </div>
<?php endif ?>

<div class="ck-burndown-toolbar">
    <div class="ck-burndown-modes">
        <span class="ck-toolbar-label">统计口径：</span>
        <?= $this->url->link(
            '按任务数量（默认）',
            'CourseAnalyticController',
            'burndown',
            array('plugin' => 'CourseKanban', 'project_id' => $project['id'], 'mode' => CourseBurndownModel::MODE_COUNT, 'from' => $fromVal, 'to' => $toVal),
            false,
            'ck-mode-btn ' . ($mode === CourseBurndownModel::MODE_COUNT ? 'is-active' : '')
        ) ?>
        <?= $this->url->link(
            '按复杂度 / 预估工时',
            'CourseAnalyticController',
            'burndown',
            array('plugin' => 'CourseKanban', 'project_id' => $project['id'], 'mode' => CourseBurndownModel::MODE_SCORE, 'from' => $fromVal, 'to' => $toVal),
            false,
            'ck-mode-btn ' . ($mode === CourseBurndownModel::MODE_SCORE ? 'is-active' : '')
        ) ?>
    </div>

    <?php if ($canRefreshStats): ?>
        <div class="ck-burndown-actions">
            <?= $this->url->link(
                '<i class="fa fa-refresh"></i> 刷新当日统计',
                'CourseAnalyticController',
                'refreshStats',
                array(
                    'plugin' => 'CourseKanban',
                    'project_id' => $project['id'],
                    'mode' => $mode,
                    'csrf_token' => $this->app->getToken()->getReusableCSRFToken(),
                ),
                false,
                'btn btn-blue'
            ) ?>
        </div>
    <?php endif ?>
</div>

<?php if (! empty($deviation['message'])): ?>
    <?php
        $bannerClass = 'alert-info';
        if ($deviation['status'] === 'behind') {
            $bannerClass = 'alert-error';
        } elseif ($deviation['status'] === 'ahead') {
            $bannerClass = 'alert-success';
        }
    ?>
    <div class="alert <?= $bannerClass ?> ck-deviation-banner">
        <strong>进度评估结论：</strong><?= $this->text->e($deviation['message']) ?>
        <span class="ck-deviation-meta">
            （口径：<?= $unitLabel ?> | 已自动剔除【完成】列 | 周期：<?= $this->text->e($fromVal) ?> ~ <?= $this->text->e($toVal) ?><?= ! empty($burndown['used_fallback']) ? '，自动按任务时间范围兜底' : '' ?>）
        </span>
    </div>
<?php endif ?>

<?php if (empty($burndown['display_graph'])): ?>
    <p class="alert">
        <?= $canRefreshStats
            ? '当前项目暂无可用任务或统计快照，请先创建任务或点击右上角“刷新当日统计”。'
            : '当前项目暂无可用任务或统计快照。' ?>
    </p>
<?php else: ?>
    <div class="ck-burndown-chart-wrap">
        <?= $this->app->component('course-project-burndown', array(
            'categories' => $burndown['categories'],
            'actualSeries' => $burndown['actual_series'],
            'idealSeries' => $burndown['ideal_series'],
            'labelActual' => '实际剩余工作量（' . $unitLabel . '）',
            'labelIdeal' => '理想燃尽参考线',
            'unitLabel' => $unitLabel,
        )) ?>
    </div>
<?php endif ?>

<hr/>

<form method="post" class="form-inline" action="<?= $this->url->href('CourseAnalyticController', 'burndown', array('plugin' => 'CourseKanban', 'project_id' => $project['id'], 'mode' => $mode)) ?>" autocomplete="off">
    <?= $this->form->csrf() ?>
    <?= $this->form->hidden('mode', array('mode' => $mode)) ?>
    <?= $this->form->date('开始日期', 'from', array('from' => $fromVal)) ?>
    <?= $this->form->date('结束日期', 'to', array('to' => $toVal)) ?>
    <?= $this->modal->submitButtons(array('submitLabel' => '重新计算')) ?>
</form>

<p class="alert alert-info">
    说明：本燃尽图复用 <code>project_daily_column_stats</code> 每日快照并显式剔除【完成】列；任务拖入【完成】列后（保持看板可见），剩余工作量将即时下降。
</p>
