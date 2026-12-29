/*
 * The shipping tools (/tools/* and the homepage estimate band).
 *
 * The visitor's list is kept in localStorage so it follows them between tools, and can be
 * passed on in a link (after the #, so it never reaches the server logs). Nothing is priced
 * here: every figure shown comes from POST /tools/estimate.
 */
(function () {
   'use strict';

   var STORE = 'ksr-planner';
   var MAX_KINDS = 60;
   var COLORS = { boxes: '#e4252c', food: '#e0962e', electronics: '#3b7dd8', appliances: '#2c9c8a', furniture: '#8a5fc2', vehicles: '#5b6b7f', other: '#c2608f' };

   // Everyday words people search with, for item names that use another word.
   var ALSO = {
      refrigerator: 'fridge', sofa: 'couch settee', loveseat: 'couch sofa', armchair: 'couch sofa recliner', 'car / sedan': 'vehicle', suv: 'car jeep vehicle',
      pickup: 'car truck vehicle', minivan: 'car vehicle', tote: 'bin storage container', barrel: 'drum', tv: 'television', tyre: 'tire wheel', suitcase: 'luggage',
      stove: 'oven cooker', washing: 'washer', bicycle: 'bike', carpet: 'rug', dresser: 'wardrobe drawers cupboard', nightstand: 'bedside', generator: 'plant tools'
   };

   function searchText(type) {
      var name = type.name.toLowerCase();
      return name + ' ' + type.group + ' ' + Object.keys(ALSO).filter(function (word) { return name.indexOf(word) !== -1; }).map(function (word) { return ALSO[word]; }).join(' ');
   }

   function el(tag, attrs, children) {
      var node = document.createElement(tag);
      Object.keys(attrs || {}).forEach(function (key) {
         if (key === 'text') { node.textContent = attrs[key]; }
         else if (attrs[key] !== null && attrs[key] !== undefined) { node.setAttribute(key, attrs[key]); }
      });
      (children || []).forEach(function (child) { if (child) { node.appendChild(child); } });
      return node;
   }

   function icon(name) { return el('i', { 'class': 'fa-solid ' + name, 'aria-hidden': 'true' }); }

   function money(amount) {
      var whole = Math.round(amount * 100) % 100 === 0;
      return '$' + Number(amount).toLocaleString('en-US', { minimumFractionDigits: whole ? 0 : 2, maximumFractionDigits: 2 });
   }

   function number(amount, digits) {
      return Number(amount).toLocaleString('en-US', { maximumFractionDigits: digits === undefined ? 0 : digits });
   }

   function clamp(value, min, max) { return Math.min(Math.max(value, min), max); }

   /* ---------- The saved list ---------- */

   function cleanItem(raw) {
      if (!raw || typeof raw !== 'object') { return null; }
      var item = { qty: clamp(parseInt(raw.qty, 10) || 1, 1, 999) };
      if (raw.value !== undefined && raw.value !== null && raw.value !== '' && isFinite(raw.value)) { item.value = clamp(Number(raw.value), 0, 1000000); }
      if (typeof raw.type === 'string' && raw.type) {
         item.type = raw.type.slice(0, 60);
         return item;
      }
      item.name = String(raw.name || 'Custom item').slice(0, 80);
      item.length = Number(raw.length); item.width = Number(raw.width); item.height = Number(raw.height);
      item.weight = clamp(Number(raw.weight) || 0, 0, 60000);
      return [item.length, item.width, item.height].every(function (side) { return side >= 1 && side <= 600; }) ? item : null;
   }

   function cleanState(raw) {
      raw = raw && typeof raw === 'object' ? raw : {};
      return {
         items: (Array.isArray(raw.items) ? raw.items : []).map(cleanItem).filter(Boolean).slice(0, MAX_KINDS),
         treatment: raw.treatment === 'commercial' ? 'commercial' : 'personal',
         container: typeof raw.container === 'string' ? raw.container : null
      };
   }

   function load() {
      try { return cleanState(JSON.parse(localStorage.getItem(STORE))); } catch (e) { return cleanState(null); }
   }

   function save(state) {
      try { localStorage.setItem(STORE, JSON.stringify(state)); } catch (e) { /* private browsing: the list lasts for this page */ }
   }

   function encode(state) {
      var bytes = new TextEncoder().encode(JSON.stringify({ items: state.items, treatment: state.treatment }));
      return btoa(String.fromCharCode.apply(null, bytes)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
   }

   function decode(text) {
      try {
         var binary = atob(text.replace(/-/g, '+').replace(/_/g, '/'));
         return cleanState(JSON.parse(new TextDecoder().decode(Uint8Array.from(binary, function (c) { return c.charCodeAt(0); }))));
      } catch (e) { return null; }
   }

   /* ---------- Container drawing: a side view, tallest and heaviest pieces first ---------- */

   function drawContainer(holder, container, lines) {
      var inside = container.inside, length = inside[0], width = inside[1], height = inside[2];
      var NS = 'http://www.w3.org/2000/svg';
      var pad = 10, wheel = 22;
      var svg = document.createElementNS(NS, 'svg');
      svg.setAttribute('viewBox', '0 0 ' + (length + pad * 2) + ' ' + (height + pad * 2 + wheel));
      svg.setAttribute('preserveAspectRatio', 'xMidYMid meet');

      function rect(x, y, w, h, cls, fill) {
         var node = document.createElementNS(NS, 'rect');
         node.setAttribute('x', x); node.setAttribute('y', y);
         node.setAttribute('width', Math.max(w, 0.5)); node.setAttribute('height', Math.max(h, 0.5));
         if (cls) { node.setAttribute('class', cls); }
         if (fill) { node.setAttribute('fill', fill); }
         svg.appendChild(node);
         return node;
      }

      // A plain car outline, stretched to the vehicle's own length and height.
      function vehicle(x, y, w, h) {
         var node = document.createElementNS(NS, 'g'), wheelSize = h * 0.2;
         node.setAttribute('class', 'sp-box__piece');
         node.setAttribute('fill', COLORS.vehicles);
         var body = document.createElementNS(NS, 'path');
         body.setAttribute('d', 'M0 .82 V.5 Q0 .44 .05 .42 L.2 .38 L.33 .06 Q.35 0 .4 0 H.7 Q.75 0 .78 .05 L.9 .38 L.97 .42 Q1 .44 1 .5 V.82 Z');
         body.setAttribute('transform', 'translate(' + x + ' ' + y + ') scale(' + w + ' ' + h + ')');
         body.setAttribute('vector-effect', 'non-scaling-stroke');
         node.appendChild(body);
         [0.19, 0.81].forEach(function (at) {
            var wheelNode = document.createElementNS(NS, 'circle');
            wheelNode.setAttribute('cx', x + w * at); wheelNode.setAttribute('cy', y + h - wheelSize); wheelNode.setAttribute('r', wheelSize);
            wheelNode.setAttribute('fill', '#052240');
            node.appendChild(wheelNode);
         });
         svg.appendChild(node);
         return node;
      }

      rect(0, 0, length + pad * 2, height + pad * 2, 'sp-box__shell');
      rect(pad, pad, length, height, 'sp-box__inside');
      for (var rib = pad + 12; rib < length + pad; rib += 12) { rect(rib, pad, 1, height, 'sp-box__rib'); }
      [0, length + pad * 2 - 16].forEach(function (x) { rect(x, height + pad * 2, 16, 8, 'sp-box__foot'); });

      var pieces = [];
      lines.forEach(function (line) {
         var size = line.size.slice();
         if (!line.is_vehicle && line.stackable && size[2] > height) { size = [size[2], size[1], size[0]]; }
         var across = line.is_vehicle ? 1 : Math.max(1, Math.floor(width / size[1]));
         var count = Math.min(Math.ceil(line.qty / across), 400);
         for (var i = 0; i < count; i++) {
            pieces.push({ w: size[0] + (line.is_vehicle ? 10 : 0), h: size[2], stackable: line.stackable, line: line });
         }
      });
      pieces.sort(function (a, b) { return (a.stackable - b.stackable) || (b.w * b.h - a.w * a.h); });

      // Columns stand on the floor; each is a pile of rows, and small pieces share a row.
      var columns = [], used = 0, drawn = 0, hidden = 0;
      pieces.slice(0, 700).forEach(function (piece) {
         var spot = null;
         for (var c = 0; c < columns.length && !spot; c++) {
            var column = columns[c], row = column.rows[column.rows.length - 1];
            if (column.closed || piece.w > column.w) { continue; }
            if (row.x + piece.w <= column.w && piece.h <= row.h) {
               spot = { x: column.x + row.x, y: row.y };
               row.x += piece.w;
            } else if (row.y + row.h + piece.h <= height) {
               column.rows.push({ y: row.y + row.h, h: piece.h, x: piece.w });
               spot = { x: column.x, y: row.y + row.h };
            }
         }
         if (!spot && used + piece.w <= length) {
            columns.push({ x: used, w: piece.w, closed: !piece.stackable, rows: [{ y: 0, h: piece.h, x: piece.w }] });
            spot = { x: used, y: 0 };
            used += piece.w;
         }
         if (!spot) { hidden++; return; }
         var gap = piece.line.is_vehicle ? 10 : 0;
         var node = piece.line.is_vehicle ? vehicle(pad + spot.x, pad + height - piece.h, piece.w - gap, piece.h) : rect(pad + spot.x + 0.6, pad + height - spot.y - piece.h + 0.6, piece.w - gap - 1.2, piece.h - 1.2, 'sp-box__piece', COLORS[piece.line.group] || COLORS.other);
         node.setAttribute('rx', 1.5);
         node.style.animationDelay = Math.min(drawn * 8, 500) + 'ms';
         node.appendChild(document.createElementNS(NS, 'title')).textContent = piece.line.name;
         drawn++;
      });

      holder.replaceChildren(svg);
      holder.setAttribute('aria-label', 'Side view of a ' + container.name + ', ' + number(container.fill) + '% full' + (hidden ? ', with some items left over' : ''));
   }

   /* ---------- Planner ---------- */

   function planner(root) {
      var catalogue = JSON.parse(document.getElementById('sp-catalogue').textContent);
      var bySlug = {};
      catalogue.forEach(function (type) { bySlug[type.slug] = type; });

      var mini = root.dataset.planner === 'mini';
      var find = function (name) { return root.querySelector('[data-' + name + ']'); };
      var findAll = function (name) { return Array.prototype.slice.call(root.querySelectorAll('[data-' + name + ']')); };
      var token = document.querySelector('meta[name="csrf-token"]').content;

      var shared = !mini && location.hash.indexOf('#plan=') === 0 ? decode(location.hash.slice(6)) : null;
      var state = shared && shared.items.length ? shared : load();
      if (shared) { history.replaceState(null, '', location.pathname + location.search); }
      if (!mini) { state.items = state.items.filter(function (item) { return !item.type || bySlug[item.type]; }); }

      var group = 'popular', result = null, timer = null, request = 0;

      function itemFor(slug) { return state.items.filter(function (item) { return item.type === slug; })[0]; }

      function setQty(slug, qty) {
         var item = itemFor(slug);
         if (qty <= 0) {
            state.items = state.items.filter(function (other) { return other !== item; });
         } else if (item) {
            // A typed value covers the whole line, so it grows and shrinks with the quantity.
            if (item.value !== undefined) { item.value = Math.round(item.value / item.qty * qty * 100) / 100; }
            item.qty = Math.min(qty, 999);
         } else if (state.items.length < MAX_KINDS) {
            state.items.push({ type: slug, qty: qty });
         }
         changed();
      }

      /* Picker */

      function card(type) {
         var qty = (itemFor(type.slug) || {}).qty || 0;
         var minus = el('button', { type: 'button', 'aria-label': 'Remove one ' + type.name }, [icon('fa-minus')]);
         var plus = el('button', { type: 'button', 'aria-label': 'Add one ' + type.name }, [icon('fa-plus')]);
         var count = el('output', { text: qty });
         var node = el('div', { 'class': 'sp-item' + (qty ? ' is-picked' : ''), 'data-slug': type.slug }, [
            el('span', { 'class': 'sp-item__icon', style: '--c:' + (COLORS[type.group] || COLORS.other) }, [icon(type.icon)]),
            el('span', { 'class': 'sp-item__text' }, [
               el('strong', { text: type.name }),
               el('small', { text: type.price ? money(type.price) + ' each' : 'Priced on request' })
            ]),
            el('span', { 'class': 'sp-step' }, [minus, count, plus])
         ]);
         minus.disabled = !qty;
         minus.addEventListener('click', function () { setQty(type.slug, ((itemFor(type.slug) || {}).qty || 0) - 1); });
         plus.addEventListener('click', function () { setQty(type.slug, ((itemFor(type.slug) || {}).qty || 0) + 1); });
         return node;
      }

      function drawPicker() {
         var words = find('search') ? find('search').value.trim().toLowerCase().split(/\s+/).filter(Boolean) : [];
         var shown = catalogue.filter(function (type) {
            if (words.length) {
               var haystack = searchText(type);
               return words.every(function (word) { return haystack.indexOf(word) !== -1; });
            }
            return mini || (group === 'popular' ? type.featured : type.group === group);
         });
         if (words.length) {
            var whole = new RegExp('(^|[^a-z])' + words[0].replace(/[^a-z0-9]/g, '') + '([^a-z]|$)');
            shown.sort(function (a, b) { return whole.test(b.name.toLowerCase()) - whole.test(a.name.toLowerCase()); });
         }
         find('items').replaceChildren.apply(find('items'), shown.map(card));
         if (find('no-match')) { find('no-match').hidden = shown.length > 0; }
      }

      // Only counts change after a click, so the buttons stay put and keep keyboard focus.
      function syncPicker() {
         find('items').querySelectorAll('.sp-item').forEach(function (node) {
            var qty = (itemFor(node.dataset.slug) || {}).qty || 0;
            node.classList.toggle('is-picked', qty > 0);
            node.querySelector('output').textContent = qty;
            node.querySelector('button').disabled = !qty;
         });
      }

      /* The visitor's list */

      function numberInput(value, label, attrs, onChange) {
         var input = el('input', Object.assign({ type: 'number', 'aria-label': label, value: value }, attrs));
         input.addEventListener('change', function () { onChange(input); });
         return input;
      }

      function drawList() {
         var list = find('list');
         if (!list) { return; }
         list.replaceChildren.apply(list, state.items.map(function (item, index) {
            var type = item.type ? bySlug[item.type] : null;
            var name = type ? type.name : item.name;
            var size = type ? type.size : [item.length, item.width, item.height];
            var qty = numberInput(item.qty, 'How many: ' + name, { min: 1, max: 999, step: 1, inputmode: 'numeric' }, function (input) {
               var next = clamp(parseInt(input.value, 10) || 1, 1, 999);
               if (item.value !== undefined) { item.value = Math.round(item.value / item.qty * next * 100) / 100; }
               item.qty = next;
               changed();
            });
            var typical = type ? (type.value || 0) * item.qty : 0;
            var value = numberInput(item.value !== undefined ? item.value : typical, 'Goods value in dollars: ' + name, { min: 0, max: 1000000, step: 'any', inputmode: 'decimal' }, function (input) {
               if (input.value === '') { delete item.value; } else { item.value = clamp(Number(input.value) || 0, 0, 1000000); }
               changed();
            });
            var remove = el('button', { type: 'button', 'class': 'sp-row__remove', 'aria-label': 'Remove ' + name }, [icon('fa-xmark')]);
            remove.addEventListener('click', function () { state.items.splice(index, 1); changed(); });
            return el('li', { 'class': 'sp-row' }, [
               el('span', { 'class': 'sp-row__name' }, [el('strong', { text: name }), el('small', { text: size.map(function (s) { return number(s, 1); }).join(' × ') + ' in' })]),
               el('label', { 'class': 'sp-row__qty' }, [el('span', { text: 'Qty' }), qty]),
               el('label', { 'class': 'sp-row__value' }, [el('span', { text: 'Goods value ($)' }), value]),
               el('span', { 'class': 'sp-row__price' }, [el('span', { text: 'Shipping' }), el('b', { 'data-line-price': index, text: '…' })]),
               remove
            ]);
         }));
         find('list-empty').hidden = state.items.length > 0;
         find('list-note').hidden = state.items.length === 0;
      }

      /* Results */

      function text(name, value) { findAll(name).forEach(function (node) { node.textContent = value; }); }
      function toggle(name, show, value) {
         findAll(name).forEach(function (node) { node.hidden = !show; if (show && value !== undefined) { node.textContent = value; } });
      }

      function drawResult() {
         var totals = result ? result.totals : { estimate: 0, shipping: 0, tax_billed: 0, tax: 0, unpriced: 0, vehicle_tax: 0, cubic_feet: 0, cubic_metres: 0, weight_lb: 0, weight_kg: 0 };
         text('total', money(totals.estimate) + (totals.unpriced ? '+' : ''));
         text('shipping', money(totals.shipping));
         text('tax-billed', money(totals.tax_billed));
         toggle('unpriced', totals.unpriced > 0, totals.unpriced + (totals.unpriced === 1 ? ' item needs' : ' items need') + ' a price from us, so the total will be higher.');
         toggle('tax-starts', !!(result && result.tax.starts), result && result.tax.starts ? 'Import tax applies to shipments booked from ' + result.tax.starts + '.' : '');
         if (mini) {
            var others = state.items.filter(function (item) { return !item.type || !bySlug[item.type]; }).length;
            toggle('others', others > 0, 'Includes ' + others + ' other kind' + (others === 1 ? '' : 's') + ' of item from your saved list.');
            return;
         }

         text('volume', number(totals.cubic_feet, 1) + ' cu ft (' + number(totals.cubic_metres, 2) + ' m³)');
         text('weight', number(totals.weight_lb) + ' lb (' + number(totals.weight_kg) + ' kg)');

         var priced = {};
         (result ? result.lines : []).forEach(function (line) { priced[line.index] = line; });
         root.querySelectorAll('[data-line-price]').forEach(function (node) {
            var line = priced[node.dataset.linePrice];
            node.textContent = line ? (line.price === null ? 'On request' : money(line.price)) : '…';
         });

         drawTax(totals);
         drawSpace();
      }

      function drawTax(totals) {
         var tax = result ? result.tax : { treatment: state.treatment, parts: { duty: 0, levies: 0, nhil_getfund: 0, vat: 0 }, personal: 0, commercial: 0 };
         var rows = tax.treatment === 'commercial'
            ? [['Duty', tax.parts.duty], ['Import levies', tax.parts.levies], ['NHIL and GETFund', tax.parts.nhil_getfund], ['VAT', tax.parts.vat], ['Total', totals.tax]]
            : [['Personal effects rate', tax.parts.duty], ['Total', totals.tax]];
         find('tax-parts').replaceChildren.apply(find('tax-parts'), rows.map(function (row) {
            return el('div', { 'class': row[0] === 'Total' ? 'is-total' : null }, [el('dt', { text: row[0] }), el('dd', { text: money(row[1]) })]);
         }));
         findAll('treatment').forEach(function (button) { button.setAttribute('aria-pressed', String(button.dataset.treatment === state.treatment)); });
         text('tax-compare', !result || !totals.tax ? 'Based on what your goods are worth.' : (tax.treatment === 'commercial'
            ? 'The same goods for personal use: ' + money(tax.personal) + '.'
            : 'The same goods for sale: ' + money(tax.commercial) + '.'));
         toggle('vehicle-tax', totals.vehicle_tax > 0, 'Vehicle duty is separate: about ' + money(totals.vehicle_tax) + ', set by customs and paid on clearance.');
      }

      function drawSpace() {
         var lines = result ? result.lines : [];
         var keys = findAll('container').map(function (button) { return button.dataset.container; });
         var advised = result && result.advice.container;
         var key = keys.indexOf(state.container) !== -1 ? state.container : (advised || keys[0]);
         findAll('container').forEach(function (button) { button.setAttribute('aria-pressed', String(button.dataset.container === key)); });
         if (!result) {
            find('drawing').classList.add('is-empty');
            find('drawing').replaceChildren(el('p', { text: 'Add items above to see them loaded here.' }));
            text('fill', '0'); text('limit', '');
            text('advice-title', 'Add items to see how much space they take.'); text('advice-text', '');
            findAll('meter').forEach(function (node) { node.querySelector('b').style.width = 0; node.querySelector('em').textContent = '0%'; });
            find('legend').replaceChildren();
            toggle('blocked', false); toggle('room', false);
            return;
         }

         var container = result.containers[key];
         find('drawing').classList.remove('is-empty');
         drawContainer(find('drawing'), container, lines);
         text('fill', number(container.fill, container.fill < 10 ? 1 : 0));
         text('advice-title', result.advice.title + '.'); text('advice-text', result.advice.text);
         findAll('meter').forEach(function (node) {
            var percent = container.percents[node.dataset.meter];
            node.querySelector('b').style.width = Math.min(percent, 100) + '%';
            node.querySelector('em').textContent = number(percent, percent < 10 ? 1 : 0) + '%';
            node.classList.toggle('is-over', percent > 100);
            node.classList.toggle('is-limit', node.dataset.meter === container.limited_by);
         });
         text('limit', container.fill > 100
            ? 'Too much for one: you would need about ' + container.needed + '.'
            : { space: 'Space runs out first.', weight: 'Weight runs out first.', floor: 'Floor area runs out first: some items cannot be stacked.' }[container.limited_by]);
         toggle('blocked', container.does_not_fit.length > 0, 'Will not fit through the door of this container: ' + container.does_not_fit.join(', ') + '.');

         var names = {};
         lines.forEach(function (line) { names[line.group] = (names[line.group] || 0) + line.qty; });
         find('legend').replaceChildren.apply(find('legend'), Object.keys(names).map(function (name) {
            var chip = root.querySelector('[data-group="' + name + '"]');
            return el('span', {}, [el('i', { style: 'background:' + COLORS[name] }), document.createTextNode((chip ? chip.textContent : name) + ' (' + names[name] + ')')]);
         }));

         toggle('room', container.room_for.length > 0);
         find('room-list').replaceChildren.apply(find('room-list'), container.room_for.map(function (room) {
            return el('li', {}, [icon(room.icon), el('b', { text: number(room.count) }), document.createTextNode(' ' + room.name)]);
         }));
      }

      function drawLinks() {
         if (mini) { return; }
         find('plan').value = state.items.length ? JSON.stringify({ items: state.items, treatment: state.treatment }) : '';
         var url = location.origin + location.pathname + (state.items.length ? '#plan=' + encode(state) : '');
         find('whatsapp').href = 'https://wa.me/?text=' + encodeURIComponent('My shipping estimate, USA to Ghana: ' + url);
         find('share').dataset.url = url;
      }

      function fetchEstimate() {
         var mine = ++request;
         if (!state.items.length) {
            result = null;
            find('results').setAttribute('aria-busy', 'false');
            toggle('error', false);
            drawResult();
            return;
         }
         find('results').setAttribute('aria-busy', 'true');
         fetch(root.dataset.estimateUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
            body: JSON.stringify({ items: state.items, treatment: state.treatment })
         }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (body) {
               if (response.ok) { return body; }
               throw new Error(response.status === 422 ? body.message
                  : response.status === 419 ? 'This page has been open a while. Please refresh it to carry on; your list is saved.'
                  : response.status === 429 ? 'That was a lot of changes at once. Please wait a moment and try again.'
                  : 'We could not work out your estimate. Please try again.');
            });
         }).then(function (body) {
            if (mine !== request) { return; }
            result = body;
            toggle('error', false);
            drawResult();
         }).catch(function (error) {
            if (mine !== request) { return; }
            // An old total next to a new list would mislead, so clear it.
            result = null;
            drawResult();
            toggle('error', true, error instanceof TypeError ? 'We could not reach the estimator. Check your connection and try again.' : error.message);
         }).finally(function () {
            if (mine === request) { find('results').setAttribute('aria-busy', 'false'); }
         });
      }

      function changed() {
         save(state);
         syncPicker();
         drawList();
         if (result) { drawResult(); }
         drawLinks();
         clearTimeout(timer);
         timer = setTimeout(fetchEstimate, 250);
      }

      if (!mini) {
         findAll('group').forEach(function (button) {
            button.addEventListener('click', function () {
               group = button.dataset.group;
               find('search').value = '';
               findAll('group').forEach(function (other) { other.setAttribute('aria-pressed', String(other === button)); });
               drawPicker();
            });
         });
         find('search').addEventListener('input', drawPicker);

         find('custom').addEventListener('submit', function (event) {
            event.preventDefault();
            var form = event.target;
            var item = cleanItem({
               name: form.elements.name.value.trim(), length: form.elements.length.value, width: form.elements.width.value,
               height: form.elements.height.value, weight: form.elements.weight.value, qty: 1
            });
            if (!item || state.items.length >= MAX_KINDS) { return; }
            state.items.push(item);
            form.reset();
            changed();
         });

         findAll('treatment').forEach(function (button) {
            button.addEventListener('click', function () { state.treatment = button.dataset.treatment; changed(); });
         });
         findAll('container').forEach(function (button) {
            button.addEventListener('click', function () { state.container = button.dataset.container; save(state); drawSpace(); });
         });
         find('clear').addEventListener('click', function () { state.items = []; changed(); });
         find('share').addEventListener('click', function () {
            var button = find('share'), before = button.innerHTML;
            var done = function () { button.textContent = 'Link copied'; setTimeout(function () { button.innerHTML = before; }, 1800); };
            if (navigator.clipboard) { navigator.clipboard.writeText(button.dataset.url).then(done, function () { window.prompt('Copy this link:', button.dataset.url); }); }
            else { window.prompt('Copy this link:', button.dataset.url); }
         });
      }

      drawPicker();
      save(state);
      drawList();
      drawLinks();
      drawResult();
      if (state.items.length) { fetchEstimate(); }
   }

   /* ---------- Size & weight calculator ---------- */

   function cbm(root) {
      var find = function (name) { return root.querySelector('[data-' + name + ']'); };
      var rows = find('cbm-rows');
      var INCHES = { 'in': 1, ft: 12, cm: 1 / 2.54 };
      var LB = { lb: 1, kg: 2.2046226 };
      var FIELDS = [['length', 'Length'], ['width', 'Width'], ['height', 'Height'], ['weight', 'Weight'], ['qty', 'How many']];

      function read(row) {
         var values = {};
         FIELDS.forEach(function (field) { values[field[0]] = Math.max(Number(row.querySelector('[name=' + field[0] + ']').value) || 0, 0); });
         var inch = INCHES[find('size-unit').value];
         return {
            length: values.length * inch, width: values.width * inch, height: values.height * inch,
            weight: values.weight * LB[find('weight-unit').value], qty: Math.floor(values.qty)
         };
      }

      function packages() {
         return Array.prototype.map.call(rows.children, read).filter(function (p) { return p.length && p.width && p.height && p.qty; });
      }

      function update() {
         var cubic = 0, weight = 0, count = 0;
         packages().forEach(function (p) {
            cubic += p.length * p.width * p.height / 1728 * p.qty;
            weight += p.weight * p.qty;
            count += p.qty;
         });
         find('cbm-m3').textContent = number(cubic * 0.0283168, 3);
         find('cbm-ft3').textContent = number(cubic, 1);
         find('cbm-weight').textContent = number(weight) + ' lb (' + number(weight * 0.453592) + ' kg)';
         find('cbm-count').textContent = number(count);
         find('cbm-send').disabled = !count;
      }

      function add() {
         var remove = el('button', { type: 'button', 'class': 'sp-row__remove', 'aria-label': 'Remove this package' }, [icon('fa-xmark')]);
         var row = el('div', { 'class': 'sp-cbm-row' }, FIELDS.map(function (field) {
            return el('label', { 'class': 'sp-field' }, [
               document.createTextNode(field[1]),
               el('input', { name: field[0], type: 'number', min: 0, step: field[0] === 'qty' ? 1 : 'any', inputmode: 'decimal', value: field[0] === 'qty' ? 1 : null })
            ]);
         }).concat(remove));
         remove.addEventListener('click', function () { row.remove(); if (!rows.children.length) { add(); } update(); });
         rows.appendChild(row);
         return row;
      }

      root.addEventListener('input', update);
      root.addEventListener('change', update);
      find('cbm-add').addEventListener('click', function () { add().querySelector('input').focus(); update(); });
      find('cbm-send').addEventListener('click', function () {
         var state = load();
         packages().forEach(function (p, index) {
            var item = cleanItem({ name: 'Package ' + (index + 1), length: Math.round(p.length * 10) / 10, width: Math.round(p.width * 10) / 10, height: Math.round(p.height * 10) / 10, weight: Math.round(p.weight), qty: p.qty });
            if (item && state.items.length < MAX_KINDS) { state.items.push(item); }
         });
         save(state);
         location.href = find('cbm-send').dataset.url;
      });
      add();
      update();
   }

   document.querySelectorAll('[data-planner]').forEach(planner);
   document.querySelectorAll('[data-cbm]').forEach(cbm);
})();
