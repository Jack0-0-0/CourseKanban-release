<?php

namespace Kanboard\Plugin\CourseKanban\Model;

use Kanboard\Model\UserModel;
use Kanboard\Notification\MailNotification;
use Kanboard\Notification\WebNotification;

/**
 * 扩展用户模型：确保新创建/邀请的用户默认开启站内通知
 */
class CourseUserModel extends UserModel
{
    /**
     * 创建用户时默认开启站内 Web 通知
     *
     * @param  array $values
     * @return bool|int
     */
    public function create(array $values)
    {
        if (! array_key_exists('notifications_enabled', $values)) {
            $values['notifications_enabled'] = 1;
        }

        $userId = parent::create($values);

        if ($userId !== false && (int) $userId > 0) {
            $selectedTypes = $this->userNotificationTypeModel->getSelectedTypes((int) $userId);
            if (empty($selectedTypes)) {
                $this->userNotificationTypeModel->saveSelectedTypes(
                    (int) $userId,
                    array(WebNotification::TYPE, MailNotification::TYPE)
                );
            }
        }

        return $userId;
    }
}
