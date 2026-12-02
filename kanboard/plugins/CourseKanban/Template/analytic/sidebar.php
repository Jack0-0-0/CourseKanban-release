<?php
$canViewCoreAnalytics = isset($project['id']) && $this->user->hasProjectAccess('AnalyticController', 'taskDistribution', $project['id']);
$canViewBurndown = isset($project['id']) && $this->user->hasProjectAccess('CourseAnalyticController', 'burndown', $project['id']);
?>
<div class="sidebar">
    <ul>
        <?php if ($canViewCoreAnalytics): ?>
            <li <?= $this->app->checkMenuSelection('AnalyticController', 'taskDistribution') ?>>
                <?= $this->modal->replaceLink(t('Task distribution'), 'AnalyticController', 'taskDistribution', array('project_id' => $project['id'])) ?>
            </li>
            <li <?= $this->app->checkMenuSelection('AnalyticController', 'userDistribution') ?>>
                <?= $this->modal->replaceLink(t('User repartition'), 'AnalyticController', 'userDistribution', array('project_id' => $project['id'])) ?>
            </li>
            <li <?= $this->app->checkMenuSelection('AnalyticController', 'cfd') ?>>
                <?= $this->modal->replaceLink(t('Cumulative flow diagram'), 'AnalyticController', 'cfd', array('project_id' => $project['id'])) ?>
            </li>
        <?php endif ?>

        <?php if ($canViewBurndown): ?>
            <li class="<?= ($this->app->checkMenuSelection('CourseAnalyticController', 'burndown') || $this->app->checkMenuSelection('AnalyticController', 'burndown')) ? 'active' : '' ?>">
                <?= $this->modal->replaceLink('燃尽图（双口径/理想线）', 'CourseAnalyticController', 'burndown', array('plugin' => 'CourseKanban', 'project_id' => $project['id'])) ?>
            </li>
        <?php endif ?>

        <?php if ($canViewCoreAnalytics): ?>
            <li <?= $this->app->checkMenuSelection('AnalyticController', 'averageTimeByColumn') ?>>
                <?= $this->modal->replaceLink(t('Average time into each column'), 'AnalyticController', 'averageTimeByColumn', array('project_id' => $project['id'])) ?>
            </li>
            <li <?= $this->app->checkMenuSelection('AnalyticController', 'leadAndCycleTime') ?>>
                <?= $this->modal->replaceLink(t('Lead and cycle time'), 'AnalyticController', 'leadAndCycleTime', array('project_id' => $project['id'])) ?>
            </li>
            <li <?= $this->app->checkMenuSelection('AnalyticController', 'timeComparison') ?>>
                <?= $this->modal->replaceLink(t('Estimated vs actual time'), 'AnalyticController', 'timeComparison', array('project_id' => $project['id'])) ?>
            </li>
            <li <?= $this->app->checkMenuSelection('AnalyticController', 'estimatedVsActualByColumn') ?>>
                <?= $this->modal->replaceLink(t('Estimated vs actual time per column'), 'AnalyticController', 'estimatedVsActualByColumn', array('project_id' => $project['id'])) ?>
            </li>
        <?php endif ?>

        <?= $this->hook->render('template:analytic:sidebar', array('project' => $project)) ?>
    </ul>
</div>
