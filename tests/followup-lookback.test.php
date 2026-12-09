<?php
/**
 * Follow Up starts BEFORE last year's date, not on it.
 *
 *     php tests/followup-lookback.test.php
 *
 * No WordPress, no database, no clock: every date is passed in.
 *
 * The bug. btp_fu_next_anniversary() only ever returned a date in the
 * future, and btp_fu_days_out_if_due() threw away anything negative. So on
 * the morning last year's date went by, that customer dropped off the list
 * completely - the one person most worth calling vanished, and the top of
 * the list was always somebody whose date had not come yet.
 *
 * Dillon: "i want it to go 1 year and 2 week back, and then keep going from
 * there ... so the top one should be from about 54 weeks ago ... so i can
 * see whats coming up".
 */

define('ABSPATH', __DIR__ . '/');
if (!function_exists('add_action'))    { function add_action() {} }
if (!function_exists('add_filter'))    { function add_filter() {} }
if (!function_exists('apply_filters')) { function apply_filters($t, $v) { return $v; } }
if (!function_exists('get_option'))    { function get_option($k, $d = false) { return $d; } }
if (!function_exists('update_option')) { function update_option() { return true; } }
if (!function_exists('wp_next_scheduled')) { function wp_next_scheduled() { return false; } }
if (!function_exists('wp_schedule_event')) { function wp_schedule_event() {} }
if (!function_exists('wp_json_encode')) { function wp_json_encode($x) { return json_encode($x); } }
if (!function_exists('sanitize_text_field')) { function sanitize_text_field($s) { return trim((string) $s); } }
if (!function_exists('wp_strip_all_tags')) { function wp_strip_all_tags($s) { return strip_tags((string) $s); } }
if (!function_exists('current_time')) { function current_time($f) { return date($f); } }
if (!function_exists('get_bloginfo')) { function get_bloginfo($k = '') { return ''; } }
if (!function_exists('wp_get_current_user')) { function wp_get_current_user() { return null; } }

require __DIR__ . '/../bt-portal/includes/followup.php';

$fails = 0;
function ok($label, $cond, $extra = null) {
    global $fails;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($extra !== null ? "   $extra" : '') . "\n";
    if (!$cond) $fails++;
}

$today = '2026-12-09';
$LOOK  = 14;   // "1 year and 2 weeks back"
$WIN   = 45;

/* ---- who is on the list ------------------------------------------------ */
$days = function ($last) use ($today, $WIN, $LOOK) {
    return btp_fu_days_out_if_due($last, $today, $WIN, $LOOK);
};
ok('14 days past is still on the list', $days('2025-11-25') === -14, var_export($days('2025-11-25'), true));
ok('1 day past is still on the list',   $days('2025-12-08') === -1);
ok('today', $days('2025-12-09') === 0);
ok('still shows things coming up',      $days('2026-01-20') === 42);
ok('15 days past has gone',             $days('2025-11-24') === null);
ok('beyond the window is not here yet', $days('2026-02-01') === null);

/* Without the lookback nothing past is kept - the old behaviour, intact. */
ok('lookback 0 drops the day after  <-- the old behaviour',
   btp_fu_days_out_if_due('2025-12-08', $today, $WIN, 0) === null);

/* ---- which group it lands in ------------------------------------------- */
ok('past dates get their own bucket', btp_fu_bucket(-14) === 'passed');
ok('yesterday is passed, not due_now', btp_fu_bucket(-1) === 'passed');
ok('today is due now', btp_fu_bucket(0) === 'due_now');
ok('7 days is due now', btp_fu_bucket(7) === 'due_now');
ok('8 days is next 2 weeks', btp_fu_bucket(8) === 'two_weeks');
ok('30 days is later', btp_fu_bucket(30) === 'later');

/* btp_fu_anniversary_from() is new in 0.60.4. Against older source the
   checks above have already failed; say why rather than dying here. */
if (!function_exists('btp_fu_anniversary_from')) {
    ok('btp_fu_anniversary_from() exists', false, 'this source predates the lookback');
    echo "\n$fails FAILED\n";
    exit(1);
}

/* ---- the anniversary itself -------------------------------------------- */
/* Nov 25 last year: the date went by a fortnight ago. It used to be rolled
   all the way to 2027 and so counted as two years old. */
ok('a date 14 days gone resolves to THIS year, not next  <-- the bug',
   btp_fu_anniversary_from('2025-11-25', $today, $LOOK) === '2026-11-25',
   btp_fu_anniversary_from('2025-11-25', $today, $LOOK));
ok('with no lookback it still rolls forward, as before',
   btp_fu_anniversary_from('2025-11-25', $today, 0) === '2027-11-25',
   btp_fu_anniversary_from('2025-11-25', $today, 0));
ok('btp_fu_next_anniversary is unchanged for its callers',
   btp_fu_next_anniversary('2025-12-20', $today) === '2026-12-20');
ok('a date still ahead is untouched by the lookback',
   btp_fu_anniversary_from('2025-12-20', $today, $LOOK) === '2026-12-20');
ok('one day past the lookback rolls on to next year',
   btp_fu_anniversary_from('2025-11-24', $today, $LOOK) === '2027-11-24',
   btp_fu_anniversary_from('2025-11-24', $today, $LOOK));

/* The January case: the nearest date belongs to LAST year, which a loop
   starting at the current year can never reach. */
ok('in January it reaches back into last year',
   btp_fu_anniversary_from('2025-12-28', '2027-01-05', $LOOK) === '2026-12-28',
   btp_fu_anniversary_from('2025-12-28', '2027-01-05', $LOOK));

ok('Feb 29 still lands on Mar 1 in a common year',
   btp_fu_anniversary_from('2024-02-29', '2027-02-10', $LOOK) === '2027-03-01',
   btp_fu_anniversary_from('2024-02-29', '2027-02-10', $LOOK));
ok('junk in, empty out', btp_fu_anniversary_from('', $today, $LOOK) === '');

/* ---- end to end, through the real card builder ------------------------- */
$row = function ($id, $email, $name, $due) {
    return array(
        'visual_id' => $id, 'printavo_id' => '', 'contact_email' => $email,
        'contact_name' => $name, 'contact_phone' => '', 'company' => $name . ' Co',
        'nickname' => $name, 'due_at' => $due, 'total' => '500', 'qty' => '40',
        'imprints' => '', 'line_items' => '', 'event_manual' => '', 'event_guess' => $name . ' Shirts',
    );
};
$rows = array(
    $row('A1', 'a@x.test', 'Fiftyfour', '2025-11-25'),   // 54 wks back, 14 days past
    $row('B1', 'b@x.test', 'Fiftytwo',  '2025-12-09'),   // exactly a year, due today
    $row('C1', 'c@x.test', 'Fifty',     '2025-12-23'),   // 50 wks back, 14 days out
);
$cards = btp_fu_cards_from_rows($rows, $today, $WIN, array(), $LOOK);

ok('all three are on the list', count($cards) === 3, count($cards));
$names = array_map(function ($c) { return $c['contact_name']; }, $cards);
ok('and the oldest order leads, then forward in time  <-- what Dillon asked for',
   $names === array('Fiftyfour', 'Fiftytwo', 'Fifty'), implode(' | ', $names));
ok('the top one is the date that already went by', $cards[0]['bucket'] === 'passed');
ok('its anniversary is this year, so the cycle is this year',
   $cards[0]['cycle_year'] === 2026, $cards[0]['cycle_year']);
ok('it reads as 14 days past', $cards[0]['days_out'] === -14, $cards[0]['days_out']);

/* The same rows with no lookback: the 54-week one is simply gone, which is
   exactly what Dillon was looking at. */
$before = btp_fu_cards_from_rows($rows, $today, $WIN, array(), 0);
ok('without the lookback that customer is missing entirely', count($before) === 2, count($before));
ok('and the list used to start with the one due today',
   $before[0]['contact_name'] === 'Fiftytwo', $before[0]['contact_name']);

echo $fails ? "\n$fails FAILED\n" : "\nall passed\n";
exit($fails ? 1 : 0);
