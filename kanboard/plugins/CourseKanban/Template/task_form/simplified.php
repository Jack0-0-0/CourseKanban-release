<?php
/**
 * 精简版任务创建/编辑共享表单：
 * 第一屏展示核心成对字段（标题、指派给/优先级、开始时间/到期时间、描述）；
 * 高级选项按“工作量与工时”与“看板属性与标签”分组对称排版。
 */
$isCreation = ! empty($is_creation);
$taskTags = isset($tags) ? $tags : array();
$hasMultipleSwimlanes = $isCreation && ! empty($swimlanes_list) && count($swimlanes_list) > 1;
$hasCategories = ! empty($categories_list) && ! (count($categories_list) === 1 && key($categories_list) == 0);
?>
<div class="ck-task-form">
    <div class="ck-form-primary">
        <div class="ck-form-field ck-field-title">
            <?= $this->task->renderTitleField($values, $errors) ?>
        </div>

        <div class="ck-form-core-grid">
            <div class="ck-form-field">
                <?= $this->task->renderAssigneeField($users_list, $values, $errors) ?>
            </div>
            <div class="ck-form-field">
                <?= $this->task->renderPriorityField($project, $values) ?>
            </div>
            <div class="ck-form-field">
                <?= $this->task->renderStartDateField($values, $errors) ?>
            </div>
            <div class="ck-form-field">
                <?= $this->task->renderDueDateField($values, $errors) ?>
            </div>
        </div>

        <div class="ck-form-field ck-field-description">
            <?= $this->task->renderDescriptionField($values, $errors) ?>
            <?= $this->task->renderDescriptionTemplateDropdown($project['id']) ?>
        </div>
    </div>

    <details class="accordion-section ck-advanced-options">
        <summary class="accordion-title ck-advanced-toggle">
            <i class="fa fa-sliders"></i> 展开更多高级选项（复杂度、预估工时、所属列、颜色、标签等）
        </summary>
        <div class="accordion-content ck-advanced-content">
            <div class="ck-advanced-group">
                <div class="ck-advanced-group-title">工作量与工时</div>
                <div class="ck-advanced-grid">
                    <div class="ck-form-field">
                        <?= $this->task->renderScoreField($values, $errors) ?>
                    </div>
                    <div class="ck-form-field">
                        <?= $this->task->renderReferenceField($values, $errors) ?>
                    </div>
                    <div class="ck-form-field">
                        <?= $this->task->renderTimeEstimatedField($values, $errors) ?>
                    </div>
                    <div class="ck-form-field">
                        <?= $this->task->renderTimeSpentField($values, $errors) ?>
                    </div>
                </div>
            </div>

            <div class="ck-advanced-group">
                <div class="ck-advanced-group-title">看板属性与标签</div>
                <div class="ck-advanced-grid">
                    <?php if ($isCreation && ! empty($columns_list)): ?>
                        <div class="ck-form-field">
                            <?= $this->task->renderColumnField($columns_list, $values, $errors) ?>
                        </div>
                    <?php endif ?>
                    <div class="ck-form-field">
                        <?= $this->task->renderColorField($values) ?>
                    </div>
                    <?php if ($hasMultipleSwimlanes): ?>
                        <div class="ck-form-field">
                            <?= $this->task->renderSwimlaneField($swimlanes_list, $values, $errors) ?>
                        </div>
                    <?php endif ?>
                    <?php if ($hasCategories): ?>
                        <div class="ck-form-field">
                            <?= $this->task->renderCategoryField($categories_list, $values, $errors) ?>
                        </div>
                    <?php endif ?>
                    <div class="ck-form-field ck-field-full">
                        <?= $this->task->renderTagField($project, $taskTags) ?>
                    </div>

                    <?= $this->hook->render('template:task:form:first-column', array('values' => $values, 'errors' => $errors)) ?>
                    <?= $this->hook->render('template:task:form:second-column', array('values' => $values, 'errors' => $errors)) ?>
                    <?= $this->hook->render('template:task:form:third-column', array('values' => $values, 'errors' => $errors)) ?>

                    <?php if ($isCreation && ! isset($duplicate)): ?>
                        <div class="ck-form-field ck-field-full ck-form-extra-check">
                            <?= $this->form->checkbox('duplicate_multiple_projects', t('Duplicate to multiple projects'), 1, false, '', array('tabindex' => '17')) ?>
                        </div>
                    <?php endif ?>
                </div>
            </div>
        </div>
    </details>

    <div class="task-form-bottom ck-form-bottom">
        <?php if ($isCreation): ?>
            <details class="accordion-section ck-attachment-options">
                <summary class="accordion-title"><i class="fa fa-paperclip"></i> <?= t('Add attachments') ?></summary>
                <div class="accordion-content">
                    <?= $this->task->renderFileUpload($screenshot, $files) ?>
                </div>
            </details>
        <?php endif ?>

        <?= $this->hook->render('template:task:form:bottom-before-buttons', array('values' => $values, 'errors' => $errors)) ?>

        <?php if ($isCreation && ! isset($duplicate)): ?>
            <div class="ck-another-task">
                <?= $this->form->checkbox('another_task', t('Create another task'), 1, isset($values['another_task']) && $values['another_task'] == 1, '', array('tabindex' => '16')) ?>
            </div>
        <?php endif ?>

        <?= $this->modal->submitButtons() ?>
    </div>
</div>
