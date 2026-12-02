<?php

namespace Kanboard\Plugin\CourseKanban\Console;

use Kanboard\Console\BaseCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * CLI 定时扫描命令：./cli course:check-deadlines
 */
class CheckDeadlinesCommand extends BaseCommand
{
    protected function configure()
    {
        $this
            ->setName('course:check-deadlines')
            ->setDescription('Scan course tasks for due-soon (<=48h) and overdue deadline alerts')
            ->addOption('project', 'p', InputOption::VALUE_OPTIONAL, 'Project ID to scan (default all active projects)', 0);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $projectId = (int) $input->getOption('project');
        $stats = $this->courseDeadlineScannerModel->scan($projectId);

        $output->writeln(sprintf(
            '扫描任务: %d | 新发送临期预警: %d | 新发送逾期预警: %d | 防重跳过: %d',
            $stats['scanned'],
            $stats['due_soon_sent'],
            $stats['overdue_sent'],
            $stats['skipped_duplicate']
        ));

        return 0;
    }
}
