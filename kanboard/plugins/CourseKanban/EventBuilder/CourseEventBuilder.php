<?php

namespace Kanboard\Plugin\CourseKanban\EventBuilder;

use Kanboard\Event\GenericEvent;
use Kanboard\EventBuilder\BaseEventBuilder;

/**
 * 课程预警通知事件文案构建器（支持 task.due_soon / task.overdue）
 */
class CourseEventBuilder extends BaseEventBuilder
{
    const EVENT_TASK_DUE_SOON = 'course.task.due_soon';
    const EVENT_TASK_OVERDUE = 'course.task.overdue';

    /**
     * 构建事件对象（本构建器主要用于通知渲染）
     *
     * @return GenericEvent|null
     */
    public function buildEvent()
    {
        return null;
    }

    /**
     * 构建带触发者名称的通知标题
     *
     * @param  string $author
     * @param  string $eventName
     * @param  array  $eventData
     * @return string
     */
    public function buildTitleWithAuthor($author, $eventName, array $eventData)
    {
        return $this->buildTitleWithoutAuthor($eventName, $eventData);
    }

    /**
     * 构建站内未读通知列表展示标题（防止空白通知）
     *
     * @param  string $eventName
     * @param  array  $eventData
     * @return string
     */
    public function buildTitleWithoutAuthor($eventName, array $eventData)
    {
        $task = isset($eventData['task']) && is_array($eventData['task']) ? $eventData['task'] : array();
        $taskId = isset($task['id']) ? (int) $task['id'] : 0;
        $taskTitle = isset($task['title']) ? $task['title'] : '未命名任务';
        $dueTs = isset($task['date_due']) ? (int) $task['date_due'] : 0;
        $dueText = $dueTs > 0 ? date('Y-m-d H:i', $dueTs) : '';

        if ($eventName === self::EVENT_TASK_DUE_SOON) {
            return sprintf('【临期预警】任务 #%d「%s」即将于 %s 截止', $taskId, $taskTitle, $dueText);
        }

        if ($eventName === self::EVENT_TASK_OVERDUE && ! empty($task)) {
            $overdueDays = $dueTs > 0 ? max(1, (int) ceil((time() - $dueTs) / 86400)) : 1;
            return sprintf('【逾期预警】任务 #%d「%s」已逾期 %d 天（原定 %s）', $taskId, $taskTitle, $overdueDays, $dueText);
        }

        return '';
    }
}
