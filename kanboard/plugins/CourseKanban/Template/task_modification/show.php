<div class="page-header">
    <h2><?= $this->text->e($project['name']) ?> &gt; <?= $this->text->e($task['title']) ?></h2>
</div>
<form method="post" action="<?= $this->url->href('TaskModificationController', 'update', array('task_id' => $task['id'])) ?>" autocomplete="off">
    <?= $this->form->csrf() ?>
    <?= $this->render('CourseKanban:task_form/simplified', array(
        'is_creation' => false,
        'project' => $project,
        'task' => $task,
        'values' => $values,
        'errors' => $errors,
        'users_list' => $users_list,
        'categories_list' => $categories_list,
        'tags' => isset($tags) ? $tags : array(),
    )) ?>
</form>
