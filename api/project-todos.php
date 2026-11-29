<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/schema.php';
require_once __DIR__ . '/../lib/todo-fields.php';

header('Content-Type: application/json');

$method    = $_SERVER['REQUEST_METHOD'];
$projectId = isset($_GET['projectId']) ? (int)$_GET['projectId'] : null;

if ($projectId === null) {
    http_response_code(400);
    echo json_encode(['error' => 'projectId is required']);
    exit;
}

// GET — all todos for a project with completion status
if ($method === 'GET') {
    try {
        // Only the templates linked to this project's type, plus the ones
        // linked to no type at all (which means "applies to every type"). An
        // override lets the form preview a type the user just picked but
        // hasn't saved.
        $typeName = isset($_GET['productType']) && $_GET['productType'] !== ''
            ? trim($_GET['productType'])
            : null;

        if ($typeName === null) {
            $stmt = $pdo->prepare('SELECT productType FROM Details WHERE projectID = ?');
            $stmt->execute([$projectId]);
            $typeName = $stmt->fetchColumn() ?: null;
        }

        // A template can also be scoped to special projects (sql/037), which is
        // a scope of its own rather than a type. Both columns are checked for,
        // because deploys here are files first and SQL second.
        $specialScoped = schemaHasColumn($pdo, 'Todos', 'appliesSpecial');
        $isSpecial     = false;

        if ($specialScoped) {
            // Same override as productType: the form previews a flag the user
            // has just ticked but not yet saved.
            if (isset($_GET['isSpecial']) && $_GET['isSpecial'] !== '') {
                $isSpecial = $_GET['isSpecial'] === '1';
            } elseif (schemaHasColumn($pdo, 'Details', 'isSpecial')) {
                $stmt = $pdo->prepare('SELECT isSpecial FROM Details WHERE projectID = ?');
                $stmt->execute([$projectId]);
                $isSpecial = (bool)(int)$stmt->fetchColumn();
            }
        }

        // "No type links = applies to everything" holds only while the template
        // isn't special-scoped, or a special-only template would be
        // indistinguishable from an untyped one and show up on every project.
        $untypedGuard  = $specialScoped ? ' AND t.appliesSpecial = 0' : '';
        $specialBranch = $specialScoped && $isSpecial ? ' OR t.appliesSpecial = 1' : '';

        // A template linked to a project field (sql/046) completes itself
        // while that field holds a value. Probed like appliesSpecial.
        $linkSql = schemaHasColumn($pdo, 'Todos', 'linkedField') ? 't.linkedField' : 'NULL';

        $stmt = $pdo->prepare("
            SELECT t.todoID, t.todoText, $linkSql AS linkedField,
                   IFNULL(pt.completed, 0) AS completed
            FROM Todos t
            LEFT JOIN ProjectTodos pt
              ON pt.todoID = t.todoID AND pt.projectID = ?
            WHERE (NOT EXISTS (SELECT 1 FROM TodoTypes tt WHERE tt.todoID = t.todoID)$untypedGuard)
               OR EXISTS (
                    SELECT 1 FROM TodoTypes tt
                    JOIN ProductTypes p ON p.typeID = tt.typeID
                    WHERE tt.todoID = t.todoID AND p.typeName = ?
                  )$specialBranch
            ORDER BY t.sortOrder ASC, t.createdAt ASC
        ");
        $stmt->execute([$projectId, $typeName]);
        $rows = $stmt->fetchAll();

        // Derived, never written: completed = ticked by hand OR its field is
        // filled. So clearing the field reopens a to-do nobody ticked, and a
        // project that already held the value needs no backfill. Read from the
        // SAVED project; the form re-checks its own inputs live on top.
        $filled = todoLinkedFieldsFilled($pdo, $projectId, array_column($rows, 'linkedField'));

        foreach ($rows as &$r) {
            $manual = (bool)(int)$r['completed'];
            $auto   = $r['linkedField'] !== null && !empty($filled[$r['linkedField']]);

            $r['linkedLabel']     = todoLinkFieldLabel($r['linkedField']);
            $r['manualCompleted'] = $manual;
            $r['autoCompleted']   = $auto;
            $r['completed']       = $manual || $auto;
        }
        unset($r);

        echo json_encode($rows);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => schemaTypesHint($pdo) ?? 'Failed to retrieve project todos', 'detail' => errorDetail($e)]);
    }
    exit;
}

// PUT — set completion status for one todo on this project
if ($method === 'PUT') {
    $todoId = isset($_GET['todoId']) ? (int)$_GET['todoId'] : null;
    if ($todoId === null) {
        http_response_code(400);
        echo json_encode(['error' => 'todoId is required']);
        exit;
    }

    try {
        $body      = json_decode(file_get_contents('php://input'), true) ?? [];
        $completed = !empty($body['completed']) ? 1 : 0;

        $pdo->prepare("
            INSERT INTO ProjectTodos (projectID, todoID, completed)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE completed = VALUES(completed)
        ")->execute([$projectId, $todoId, $completed]);

        echo json_encode(['projectID' => $projectId, 'todoID' => $todoId, 'completed' => (bool)$completed]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to update project todo', 'detail' => errorDetail($e)]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
