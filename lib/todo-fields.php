<?php
/**
 * lib/todo-fields.php — is a to-do's linked field filled in on a project?
 *
 * The one place that answers it, shared by api/project-todos.php (the form's
 * list) and lib/insights.php (the connector's open to-dos), so the two can't
 * disagree about which to-dos are done. Config-vs-lib split like
 * config/utm.php ↔ lib/utm.php.
 */

require_once __DIR__ . '/../config/todo-fields.php';
require_once __DIR__ . '/project-images.php';

/**
 * key → bool for each of $keys on one project. A key that isn't in
 * TODO_LINK_FIELDS answers false (it can never complete anything).
 *
 * SELECT * rather than a column list, so a field whose migration hasn't been
 * run on this database reads as empty instead of failing the whole list.
 */
function todoLinkedFieldsFilled(PDO $pdo, int $projectId, array $keys): array {
    $keys = array_values(array_unique(array_filter($keys, 'is_string')));
    if (!$keys) return [];

    $need = [];
    foreach ($keys as $k) {
        if (isset(TODO_LINK_FIELDS[$k])) $need[TODO_LINK_FIELDS[$k]['source']] = true;
    }

    $rows = ['Projects' => [], 'Details' => []];
    foreach (['Projects', 'Details'] as $table) {
        if (empty($need[$table])) continue;
        $stmt = $pdo->prepare("SELECT * FROM $table WHERE projectID = ?");
        $stmt->execute([$projectId]);
        $rows[$table] = $stmt->fetch() ?: [];
    }

    $out = [];
    foreach ($keys as $k) {
        $def = TODO_LINK_FIELDS[$k] ?? null;
        if ($def === null) {
            $out[$k] = false;
        } elseif ($def['source'] === 'image') {
            $out[$k] = projectImageInfo($projectId)['hasImage'];
        } else {
            $v = $rows[$def['source']][$k] ?? null;
            $out[$k] = $v !== null && trim((string)$v) !== '';
        }
    }
    return $out;
}
