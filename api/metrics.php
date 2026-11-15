<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';

header('Content-Type: application/json');

$method = $_SERVER['REQUEST_METHOD'];

if ($method !== 'GET') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// ── GET /api/metrics — per-project cycle/lead-time metrics from StatusHistory ──
//
// For each project we replay its status transitions to measure how long it has
// spent in each column. A transition row means "entered toStatus at changedAt";
// that segment runs until the next transition (or NOW() for the current column).
try {
    $now = time();

    $projects = $pdo->query(
        'SELECT projectID, projectName, lane, status, dateCreated
         FROM Projects
         ORDER BY projectName ASC'
    )->fetchAll();

    // All history, grouped by project (ascending, so segments read in order).
    $histStmt = $pdo->query(
        'SELECT projectID, fromStatus, toStatus, changedAt
         FROM StatusHistory
         ORDER BY projectID ASC, changedAt ASC, historyID ASC'
    );
    $byProject = [];
    foreach ($histStmt->fetchAll() as $h) {
        $byProject[(int)$h['projectID']][] = $h;
    }

    $out = [];
    $sumLead = 0; $nLead = 0;
    $sumInProg = 0; $nInProg = 0;
    $sumReview = 0; $nReview = 0;

    foreach ($projects as $p) {
        $pid  = (int)$p['projectID'];
        $rows = $byProject[$pid] ?? [];

        $perStatus  = [];          // status => seconds accumulated
        $firstNext  = null;        // first time the card entered "Next"
        $firstDone  = null;        // first time the card reached "Done"
        $lastAt     = null;        // changedAt of the current (open) segment

        $count = count($rows);
        for ($i = 0; $i < $count; $i++) {
            $enterAt = strtotime($rows[$i]['changedAt']);
            $status  = $rows[$i]['toStatus'];
            $endAt   = ($i + 1 < $count) ? strtotime($rows[$i + 1]['changedAt']) : $now;
            $dur     = max(0, $endAt - $enterAt);

            $perStatus[$status] = ($perStatus[$status] ?? 0) + $dur;

            if ($status === 'Next' && $firstNext === null) $firstNext = $enterAt;
            if ($status === 'Done' && $firstDone === null) $firstDone = $enterAt;
            $lastAt = $enterAt;
        }

        $currentStatus  = $p['status'] ?? 'Backlog';
        $currentDwellSec = $lastAt !== null ? max(0, $now - $lastAt) : max(0, $now - strtotime($p['dateCreated']));

        $timeInProgressSec = $perStatus['In Progress'] ?? 0;
        $timeInReviewSec   = $perStatus['Review'] ?? 0;

        // Lead time Next -> Done (fall back to first-ever transition if Next was skipped).
        $leadTimeSec = null;
        if ($firstDone !== null) {
            $start = $firstNext ?? (isset($rows[0]) ? strtotime($rows[0]['changedAt']) : null);
            if ($start !== null && $firstDone >= $start) {
                $leadTimeSec = $firstDone - $start;
            }
        }

        if ($leadTimeSec !== null) { $sumLead += $leadTimeSec; $nLead++; }
        if ($timeInProgressSec > 0) { $sumInProg += $timeInProgressSec; $nInProg++; }
        if ($timeInReviewSec > 0)   { $sumReview += $timeInReviewSec; $nReview++; }

        $out[] = [
            'projectID'         => $pid,
            'projectName'       => $p['projectName'],
            'lane'              => $p['lane'],
            'currentStatus'     => $currentStatus,
            'currentDwellSec'   => $currentDwellSec,
            'timeInProgressSec' => $timeInProgressSec,
            'timeInReviewSec'   => $timeInReviewSec,
            'leadTimeSec'       => $leadTimeSec,
        ];
    }

    echo json_encode([
        'projects' => $out,
        'averages' => [
            'leadTimeSec'       => $nLead   ? (int)round($sumLead / $nLead)     : null,
            'timeInProgressSec' => $nInProg ? (int)round($sumInProg / $nInProg) : null,
            'timeInReviewSec'   => $nReview ? (int)round($sumReview / $nReview) : null,
        ],
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Failed to compute metrics', 'detail' => errorDetail($e)]);
}
