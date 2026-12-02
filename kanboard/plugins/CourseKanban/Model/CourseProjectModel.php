<?php

namespace Kanboard\Plugin\CourseKanban\Model;

use Kanboard\Model\ProjectModel;

/**
 * 扩展项目模型：新建课程项目时锁定优先级范围 1~3，并支持保存起止日期
 */
class CourseProjectModel extends ProjectModel
{
    /**
     * 创建项目并应用课程默认配置（优先级 1~3、起止日期）
     *
     * @param  array   $values
     * @param  integer $userId
     * @param  bool    $addUser
     * @return int|false
     */
    public function create(array $values, $userId = 0, $addUser = false)
    {
        // 统一锁定课程项目优先级口径为 1(低) ~ 3(高)，默认 1(低)
        $values['priority_start'] = 1;
        $values['priority_end'] = 3;
        if (! isset($values['priority_default']) || (int) $values['priority_default'] < 1 || (int) $values['priority_default'] > 3) {
            $values['priority_default'] = 1;
        }

        // 兼容 ProjectCreationController 未透传表单 start_date / end_date 的情况
        if (isset($this->request)) {
            $requestValues = $this->request->getValues();
            if (empty($values['start_date']) && ! empty($requestValues['start_date'])) {
                $values['start_date'] = $requestValues['start_date'];
            }
            if (empty($values['end_date']) && ! empty($requestValues['end_date'])) {
                $values['end_date'] = $requestValues['end_date'];
            }
        }

        if (! empty($values['start_date'])) {
            $values['start_date'] = $this->dateParser->getIsoDate($values['start_date']);
        }
        if (! empty($values['end_date'])) {
            $values['end_date'] = $this->dateParser->getIsoDate($values['end_date']);
        }

        return parent::create($values, $userId, $addUser);
    }
}
