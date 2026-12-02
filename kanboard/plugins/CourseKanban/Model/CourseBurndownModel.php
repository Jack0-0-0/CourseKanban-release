<?php

namespace Kanboard\Plugin\CourseKanban\Model;

use Kanboard\Core\Base;
use Kanboard\Model\ColumnModel;
use Kanboard\Model\ProjectDailyColumnStatsModel;
use Kanboard\Model\TaskModel;

/**
 * 燃尽图核心算法模型：
 * 1. 复用 project_daily_column_stats 的 total / score 支持双口径切换
 * 2. 显式剔除【完成】列，保证拖入完成列后剩余工作量正常下降
 * 3. 计算理想燃尽参考线、起止日期兜底与中文进度偏差结论
 */
class CourseBurndownModel extends Base
{
    const MODE_COUNT = 'count';
    const MODE_SCORE = 'score';

    /**
     * 解析项目起止日期范围（支持显式覆盖与无日期自动兜底）
     *
     * @param  array  $project
     * @param  array  $tasks       该项目任务列表（含 date_creation, date_due）
     * @param  string $overrideFrom
     * @param  string $overrideTo
     * @param  int|null $now
     * @return array{from:string,to:string,used_fallback:bool}
     */
    public static function resolveDateRange(array $project, array $tasks, $overrideFrom = '', $overrideTo = '', $now = null)
    {
        $now = $now === null ? time() : (int) $now;
        $today = date('Y-m-d', $now);
        $usedFallback = false;

        $from = self::normalizeIsoDate($overrideFrom);
        $to = self::normalizeIsoDate($overrideTo);

        if ($from === '') {
            $from = self::normalizeIsoDate(isset($project['start_date']) ? $project['start_date'] : '');
        }
        if ($to === '') {
            $to = self::normalizeIsoDate(isset($project['end_date']) ? $project['end_date'] : '');
        }

        if ($from === '') {
            $usedFallback = true;
            $minCreation = null;
            foreach ($tasks as $task) {
                $created = isset($task['date_creation']) ? (int) $task['date_creation'] : 0;
                if ($created > 0 && ($minCreation === null || $created < $minCreation)) {
                    $minCreation = $created;
                }
            }
            $from = $minCreation !== null ? date('Y-m-d', $minCreation) : $today;
        }

        if ($to === '') {
            $usedFallback = true;
            $maxDue = null;
            foreach ($tasks as $task) {
                $due = isset($task['date_due']) ? (int) $task['date_due'] : 0;
                if ($due > 0 && ($maxDue === null || $due > $maxDue)) {
                    $maxDue = $due;
                }
            }
            $candidateEnd = $maxDue !== null ? date('Y-m-d', $maxDue) : $today;
            $to = strcmp($candidateEnd, $today) >= 0 ? $candidateEnd : $today;
        }

        if (strcmp($from, $to) > 0) {
            $to = $from;
        }

        return array(
            'from' => $from,
            'to' => $to,
            'used_fallback' => $usedFallback,
        );
    }

    /**
     * 按日历范围计算理想燃尽参考序列（线性从 initialTotal 降至 0）
     *
     * @param  string    $from         YYYY-MM-DD
     * @param  string    $to           YYYY-MM-DD
     * @param  float|int $initialTotal 初始工作总量
     * @return array<string, float>
     */
    public static function computeIdealSeries($from, $to, $initialTotal)
    {
        $startTs = strtotime($from . ' 00:00:00');
        $endTs = strtotime($to . ' 00:00:00');
        $initialTotal = max(0.0, (float) $initialTotal);

        if ($startTs === false || $endTs === false || $endTs <= $startTs) {
            return array($from => round($initialTotal, 2));
        }

        $totalDays = (int) round(($endTs - $startTs) / 86400);
        $series = array();

        for ($i = 0; $i <= $totalDays; $i++) {
            $day = date('Y-m-d', $startTs + $i * 86400);
            $remaining = $initialTotal * (1 - ($i / $totalDays));
            $series[$day] = round(max(0.0, $remaining), 2);
        }

        return $series;
    }

    /**
     * 从 project_daily_column_stats 原始记录聚合每日剩余工作量（显式剔除完成列）
     *
     * @param  array  $dailyRows    project_daily_column_stats 行集
     * @param  int[]  $doneColIds   需要剔除的【完成】列 ID 集合
     * @param  string $mode         'count' | 'score'
     * @return array<string, int>   ['YYYY-MM-DD' => remainingValue]
     */
    public static function aggregateDailyRemaining(array $dailyRows, array $doneColIds, $mode = self::MODE_COUNT)
    {
        $field = $mode === self::MODE_SCORE ? 'score' : 'total';
        $doneSet = array_flip(array_map('intval', $doneColIds));
        $byDay = array();

        foreach ($dailyRows as $row) {
            $day = isset($row['day']) ? (string) $row['day'] : '';
            $colId = isset($row['column_id']) ? (int) $row['column_id'] : 0;
            if ($day === '') {
                continue;
            }
            if (! isset($byDay[$day])) {
                $byDay[$day] = 0;
            }
            // 核心口径：严禁把【完成】列计入剩余工作量
            if (isset($doneSet[$colId])) {
                continue;
            }
            $byDay[$day] += (int) (isset($row[$field]) ? $row[$field] : 0);
        }

        ksort($byDay);
        return $byDay;
    }

    /**
     * 计算当前实时剩余工作量（剔除已归档、已有完成时间或处于完成列的任务）
     *
     * @param  array  $tasks
     * @param  int[]  $doneColIds
     * @param  string $mode
     * @return int
     */
    public static function computeCurrentRemaining(array $tasks, array $doneColIds, $mode = self::MODE_COUNT)
    {
        $doneSet = array_flip(array_map('intval', $doneColIds));
        $sum = 0;

        foreach ($tasks as $task) {
            if (isset($task['is_active']) && (int) $task['is_active'] === TaskModel::STATUS_CLOSED) {
                continue;
            }
            if (! empty($task['date_completed']) && (int) $task['date_completed'] > 0) {
                continue;
            }
            $colId = isset($task['column_id']) ? (int) $task['column_id'] : 0;
            if (isset($doneSet[$colId])) {
                continue;
            }

            if ($mode === self::MODE_SCORE) {
                $sum += max(0, (int) (isset($task['score']) ? $task['score'] : 0));
            } else {
                $sum += 1;
            }
        }

        return $sum;
    }

    /**
     * 生成中文进度偏差结论
     *
     * @param  float|int $actualRemaining
     * @param  float|int $idealRemaining
     * @param  string    $mode
     * @return array{status:string,delta:float,message:string}
     */
    public static function evaluateDeviation($actualRemaining, $idealRemaining, $mode = self::MODE_COUNT)
    {
        $unit = $mode === self::MODE_SCORE ? '复杂度分' : '个任务';
        $actual = round((float) $actualRemaining, 1);
        $ideal = round((float) $idealRemaining, 1);
        $delta = round($actual - $ideal, 1);

        $formatNum = function ($v) {
            return abs($v - round($v)) < 0.05 ? (string) ((int) round($v)) : number_format($v, 1, '.', '');
        };

        if ($delta > 0.05) {
            return array(
                'status' => 'behind',
                'delta' => $delta,
                'message' => sprintf('当前剩余 %s %s，进度滞后理想计划 %s %s', $formatNum($actual), $unit, $formatNum($delta), $unit),
            );
        }

        if ($delta < -0.05) {
            $ahead = abs($delta);
            return array(
                'status' => 'ahead',
                'delta' => $delta,
                'message' => sprintf('当前剩余 %s %s，进度超前理想计划 %s %s', $formatNum($actual), $unit, $formatNum($ahead), $unit),
            );
        }

        return array(
            'status' => 'on_track',
            'delta' => 0.0,
            'message' => sprintf('当前剩余 %s %s，进度与理想计划基本一致', $formatNum($actual), $unit),
        );
    }

    /**
     * 立即刷新当日的列统计快照（写入 project_daily_column_stats）
     *
     * @param  int         $projectId
     * @param  string|null $date
     * @return bool
     */
    public function refreshTodaySnapshot($projectId, $date = null)
    {
        $date = $date ?: date('Y-m-d');
        return (bool) $this->projectDailyColumnStatsModel->updateTotals((int) $projectId, $date);
    }

    /**
     * 构建完整的项目燃尽图数据（供控制器与视图使用）
     *
     * @param  int      $projectId
     * @param  string   $overrideFrom
     * @param  string   $overrideTo
     * @param  string   $mode
     * @param  int|null $now
     * @return array
     */
    public function build($projectId, $overrideFrom = '', $overrideTo = '', $mode = self::MODE_COUNT, $now = null)
    {
        $now = $now === null ? time() : (int) $now;
        $today = date('Y-m-d', $now);
        $mode = $mode === self::MODE_SCORE ? self::MODE_SCORE : self::MODE_COUNT;

        $project = $this->projectModel->getById((int) $projectId);
        if (empty($project)) {
            return array('display_graph' => false);
        }

        $tasks = $this->db->table(TaskModel::TABLE)
            ->eq('project_id', (int) $projectId)
            ->findAll();

        $range = self::resolveDateRange($project, $tasks, $overrideFrom, $overrideTo, $now);
        $from = $range['from'];
        $to = $range['to'];

        // 确保当日至少存在最新实时快照（若在展示区间内或刚操作任务）
        $todayCount = $this->db->table(ProjectDailyColumnStatsModel::TABLE)
            ->eq('project_id', (int) $projectId)
            ->eq('day', $today)
            ->count();
        if ($todayCount === 0 && ! empty($tasks)) {
            $this->refreshTodaySnapshot((int) $projectId, $today);
        }

        $doneColIds = $this->getDoneColumnIds((int) $projectId);
        $dailyRows = $this->projectDailyColumnStatsModel->getMetrics((int) $projectId, $from, $to);
        $actualByDay = self::aggregateDailyRemaining($dailyRows, $doneColIds, $mode);

        // 若今天处于起止区间内，实时覆盖今天的剩余工作量，保障即时反馈
        $currentRemaining = self::computeCurrentRemaining($tasks, $doneColIds, $mode);
        if (strcmp($today, $from) >= 0 && strcmp($today, $to) <= 0) {
            $actualByDay[$today] = $currentRemaining;
            ksort($actualByDay);
        }

        // 计算理想线起点总量：取区间首日快照值，若全为 0 则兜底取项目全量（含完成）工作量
        $initialTotal = 0;
        if (! empty($actualByDay)) {
            $firstDayVal = reset($actualByDay);
            $initialTotal = max((int) $firstDayVal, $currentRemaining);
        }
        if ($initialTotal === 0 && ! empty($tasks)) {
            foreach ($tasks as $t) {
                $initialTotal += $mode === self::MODE_SCORE ? max(0, (int) $t['score']) : 1;
            }
        }

        $idealByDay = self::computeIdealSeries($from, $to, $initialTotal);

        // 计算今日对应的理想值（若今日早于起点取起点，晚于终点取 0）
        if (isset($idealByDay[$today])) {
            $idealToday = $idealByDay[$today];
        } elseif (strcmp($today, $from) < 0) {
            $idealToday = $initialTotal;
        } else {
            $idealToday = 0.0;
        }

        $deviation = self::evaluateDeviation($currentRemaining, $idealToday, $mode);

        // 构造前端 C3 图表数据序列
        $categories = array_keys($idealByDay);
        $idealSeries = array();
        $actualSeries = array();

        foreach ($categories as $day) {
            $idealSeries[] = $idealByDay[$day];
            if (array_key_exists($day, $actualByDay)) {
                $actualSeries[] = $actualByDay[$day];
            } elseif (strcmp($day, $today) <= 0) {
                $actualSeries[] = null;
            } else {
                $actualSeries[] = null;
            }
        }

        return array(
            'display_graph' => count($categories) >= 1 && (! empty($actualByDay) || ! empty($tasks)),
            'mode' => $mode,
            'from' => $from,
            'to' => $to,
            'used_fallback' => $range['used_fallback'],
            'categories' => $categories,
            'ideal_series' => $idealSeries,
            'actual_series' => $actualSeries,
            'initial_total' => $initialTotal,
            'current_remaining' => $currentRemaining,
            'ideal_today' => $idealToday,
            'deviation' => $deviation,
            'done_column_ids' => $doneColIds,
        );
    }

    /**
     * 获取项目【完成】列 ID 列表
     *
     * @param  int $projectId
     * @return int[]
     */
    private function getDoneColumnIds($projectId)
    {
        $columns = $this->columnModel->getAll((int) $projectId);
        $doneIds = array();

        foreach ($columns as $col) {
            if (CourseColumnSyncModel::isDoneColumnTitle($col['title'])) {
                $doneIds[] = (int) $col['id'];
            }
        }

        return $doneIds;
    }

    /**
     * 规范化 YYYY-MM-DD 日期字符串
     *
     * @param  string $date
     * @return string
     */
    private static function normalizeIsoDate($date)
    {
        $date = trim((string) $date);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $date;
        }

        return '';
    }
}
