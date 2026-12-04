<?php
/**
 * A new column needs a new migration gate.
 *
 *     php tests/migrations.test.php
 *
 * No WordPress, no database. db.php and rest.php are read as text.
 *
 * The bug: 0.60.1 added the `line_items` column inside the migration guarded
 * by `bt_schedule_db_migrated_v3`. Every live site had run v3 years earlier,
 * so that function returns at its first line and the ALTER never ran. The job
 * INSERT names line_items, $wpdb->insert failed, and saving ANY new job came
 * back "Error saving job. Please try again." A refresh could not help: there
 * was no column.
 *
 * Two rules come out of it, and both are checked here:
 *   1. every ALTER lives in a migration whose option nobody has set yet;
 *   2. a job write is filtered to columns the table really has, so a missing
 *      one loses a field instead of the whole save.
 */

$db   = file_get_contents(__DIR__ . '/../bt-portal/includes/db.php');
$rest = file_get_contents(__DIR__ . '/../bt-portal/includes/rest.php');
if ($db === false || $rest === false) { fwrite(STDERR, "cannot read sources\n"); exit(1); }

$fails = 0;
function ok($label, $cond, $extra = null) {
    global $fails;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($extra !== null ? "   $extra" : '') . "\n";
    if (!$cond) $fails++;
}

/* ---- split db.php into its migration blocks ---------------------------- */
// Each is add_action('init', function(){ if (get_option('<gate>')) return; ... });
preg_match_all(
    "/add_action\(\s*'init'\s*,\s*function\(\)\s*\{\s*if\s*\(\s*get_option\(\s*'([a-z0-9_]+)'\s*\)\s*\)\s*return;(.*?)\n\}\);/s",
    $db, $blocks, PREG_SET_ORDER);
ok('db.php has gated migration blocks', count($blocks) >= 3, count($blocks) . ' blocks');

$gateOf = [];                       // column => gate that creates it
foreach ($blocks as $b) {
    [$whole, $gate, $body] = $b;
    ok("migration '$gate' sets its own option when it finishes",
        strpos($body, "update_option( '$gate'") !== false || strpos($body, "update_option('$gate'") !== false);
    if (preg_match_all('/ADD COLUMN\s+(\w+)/', $body, $cm)) {
        foreach ($cm[1] as $col) $gateOf[$col] = $gate;
    }
}

/* ---- the gates that are already set on every live site ----------------- */
// Adding a column to one of these is adding a column that never gets created.
$spent = ['bt_schedule_db_migrated_v3', 'bt_schedule_db_migrated_v4'];
ok('line_items is created by its own gate, not a spent one',
   isset($gateOf['line_items']) && !in_array($gateOf['line_items'], $spent, true),
   $gateOf['line_items'] ?? 'NOT CREATED ANYWHERE');
ok('line_items is created at all', isset($gateOf['line_items']));

/* ---- every column the job writes name must be reachable ---------------- */
// Lift the field keys out of the insert and the full update.
preg_match_all("/btp_jobs_fields\(\[(.*?)\n\s*\]\)/s", $rest, $writes, PREG_SET_ORDER);
ok('both job writes go through btp_jobs_fields()', count($writes) === 2, count($writes) . ' found');

$named = [];
foreach ($writes as $w) {
    if (preg_match_all("/'([a-z_]+)'\s*=>/", $w[1], $km)) $named = array_merge($named, $km[1]);
}
$named = array_unique($named);
ok('the writes name a sensible set of columns', count($named) > 8, implode(' ', $named));

// Columns in the CREATE TABLE exist on a fresh install.
preg_match('/\$sql_jobs = "CREATE TABLE IF NOT EXISTS \$jobs_table \((.*?)PRIMARY KEY/s', $db, $ct);
$created = [];
if (!empty($ct[1]) && preg_match_all('/^\s*(\w+)\s+(?:bigint|varchar|int|text|longtext|date|datetime|tinyint)/mi', $ct[1], $cm2)) {
    $created = $cm2[1];
}
ok('the CREATE TABLE for jobs was found', count($created) > 8, count($created) . ' columns');

// An existing install gets a column either from a migration whose gate is not
// already spent, or from an ungated self-heal (shortcode.php does this for
// created_by, and that pattern always runs).
$selfHealed = [];
foreach (glob(__DIR__ . '/../bt-portal/includes/*.php') as $file) {
    $txt = file_get_contents($file);
    if (basename($file) === 'db.php') continue;              // handled by the gate scan
    if (preg_match_all('/SHOW COLUMNS FROM `?\{?\$\w*jobs\w*\}?`? LIKE \'(\w+)\'/i', $txt, $sh))
        $selfHealed = array_merge($selfHealed, $sh[1]);
}
ok('the self-healing columns were found', count($selfHealed) > 0, implode(' ', $selfHealed) ?: 'none');

foreach ($named as $col) {
    $fresh = in_array($col, $created, true) || in_array($col, $selfHealed, true);
    $live  = in_array($col, $selfHealed, true)
             || (isset($gateOf[$col]) && !in_array($gateOf[$col], $spent, true));
    $how   = in_array($col, $selfHealed, true) ? 'self-healed'
             : (isset($gateOf[$col]) ? 'migration ' . $gateOf[$col] : 'CREATE TABLE only');
    ok("'$col' exists on a fresh install", $fresh, $how);
    // Being in the CREATE TABLE says nothing about an EXISTING install: that
    // table was created once, years ago, and is never re-created. line_items
    // was in the CREATE TABLE and still missing everywhere, which is the whole
    // bug. Whether a given column is old enough to be there already is not
    // something this file can work out, so it is not guessed at here - the
    // named check below is the one that catches a column added too late.
    unset($live);
}

// The regression itself, stated plainly.
ok('line_items is in the CREATE TABLE', in_array('line_items', $created, true));
ok('line_items has a migration that has not already run everywhere',
   isset($gateOf['line_items']) && !in_array($gateOf['line_items'], $spent, true),
   $gateOf['line_items'] ?? 'none');

/* ---- and the write must survive a column that is missing anyway --------- */
ok('btp_jobs_fields() exists', strpos($rest, 'function btp_jobs_fields(') !== false);
ok('it intersects against the real columns', preg_match('/function btp_jobs_fields.*?array_intersect_key.*?btp_jobs_cols|function btp_jobs_fields.*?btp_jobs_cols.*?array_intersect_key/s', $rest) === 1);
ok('it leaves the fields alone when the columns cannot be read',
   preg_match('/function btp_jobs_fields\(\$fields\)\s*\{\s*\$cols = btp_jobs_cols\(\);\s*if\s*\(\s*!\s*\$cols\s*\)\s*return \$fields;/s', $rest) === 1);
ok('btp_jobs_cols() reads SHOW COLUMNS once per request',
   preg_match('/function btp_jobs_cols.*?static \$cols.*?SHOW COLUMNS/s', $rest) === 1);

/* ---- btp_jobs_fields itself, run for real ------------------------------ */
if (preg_match('/\nfunction btp_jobs_fields\(.*?\n\}\n/s', $rest, $m)) {
    function btp_jobs_cols() { return ['id', 'order_num', 'customer', 'qty', 'caution']; }
    eval($m[0]);
    $out = btp_jobs_fields(['order_num' => 'x', 'customer' => 'y', 'line_items' => '[]', 'caution' => 1]);
    ok('a missing column is dropped from the write', !array_key_exists('line_items', $out));
    ok('every column that does exist is kept',
       $out === ['order_num' => 'x', 'customer' => 'y', 'caution' => 1], json_encode($out));
} else {
    ok('could lift btp_jobs_fields', false);
}

echo $fails ? "\n$fails FAILED\n" : "\nall passed\n";
exit($fails ? 1 : 0);
