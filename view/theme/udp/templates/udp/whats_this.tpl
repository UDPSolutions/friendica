{{*
  * UDP "What's this?" runtime — injected into every page's footer for logged-in users (theme.php udp_whats_this_runtime()).
  * Started by any .udp-wt-start button (help box, /help). Words and selectors: src/Util/UdpWhatsThis.php.
  *
  * While on, a clear layer (shield) covers the page and takes every tap, so nothing underneath can fire: not links,
  * javascript: menu items or file pickers, and greyed-out buttons can be asked about too. What was tapped is found
  * with elementsFromPoint. Menu openers are the exception: the runtime clicks the real button, notes what opened
  * beside the menu, and stays on. Anything else is explained, and the tool turns itself off.
  * Our own taps and keys must not bubble to the page: Bootstrap and the help box close on any outside click.
  *}}
<div id="udp-wt" hidden>
	<div class="udp-wt-shield"></div>
	<div class="udp-wt-ring" aria-hidden="true" hidden></div>
	<div class="udp-wt-bar" role="status">
		<span class="udp-wt-bar-text">Tap anything to learn about it</span>
		<button type="button" class="btn btn-default btn-sm udp-wt-cancel">Cancel</button>
	</div>
	<div class="udp-wt-note" role="status" hidden>
		<strong class="udp-wt-note-title"></strong>
		<span class="udp-wt-note-text"></span>
		Tap anything in it to learn more.
	</div>
	<div class="udp-wt-card" role="dialog" aria-labelledby="udp-wt-title" aria-describedby="udp-wt-text" hidden>
		<h4 id="udp-wt-title" tabindex="-1"></h4>
		<p id="udp-wt-text"></p>
		<p class="udp-wt-links">
			<button type="button" class="udp-help-here udp-wt-trail" hidden></button>
			<a class="udp-wt-blog" target="_blank" rel="noopener" hidden>Read more at the blog</a>
			<a class="udp-wt-feedback" href="udp/feedback" target="_blank" rel="noopener" hidden>Ask us about it</a>
		</p>
		<div class="udp-wt-actions">
			<button type="button" class="btn btn-default btn-sm udp-wt-again">Pick another</button>
			<button type="button" class="btn btn-primary btn-sm udp-wt-done">Done</button>
		</div>
	</div>
</div>
<script type="application/json" id="udp-wt-data">{{$data nofilter}}</script>
<script>
(function () {
	var START_KEY = 'udp_wt_start';
	var CLOSERS = '.udp-user-menu-backdrop, .udp-menu-close, .udp-compose-sheet-backdrop';
	var root = document.getElementById('udp-wt');
	if (!root || !document.elementsFromPoint) return;
	var data;
	try { data = JSON.parse(document.getElementById('udp-wt-data').textContent); } catch (e) { return; }

	function part(name) { return root.querySelector('.udp-wt-' + name); }
	var shield = part('shield'), ring = part('ring'), bar = part('bar'), note = part('note'), card = part('card');
	var titleEl = document.getElementById('udp-wt-title'), textEl = document.getElementById('udp-wt-text');
	var trailBtn = part('trail'), blog = part('blog'), feedback = part('feedback');
	var mode = 'off';      // off | pick (shield up) | card (explaining, shield down)
	var target = null;     // element the ring sits on
	var opened = null;     // {opener, panel} of the menu we opened last
	var cameFrom = null;   // focus goes back here

	function selector(list) { return list.map(function (x) { return x.sel.join(','); }).join(','); }
	var EXPLAINABLE = selector(data.items) + ',' + selector(data.openers);

	// Outline by stylesheet, so posts loaded while scrolling are covered too.
	var css = document.createElement('style');
	css.textContent = EXPLAINABLE.split(',').map(function (s) { return 'html.udp-wt-on ' + s; }).join(',')
		+ '{outline:2px dashed #e07b00 !important;outline-offset:1px;}';
	document.head.appendChild(css);

	function shown(el) {
		if (!el || !el.getClientRects().length) return false;
		var r = el.getBoundingClientRect();
		return r.width > 0 && r.height > 0 && r.right > 0 && r.left < innerWidth && getComputedStyle(el).visibility !== 'hidden';
	}
	function match(el, list) {
		for (var i = 0; i < list.length; i++) {
			if (el.matches(list[i].sel.join(','))) return list[i];
		}
		return null;
	}
	// Nearest explainable thing at or above el; whole-area fallbacks only when there is none.
	function lookup(el) {
		var p, hit;
		for (p = el; p && p.matches; p = p.parentElement) {
			if ((hit = match(p, data.openers))) return { el: p, opener: hit };
			if ((hit = match(p, data.items))) return { el: p, item: hit };
		}
		// An unknown menu item is not "a post", even though post menus sit inside the post.
		if (el.closest('.dropdown-menu')) return null;
		for (p = el; p && p.matches; p = p.parentElement) {
			if ((hit = match(p, data.areas))) return { el: p, item: hit };
		}
		return null;
	}
	function under(x, y) {
		return document.elementsFromPoint(x, y).filter(function (el) {
			return !root.contains(el) && !el.classList.contains('dropdown-backdrop');
		})[0] || null;
	}

	function setRing(el) {
		target = el;
		ring.hidden = !el;
		if (el) placeRing();
	}
	function placeRing() {
		if (!target) return;
		var r = target.getBoundingClientRect();
		ring.style.cssText = 'left:' + (r.left - 4) + 'px;top:' + (r.top - 4) + 'px;width:' + (r.width + 8) + 'px;height:' + (r.height + 8) + 'px';
	}
	// Put box beside rect without covering it. Returns false when no side has room.
	function beside(box, r, sidesFirst) {
		var gap = 12, w = box.offsetWidth, h = box.offsetHeight, W = innerWidth, H = innerHeight;
		function clamp(v, max) { return Math.max(gap, Math.min(v, max - gap)); }
		var midX = clamp(r.left + r.width / 2 - w / 2, W - w), topY = clamp(r.top, H - h);
		var places = {
			below: [midX, r.bottom + gap, r.bottom + gap * 2 + h <= H],
			above: [midX, r.top - gap - h, r.top - gap * 2 - h >= 0],
			right: [r.right + gap, topY, r.right + gap * 2 + w <= W],
			left:  [r.left - gap - w, topY, r.left - gap * 2 - w >= 0]
		};
		var order = sidesFirst ? ['right', 'left', 'below', 'above'] : ['below', 'above', 'right', 'left'];
		for (var i = 0; i < order.length; i++) {
			var p = places[order[i]];
			if (p[2]) {
				box.style.left = p[0] + 'px';
				box.style.top = p[1] + 'px';
				return true;
			}
		}
		box.style.left = clamp(W / 2 - w / 2, W - w) + 'px';
		box.style.top = clamp(H - h - gap, H - h) + 'px';
		return false;
	}

	function pick() {
		if (mode === 'off') cameFrom = document.activeElement;
		mode = 'pick';
		root.hidden = false;
		shield.hidden = bar.hidden = false;
		card.hidden = note.hidden = true;
		setRing(null);
		document.documentElement.classList.add('udp-wt-on');
		bar.classList.remove('udp-wt-bar-top');
		part('cancel').focus({ preventScroll: true });
		showNote(); // "Pick another" with the menu still open
	}
	function off() {
		mode = 'off';
		opened = null;
		setRing(null);
		root.hidden = true;
		document.documentElement.classList.remove('udp-wt-on');
		if (cameFrom && document.contains(cameFrom) && shown(cameFrom)) cameFrom.focus({ preventScroll: true });
		cameFrom = null;
	}

	function explain(el, item) {
		mode = 'card';
		shield.hidden = bar.hidden = note.hidden = true;
		document.documentElement.classList.remove('udp-wt-on');
		titleEl.textContent = item.title;
		textEl.textContent = item.text;
		trailBtn.hidden = !(item.path && window.udpSpot && window.udpSpot.canShow(item.path));
		trailBtn.textContent = item.label || '';
		trailBtn.onclick = function () { off(); window.udpSpot.start(item.path, ''); };
		blog.hidden = !item.blog;
		if (item.blog) blog.href = item.blog;
		feedback.hidden = !item.unknown;
		setRing(item.unknown ? null : el);
		card.hidden = false;
		beside(card, el.getBoundingClientRect(), false);
		titleEl.focus({ preventScroll: true });
	}

	function panelOf(el, opener) {
		if (opener.panel) return document.querySelector(opener.panel);
		return el.parentElement.querySelector('.dropdown-menu');
	}
	// The menu may still be sliding in, so place the note again once it has settled.
	function showNote() {
		if (mode !== 'pick' || !opened) return;
		var panel = panelOf(opened.el, opened.opener);
		note.hidden = !shown(panel);
		bar.classList.remove('udp-wt-bar-top');
		if (note.hidden) return;
		// Don't let the bar cover the menu's last items.
		var b = bar.getBoundingClientRect(), m = panel.getBoundingClientRect();
		bar.classList.toggle('udp-wt-bar-top', m.bottom > b.top && m.top < b.bottom && m.right > b.left && m.left < b.right);
		part('note-title').textContent = 'This opened ' + opened.opener.name + '.';
		part('note-text').textContent = opened.opener.text;
		beside(note, panel.getBoundingClientRect(), true);
	}

	function ask(el) {
		if (!el) return;
		if (el.closest(CLOSERS)) {
			opened = null;
			note.hidden = true;
			el.closest(CLOSERS).click();
			return;
		}
		var hit = lookup(el);
		if (hit && hit.opener) {
			setRing(null);
			var was = shown(panelOf(hit.el, hit.opener)), mine = opened = { el: hit.el, opener: hit.opener };
			hit.el.click();
			showNote();
			setTimeout(function () {
				showNote();
				// Nothing opened (say, a page with no side panel): explain the button instead of staying silent.
				if (mode === 'pick' && opened === mine && !was && note.hidden) {
					var name = mine.opener.name;
					explain(mine.el, { title: name.charAt(0).toUpperCase() + name.slice(1), text: mine.opener.text });
				}
			}, 400);
			return;
		}
		explain(hit ? hit.el : el, hit ? hit.item : {
			title: 'Good question', text: 'We don\'t have a note on this one yet.', unknown: true
		});
	}

	// ── Taps ─────────────────────────────────────────────────────────────
	['click', 'mousedown', 'mouseup', 'pointerdown', 'pointerup', 'touchstart', 'touchend'].forEach(function (type) {
		root.addEventListener(type, function (e) { e.stopPropagation(); }, { passive: true });
	});
	shield.addEventListener('click', function (e) { ask(under(e.clientX, e.clientY)); });
	shield.addEventListener('contextmenu', function (e) { e.preventDefault(); });
	part('cancel').addEventListener('click', off);
	part('done').addEventListener('click', off);
	part('again').addEventListener('click', pick);
	// Card up, shield down: tapping the page closes the card and works as usual.
	document.addEventListener('click', function (e) {
		if (mode === 'card' && !root.contains(e.target)) { cameFrom = null; off(); }
	}, true);

	// The page scrolls by itself under the shield; a long open menu needs a hand.
	function scroller(x, y) {
		for (var p = under(x, y); p && p !== document.body && p !== document.documentElement; p = p.parentElement) {
			if (p.scrollHeight > p.clientHeight + 1 && /(auto|scroll)/.test(getComputedStyle(p).overflowY)) return p;
		}
		return null;
	}
	shield.addEventListener('wheel', function (e) {
		var s = scroller(e.clientX, e.clientY);
		if (s) { s.scrollTop += e.deltaMode ? e.deltaY * 20 : e.deltaY; e.preventDefault(); }
	}, { passive: false });
	var touch = null;
	shield.addEventListener('touchstart', function (e) {
		var t = e.touches[0];
		touch = { s: scroller(t.clientX, t.clientY), y: t.clientY };
	}, { passive: true });
	shield.addEventListener('touchmove', function (e) {
		if (!touch || !touch.s) return;
		var y = e.touches[0].clientY;
		touch.s.scrollTop += touch.y - y;
		touch.y = y;
		if (e.cancelable) e.preventDefault();
	}, { passive: false });

	// ── Keyboard: Tab moves between explainable things, Enter asks, Esc leaves ──
	function step(back) {
		var all = Array.prototype.filter.call(document.querySelectorAll(EXPLAINABLE), shown);
		if (!all.length) return;
		var i = all.indexOf(target);
		i = i < 0 ? (back ? all.length - 1 : 0) : (i + (back ? -1 : 1) + all.length) % all.length;
		all[i].scrollIntoView({ block: 'nearest' });
		setRing(all[i]);
		var hit = lookup(all[i]);
		part('bar-text').textContent = 'Press Enter to ask about: ' + (hit.item ? hit.item.title : hit.opener.name);
	}
	addEventListener('keydown', function (e) {
		if (mode === 'off') return;
		if (e.key === 'Escape') {
			off();
		} else if (mode === 'pick' && e.key === 'Tab') {
			step(e.shiftKey);
		} else if (mode === 'pick' && target && (e.key === 'Enter' || e.key === ' ')) {
			ask(target);
		} else {
			return;
		}
		e.preventDefault();
		e.stopImmediatePropagation();
	}, true);

	addEventListener('scroll', function () {
		if (mode === 'off') return;
		placeRing();
		if (mode === 'card' && target) beside(card, target.getBoundingClientRect(), false);
		if (mode === 'pick') showNote();
	}, { passive: true, capture: true });
	addEventListener('resize', function () {
		if (mode === 'card' && target) { placeRing(); beside(card, target.getBoundingClientRect(), false); }
		if (mode === 'pick') showNote();
	});

	// ── Starting ─────────────────────────────────────────────────────────
	function begin() {
		part('bar-text').textContent = 'Tap anything to learn about it';
		pick();
	}
	window.udpWhatsThis = { start: begin };

	document.addEventListener('click', function (e) {
		var btn = e.target.closest && e.target.closest('.udp-wt-start');
		if (!btn) return;
		if (btn.getAttribute('data-elsewhere') === null) { begin(); return; }
		// From /help: go back to the page they came from (or the timeline) and start there.
		var to = new URL('timeline', document.baseURI).href;
		try {
			var ref = new URL(document.referrer);
			if (ref.origin === location.origin && !/^\/(help|login|udp\/welcome)(\/|$)/.test(ref.pathname)) to = ref.href;
		} catch (err) {}
		try { sessionStorage.setItem(START_KEY, '1'); } catch (err) {}
		location.href = to;
	});
	var resume = false;
	try { resume = sessionStorage.getItem(START_KEY) === '1'; sessionStorage.removeItem(START_KEY); } catch (e) {}
	if (resume) {
		if (document.readyState === 'complete') begin(); else addEventListener('load', begin);
	}
}());
</script>
