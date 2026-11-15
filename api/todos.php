<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/schema.php';
require_once __DIR__ . '/../config/todo-fields.php';

header('Content-Type: application/json');

// A template can belong to several types (TodoTypes), or to none at all, which
// means "applies to every type" — unless it is scoped to special projects
// (Todos.appliesSpecial, sql/037), which is a scope of its own and not a type.

// sql/037 is new and deploys here are files first, SQL second. Rather than
// failing every read of this page until the migration is run, the column is
// only used when it's actually there.
function todoSpecialEnabled(PDO $pdo): bool {
    static $has = null;
    if ($has === null) $has = schemaHasColumn($pdo, 'Todos', 'appliesSpecial');
    return $has;
}

// Reading degrades silently when sql/037 hasn't been run (every template just
// reads as not-special), but a WRITE that ticks the box must not: the box would
// appear to save and then do nothing. Says which file to run instead — it is
// listed as pending in Diagnostics > Database on the same page.
function todoSpecialWritable(PDO $pdo, array $body): bool {
    if (empty($body['appliesSpecial']) || todoSpecialEnabled($pdo)) return true;

    http_response_code(400);
    echo json_encode(['error' => 'The Todos table is missing appliesSpecial - run sql/037_todo_special.sql against this database.']);
    return false;
}

// Todos.linkedField (sql/046) — the one project field that completes this
// to-do on its own. Probed the same way as appliesSpecial.
function todoLinkEnabled(PDO $pdo): bool {
    static $has = null;
    if ($has === null) $has = schemaHasColumn($pdo, 'Todos', 'linkedField');
    return $has;
}

// The posted link as a key from TODO_LINK_FIELDS, null for "not linked", or
// false (after emitting the error) for a key that isn't in the list or a link
// the database can't store yet — a dropdown that saves and does nothing is
// worse than an error, the same rule as todoSpecialWritable().
function todoLinkedField(PDO $pdo, array $body) {
    $key = trim((string)($body['linkedField'] ?? ''));
    if ($key === '') return null;

    if (!isset(TODO_LINK_FIELDS[$key])) {
        http_response_code(400);
        echo json_encode(['error' => 'Unknown field to link: ' . $key]);
        return false;
    }
    if (!todoLinkEnabled($pdo)) {
        http_response_code(400);
        echo json_encode(['error' => 'The Todos table is missing linkedField - run sql/046_todo_linked_field.sql against this database.']);
        return false;
    }
    return $key;
}

function todoSelect(PDO $pdo): string {
    return 'SELECT t.todoID, t.todoText, t.sortOrder, t.createdAt'
         . (todoSpecialEnabled($pdo) ? ', t.appliesSpecial' : '')
         . (todoLinkEnabled($pdo) ? ', t.linkedField' : '')
         . ' FROM Todos t';
}

// Write the link on its own, after the main statement, so the INSERT/UPDATE
// above it never has to know whether sql/046 has been run.
function setTodoLinkedField(PDO $pdo, int $todoID, ?string $key): void {
    if (!todoLinkEnabled($pdo)) return;
    $pdo->prepare('UPDATE Todos SET linkedField = ? WHERE todoID = ?')->execute([$key, $todoID]);
}

// Attach typeIDs/typeNames to each row. Fetched in one extra query and matched
// in PHP rather than GROUP_CONCAT'ed, so the shape is a real array and the
// client never has to parse a delimited string.
function todoRows(PDO $pdo, array $rows): array {
    if (!$rows) return [];

    $byTodo = [];
    $sql = 'SELECT tt.todoID, tt.typeID, pt.typeName
            FROM TodoTypes tt
            JOIN ProductTypes pt ON pt.typeID = tt.typeID
            ORDER BY pt.sortOrder ASC, pt.typeID ASC';
    foreach ($pdo->query($sql)->fetchAll() as $r) {
        $byTodo[(int)$r['todoID']][] = ['typeID' => (int)$r['typeID'], 'typeName' => $r['typeName']];
    }

    foreach ($rows as &$row) {
        $links = $byTodo[(int)$row['todoID']] ?? [];
        $row['typeIDs']   = array_column($links, 'typeID');
        $row['typeNames'] = array_column($links, 'typeName');
        // Always present in the response, even before sql/037 has been run, so
        // the client never has to ask whether the column exists.
        $row['appliesSpecial'] = (bool)(int)($row['appliesSpecial'] ?? 0);
        $row['linkedField']    = $row['linkedField'] ?? null;
        $row['linkedLabel']    = todoLinkFieldLabel($row['linkedField']);
    }
    unset($row);

    return $rows;
}

// Resolve the posted types to a clean list of ids. An empty list means "all
// types". Returns false (after emitting the error response) if an id doesn't
// name a real type. Accepts the older scalar `typeID` too, so an existing
// integration doesn't break on the switch to many.
function todoTypeIDs(PDO $pdo, array $body) {
    $raw = $body['typeIDs'] ?? $body['typeID'] ?? null;
    if (!is_array($raw)) $raw = ($raw === null || $raw === '' || (int)$raw === 0) ? [] : [$raw];

    $ids = [];
    foreach ($raw as $v) {
        $id = (int)$v;
        if ($id > 0 && !in_array($id, $ids, true)) $ids[] = $id;
    }
    if (!$ids) return [];

    $in   = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT typeID FROM ProductTypes WHERE typeID IN ($in)");
    $stmt->execute($ids);
    $known = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    if (count($known) !== count($ids)) {
        http_response_code(400);
        echo json_encode(['error' => 'Unknown type']);
        return false;
    }
    return $ids;
}

// Replace a template's type links. Caller owns the transaction.
function setTodoTypes(PDO $pdo, int $todoID, array $typeIDs): void {
    $pdo->prepare('DELETE FROM TodoTypes WHERE todoID = ?')->execute([$todoID]);

    if (!$typeIDs) return;
    $ins = $pdo->prepare('INSERT INTO TodoTypes (todoID, typeID) VALUES (?, ?)');
    foreach ($typeIDs as $typeID) {
        $ins->execute([$todoID, $typeID]);
    }
}

// The WHERE fragment that narrows the list to one type, or '' for no filter.
function todoTypeFilterSql(?int $typeID): string {
    return $typeID === null
        ? ''
        : ' WHERE EXISTS (SELECT 1 FROM TodoTypes tt WHERE tt.todoID = t.todoID AND tt.typeID = ?)';
}

// The list filter is a single <select>, so "special" and a typeID are never
// asked for together. Returns '' when the column isn't there yet, which shows
// everything rather than erroring on a filter that can't mean anything.
function todoSpecialFilterSql(PDO $pdo, bool $special): string {
    return $special && todoSpecialEnabled($pdo) ? ' WHERE t.appliesSpecial = 1' : '';
}

// The filter fragment plus the parameters it needs, as [sql, params].
function todoListFilter(PDO $pdo): array {
    $typeID = isset($_GET['typeID']) && $_GET['typeID'] !== '' ? (int)$_GET['typeID'] : null;
    if ($typeID !== null) return [todoTypeFilterSql($typeID), [$typeID]];

    return [todoSpecialFilterSql($pdo, ($_GET['special'] ?? '') === '1'), []];
}

$method = $_SERVER['REQUEST_METHOD'];
$id     = isset($_GET['id']) ? (int)$_GET['id'] : null;

// GET — list all to-do templates
if ($method === 'GET') {
    try {
        [$where, $params] = todoListFilter($pdo);

        $stmt = $pdo->prepare(todoSelect($pdo) . $where . ' ORDER BY t.sortOrder ASC, t.createdAt ASC');
        $stmt->execute($params);
        echo json_encode(todoRows($pdo, $stmt->fetchAll()));
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => schemaTypesHint($pdo) ?? 'Failed to retrieve todos', 'detail' => errorDetail($e)]);
    }
    exit;
}

// POST — create a new to-do template
if ($method === 'POST') {
    try {
        $body     = json_decode(file_get_contents('php://input'), true) ?? [];
        $todoText = trim($body['todoText'] ?? '');

        if ($todoText === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Todo text is required']);
            exit;
        }
        if (mb_strlen($todoText) > 250) {
            http_response_code(400);
            echo json_encode(['error' => 'Todo text must be 250 characters or less']);
            exit;
        }

        $typeIDs = todoTypeIDs($pdo, $body);
        if ($typeIDs === false) exit;

        // Without this every new row keeps the column default of 0, which makes
        // the list order arbitrary and leaves duplicate slots for the reorder
        // above to clean up.
        $next = (int)$pdo->query('SELECT IFNULL(MAX(sortOrder), -1) + 1 FROM Todos')->fetchColumn();

        if (!todoSpecialWritable($pdo, $body)) exit;
        $special = !empty($body['appliesSpecial']) ? 1 : 0;

        $linked = todoLinkedField($pdo, $body);
        if ($linked === false) exit;

        $pdo->beginTransaction();
        if (todoSpecialEnabled($pdo)) {
            $pdo->prepare('INSERT INTO Todos (todoText, sortOrder, appliesSpecial) VALUES (?, ?, ?)')
                ->execute([$todoText, $next, $special]);
        } else {
            $pdo->prepare('INSERT INTO Todos (todoText, sortOrder) VALUES (?, ?)')
                ->execute([$todoText, $next]);
        }
        $newId = (int)$pdo->lastInsertId();
        setTodoTypes($pdo, $newId, $typeIDs);
        setTodoLinkedField($pdo, $newId, $linked);
        $pdo->commit();

        $stmt = $pdo->prepare(todoSelect($pdo) . ' WHERE t.todoID = ?');
        $stmt->execute([$newId]);

        http_response_code(201);
        echo json_encode(todoRows($pdo, [$stmt->fetch()])[0]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['error' => schemaTypesHint($pdo) ?? 'Failed to create todo', 'detail' => errorDetail($e)]);
    }
    exit;
}

// PUT — reorder all to-dos  (body: { order: [todoID, ...] }, no ?id=)
if ($method === 'PUT' && $id === null) {
    $body  = json_decode(file_get_contents('php://input'), true) ?? [];
    $order = $body['order'] ?? null;

    if (!is_array($order)) {
        http_response_code(400);
        echo json_encode(['error' => 'Todo ID is required']);
        exit;
    }

    $ids = array_map('intval', array_values($order));

    try {
        // The client may be showing only one type's templates, so $ids is often
        // a subset. Renumbering just that subset 0..n would collide with every
        // other type's numbering — and project-todos.php merges a type's
        // templates with the untyped ones, so they'd interleave unpredictably.
        //
        // Instead: drop the submitted rows into the global positions they
        // already occupied, in the order the client sent them, leave every
        // other row where it was, then renumber the whole table. Renumbering
        // globally also repairs duplicate sortOrder values, which existing data
        // is full of — Todos.sortOrder defaults to 0 and POST doesn't set it.
        $all = array_map('intval', $pdo->query(
            'SELECT todoID FROM Todos ORDER BY sortOrder ASC, createdAt ASC'
        )->fetchAll(PDO::FETCH_COLUMN));

        // Ignore anything the client sent that no longer exists, so the ids and
        // the positions they occupy stay aligned one-to-one.
        $ids = array_values(array_filter($ids, fn($t) => in_array($t, $all, true)));

        $positions = [];
        foreach ($all as $i => $todoID) {
            if (in_array($todoID, $ids, true)) $positions[] = $i;
        }

        $ordered = $all;
        foreach ($positions as $k => $pos) {
            $ordered[$pos] = $ids[$k];
        }

        $pdo->beginTransaction();
        $upd = $pdo->prepare('UPDATE Todos SET sortOrder = ? WHERE todoID = ?');
        foreach ($ordered as $pos => $todoID) {
            $upd->execute([$pos, $todoID]);
        }
        $pdo->commit();

        [$where, $params] = todoListFilter($pdo);

        $stmt = $pdo->prepare(todoSelect($pdo) . $where . ' ORDER BY t.sortOrder ASC, t.createdAt ASC');
        $stmt->execute($params);
        echo json_encode(todoRows($pdo, $stmt->fetchAll()));
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['error' => schemaTypesHint($pdo) ?? 'Failed to save order', 'detail' => errorDetail($e)]);
    }
    exit;
}

// PUT — update a to-do template
if ($method === 'PUT') {
    if ($id === null) {
        http_response_code(400);
        echo json_encode(['error' => 'Todo ID is required']);
        exit;
    }
    try {
        $body     = json_decode(file_get_contents('php://input'), true) ?? [];
        $todoText = trim($body['todoText'] ?? '');

        if ($todoText === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Todo text is required']);
            exit;
        }
        if (mb_strlen($todoText) > 250) {
            http_response_code(400);
            echo json_encode(['error' => 'Todo text must be 250 characters or less']);
            exit;
        }

        $typeIDs = todoTypeIDs($pdo, $body);
        if ($typeIDs === false) exit;

        $stmt = $pdo->prepare('SELECT 1 FROM Todos WHERE todoID = ?');
        $stmt->execute([$id]);
        if (!$stmt->fetchColumn()) {
            http_response_code(404);
            echo json_encode(['error' => 'Todo not found']);
            exit;
        }

        if (!todoSpecialWritable($pdo, $body)) exit;
        $special = !empty($body['appliesSpecial']) ? 1 : 0;

        $linked = todoLinkedField($pdo, $body);
        if ($linked === false) exit;

        $pdo->beginTransaction();
        if (todoSpecialEnabled($pdo)) {
            $pdo->prepare('UPDATE Todos SET todoText = ?, appliesSpecial = ? WHERE todoID = ?')
                ->execute([$todoText, $special, $id]);
        } else {
            $pdo->prepare('UPDATE Todos SET todoText = ? WHERE todoID = ?')->execute([$todoText, $id]);
        }
        setTodoTypes($pdo, $id, $typeIDs);
        setTodoLinkedField($pdo, $id, $linked);
        $pdo->commit();

        $stmt = $pdo->prepare(todoSelect($pdo) . ' WHERE t.todoID = ?');
        $stmt->execute([$id]);
        echo json_encode(todoRows($pdo, [$stmt->fetch()])[0]);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['error' => schemaTypesHint($pdo) ?? 'Failed to update todo', 'detail' => errorDetail($e)]);
    }
    exit;
}

// DELETE — remove a to-do template (cascades to ProjectTodos)
if ($method === 'DELETE') {
    if ($id === null) {
        http_response_code(400);
        echo json_encode(['error' => 'Todo ID is required']);
        exit;
    }
    try {
        $stmt = $pdo->prepare('DELETE FROM Todos WHERE todoID = ?');
        $stmt->execute([$id]);

        if ($stmt->rowCount() === 0) {
            http_response_code(404);
            echo json_encode(['error' => 'Todo not found']);
            exit;
        }
        echo json_encode(['success' => true]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to delete todo', 'detail' => errorDetail($e)]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
