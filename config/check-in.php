<?php
/**
 * The check-in message's timing (Details.sendCheckIn / checkInDays, sql/076).
 *
 * CHECK_IN_DAYS is the one list of choices: the project form's dropdown is
 * drawn from it (window.CHECK_IN_DAYS) and api/details.php refuses anything
 * else. Days count from the day the order was paid.
 */

require_once __DIR__ . '/dod.php';   // isMysteryType()

const CHECK_IN_DAYS = [7, 14, 21, 30, 45, 60];

/** What the form shows for a type that checks in by default. Metrics' own setting is the same 7. */
const CHECK_IN_DEFAULT_DAYS = 7;

/**
 * Is a check-in sent for this product? $sendCheckIn is the stored column; NULL
 * (never chosen) is off for the Mystery types, because a party is often weeks
 * after the order, and on for everything else. renderCheckIn() in
 * js/project-form.js mirrors the rule.
 */
function checkInEnabled($sendCheckIn, ?string $productType): bool {
    return $sendCheckIn === null ? !isMysteryType($productType) : (bool)(int)$sendCheckIn;
}
