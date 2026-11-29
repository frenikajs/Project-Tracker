<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/reveal.php';   // revealFindBySlug() / revealCreateStub() / … + config/reveal.php

header('Content-Type: application/json');

// ── /api/reveal.php — a Printable Mystery's mystery in Reveal ───────────────
//
// GET  ?projectId=N                  → what the form's Reveal section is painted
//                                      from: the Reveal mystery with this
//                                      project's slug, its host code and its
//                                      puzzles' codes, and whether the code
//                                      matches the Access Code here.
// GET  ?action=newcode&projectId=N   → a fresh 6-character code that nothing in
//                                      Reveal or here uses (the New code button).
// POST {action:"create", projectId}  → make a DRAFT stub in Reveal: title, slug,
//                                      code = the saved Access Code, empty script.
// POST {action:"push", projectId, code:true, slug:true, fromSlug}
//                                    → write the saved Access Code and/or slug
//                                      onto the Reveal mystery (found by fromSlug
//                                      when the slug itself is what changed).
// POST {action:"adopt", projectId}   → "Use Reveal's code": copy Reveal's code
//                                      into this project's Access Code.
//
// Everything acts on SAVED values, never on unsaved form edits, because those
// are what the slug match and the code are. Only REVEAL_TYPES are served.
//
// GET IS BEST-EFFORT: it decorates a form, so an unreachable Reveal answers 200
// with available:false and a reason. POST IS NOT: somebody pressed a button (or
// confirmed a save) and is waiting, so a failure is reported in full and
// nothing is changed. Same split as api/puzzle-vault.php / api/puzzle-link.php.

$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'GET' && $method !== 'POST') {
    revealFail(405, 'Method not allowed');
}

$body      = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?? []) : [];
$action    = (string) ($method === 'POST' ? ($body['action'] ?? '') : ($_GET['action'] ?? 'state'));
$projectId = (int) ($method === 'POST' ? ($body['projectId'] ?? 0) : ($_GET['projectId'] ?? 0));

if ($projectId <= 0) revealFail(400, 'projectId is required');

try {
    $st = $pdo->prepare('SELECT p.projectID, p.projectName, p.slug, d.accessCode, d.productType
                           FROM Projects p LEFT JOIN Details d ON d.projectID = p.projectID
                          WHERE p.projectID = ?');
    $st->execute([$projectId]);
    $project = $st->fetch();
} catch (PDOException $e) {
    revealFail(500, 'Failed to load the project', $e);
}
if (!$project) revealFail(404, 'Project not found');

$slug       = trim((string) ($project['slug'] ?? ''));
$savedCode  = revealNormalizeCode($project['accessCode'] ?? '');
$type       = (string) ($project['productType'] ?? '');

if (!isRevealType($type)) {
    if ($method === 'GET' && $action === 'state') {
        echo json_encode(['projectId' => $projectId, 'applies' => false]);
        exit;
    }
    revealFail(422, 'Only a ' . implode(' / ', REVEAL_TYPES) . ' is linked to Reveal, and this project is saved as "'
                    . ($type ?: 'no type') . '".');
}

// ── GET: the panel's state ──────────────────────────────────────────────────
if ($method === 'GET' && $action === 'state') {
    $out = [
        'projectId'     => $projectId,
        'applies'       => true,
        'slug'          => $slug,
        'code'          => $savedCode,
        'prettyCode'    => revealPrettyCode($savedCode),
        'codeFormatOk'  => revealCodeFormatOk($savedCode),
        'available'     => true,
        'reason'        => null,
        'linked'        => false,
        'mystery'       => null,
        'puzzles'       => [],
        'codeMatches'   => false,
        'createBlocker' => null,
    ];
    if ($slug === '') {
        $out['reason'] = 'This project has no slug yet, and Reveal is matched by slug. Save the project first.';
        echo json_encode($out);
        exit;
    }
    try {
        $reveal  = linkedDb('reveal');
        $mystery = revealFindBySlug($reveal, $slug);
        if ($mystery !== null) {
            $out['linked']      = true;
            $out['mystery']     = $mystery;
            $out['puzzles']     = revealPuzzles($reveal, $mystery['id']);
            $out['codeMatches'] = $savedCode !== '' && $savedCode === $mystery['code'];
        } else {
            // Why "Create in Reveal" can't be pressed yet, said before it is.
            if ($savedCode === '') {
                $out['createBlocker'] = 'Add an Access Code (or press New code) and save first: it becomes the Reveal host code.';
            } elseif (!revealCodeFormatOk($savedCode)) {
                $out['createBlocker'] = 'The Access Code ' . REVEAL_CODE_FORMAT_HELP . ' before Reveal can use it.';
            } elseif ($holder = revealCodeHolder($reveal, $savedCode)) {
                $out['createBlocker'] = 'The code ' . revealPrettyCode($savedCode) . ' is already used by ' . $holder . ' in Reveal. Press New code and save.';
            }
        }
    } catch (PDOException $e) {
        $out['available'] = false;
        $out['reason']    = 'Reveal could not be reached';
        $out['detail']    = errorDetail($e);
        if (!linkedDbConfigured('reveal')) {
            $out['notConfigured'] = true;
            $out['reason']        = 'config/db.php on the server has no Reveal database settings';
        }
    }
    echo json_encode($out);
    exit;
}

// ── GET ?action=newcode ─────────────────────────────────────────────────────
if ($method === 'GET' && $action === 'newcode') {
    try {
        $code = revealUniqueCode(linkedDb('reveal'), $pdo);
    } catch (Throwable $e) {
        revealFail(502, 'Could not reach Reveal to check a new code is unused, so none was made.', $e);
    }
    echo json_encode(['code' => $code, 'prettyCode' => revealPrettyCode($code)]);
    exit;
}

if ($method !== 'POST') revealFail(400, 'Unknown action');

try {
    $reveal = linkedDb('reveal');
} catch (PDOException $e) {
    revealFail(502, linkedDbConfigured('reveal')
        ? 'Could not reach Reveal, so nothing was changed.'
        : 'config/db.php on the server has no Reveal database settings, so nothing was changed.', $e);
}

// ── POST create: the draft stub ─────────────────────────────────────────────
if ($action === 'create') {
    if ($slug === '') revealFail(422, 'Save the project with a slug first: Reveal is matched by slug.');
    if (!preg_match('/^[a-z0-9-]{1,120}$/', $slug)) revealFail(422, 'The slug "' . $slug . '" is not one Reveal can use (lowercase letters, digits and dashes).');
    if ($savedCode === '') revealFail(422, 'Add an Access Code (or press New code) and save first: it becomes the Reveal host code.');
    if (!revealCodeFormatOk($savedCode)) revealFail(422, 'The Access Code ' . REVEAL_CODE_FORMAT_HELP . '.');
    try {
        if ($existing = revealFindBySlug($reveal, $slug)) {
            revealFail(409, 'Reveal already has a mystery with the slug "' . $slug . '" ("' . $existing['title'] . '"). Reload the page.');
        }
        if ($holder = revealCodeHolder($reveal, $savedCode)) {
            revealFail(409, 'The code ' . revealPrettyCode($savedCode) . ' is already used by ' . $holder . '. Press New code, save, and try again.');
        }
        $id = revealCreateStub($reveal, (string) $project['projectName'], $slug, $savedCode, $projectId);
        $mystery = revealFindBySlug($reveal, $slug);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') revealFail(409, 'Reveal already has that slug or code. Reload the page and try again.', $e);
        revealFail(502, 'Could not create the mystery in Reveal, so nothing was changed.', $e);
    }
    echo json_encode(['ok' => true, 'mystery' => $mystery, 'puzzles' => []]);
    exit;
}

// ── POST push: code and/or slug onto the Reveal mystery ─────────────────────
if ($action === 'push') {
    $pushCode = !empty($body['code']);
    $pushSlug = !empty($body['slug']);
    $fromSlug = trim((string) ($body['fromSlug'] ?? '')) ?: $slug;
    if (!$pushCode && !$pushSlug) revealFail(400, 'Nothing to push: send code and/or slug.');
    try {
        $mystery = revealFindBySlug($reveal, $fromSlug);
        if ($mystery === null) revealFail(404, 'Reveal has no mystery with the slug "' . $fromSlug . '".');

        $newCode = null;
        if ($pushCode && $savedCode !== $mystery['code']) {
            if ($savedCode === '') revealFail(422, 'This project has no Access Code to send.');
            if (!revealCodeFormatOk($savedCode)) revealFail(422, 'The Access Code ' . REVEAL_CODE_FORMAT_HELP . '.');
            if ($holder = revealCodeHolder($reveal, $savedCode, $mystery['id'])) {
                revealFail(409, 'The code ' . revealPrettyCode($savedCode) . ' is already used by ' . $holder . ' in Reveal, so it was not changed.');
            }
            $newCode = $savedCode;
        }
        $newSlug = null;
        if ($pushSlug && $slug !== $mystery['slug']) {
            if (!preg_match('/^[a-z0-9-]{1,120}$/', $slug)) revealFail(422, 'The slug "' . $slug . '" is not one Reveal can use.');
            if (($other = revealFindBySlug($reveal, $slug)) && $other['id'] !== $mystery['id']) {
                revealFail(409, 'Reveal already has another mystery with the slug "' . $slug . '" ("' . $other['title'] . '").');
            }
            $newSlug = $slug;
        }
        revealUpdateMystery($reveal, $mystery['id'], $newCode, $newSlug);
        $mystery = revealFindBySlug($reveal, $newSlug ?? $mystery['slug']);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') revealFail(409, 'Reveal already has that slug or code, so nothing was changed.', $e);
        revealFail(502, 'Could not update Reveal, so nothing was changed there.', $e);
    }
    echo json_encode(['ok' => true, 'codeChanged' => $newCode !== null, 'slugChanged' => $newSlug !== null, 'mystery' => $mystery]);
    exit;
}

// ── POST adopt: Reveal's code becomes the Access Code ───────────────────────
if ($action === 'adopt') {
    try {
        $mystery = revealFindBySlug($reveal, $slug);
    } catch (PDOException $e) {
        revealFail(502, 'Could not reach Reveal, so nothing was changed.', $e);
    }
    if ($mystery === null) revealFail(404, 'Reveal has no mystery with the slug "' . $slug . '".');
    $pretty = revealPrettyCode($mystery['code']);
    try {
        $pdo->prepare('UPDATE Details SET accessCode = ? WHERE projectID = ?')->execute([$pretty, $projectId]);
    } catch (PDOException $e) {
        revealFail(500, 'Could not save the code to this project.', $e);
    }
    echo json_encode(['ok' => true, 'accessCode' => $pretty, 'mystery' => $mystery]);
    exit;
}

revealFail(400, 'Unknown action');

/** Answer an error and stop. */
function revealFail(int $status, string $message, ?Throwable $e = null): void {
    http_response_code($status);
    $out = ['error' => $message];
    if ($e) $out['detail'] = errorDetail($e);
    echo json_encode($out);
    exit;
}
