<?php

namespace Kanboard\Plugin\CourseKanban\Filter;

use Kanboard\Core\Filter\FilterInterface;
use Kanboard\Filter\BaseFilter;
use Kanboard\Model\ColumnModel;
use Kanboard\Model\TaskModel;

/**
 * 课程看板自定义筛选器：支持 course_due:due_soon 与 course_due:overdue
 */
class CourseTaskDueFilter extends BaseFilter implements FilterInterface
{
    /**
     * 获取支持的搜索属性名
     *
     * @return string[]
     */
    public function getAttributes()
    {
        return array('course_due');
    }

    /**
     * 应用临期/逾期过滤条件（自动排除已完成与已归档任务）
     *
     * @return FilterInterface
     */
    public function apply()
    {
        $now = time();
        $mode = strtolower(trim((string) $this->value));

        $this->query
            ->eq(TaskModel::TABLE . '.is_active', TaskModel::STATUS_OPEN)
            ->beginOr()
                ->isNull(TaskModel::TABLE . '.date_completed')
                ->eq(TaskModel::TABLE . '.date_completed', 0)
            ->closeOr()
            ->notIn(ColumnModel::TABLE . '.title', array('完成', '已完成', 'Done', 'done'))
            ->notNull(TaskModel::TABLE . '.date_due')
            ->gt(TaskModel::TABLE . '.date_due', 0);

        if ($mode === 'overdue') {
            $this->query->lt(TaskModel::TABLE . '.date_due', $now);
        } elseif ($mode === 'due_soon') {
            $this->query
                ->gte(TaskModel::TABLE . '.date_due', $now)
                ->lte(TaskModel::TABLE . '.date_due', $now + 48 * 3600);
        }

        return $this;
    }
}
