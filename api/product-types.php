<?php
require_once __DIR__ . '/../config/auth_check.php';
requireAuth();
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../lib/schema.php';

header('Content-Type: application/json');

$method = $_SERVER['REQUEST_METHOD'];
$id     = isset($_GET['id']) ? (int)$_GET['id'] : null;

// GET — list all types, plus how many projects currently use each one
if ($method === 'GET') {
    try {
        $rows = $pdo->query(
            'SELECT typeID, typeName, parentID, sortOrder, createdAt FROM ProductTypes
             ORDER BY sortOrder ASC, typeID ASC'
        )->fetchAll();

        // Counted with two GROUP BYs and matched in PHP rather than with
        // correlated subqueries. Joining Details.productType to
        // ProductTypes.typeName compares string columns across two tables, and
        // MySQL raises "Illegal mix of collations" whenever those tables were
        // created under different collations - which is exactly what happens to
        // a table added years after the original schema. Matching here is
        // collation-proof, and it's two extra small queries, not N.
        $projectCounts = [];
        foreach ($pdo->query('SELECT productType, COUNT(*) AS n FROM Details GROUP BY productType')->fetchAll() as $r) {
            $key = mb_strtolower(trim((string)$r['productType']));
            $projectCounts[$key] = ($projectCounts[$key] ?? 0) + (int)$r['n'];
        }

        // How many types name each one as their parent. A type with children is
        // a GROUP, not a product: the form offers only leaves, so this count is
        // what decides whether a type appears in the Type toggle at all, and
        // what the delete guard below refuses on. 'Escape Room' and 'Other'
        // have no children and are therefore selectable in their own right.
        $childCounts = [];
        foreach ($pdo->query('SELECT parentID, COUNT(*) AS n FROM ProductTypes WHERE parentID IS NOT NULL GROUP BY parentID')->fetchAll() as $r) {
            $childCounts[(int)$r['parentID']] = (int)$r['n'];
        }

        $todoCounts = [];
        foreach ($pdo->query('SELECT typeID, COUNT(*) AS n FROM TodoTypes GROUP BY typeID')->fetchAll() as $r) {
            $todoCounts[(int)$r['typeID']] = (int)$r['n'];
        }

        foreach ($rows as &$r) {
            $r['typeID']       = (int)$r['typeID'];
            $r['sortOrder']    = (int)$r['sortOrder'];
            $r['parentID']     = $r['parentID'] !== null ? (int)$r['parentID'] : null;
            $r['projectCount'] = $projectCounts[mb_strtolower(trim((string)$r['typeName']))] ?? 0;
            $r['todoCount']    = $todoCounts[$r['typeID']] ?? 0;
            $r['childCount']   = $childCounts[$r['typeID']] ?? 0;
            // A project can only ever BE a leaf (see sql/031). Sent explicitly
            // rather than left for each client to re-derive from childCount.
            $r['selectable']   = ($r['childCount'] === 0);
        }
        unset($r);

        echo json_encode($rows);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => schemaTypesHint($pdo) ?? 'Failed to retrieve types', 'detail' => errorDetail($e)]);
    }
    exit;
}

// POST — create a new type
if ($method === 'POST') {
    try {
        $body     = json_decode(file_get_contents('php://input'), true) ?? [];
        $typeName = trim($body['typeName'] ?? '');

        if ($typeName === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Type name is required']);
            exit;
        }
        if (mb_strlen($typeName) > 50) {
            http_response_code(400);
            echo json_encode(['error' => 'Type name must be 50 characters or less']);
            exit;
        }

        // Which parent this type sits under, or null for a new top-level one.
        // Validated rather than trusted: the FK would reject a bad id anyway,
        // but an "unknown parent" message beats a raw constraint violation.
        $parentID = isset($body['parentID']) && $body['parentID'] !== '' && $body['parentID'] !== null
            ? (int)$body['parentID'] : null;
        if ($parentID !== null) {
            $chk = $pdo->prepare('SELECT 1 FROM ProductTypes WHERE typeID = ?');
            $chk->execute([$parentID]);
            if (!$chk->fetchColumn()) {
                http_response_code(400);
                echo json_encode(['error' => 'That parent type does not exist']);
                exit;
            }
        }

        $next = (int)$pdo->query('SELECT IFNULL(MAX(sortOrder), -1) + 1 FROM ProductTypes')->fetchColumn();

        $stmt = $pdo->prepare('INSERT INTO ProductTypes (typeName, parentID, sortOrder) VALUES (?, ?, ?)');
        $stmt->execute([$typeName, $parentID, $next]);

        $stmt = $pdo->prepare('SELECT * FROM ProductTypes WHERE typeID = ?');
        $stmt->execute([(int)$pdo->lastInsertId()]);

        http_response_code(201);
        echo json_encode($stmt->fetch());
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? null) === 1062) {
            http_response_code(409);
            echo json_encode(['error' => 'That type already exists']);
            exit;
        }
        http_response_code(500);
        echo json_encode(['error' => schemaTypesHint($pdo) ?? 'Failed to create type', 'detail' => errorDetail($e)]);
    }
    exit;
}

// PUT — reorder all types  (body: { order: [typeID, ...] }, no ?id=)
if ($method === 'PUT' && $id === null) {
    $body  = json_decode(file_get_contents('php://input'), true) ?? [];
    $order = $body['order'] ?? null;

    if (!is_array($order)) {
        http_response_code(400);
        echo json_encode(['error' => 'Type ID is required']);
        exit;
    }

    try {
        $pdo->beginTransaction();
        $upd = $pdo->prepare('UPDATE ProductTypes SET sortOrder = ? WHERE typeID = ?');
        foreach (array_values($order) as $pos => $typeID) {
            $upd->execute([$pos, (int)$typeID]);
        }
        $pdo->commit();

        $rows = $pdo->query('SELECT * FROM ProductTypes ORDER BY sortOrder ASC, typeID ASC')->fetchAll();
        echo json_encode($rows);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['error' => schemaTypesHint($pdo) ?? 'Failed to save order', 'detail' => errorDetail($e)]);
    }
    exit;
}

// PUT — rename a type. Projects store the type by NAME (Details.productType), so
// a rename has to carry the existing projects with it or they'd silently orphan.
if ($method === 'PUT') {
    try {
        $body     = json_decode(file_get_contents('php://input'), true) ?? [];
        $typeName = trim($body['typeName'] ?? '');

        if ($typeName === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Type name is required']);
            exit;
        }
        if (mb_strlen($typeName) > 50) {
            http_response_code(400);
            echo json_encode(['error' => 'Type name must be 50 characters or less']);
            exit;
        }

        $stmt = $pdo->prepare('SELECT * FROM ProductTypes WHERE typeID = ?');
        $stmt->execute([$id]);
        $existing = $stmt->fetch();

        if (!$existing) {
            http_response_code(404);
            echo json_encode(['error' => 'Type not found']);
            exit;
        }

        // The parent may be changed in the same call. `parentID` absent means
        // "leave it alone"; present-but-null means "make this top-level".
        $reparent = array_key_exists('parentID', $body);
        $parentID = $reparent && $body['parentID'] !== '' && $body['parentID'] !== null
            ? (int)$body['parentID'] : null;

        if ($reparent && $parentID !== null) {
            if ($parentID === $id) {
                http_response_code(400);
                echo json_encode(['error' => 'A type cannot be its own parent']);
                exit;
            }
            // ONE LEVEL DEEP, deliberately. The form renders a parent heading
            // and its leaves beneath it; a grandchild has nowhere to appear, so
            // it would simply vanish from the Type toggle. Refuse it here rather
            // than let somebody build a level the UI cannot show.
            $chk = $pdo->prepare('SELECT typeName, parentID FROM ProductTypes WHERE typeID = ?');
            $chk->execute([$parentID]);
            $parent = $chk->fetch();
            if (!$parent) {
                http_response_code(400);
                echo json_encode(['error' => 'That parent type does not exist']);
                exit;
            }
            if ($parent['parentID'] !== null) {
                http_response_code(400);
                echo json_encode(['error' => 'Types only nest one level deep - pick a top-level type as the parent.']);
                exit;
            }

            // Giving a type its FIRST child turns it into a group, and groups
            // are not offered on the form. Refuse that while projects still sit
            // on it, or they would be left holding a value nobody could pick
            // again - the same reasoning the delete guard below follows. Once it
            // already has children the question is settled, so this only ever
            // bites on the move that creates the group.
            $kids = $pdo->prepare('SELECT COUNT(*) FROM ProductTypes WHERE parentID = ? AND typeID <> ?');
            $kids->execute([$parentID, $id]);

            if ((int)$kids->fetchColumn() === 0) {
                $used = $pdo->prepare('SELECT COUNT(*) FROM Details WHERE productType = ?');
                $used->execute([$parent['typeName']]);
                $inUse = (int)$used->fetchColumn();
                if ($inUse > 0) {
                    http_response_code(409);
                    echo json_encode(['error' => '"' . $parent['typeName'] . '" is used by ' . $inUse
                        . ' project(s). Move them off it before making it a parent type.']);
                    exit;
                }
            }
        }

        $pdo->beginTransaction();
        $pdo->prepare('UPDATE ProductTypes SET typeName = ? WHERE typeID = ?')
            ->execute([$typeName, $id]);
        if ($reparent) {
            $pdo->prepare('UPDATE ProductTypes SET parentID = ? WHERE typeID = ?')
                ->execute([$parentID, $id]);
        }
        $pdo->prepare('UPDATE Details SET productType = ? WHERE productType = ?')
            ->execute([$typeName, $existing['typeName']]);
        $pdo->commit();

        $stmt = $pdo->prepare('SELECT * FROM ProductTypes WHERE typeID = ?');
        $stmt->execute([$id]);
        echo json_encode($stmt->fetch());
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (($e->errorInfo[1] ?? null) === 1062) {
            http_response_code(409);
            echo json_encode(['error' => 'That type already exists']);
            exit;
        }
        http_response_code(500);
        echo json_encode(['error' => schemaTypesHint($pdo) ?? 'Failed to update type', 'detail' => errorDetail($e)]);
    }
    exit;
}

// DELETE — remove a type (cascades to its to-do templates). Refused while any
// project still uses it, since Details.productType would be left dangling.
if ($method === 'DELETE') {
    if ($id === null) {
        http_response_code(400);
        echo json_encode(['error' => 'Type ID is required']);
        exit;
    }
    try {
        $stmt = $pdo->prepare('SELECT typeName FROM ProductTypes WHERE typeID = ?');
        $stmt->execute([$id]);
        $typeName = $stmt->fetchColumn();

        if ($typeName === false) {
            http_response_code(404);
            echo json_encode(['error' => 'Type not found']);
            exit;
        }

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM Details WHERE productType = ?');
        $stmt->execute([$typeName]);
        $inUse = (int)$stmt->fetchColumn();

        if ($inUse > 0) {
            http_response_code(409);
            echo json_encode(['error' => "$inUse project(s) still use this type. Change them first."]);
            exit;
        }

        // A parent's children would be orphaned to the top level by the FK's
        // ON DELETE SET NULL (sql/031) — which is a safe landing, not a good
        // one. Refuse instead, and say how many are in the way.
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM ProductTypes WHERE parentID = ?');
        $stmt->execute([$id]);
        $children = (int)$stmt->fetchColumn();

        if ($children > 0) {
            http_response_code(409);
            echo json_encode(['error' => "$children type(s) sit under this one. Move or delete them first."]);
            exit;
        }

        $pdo->prepare('DELETE FROM ProductTypes WHERE typeID = ?')->execute([$id]);
        echo json_encode(['success' => true]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['error' => schemaTypesHint($pdo) ?? 'Failed to delete type', 'detail' => errorDetail($e)]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Method not allowed']);
