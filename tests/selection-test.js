// Run: node tests/selection-test.js
const assert = require('assert');
const { toggle } = require('../assets/selection.js');

const taken = new Set([2, 3]);            // 11 AM and 12 PM taken in a 9 AM day
const free = (i) => !taken.has(i);
const run = (taps) => taps.reduce((sel, i) => toggle(sel, i, free), []);
const cases = [
  [[4], [4], 'first tap starts a run'],
  [[4, 5], [4, 5], 'next Hour joins'],
  [[5, 4], [4, 5], 'Hour before joins'],
  [[4, 5, 5], [4], 'tapping the last Hour again removes it'],
  [[4, 5, 6, 4], [5, 6], 'tapping the first Hour again removes it'],
  [[4, 5, 6, 7, 5], [4], 'tapping a middle Hour removes it and the rest'],
  [[0, 4], [4], 'an Hour not next to the run starts a new run'],
  [[0, 1, 2], [0, 1], 'a taken Hour does nothing'],
  [[4, 4], [], 'tapping the only Hour clears it'],
];
for (const [taps, want, what] of cases) {
  assert.deepStrictEqual(run(taps), want, what);
  console.log('ok   ' + what);
}
console.log('\nall passed');
