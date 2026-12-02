<?php

namespace Kanboard\Plugin\CourseKanban\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\CourseKanban\Model\CourseBurndownModel;

/**
 * 课程燃尽图控制器：支持任务数/复杂度双口径切换与当日快照实时刷新
 */
class CourseAnalyticController extends BaseController
{
    /**
     * 展示增强版燃尽图
     */
    public function burndown()
    {
        $project = $this->getProject();
        if (! $this->helper->user->hasProjectAccess('CourseAnalyticController', 'burndown', $project['id'])) {
            throw new AccessForbiddenException();
        }
        $values = $this->request->getValues();

        $mode = $this->request->getStringParam('mode', CourseBurndownModel::MODE_COUNT);
        if (! empty($values['mode'])) {
            $mode = $values['mode'];
        }

        $overrideFrom = $this->request->getStringParam('from', '');
        $overrideTo = $this->request->getStringParam('to', '');
        if (! empty($values['from'])) {
            $overrideFrom = $this->dateParser->getIsoDate($values['from']);
        }
        if (! empty($values['to'])) {
            $overrideTo = $this->dateParser->getIsoDate($values['to']);
        }

        $burndown = $this->courseBurndownModel->build($project['id'], $overrideFrom, $overrideTo, $mode);

        $this->response->html($this->helper->layout->analytic('CourseKanban:analytic/burndown', array(
            'project' => $project,
            'title' => '课程项目燃尽图',
            'burndown' => $burndown,
            'values' => array(
                'from' => isset($burndown['from']) ? $burndown['from'] : '',
                'to' => isset($burndown['to']) ? $burndown['to'] : '',
            ),
        )));
    }

    /**
     * 手动刷新当日统计快照并重新渲染燃尽图
     */
    public function refreshStats()
    {
        $this->checkReusableGETCSRFParam();
        $project = $this->getProject();
        if (! $this->helper->user->hasProjectAccess('CourseAnalyticController', 'refreshStats', $project['id'])) {
            throw new AccessForbiddenException();
        }
        $mode = $this->request->getStringParam('mode', CourseBurndownModel::MODE_COUNT);

        $this->courseBurndownModel->refreshTodaySnapshot($project['id']);
        $this->flash->success('已刷新当日燃尽图统计快照。');

        $this->response->redirect($this->helper->url->to(
            'CourseAnalyticController',
            'burndown',
            array('plugin' => 'CourseKanban', 'project_id' => $project['id'], 'mode' => $mode)
        ), false);
    }
}
