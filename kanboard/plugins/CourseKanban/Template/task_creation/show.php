<div class="page-header">
    <h2><?= $this->text->e($project['name']) ?> &gt; <?= t('New task') ?></h2>
</div>
<form method="post" action="<?= $this->url->href('TaskCreationController', 'save', array('project_id' => $project['id'])) ?>" autocomplete="off">
    <?= $this->form->csrf() ?>
    <?= $this->render('CourseKanban:task_form/simplified', array(
        'is_creation' => true,
        'project' => $project,
        'values' => $values,
        'errors' => $errors,
        'users_list' => $users_list,
        'categories_list' => $categories_list,
        'columns_list' => $columns_list,
        'swimlanes_list' => $swimlanes_list,
        'screenshot' => isset($screenshot) ? $screenshot : '',
        'files' => isset($files) ? $files : array(),
        'duplicate' => isset($duplicate) ? $duplicate : null,
    )) ?>
</form>
