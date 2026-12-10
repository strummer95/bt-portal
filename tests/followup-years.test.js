/**
 * The Follow Up time frame filter: how far back a last order may sit.
 *
 *     node tests/followup-years.test.js
 *
 * The rules are lifted out of followup-page.php as text. No browser, no
 * WordPress, no database.
 *
 * The bug this exists for: btp_fu_next_anniversary() rolls a due date
 * forward to the next time that date comes round, for ever. An event last
 * ordered in 2021 and never repeated still produced a card every single
 * year, so the list filled up with people who stopped ordering years ago
 * and the ones who ordered last season were buried among them. Dillon:
 * "i dont want to see stuff from 2 years ago by default".
 */
const fs = require('fs');
const path = require('path');

const src = fs.readFileSync(path.join(__dirname, '../bt-portal/includes/followup-page.php'), 'utf8');

function lift(name) {
  const re = new RegExp('\\n  function ' + name + '\\([^)]*\\) \\{[\\s\\S]*?\\n  \\}\\n');
  const m = src.match(re);
  if (!m) { console.error('could not lift ' + name + '() out of followup-page.php'); process.exit(1); }
  return m[0].trim();
}

const scope = new Function(
  lift('btFuYearsSince') + '\n' + lift('btFuWithinYears') +
  '\nreturn { btFuYearsSince: btFuYearsSince, btFuWithinYears: btFuWithinYears };'
)();
const { btFuYearsSince, btFuWithinYears } = scope;

let fails = 0;
function ok(label, cond, extra) {
  console.log((cond ? '  PASS  ' : '  FAIL  ') + label + (extra !== undefined ? '   ' + JSON.stringify(extra) : ''));
  if (!cond) fails++;
}

/* An event as the card builder emits it: the last order that opened the
   window, and the anniversary it rolled forward to. */
const ev = (last, next) => ({ last_due: last, next_due: next });

/* ---- counting the years ------------------------------------------------ */
/* Ordered last December, due again this December: one year back, even
   though fewer than 365 days have passed. A day count would say zero. */
ok('354 days back still counts as 1 year', btFuYearsSince(ev('2025-12-20', '2026-12-20')) === 1,
   btFuYearsSince(ev('2025-12-20', '2026-12-20')));
ok('two years back', btFuYearsSince(ev('2024-12-20', '2026-12-20')) === 2);
ok('five years back', btFuYearsSince(ev('2021-11-02', '2026-11-02')) === 5);
ok('an anniversary that crossed New Year is still 1 year',
   btFuYearsSince(ev('2026-01-05', '2027-01-05')) === 1);
ok('junk dates do not throw', btFuYearsSince(ev('', '')) === 0);
ok('a missing event does not throw', btFuYearsSince(undefined) === 0);

/* ---- the default: 1 year ----------------------------------------------- */
const lastSeason = ev('2025-12-20', '2026-12-20');
const twoYears   = ev('2024-12-20', '2026-12-20');
const fiveYears  = ev('2021-12-20', '2026-12-20');

ok('default keeps last season', btFuWithinYears(lastSeason, 1) === true);
ok('default drops 2 years ago  <-- the bug', btFuWithinYears(twoYears, 1) === false);
ok('default drops 5 years ago', btFuWithinYears(fiveYears, 1) === false);

/* ---- widening is cumulative, not a single year ------------------------- */
ok('2 years keeps last season too', btFuWithinYears(lastSeason, 2) === true);
ok('2 years keeps the 2-year-old', btFuWithinYears(twoYears, 2) === true);
ok('2 years still drops the 5-year-old', btFuWithinYears(fiveYears, 2) === false);
ok('4 years still drops the 5-year-old', btFuWithinYears(fiveYears, 4) === false);

/* ---- "5+ years" means no limit ----------------------------------------- */
ok('5+ keeps the 5-year-old', btFuWithinYears(fiveYears, 99) === true);
ok('5+ keeps a 12-year-old', btFuWithinYears(ev('2014-12-20', '2026-12-20'), 99) === true);

/* ---- the markup and wiring the rules depend on ------------------------- */
ok('the select exists', /id="fuYears"/.test(src));
ok('it defaults to 1 year', /<option value="1" selected>1 year<\/option>/.test(src));
ok('5+ years carries 99, so no-limit needs no special case',
   /<option value="99">5\+ years<\/option>/.test(src));
ok('every option 1-4 is offered',
   [2, 3, 4].every(n => new RegExp('<option value="' + n + '">' + n + ' years</option>').test(src)));
ok('changing it re-renders', /getElementById\('fuYears'\)\.addEventListener\('change'/.test(src));

/* visibleEvents() is the single gate; if the row or the bulk button went
   back to reading underEvents() directly they could show what the time
   frame hides. */
ok('the row reads visibleEvents()', /function leadEvent\(c\) \{ return visibleEvents\(c\)/.test(src));
ok('matches() reads visibleEvents()', /function matches\(c\) \{\s*\n\s*if \(!visibleEvents\(c\)\.length\) return false;/.test(src));
ok('bulk acts on visibleEvents()', /shown\.forEach\(function \(c\) \{\s*\n\s*visibleEvents\(c\)\.forEach/.test(src));
ok('an emptied list says why', /function emptyText\(\)/.test(src) && /Widen "Last ordered within"/.test(src));

console.log(fails ? '\n' + fails + ' FAILED' : '\nall passed');
process.exit(fails ? 1 : 0);
