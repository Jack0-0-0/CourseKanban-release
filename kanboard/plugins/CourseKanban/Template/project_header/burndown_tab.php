<?php
$canViewAnalytics = isset($project['id']) && $this->user->hasProjectAccess('CourseAnalyticController', 'burndown', $project['id']);
$isAnalyticActive = ($this->app->checkMenuSelection('CourseAnalyticController') !== ''
    || $this->app->checkMenuSelection('AnalyticController') !== '');
?>
<?php if ($canViewAnalytics): ?>
    <li class="ck-view-burndown-tab <?= $isAnalyticActive ? 'active' : '' ?>">
        <?= $this->url->icon(
            'line-chart',
            '燃尽图分析',
            'CourseAnalyticController',
            'burndown',
            array('plugin' => 'CourseKanban', 'project_id' => $project['id']),
            false,
            'view-burndown'
        ) ?>
    </li>
<?php endif ?>
