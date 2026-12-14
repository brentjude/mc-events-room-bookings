/* Booking calendar and pay step. Needs MCERB (localized) and MCERBSelection. */
(function () {
  'use strict';
  var T = (window.MCERB && MCERB.text) || {};

  function el(tag, attrs, kids) {
    var n = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      var v = attrs[k];
      if (v === false || v == null) return;
      if (k === 'text') n.textContent = v;
      else if (k === 'on') Object.keys(v).forEach(function (e) { n.addEventListener(e, v[e]); });
      else n.setAttribute(k, v === true ? '' : v);
    });
    (kids || []).forEach(function (c) { if (c) n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
    return n;
  }

  function api(path, opts) {
    opts = opts || {};
    opts.headers = Object.assign({ 'X-WP-Nonce': MCERB.nonce }, opts.headers || {});
    opts.credentials = 'same-origin';
    return fetch(MCERB.rest + path, opts).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (body) {
        if (!r.ok) { var e = new Error(body.message || T.error); e.data = body.data || {}; throw e; }
        return body;
      });
    });
  }

  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function ym(y, m) { return y + '-' + pad(m); }
  function money(cur, n) { return cur + Number(n).toLocaleString(undefined, { maximumFractionDigits: 2 }); }

  function Calendar(root) {
    this.root = root;
    this.rooms = JSON.parse(root.getAttribute('data-rooms') || '[]');
    this.room = parseInt(root.getAttribute('data-room'), 10);
    var start = root.getAttribute('data-date');
    var now = new Date();
    this.month = start ? start.slice(0, 7) : ym(now.getFullYear(), now.getMonth() + 1);
    this.firstMonth = ym(now.getFullYear(), now.getMonth() + 1);
    this.sel = [];
    root.innerHTML = '';
    this.top = el('div', { class: 'mcerb-top' });
    this.body = el('div', { class: 'mcerb-body', 'aria-live': 'polite' });
    root.appendChild(this.top);
    root.appendChild(this.body);
    this.renderRooms();
    if (start) this.openDay(start); else this.loadMonth();
  }

  Calendar.prototype.renderRooms = function () {
    var self = this;
    this.top.innerHTML = '';
    if (this.rooms.length < 2) return; // one Room: no picker
    var select = el('select', { id: 'mcerb-room-' + this.room, on: { change: function () {
      self.room = parseInt(this.value, 10); self.sel = []; self.loadMonth();
    } } }, this.rooms.map(function (r) {
      return el('option', { value: r.id, selected: r.id === self.room, text: r.name + (r.seats ? ' (' + r.seats + ')' : '') });
    }));
    this.top.appendChild(el('label', { class: 'mcerb-label', for: select.id, text: 'Room' }));
    this.top.appendChild(select);
  };

  Calendar.prototype.loadMonth = function () {
    var self = this;
    this.view = 'month';
    this.body.setAttribute('aria-busy', 'true');
    api('month?room=' + this.room + '&month=' + this.month).then(function (d) {
      self.body.removeAttribute('aria-busy');
      self.renderMonth(d);
    }).catch(function (e) { self.fail(e); });
  };

  Calendar.prototype.shift = function (delta) {
    var p = this.month.split('-'), d = new Date(+p[0], +p[1] - 1 + delta, 1);
    this.month = ym(d.getFullYear(), d.getMonth() + 1);
    this.loadMonth();
  };

  Calendar.prototype.renderMonth = function (d) {
    var self = this, p = this.month.split('-'), first = new Date(+p[0], +p[1] - 1, 1);
    var label = first.toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
    var grid = el('div', { class: 'mcerb-month', role: 'grid', 'aria-label': label });
    grid.appendChild(el('div', { class: 'mcerb-week mcerb-weekdays', role: 'row' }, (T.weekdays || []).map(function (w) {
      return el('span', { role: 'columnheader', text: w });
    })));
    var row = el('div', { class: 'mcerb-week', role: 'row' });
    for (var b = 0; b < first.getDay(); b++) row.appendChild(el('span', { class: 'mcerb-blank', role: 'gridcell' }));
    Object.keys(d.days).forEach(function (date) {
      var state = d.days[date], n = +date.slice(8);
      var dt = new Date(+p[0], +p[1] - 1, n);
      var full = dt.toLocaleDateString(undefined, { weekday: 'long', month: 'long', day: 'numeric' });
      var note = state === 'full' ? T.full : state === 'closed' ? T.closed : '';
      var ev = (d.events || []).indexOf(date) > -1;
      if (ev) note = (note ? note + ', ' : '') + T.has_event;
      row.appendChild(el('span', { role: 'gridcell' }, [el('button', {
        type: 'button', class: 'mcerb-day is-' + state + (date === d.today ? ' is-today' : '') + (ev ? ' has-event' : ''),
        disabled: state !== 'free', 'aria-label': full + (note ? ', ' + note : ''),
        on: { click: function () { self.openDay(date); } }
      }, [el('span', { text: String(n) }), ev ? el('span', { class: 'mcerb-dot', 'aria-hidden': 'true' }) : null])]));
      if (dt.getDay() === 6) { grid.appendChild(row); row = el('div', { class: 'mcerb-week', role: 'row' }); }
    });
    if (row.childNodes.length) grid.appendChild(row);

    this.body.innerHTML = '';
    this.body.appendChild(el('div', { class: 'mcerb-nav' }, [
      el('button', { type: 'button', class: 'mcerb-arrow', 'aria-label': T.prev, disabled: this.month <= this.firstMonth, on: { click: function () { self.shift(-1); } }, text: '‹' }),
      el('h3', { class: 'mcerb-month-label', text: label }),
      el('button', { type: 'button', class: 'mcerb-arrow', 'aria-label': T.next, on: { click: function () { self.shift(1); } }, text: '›' })
    ]));
    this.body.appendChild(el('p', { class: 'mcerb-help', text: T.pick_day }));
    this.body.appendChild(grid);
  };

  Calendar.prototype.openDay = function (date) {
    var self = this;
    this.view = 'day';
    this.date = date;
    this.month = date.slice(0, 7);
    this.sel = [];
    this.body.setAttribute('aria-busy', 'true');
    api('day?room=' + this.room + '&date=' + date).then(function (d) {
      self.body.removeAttribute('aria-busy');
      self.day = d;
      self.renderDay();
    }).catch(function (e) { self.fail(e); });
  };

  Calendar.prototype.renderDay = function () {
    var self = this, d = this.day;
    var free = function (i) { return d.hours[i] && d.hours[i].state === 'free'; };
    this.body.innerHTML = '';
    this.body.appendChild(el('div', { class: 'mcerb-nav' }, [
      el('button', { type: 'button', class: 'mcerb-back', on: { click: function () { self.loadMonth(); } }, text: '‹ ' + T.back }),
    ]));
    this.body.appendChild(el('h3', { class: 'mcerb-day-label', text: d.label }));
    if (!d.hours.length || !d.hours.some(function (h) { return h.state === 'free'; })) {
      this.body.appendChild(el('p', { class: 'mcerb-note', text: T.no_hours }));
      return;
    }
    this.body.appendChild(el('p', { class: 'mcerb-help', text: T.pick + (d.min_hours > 1 ? ' ' + T.min.replace('%d', d.min_hours) + '.' : '') }));
    var grid = el('div', { class: 'mcerb-hours', role: 'group', 'aria-label': d.label });
    d.hours.forEach(function (h, i) {
      var on = self.sel.indexOf(i) !== -1;
      grid.appendChild(el('button', {
        type: 'button', class: 'mcerb-hour is-' + h.state + (on ? ' is-on' : ''), disabled: h.state !== 'free',
        'aria-pressed': h.state === 'free' ? String(on) : false,
        'aria-label': h.label + ' to ' + h.end_label + (h.reason ? ', ' + h.reason : ''),
        on: { click: function () {
          self.sel = MCERBSelection.toggle(self.sel, i, free);
          self.renderDay();
          var again = self.body.querySelectorAll('.mcerb-hour')[i];
          if (again) again.focus();
        } }
      }, [el('span', { class: 'mcerb-hour-time', text: h.label }), h.reason ? el('span', { class: 'mcerb-hour-why', text: h.reason }) : null]));
    });
    this.body.appendChild(grid);
    if (this.sel.length) this.body.appendChild(this.renderDetails());
  };

  Calendar.prototype.renderDetails = function () {
    var self = this, d = this.day, hrs = this.sel.length;
    var first = d.hours[this.sel[0]], last = d.hours[this.sel[hrs - 1]];
    var short = hrs < d.min_hours;
    var field = function (name, label, type, auto) {
      var id = 'mcerb-' + name + '-' + self.room;
      return el('div', { class: 'mcerb-field' }, [
        el('label', { for: id, text: label }),
        el('input', { id: id, name: name, type: type, autocomplete: auto, required: true, 'aria-describedby': id + '-err' }),
        el('p', { class: 'mcerb-error', id: id + '-err' })
      ]);
    };
    var btn = el('button', { type: 'submit', class: 'mcerb-btn', disabled: short, text: T.continue });
    var formErr = el('p', { class: 'mcerb-error', role: 'alert' });
    var form = el('form', { class: 'mcerb-details', novalidate: true, on: { submit: function (e) {
      e.preventDefault();
      form.querySelectorAll('.mcerb-error').forEach(function (p) { p.textContent = ''; });
      btn.disabled = true; btn.textContent = T.sending;
      var data = { room: self.room, date: d.date, starts: self.sel.map(function (i) { return d.hours[i].start; }) };
      ['name', 'phone', 'email'].forEach(function (k) { data[k] = form.elements[k].value; });
      api('bookings', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) })
        .then(function (r) { window.location.href = r.pay_url; })
        .catch(function (err) {
          btn.disabled = false; btn.textContent = T.continue;
          var fields = (err.data && err.data.fields) || {};
          Object.keys(fields).forEach(function (k) {
            var p = document.getElementById('mcerb-' + k + '-' + self.room + '-err');
            if (p) p.textContent = fields[k];
          });
          if (!Object.keys(fields).length) {
            formErr.textContent = err.message;
            if (err.data && err.data.status === 409) self.openDay(d.date);
          }
        });
    } } }, [
      el('div', { class: 'mcerb-summary-line' }, [
        el('strong', { text: first.label + ' to ' + last.end_label }),
        el('span', { text: hrs + ' ' + (hrs === 1 ? T.hour : T.hours) + ' · ' + T.total + ' ' + money(d.currency, d.price * hrs) })
      ]),
      field('name', 'Name', 'text', 'name'),
      field('phone', 'Mobile number', 'tel', 'tel'),
      field('email', 'Email', 'email', 'email'),
      formErr, btn
    ]);
    return form;
  };

  Calendar.prototype.fail = function (e) {
    this.body.removeAttribute('aria-busy');
    this.body.innerHTML = '';
    this.body.appendChild(el('p', { class: 'mcerb-error', role: 'alert', text: (e && e.message) || T.error }));
  };

  function initPay(root) {
    root.querySelectorAll('.mcerb-copy').forEach(function (b) {
      b.addEventListener('click', function () {
        var done = function () { var t = b.textContent; b.textContent = T.copied; setTimeout(function () { b.textContent = t; }, 1500); };
        if (navigator.clipboard) navigator.clipboard.writeText(b.getAttribute('data-copy')).then(done);
      });
    });
    var form = root.querySelector('.mcerb-upload'), merr = root.querySelector('.mcerb-method-error');
    root.querySelectorAll('input[name=mcerb_method]').forEach(function (r) {
      r.addEventListener('change', function () {
        root.querySelectorAll('.mcerb-method').forEach(function (p) { p.hidden = p.getAttribute('data-method') !== r.value; });
        if (form) form.setAttribute('data-method', r.value);
        merr.textContent = '';
        api('pay/' + root.getAttribute('data-token') + '/method', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ method: r.value }) })
          .catch(function (x) { merr.textContent = x.message; });
      });
    });
    if (!form) return;
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var input = form.querySelector('input[type=file]'), err = form.querySelector('.mcerb-error'), btn = form.querySelector('button');
      err.textContent = '';
      if (!form.getAttribute('data-method')) { merr.textContent = T.pick_method; root.querySelector('input[name=mcerb_method]').focus(); return; }
      if (!input.files.length) { err.textContent = 'Add the receipt so we can match your payment.'; input.focus(); return; }
      var fd = new FormData(); fd.append('receipt', input.files[0]);
      var label = btn.textContent; btn.disabled = true; btn.textContent = T.uploading;
      api('pay/' + root.getAttribute('data-token') + '/receipt', { method: 'POST', body: fd })
        .then(function () { window.location.reload(); })
        .catch(function (x) { btn.disabled = false; btn.textContent = label; err.textContent = x.message; });
    });
  }

  function initTickets(root) {
    var form = root.querySelector('.mcerb-tk-form');
    if (!form) return;
    var cur = root.getAttribute('data-currency'), max = +root.getAttribute('data-max');
    var inputs = [].slice.call(form.querySelectorAll('input[data-ticket]'));
    var btn = form.querySelector('button[type=submit]');
    var total = function () { return inputs.reduce(function (a, i) { return a + (+i.value || 0); }, 0); };
    var update = function () {
      var n = total(), sum = inputs.reduce(function (a, i) { return a + (+i.value || 0) * +i.getAttribute('data-price'); }, 0);
      form.querySelector('.mcerb-tk-count').textContent = n ? n + ' ' + (n === 1 ? T.person : T.persons) : '';
      form.querySelector('.mcerb-tk-total').textContent = n ? (sum > 0 ? money(cur, sum) : T.free) : '';
      inputs.forEach(function (i) {
        var row = i.parentNode, v = +i.value || 0;
        row.querySelector('[data-step="-1"]').disabled = i.disabled || v <= 0;
        row.querySelector('[data-step="1"]').disabled = i.disabled || v >= +i.max || n >= max;
      });
      btn.disabled = !n;
    };
    inputs.forEach(function (i) {
      i.addEventListener('input', function () {
        var others = total() - (+i.value || 0);
        i.value = Math.max(0, Math.min(+i.max, max - others, parseInt(i.value, 10) || 0)); update();
      });
      i.parentNode.querySelectorAll('.mcerb-step').forEach(function (b) {
        b.addEventListener('click', function () { i.value = (+i.value || 0) + +b.getAttribute('data-step'); update(); });
      });
    });
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var all = form.querySelector('.mcerb-tk-error');
      form.querySelectorAll('.mcerb-error').forEach(function (p) { p.textContent = ''; });
      var data = { event: +root.getAttribute('data-event'), date: +root.getAttribute('data-date'), tickets: {} };
      inputs.forEach(function (i) { if (+i.value > 0) data.tickets[i.getAttribute('data-ticket')] = +i.value; });
      ['name', 'phone', 'email'].forEach(function (k) { data[k] = form.elements[k].value; });
      var label = btn.textContent; btn.disabled = true; btn.textContent = T.sending;
      api('purchases', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) })
        .then(function (r) { window.location.href = r.pay_url; })
        .catch(function (err) {
          btn.disabled = false; btn.textContent = label;
          var fields = (err.data && err.data.fields) || {}, first = null;
          Object.keys(fields).forEach(function (k) {
            var p = form.querySelector('#mcerb-tk-f-' + k + '-err');
            if (p) { p.textContent = fields[k]; first = first || form.elements[k]; }
          });
          if (first) first.focus(); else all.textContent = err.message;
        });
    });
    update();
  }

  // Next events carousel: native scroll-snap track (swipe works on its own); arrows and dots scroll it
  function initNext(root) {
    var track = root.querySelector('.mcerb-next-track'), dots = root.querySelectorAll('.mcerb-next-dot');
    if (!dots.length) return;
    var smooth = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';
    function at() { return Math.round(track.scrollLeft / track.clientWidth); }
    var cur = 0;
    function mark(i) { cur = i; dots.forEach(function (d, k) { if (k === i) d.setAttribute('aria-current', 'true'); else d.removeAttribute('aria-current'); }); }
    function go(i) { i = (i + dots.length) % dots.length; mark(i); track.scrollTo({ left: i * track.clientWidth, behavior: smooth }); }
    root.querySelector('.mcerb-next-prev').addEventListener('click', function () { go(cur - 1); });
    root.querySelector('.mcerb-next-next').addEventListener('click', function () { go(cur + 1); });
    dots.forEach(function (d, i) { d.addEventListener('click', function () { go(i); }); });
    var settle;
    track.addEventListener('scroll', function () { clearTimeout(settle); settle = setTimeout(function () { mark(at()); }, 150); }, { passive: true }); // swipes
  }

  function init(scope) {
    (scope || document).querySelectorAll('.mcerb-tickets').forEach(function (n) {
      if (n.getAttribute('data-ready')) return;
      n.setAttribute('data-ready', '1');
      initTickets(n);
    });
    (scope || document).querySelectorAll('.mcerb-booking').forEach(function (n) {
      if (n.getAttribute('data-ready')) return;
      n.setAttribute('data-ready', '1');
      new Calendar(n);
    });
    (scope || document).querySelectorAll('.mcerb-next').forEach(function (n) {
      if (n.getAttribute('data-ready')) return;
      n.setAttribute('data-ready', '1');
      initNext(n);
    });
    (scope || document).querySelectorAll('.mcerb-pay').forEach(function (n) {
      if (n.getAttribute('data-ready')) return;
      n.setAttribute('data-ready', '1');
      initPay(n);
    });
  }

  // My bookings: the Show / Hide button beside a password
  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('.mcerb-eye') : null;
    if (!b) return;
    var input = document.getElementById(b.getAttribute('aria-controls'));
    var show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    b.setAttribute('aria-pressed', show ? 'true' : 'false');
    b.textContent = show ? MCERB.text.hide : MCERB.text.show;
  });

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { init(); });
  else init();
  // Elementor editor preview renders widgets after load
  window.addEventListener('elementor/frontend/init', function () {
    if (window.elementorFrontend && elementorFrontend.hooks) {
      ['mcerb-booking-calendar', 'mcerb-event-tickets', 'mcerb-next-event'].forEach(function (w) {
        elementorFrontend.hooks.addAction('frontend/element_ready/' + w + '.default', function ($el) { init($el[0]); });
      });
    }
  });
})();
