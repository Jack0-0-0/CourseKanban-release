<?php

namespace Kanboard\Plugin\CourseKanban\Helper;

use Kanboard\Helper\TaskHelper;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\CourseKanban\Model\CourseColumnSyncModel;

/**
 * 扩展任务辅助类：统一优先级 1~3（低/中/高）与截止日期动态状态标签
 */
class CourseTaskHelper extends TaskHelper
{
    /**
     * 课程项目优先级映射（0 兜底为低）
     *
     * @param  int $priority
     * @return array{level:int,label:string,class:string}
     */
    public static function getPriorityMeta($priority)
    {
        $p = (int) $priority;
        if ($p >= 3) {
            return array('level' => 3, 'label' => '高', 'class' => 'ck-priority-high');
        }
        if ($p === 2) {
            return array('level' => 2, 'label' => '中', 'class' => 'ck-priority-medium');
        }

        return array('level' => 1, 'label' => '低', 'class' => 'ck-priority-low');
    }

    /**
     * 计算任务动态截止状态（已完成 / 已逾期 X 天 / 临期 / 正常）
     *
     * @param  array    $task
     * @param  int|null $now
     * @return array{state:string,label:string,class:string}
     */
    public static function getDueBadgeInfo(array $task, $now = null)
    {
        $now = $now === null ? time() : (int) $now;
        $columnTitle = isset($task['column_title']) ? $task['column_title'] : '';
        $isCompleted = ((int) (isset($task['is_active']) ? $task['is_active'] : 1) === TaskModel::STATUS_CLOSED)
            || (! empty($task['date_completed']) && (int) $task['date_completed'] > 0)
            || CourseColumnSyncModel::isDoneColumnTitle($columnTitle);

        if ($isCompleted) {
            return array(
                'state' => 'completed',
                'label' => '已完成',
                'class' => 'ck-due-completed',
            );
        }

        $dueTs = isset($task['date_due']) ? (int) $task['date_due'] : 0;
        if ($dueTs <= 0) {
            return array(
                'state' => 'none',
                'label' => '',
                'class' => '',
            );
        }

        $diff = $dueTs - $now;
        if ($diff < 0) {
            $days = max(1, (int) ceil(abs($diff) / 86400));
            return array(
                'state' => 'overdue',
                'label' => '已逾期 ' . $days . ' 天',
                'class' => 'ck-due-overdue',
            );
        }

        if ($diff <= 48 * 3600) {
            if ($diff < 3600) {
                $label = '即将逾期（不足1小时）';
            } elseif ($diff < 86400) {
                $hours = max(1, (int) ceil($diff / 3600));
                $label = '即将逾期（剩 ' . $hours . ' 小时）';
            } else {
                $days = (int) ceil($diff / 86400);
                $label = '剩余 ' . $days . ' 天';
            }

            return array(
                'state' => 'due_soon',
                'label' => $label,
                'class' => 'ck-due-soon',
            );
        }

        $days = (int) ceil($diff / 86400);
        return array(
            'state' => 'normal',
            'label' => '剩余 ' . $days . ' 天',
            'class' => 'ck-due-normal',
        );
    }

    /**
     * 表单指派人字段：将原“我”文本链接升级为与标签同行右对齐的“指派给我”胶囊按钮，下拉框占满整列对齐
     *
     * @param  array $users
     * @param  array $values
     * @param  array $errors
     * @param  array $attributes
     * @return string
     */
    public function renderAssigneeField(array $users, array $values, array $errors = array(), array $attributes = array())
    {
        if (isset($values['project_id']) && ! $this->helper->projectRole->canChangeAssignee($values)) {
            return '';
        }

        $attributes = array_merge(array('tabindex="5"'), $attributes);

        $html = '<div class="ck-assignee-header">';
        $html .= $this->helper->form->label(t('Assignee'), 'owner_id');
        $html .= '<a href="#" class="assign-me ck-assign-me-pill" data-target-id="form-owner_id" data-current-id="' . $this->userSession->getId() . '" title="' . t('Assign to me') . '" aria-label="' . t('Assign to me') . '">';
        $html .= '<i class="fa fa-user-o" aria-hidden="true"></i> 指派给我';
        $html .= '</a>';
        $html .= '</div>';
        $html .= $this->helper->form->select('owner_id', $users, $values, $errors, $attributes);

        return $html;
    }

    /**
     * 表单预估工时字段：将“小时”单位内联对齐，避免在网格布局中换行错位
     *
     * @param  array $values
     * @param  array $errors
     * @param  array $attributes
     * @return string
     */
    public function renderTimeEstimatedField(array $values, array $errors = array(), array $attributes = array())
    {
        $attributes = array_merge(array('tabindex="12"'), $attributes);

        $html = $this->helper->form->label(t('Original estimate'), 'time_estimated');
        $html .= '<div class="ck-input-with-unit">';
        $html .= $this->helper->form->numeric('time_estimated', $values, $errors, $attributes);
        $html .= '<span class="ck-unit">' . t('hours') . '</span>';
        $html .= '</div>';

        return $html;
    }

    /**
     * 表单实际花费工时字段：与预估工时同级对齐
     *
     * @param  array $values
     * @param  array $errors
     * @param  array $attributes
     * @return string
     */
    public function renderTimeSpentField(array $values, array $errors = array(), array $attributes = array())
    {
        $attributes = array_merge(array('tabindex="13"'), $attributes);

        $html = $this->helper->form->label(t('Time spent'), 'time_spent');
        $html .= '<div class="ck-input-with-unit">';
        $html .= $this->helper->form->numeric('time_spent', $values, $errors, $attributes);
        $html .= '<span class="ck-unit">' . t('hours') . '</span>';
        $html .= '</div>';

        return $html;
    }

    /**
     * 表单所属列下拉框：普通员工不可直接在【完成】列新建任务，自动隐藏完成列选项
     *
     * @param  array $columns
     * @param  array $values
     * @param  array $errors
     * @param  array $attributes
     * @return string
     */
    public function renderColumnField(array $columns, array $values, array $errors = array(), array $attributes = array())
    {
        if (isset($values['project_id']) && ! $this->helper->projectRole->canManageCompletion((int) $values['project_id'])) {
            $projectId = (int) $values['project_id'];
            $filtered = array();
            foreach ($columns as $columnId => $title) {
                if ($this->helper->projectRole->canCreateTaskInColumn($projectId, (int) $columnId)) {
                    $filtered[$columnId] = $title;
                }
            }
            if (! empty($filtered)) {
                $columns = $filtered;
            }
        }

        return parent::renderColumnField($columns, $values, $errors, $attributes);
    }

    /**
     * 表单优先级下拉框：锁定为 1=低、2=中、3=高
     *
     * @param  array $project
     * @param  array $values
     * @return string
     */
    public function renderPriorityField(array $project, array $values)
    {
        $options = array(
            1 => '低 (1)',
            2 => '中 (2)',
            3 => '高 (3)',
        );

        $defaultPriority = isset($project['priority_default']) ? (int) $project['priority_default'] : 1;
        if ($defaultPriority < 1 || $defaultPriority > 3) {
            $defaultPriority = 1;
        }

        if (! isset($values['priority']) || (int) $values['priority'] < 1 || (int) $values['priority'] > 3) {
            $values['priority'] = $defaultPriority;
        }

        $html = $this->helper->form->label('优先级', 'priority');
        $html .= $this->helper->form->select('priority', $options, $values, array(), array('tabindex="9"'));

        return $html;
    }

    /**
     * 卡片优先级中文彩色徽章（3=高红 / 2=中橙 / 1或0=低蓝）
     *
     * @param  int $priority
     * @return string
     */
    public function renderPriority($priority)
    {
        $meta = self::getPriorityMeta($priority);

        $html = '<span class="task-priority ck-priority-badge ' . $meta['class'] . '" title="优先级：' . $meta['label'] . '">';
        $html .= '<span class="ui-helper-hidden-accessible">优先级 </span>';
        $html .= $meta['label'];
        $html .= '</span>';

        return $html;
    }
}
