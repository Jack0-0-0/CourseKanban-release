<div class="page-header">
    <h2>上传任务附件</h2>
</div>

<div class="alert alert-info ck-upload-tips">
    <strong>课程附件上传规范：</strong>
    支持课程常用文档与素材格式（<code>PDF</code>、<code>Word (.doc/.docx)</code>、<code>PPT (.ppt/.pptx)</code>、<code>Excel</code>、<code>ZIP/RAR/7z</code>、<code>PNG/JPG/GIF</code> 及代码文本等）；
    支持拖拽文件至下方区域或粘贴截图，中文文件名将自动保留 UTF-8 编码下载，<?= $max_size > 0 ? '单文件大小上限为 <strong>' . $this->text->bytes($max_size) . 'B</strong>。' : '请勿上传过大临时文件。' ?>
</div>

<?= $this->app->component('file-upload', array(
    'csrf'              => $this->app->getToken()->getReusableCSRFToken(),
    'maxSize'           => $max_size,
    'url'               => $this->url->to('TaskFileController', 'save', array('task_id' => $task['id'])),
    'labelDropzone'     => '将文件拖拽至此处',
    'labelOr'           => '或',
    'labelChooseFiles'  => '选择本地文件',
    'labelOversize'     => $max_size > 0 ? sprintf('允许的最大单文件大小为 %sB。', $this->text->bytes($max_size)) : null,
    'labelSuccess'      => '全部附件上传成功。',
    'labelCloseSuccess' => '关闭窗口并刷新',
    'labelUploadError'  => '文件上传失败，请检查文件大小或目录权限。',
)) ?>

<?= $this->modal->submitButtons(array(
   'submitLabel' => '开始上传附件',
   'disabled'    => true,
)) ?>
