/**
 * Reading a job card back: new cards keep each line's own type, old ones
 * still behave exactly as they did.
 *
 *     node tests/normalize-job.test.js
 *
 * btNormalizeJob() is lifted out of shortcode.php. No browser, no WordPress.
 */
const fs = require('fs');
const path = require('path');

const src = fs.readFileSync(path.join(__dirname, '../bt-portal/includes/shortcode.php'), 'utf8');
const m = src.match(/\nfunction btNormalizeJob\(j\) \{[\s\S]*?\n\}\n/);
if (!m) { console.error('could not lift btNormalizeJob out of shortcode.php'); process.exit(1); }
const btNormalizeJob = new Function('return (' + m[0].trim().replace(/^function /, 'function ') + ')')();

let fails = 0;
function ok(label, cond, extra) {
  console.log((cond ? '  PASS  ' : '  FAIL  ') + label + (extra !== undefined ? '   ' + JSON.stringify(extra) : ''));
  if (!cond) fails++;
}

/* ---- a card saved since the fix ---------------------------------------- */
let j = btNormalizeJob({
  id: 1, location: '20 @ 1 | 22 @ 1', garment_type: 'Shirts',
  line_items: JSON.stringify([
    { qty: '20', location: '1', garment: 'Shirts' },
    { qty: '22', location: '1', garment: 'Other'  }
  ])
});
ok('two lines read back', j.lineItems.length === 2, j.lineItems.length);
ok('line 1 is Shirts', j.lineItems[0].garment === 'Shirts');
ok('line 2 is Other  <-- the bug', j.lineItems[1].garment === 'Other', j.lineItems[1].garment);
ok('quantities intact', j.lineItems[0].qty === '20' && j.lineItems[1].qty === '22');

/* ---- a card written before the fix: unchanged behaviour ---------------- */
j = btNormalizeJob({ id: 2, location: '20 @ 1 | 22 @ 1', garment_type: 'Shirts' });
ok('old card still splits into two lines', j.lineItems.length === 2, j.lineItems.length);
ok('old card: both inherit the job type (as before)',
   j.lineItems[0].garment === 'Shirts' && j.lineItems[1].garment === 'Shirts');
ok('old card: quantities still parsed', j.lineItems[0].qty === '20' && j.lineItems[1].qty === '22');

/* ---- a single-line card ------------------------------------------------- */
j = btNormalizeJob({ id: 3, location: '1', qty: 12, garment_type: 'Hoodies' });
ok('single line, no packed separator', j.lineItems.length === 1);
ok('  ...keeps the job type', j.lineItems[0].garment === 'Hoodies');

/* ---- a line saved with no type falls back ------------------------------ */
j = btNormalizeJob({
  id: 4, location: '5 @ 2', garment_type: 'Hats',
  line_items: JSON.stringify([{ qty: '5', location: '2', garment: '' }])
});
ok('a blank line type falls back to the job type', j.lineItems[0].garment === 'Hats', j.lineItems[0].garment);

/* ---- rubbish in the column must not break the card --------------------- */
for (const bad of ['{not json', '"a string"', '[]', 'null']) {
  j = btNormalizeJob({ id: 5, location: '20 @ 1 | 22 @ 1', garment_type: 'Shirts', line_items: bad });
  ok('unreadable line_items (' + bad + ') falls back to the packed string',
     j.lineItems.length === 2 && j.lineItems[0].qty === '20', j.lineItems.length);
}

/* ---- the job-level fields are untouched -------------------------------- */
j = btNormalizeJob({ id: 6, location: '1', customer: 'WV Dance', dept: 'Digi',
                     status: 'Approved / Items Ordered', garment_type: 'Shirts' });
ok('customer, dept and status survive',
   j.customer === 'WV Dance' && j.dept === 'Digi' && j.status === 'Approved / Items Ordered');

console.log(fails ? `\n${fails} FAILED` : '\nall passed');
process.exit(fails ? 1 : 0);
