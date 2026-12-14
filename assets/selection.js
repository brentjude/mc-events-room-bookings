/**
 * The hour-tap rule. `sel` is a sorted run of Hour indexes with no gaps.
 * Tap a free Hour next to the run: it joins. Tap an end Hour: it leaves.
 * Tap a middle Hour: it and everything after it leave. Tap a free Hour not next to the run: a new run starts there.
 */
(function (root) {
  function toggle(sel, i, isFree) {
    if (!isFree(i)) return sel.slice();
    if (!sel.length) return [i];
    var first = sel[0], last = sel[sel.length - 1];
    if (sel.indexOf(i) !== -1) {
      if (i === first) return sel.slice(1);
      if (i === last) return sel.slice(0, -1);
      return sel.filter(function (x) { return x < i; });
    }
    if (i === last + 1) return sel.concat([i]);
    if (i === first - 1) return [i].concat(sel);
    return [i];
  }
  if (typeof module === 'object' && module.exports) module.exports = { toggle: toggle };
  else root.MCERBSelection = { toggle: toggle };
})(this);
