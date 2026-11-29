<?php
// ============================================================================
// config/events.php — the events mini-spine (docs/Registry_Spec.md §11).
//
// A booked pop-up / market / live event gets these Priorities tasks, made by
// eventMiniSpine() in lib/events-giveaways.php through lib/priorities-sync.php.
// `offset` counts days from the event's start date (T); 'each_day' repeats a
// task on every day from start to end. `{event}` is the event's name, which is
// also every task's category. Durations are minutes, rounded to the nearest
// bucket Priorities accepts (15, 30, 45, 60 …).
// ============================================================================

const EVENT_TYPES    = ['popup' => 'Pop-up', 'market' => 'Market', 'live_event' => 'Live event', 'other' => 'Other'];
const EVENT_STATUSES = ['tentative' => 'Tentative', 'booked' => 'Booked', 'done' => 'Done', 'cancelled' => 'Cancelled'];

// The brand an event's tasks are filed under when it names none.
const EVENT_DEFAULT_BRAND = 'Simply Art & Designs';

const EVENT_SPINE = [
    ['offset' => -14, 'title' => 'Announce {event} (post + Stories)', 'priority' => 'High', 'duration' => 30],
    ['offset' => -10, 'title' => 'Capture-kit check for {event} (QR sign, clipboard, business cards, stock count)', 'priority' => 'High', 'duration' => 30],
    ['offset' => -3,  'title' => 'Countdown post for {event}', 'priority' => 'Low', 'duration' => 20],
    ['each_day' => true, 'title' => 'Stories from {event}', 'priority' => 'Low', 'duration' => 15],
    ['after_end' => 1, 'title' => 'Recap post + thank-yous for {event}', 'priority' => 'Low', 'duration' => 30],
];
