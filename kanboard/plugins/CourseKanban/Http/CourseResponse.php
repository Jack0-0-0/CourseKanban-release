<?php

namespace Kanboard\Plugin\CourseKanban\Http;

use Kanboard\Core\Http\Response;

/**
 * 扩展 HTTP 响应类：修复中文等非 ASCII 文件名下载时的 Content-Disposition 乱码问题
 */
class CourseResponse extends Response
{
    /**
     * 强制浏览器下载附件（兼容 ASCII 回退名与 RFC 5987 UTF-8 文件名）
     *
     * @param string $filename
     * @return $this
     */
    public function withFileDownload($filename)
    {
        $filename = str_replace(array("\r", "\n", '"'), '', (string) $filename);
        $asciiFallback = preg_replace('/[^\x20-\x7E]/', '_', $filename);
        if ($asciiFallback === '' || trim($asciiFallback, '_') === '') {
            $ext = pathinfo($filename, PATHINFO_EXTENSION);
            $asciiFallback = 'attachment' . ($ext !== '' ? '.' . $ext : '');
        }

        $disposition = sprintf(
            'attachment; filename="%s"; filename*=UTF-8\'\'%s',
            $asciiFallback,
            rawurlencode($filename)
        );

        $this->withHeader('Content-Disposition', $disposition);
        $this->withHeader('Content-Transfer-Encoding', 'binary');
        $this->withHeader('Content-Type', 'application/octet-stream');

        return $this;
    }
}
