<?php

namespace Kanboard\Plugin\CourseKanban\Model;

use Kanboard\Model\NotificationModel;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\CourseKanban\EventBuilder\CourseEventBuilder;

/**
 * 扩展通知模型：挂载 CourseEventBuilder，确保自定义预警事件正确解析标题与跳转任务 ID
 */
class CourseNotificationModel extends NotificationModel
{
    /**
     * 优先交由课程预警构建器解析通知标题（带触发者）
     */
    public function getTitleWithAuthor($eventAuthor, $eventName, array $eventData)
    {
        $title = CourseEventBuilder::getInstance($this->container)->buildTitleWithAuthor($eventAuthor, $eventName, $eventData);
        if ($title !== '') {
            return $title;
        }

        return parent::getTitleWithAuthor($eventAuthor, $eventName, $eventData);
    }

    /**
     * 优先交由课程预警构建器解析通知标题（无触发者）
     */
    public function getTitleWithoutAuthor($eventName, array $eventData)
    {
        $title = CourseEventBuilder::getInstance($this->container)->buildTitleWithoutAuthor($eventName, $eventData);
        if ($title !== '') {
            return $title;
        }

        return parent::getTitleWithoutAuthor($eventName, $eventData);
    }

    /**
     * 获取跳转的任务 ID
     *
     * @param  string $eventName
     * @param  array  $eventData
     * @return int
     */
    public function getTaskIdFromEvent($eventName, array $eventData)
    {
        if (isset($eventData['task']['id'])) {
            return (int) $eventData['task']['id'];
        }

        if ($eventName === TaskModel::EVENT_OVERDUE && isset($eventData['tasks'][0]['id'])) {
            return (int) $eventData['tasks'][0]['id'];
        }

        return parent::getTaskIdFromEvent($eventName, $eventData);
    }

    /**
     * 将自定义预警事件构建器加入通知迭代器
     *
     * @return \Kanboard\EventBuilder\EventIteratorBuilder
     */
    protected function getIteratorBuilder()
    {
        $iterator = parent::getIteratorBuilder();
        $iterator->withBuilder(CourseEventBuilder::getInstance($this->container));
        return $iterator;
    }
}
