/**
 * SQL autocompletion for the query editors (the SQL popup, the database SQL
 * page and the query box shown above browse results).
 *
 * Suggests SQL keywords plus the schema objects (relations, columns, functions
 * and schemas) of the current database. The list appears while typing, can be
 * forced with Ctrl+Space, and is driven with the arrow keys (Enter/Tab accept,
 * Esc closes).
 */
(function ($) {
	'use strict';

	var KEYWORDS = [
		'SELECT', 'FROM', 'WHERE', 'INSERT', 'INTO', 'VALUES', 'UPDATE', 'SET', 'DELETE',
		'CREATE', 'ALTER', 'DROP', 'TABLE', 'VIEW', 'INDEX', 'SEQUENCE', 'FUNCTION',
		'TRIGGER', 'SCHEMA', 'JOIN', 'INNER', 'LEFT', 'RIGHT', 'FULL', 'OUTER', 'CROSS',
		'ON', 'USING', 'GROUP', 'BY', 'ORDER', 'HAVING', 'LIMIT', 'OFFSET', 'UNION',
		'ALL', 'DISTINCT', 'AS', 'AND', 'OR', 'NOT', 'NULL', 'IS', 'IN', 'BETWEEN',
		'LIKE', 'ILIKE', 'EXISTS', 'CASE', 'WHEN', 'THEN', 'ELSE', 'END', 'CAST', 'WITH',
		'RETURNING', 'PRIMARY', 'KEY', 'FOREIGN', 'REFERENCES', 'UNIQUE', 'CHECK',
		'DEFAULT', 'CONSTRAINT', 'GRANT', 'REVOKE', 'BEGIN', 'COMMIT', 'ROLLBACK',
		'TRANSACTION', 'EXPLAIN', 'ANALYZE', 'VACUUM', 'TRUNCATE', 'ASC', 'DESC',
		'COUNT', 'SUM', 'AVG', 'MIN', 'MAX', 'COALESCE', 'NULLIF', 'NOW', 'CURRENT_DATE',
		'CURRENT_TIMESTAMP', 'INTEGER', 'BIGINT', 'SMALLINT', 'TEXT', 'VARCHAR', 'CHAR',
		'BOOLEAN', 'NUMERIC', 'DECIMAL', 'REAL', 'DOUBLE', 'PRECISION', 'DATE', 'TIME',
		'TIMESTAMP', 'INTERVAL', 'JSON', 'JSONB', 'UUID', 'SERIAL', 'BIGSERIAL', 'ARRAY',
		'TRUE', 'FALSE'
	];

	var MAX_ITEMS = 12;

	var TYPE_LABEL = {
		relation: 'table/view',
		column: 'column',
		function: 'function',
		schema: 'schema'
	};

	var objects = null;
	var fetchStarted = false;
	var $list = null;
	var state = { $ta: null, items: [], index: 0 };
	var isOpen = false;

	/* ---------------------------------------------------------------- helpers */

	function esc(str) {
		return String(str).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	function ensureStyles() {
		if (document.getElementById('ppa-sql-ac-styles')) return;
		var css = '' +
			'#ppa-sql-ac{position:fixed;z-index:10000;margin:0;padding:2px 0;list-style:none;' +
			'background:#fff;border:1px solid #c3ccb8;border-radius:4px;' +
			'box-shadow:0 2px 8px rgba(0,0,0,0.25);min-width:140px;max-width:340px;' +
			'max-height:220px;overflow:auto;font-size:13px;color:#333;}' +
			'#ppa-sql-ac li{padding:3px 10px;cursor:pointer;white-space:nowrap;overflow:hidden;' +
			'text-overflow:ellipsis;}' +
			'#ppa-sql-ac li.sel{background:#3d80df;color:#fff;}' +
			'#ppa-sql-ac li .ppa-ac-type{margin-left:12px;color:#8a9a72;font-size:11px;}' +
			'#ppa-sql-ac li.sel .ppa-ac-type{color:#dfe7f5;}';
		var style = document.createElement('style');
		style.id = 'ppa-sql-ac-styles';
		style.type = 'text/css';
		if (style.styleSheet) style.styleSheet.textContent = css;
		else style.appendChild(document.createTextNode(css));
		document.getElementsByTagName('head')[0].appendChild(style);
	}

	function listEl() {
		if ($list) return $list;
		$list = $('<ul id="ppa-sql-ac"></ul>').css('display', 'none').appendTo('body');
		// Using mousedown keeps the focus on the textarea while picking an item.
		$list.on('mousedown', 'li', function (e) {
			e.preventDefault();
			accept($(this).index());
		});
		return $list;
	}

	/* -------------------------------------------------------------- data load */

	function requestParams() {
		var p = {};
		var q = window.location.search.replace(/^[^?]*\?/, '').split('&');
		for (var i = 0; i < q.length; i++) {
			if (!q[i]) continue;
			var kv = q[i].split('=');
			p[decodeURIComponent(kv[0])] = decodeURIComponent((kv[1] || '').replace(/\+/g, ' '));
		}
		return p;
	}

	function loadObjects() {
		if (fetchStarted) return;
		fetchStarted = true;
		var p = requestParams();
		if (!p.server) return;
		var url = 'ajax-sql-autocomplete.php?server=' + encodeURIComponent(p.server);
		if (p.database) url += '&database=' + encodeURIComponent(p.database);
		if (p.schema) url += '&schema=' + encodeURIComponent(p.schema);
		$.ajax({ url: url, dataType: 'json', cache: false })
			.done(function (data) { objects = data || []; })
			.fail(function () { objects = []; });
	}

	/* ------------------------------------------------------------- matching  */

	// The identifier being typed right before the caret.
	function wordAt(value, pos) {
		var start = pos;
		while (start > 0 && /[A-Za-z0-9_$]/.test(value.charAt(start - 1))) start--;
		return { start: start, end: pos, word: value.slice(start, pos) };
	}

	// Do not suggest inside a string literal or a comment.
	function inLiteral(value, pos) {
		var before = value.slice(0, pos);
		var open = before.lastIndexOf('/*');
		if (open !== -1 && before.indexOf('*/', open) === -1) return true;
		var line = before.slice(before.lastIndexOf('\n') + 1);
		if (line.indexOf('--') !== -1) return true;
		if ((before.split("'").length - 1) % 2 === 1) return true;
		return false;
	}

	function suggest(word) {
		var low = word.toLowerCase();
		var res = [];
		var seen = {};
		var i, name;
		for (i = 0; i < KEYWORDS.length; i++) {
			name = KEYWORDS[i];
			if (name.toLowerCase().indexOf(low) === 0 && !seen[name.toLowerCase()]) {
				seen[name.toLowerCase()] = true;
				res.push({ v: name, t: 'keyword' });
			}
		}
		if (objects) {
			for (i = 0; i < objects.length; i++) {
				var o = objects[i];
				if (!o || !o.v || seen[o.v.toLowerCase()]) continue;
				if (o.v.toLowerCase().indexOf(low) === 0) {
					seen[o.v.toLowerCase()] = true;
					res.push(o);
				}
			}
		}
		res.sort(function (a, b) {
			var as = a.v.toLowerCase(), bs = b.v.toLowerCase();
			return as < bs ? -1 : (as > bs ? 1 : 0);
		});
		return res.slice(0, MAX_ITEMS);
	}

	/* ------------------------------------------------------------ rendering  */

	function render(items) {
		var html = '';
		for (var i = 0; i < items.length; i++) {
			var label = TYPE_LABEL[items[i].t] || '';
			html += '<li>' + esc(items[i].v) +
				(label ? '<span class="ppa-ac-type">' + esc(label) + '</span>' : '') + '</li>';
		}
		listEl().html(html);
	}

	function highlight(index) {
		state.index = index;
		listEl().children('li').removeClass('sel').eq(index).addClass('sel');
	}

	function show() {
		listEl().css('display', 'block');
		isOpen = true;
	}

	function hide() {
		if ($list) $list.css('display', 'none');
		isOpen = false;
		state.items = [];
		state.index = 0;
	}

	// Approximate the caret coordinates using a hidden mirror of the textarea.
	function caretPosition($ta, pos) {
		var ta = $ta[0];
		var rect = ta.getBoundingClientRect();
		var cs = window.getComputedStyle(ta);
		var div = document.createElement('div');
		var s = div.style;
		s.position = 'fixed';
		s.visibility = 'hidden';
		s.whiteSpace = 'pre-wrap';
		s.wordWrap = 'break-word';
		s.overflowWrap = 'break-word';
		s.wordBreak = 'break-word';
		s.overflow = 'hidden';
		s.left = rect.left + 'px';
		s.top = rect.top + 'px';
		s.width = rect.width + 'px';
		s.height = rect.height + 'px';
		var copy = ['boxSizing', 'fontFamily', 'fontSize', 'fontWeight', 'fontStyle',
			'letterSpacing', 'lineHeight', 'textTransform', 'textIndent', 'wordSpacing',
			'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft',
			'borderTopWidth', 'borderRightWidth', 'borderBottomWidth', 'borderLeftWidth'];
		for (var i = 0; i < copy.length; i++) s[copy[i]] = cs[copy[i]];
		div.textContent = ta.value.substring(0, pos);
		var span = document.createElement('span');
		span.textContent = '\u200b';
		div.appendChild(span);
		document.body.appendChild(div);
		var spanRect = span.getBoundingClientRect();
		var divRect = div.getBoundingClientRect();
		document.body.removeChild(div);
		var lineHeight = parseFloat(cs.lineHeight);
		if (!lineHeight || isNaN(lineHeight)) lineHeight = parseFloat(cs.fontSize) * 1.2;
		return {
			left: rect.left + (spanRect.left - divRect.left) - ta.scrollLeft,
			top: rect.top + (spanRect.top - divRect.top) - ta.scrollTop,
			height: lineHeight
		};
	}

	function position(pos) {
		var c = caretPosition(state.$ta, pos);
		var $l = listEl().css({ display: 'block', left: '0px', top: '0px' });
		var w = $l.outerWidth(), h = $l.outerHeight();
		var left = c.left;
		var top = c.top + c.height;
		if (left + w > window.innerWidth - 4) left = Math.max(4, window.innerWidth - w - 4);
		if (top + h > window.innerHeight - 4 && c.top - h >= 0) top = c.top - h;
		$l.css({ left: left + 'px', top: top + 'px' });
	}

	/* -------------------------------------------------------------- behaviour */

	function update() {
		var $ta = state.$ta;
		if (!$ta || !$ta.length) { hide(); return; }
		var ta = $ta[0];
		if (ta.selectionStart !== ta.selectionEnd) { hide(); return; }
		var pos = ta.selectionStart;
		var w = wordAt(ta.value, pos);
		if (w.word.length < 1 || inLiteral(ta.value, pos)) { hide(); return; }
		var items = suggest(w.word);
		if (!items.length) { hide(); return; }
		state.items = items;
		render(items);
		highlight(0);
		position(pos);
		show();
	}

	function move(step) {
		var n = state.items.length;
		if (!n) return;
		highlight((state.index + step + n) % n);
		var li = listEl().children('li').eq(state.index)[0];
		if (li && li.scrollIntoView) {
			try { li.scrollIntoView({ block: 'nearest' }); }
			catch (e) { li.scrollIntoView(false); }
		}
	}

	function accept(index) {
		var item = state.items[index];
		if (!item) return;
		var ta = state.$ta[0];
		var pos = ta.selectionStart;
		var w = wordAt(ta.value, pos);
		if (typeof ta.setRangeText === 'function') {
			ta.setRangeText(item.v, w.start, pos, 'end');
		}
		else {
			ta.value = ta.value.slice(0, w.start) + item.v + ta.value.slice(pos);
			ta.setSelectionRange(w.start + item.v.length, w.start + item.v.length);
		}
		ta.focus();
		hide();
	}

	function onKeyDown(e) {
		if (e.ctrlKey && e.keyCode === 32) { e.preventDefault(); update(); return; }
		if (!isOpen) return;
		if (e.keyCode === 40) { e.preventDefault(); move(1); }
		else if (e.keyCode === 38) { e.preventDefault(); move(-1); }
		else if (e.keyCode === 13 || e.keyCode === 9) { e.preventDefault(); accept(state.index); }
		else if (e.keyCode === 27) { e.preventDefault(); hide(); }
		else if (e.keyCode >= 33 && e.keyCode <= 36) { hide(); }
		else if (e.keyCode === 37 || e.keyCode === 39) { hide(); }
	}

	$(function () {
		var $editors = $('textarea[name="query"]');
		if (!$editors.length) return;
		ensureStyles();
		$editors.each(function () {
			var $ta = $(this);
			$ta.attr('autocomplete', 'off')
				.on('keydown', function (e) { state.$ta = $ta; onKeyDown(e); })
				.on('input', function () { state.$ta = $ta; update(); })
				.on('click focus', function () { state.$ta = $ta; loadObjects(); setTimeout(update, 0); })
				.on('blur', function () { setTimeout(hide, 150); })
				.on('scroll', function () { if (isOpen) hide(); });
		});
		$(window).on('resize', function () { if (isOpen) hide(); });
	});
})(jQuery);
