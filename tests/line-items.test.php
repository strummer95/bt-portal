<?php
/**
 * Each line on a job card keeps its own item type.
 *
 *     php tests/line-items.test.php
 *
 * No WordPress, no database. btp_sanitize_line_items() is lifted out of
 * rest.php and run against stubs.
 *
 * The bug: a card with 20 Shirts on line 1 and 22 Other on line 2 saved only
 * line 1's type, as a single job-level garment_type, and rebuilt the lines on
 * load by parsing the packed `location` string ("20 @ 1 | 22 @ 1"), which
 * carries no type at all. Every line came back as line 1's type.
 */

$src = file_get_contents(__DIR__ . '/../bt-portal/includes/rest.php');
if ($src === false) { fwrite(STDERR, "cannot read rest.php\n"); exit(1); }

function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function wp_json_encode($d) { return json_encode($d); }

if (!preg_match('/\nfunction btp_sanitize_line_items\(.*?\n\}\n/s', $src, $m)) {
    fwrite(STDERR, "could not lift btp_sanitize_line_items out of rest.php\n"); exit(1);
}
eval($m[0]);

$fails = 0;
function ok($label, $cond, $extra = '') {
    global $fails;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($extra !== '' ? "   $extra" : '') . "\n";
    if (!$cond) $fails++;
}
function back($json) { return json_decode(btp_sanitize_line_items($json), true); }

/* ---- the reported case ------------------------------------------------- */
$in  = json_encode([
    ['qty' => '20', 'location' => '1', 'garment' => 'Shirts'],
    ['qty' => '22', 'location' => '1', 'garment' => 'Other'],
]);
$out = back($in);
ok('two lines survive', is_array($out) && count($out) === 2, json_encode($out));
ok('line 1 keeps Shirts', $out[0]['garment'] === 'Shirts');
ok('line 2 keeps Other  <-- the bug', $out[1]['garment'] === 'Other', $out[1]['garment'] ?? 'missing');
ok('quantities survive', $out[0]['qty'] === '20' && $out[1]['qty'] === '22');
ok('locations survive',  $out[0]['location'] === '1' && $out[1]['location'] === '1');

/* ---- only the three fields are stored ---------------------------------- */
$out = back(json_encode([['qty'=>'5','location'=>'2','garment'=>'Hats','evil'=>'DROP TABLE','id'=>99]]));
ok('unknown fields are dropped', array_keys($out[0]) === ['qty','location','garment'], json_encode(array_keys($out[0])));

/* ---- rubbish in, nothing out ------------------------------------------- */
ok('empty string -> no value',      btp_sanitize_line_items('') === '');
ok('not a string -> no value',      btp_sanitize_line_items(null) === '');
ok('not JSON -> no value',          btp_sanitize_line_items('{oh dear') === '');
ok('JSON that is not a list',       btp_sanitize_line_items('"hello"') === '');
ok('empty list -> no value',        btp_sanitize_line_items('[]') === '');
ok('list of scalars is skipped',    btp_sanitize_line_items('[1,2,3]') === '');
ok('rows with nothing in them go',  btp_sanitize_line_items('[{"qty":"","location":"","garment":""}]') === '');

/* ---- markup cannot ride in on a type ----------------------------------- */
$out = back(json_encode([['qty'=>'1','location'=>'1','garment'=>'<script>alert(1)</script>Hats']]));
ok('tags are stripped from a type', strpos($out[0]['garment'], '<') === false, $out[0]['garment']);

/* ---- bounded ------------------------------------------------------------ */
$out = back(json_encode([['qty'=>str_repeat('9',200),'location'=>str_repeat('x',200),'garment'=>str_repeat('y',200)]]));
ok('qty is capped',      strlen($out[0]['qty']) <= 12,      strlen($out[0]['qty']));
ok('location is capped', strlen($out[0]['location']) <= 60, strlen($out[0]['location']));
ok('garment is capped',  strlen($out[0]['garment']) <= 60,  strlen($out[0]['garment']));
$many = array_fill(0, 500, ['qty'=>'1','location'=>'1','garment'=>'Shirts']);
ok('no more than 50 lines are kept', count(back(json_encode($many))) === 50, count(back(json_encode($many))));

/* ---- a single line still works ------------------------------------------ */
$out = back(json_encode([['qty'=>'12','location'=>'3','garment'=>'Hoodies']]));
ok('one line round-trips', count($out) === 1 && $out[0]['garment'] === 'Hoodies');

echo $fails ? "\n$fails FAILED\n" : "\nall passed\n";
exit($fails ? 1 : 0);
