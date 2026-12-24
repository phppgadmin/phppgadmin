/**
 * SQL editor modal dialog.
 *
 * The SQL editor, the object finder and the query history are opened in a
 * modal dialog (iframe) over the current page instead of a separate browser
 * window.
 *
 * Because the editor page takes a moment to render (it connects to the
 * database and builds its server/database dropdowns), the dialog shows a
 * loading indicator until the iframe has finished loading.
 */
(function ($) {
	'use strict';

	var cfg = window.PPASQL || {};
	var LOAD_TIMEOUT = 15000;
	var $overlay = null;
	var $frame = null;
	var $title = null;
	var $loading = null;
	var loadTimer = null;

	function msg(key, fallback) {
		return (cfg[key] !== undefined && cfg[key] !== '') ? cfg[key] : fallback;
	}

	function loadingText() {
		return (window.PPAAsync && window.PPAAsync.loading) || 'Loading...';
	}

	function ensureStyles() {
		if (document.getElementById('ppa-sql-styles')) return;
		var css = '' +
			'#ppa-sql-overlay{position:fixed;z-index:9000;top:0;left:0;right:0;bottom:0;' +
			'background:rgba(0,0,0,0.35);display:none;align-items:center;justify-content:center;}' +
			'#ppa-sql-overlay .ppa-sql-dialog{display:flex;flex-direction:column;' +
			'width:92%;max-width:900px;height:88%;max-height:640px;background:#fff;' +
			'border:2px solid #CECF9C;border-radius:6px;box-shadow:0 6px 24px rgba(0,0,0,0.4);}' +
			'#ppa-sql-overlay .ppa-sql-head{display:flex;align-items:center;justify-content:space-between;' +
			'padding:6px 10px;background:#CECF9C;border-bottom:1px solid #b7b98a;font-weight:bold;' +
			'font-family:arial,tahoma,verdana,helvetica,sans-serif;font-size:smaller;}' +
			'#ppa-sql-overlay .ppa-sql-close{border:0;background:transparent;cursor:pointer;' +
			'font-size:16px;line-height:1;font-weight:bold;color:#4b5b3a;padding:0 4px;}' +
			'#ppa-sql-overlay .ppa-sql-close:hover{color:#cc0000;}' +
			'#ppa-sql-overlay .ppa-sql-body{flex:1;position:relative;}' +
			'#ppa-sql-overlay .ppa-sql-frame{position:absolute;z-index:1;top:0;left:0;width:100%;height:100%;border:0;}' +
			'#ppa-sql-overlay .ppa-sql-loading{position:absolute;z-index:2;top:0;left:0;right:0;bottom:0;' +
			'display:flex;align-items:center;justify-content:center;gap:10px;background:#fff;' +
			'color:#4b5b3a;font-family:arial,tahoma,verdana,helvetica,sans-serif;font-size:14px;}' +
			'#ppa-sql-overlay .ppa-sql-spinner{width:18px;height:18px;border:2px solid #c3ccb8;' +
			'border-top-color:#4b5b3a;border-radius:50%;animation:ppa-sql-spin 0.7s linear infinite;}' +
			'@keyframes ppa-sql-spin{to{transform:rotate(360deg);}}' +
			'body.ppa-sql-open{overflow:hidden;}';
		var style = document.createElement('style');
		style.id = 'ppa-sql-styles';
		style.type = 'text/css';
		if (style.styleSheet) style.styleSheet.cssText = css;
		else style.appendChild(document.createTextNode(css));
		document.getElementsByTagName('head')[0].appendChild(style);
	}

	function showLoading() {
		if ($loading) $loading.css('display', 'flex');
	}

	function hideLoading() {
		if (loadTimer) { clearTimeout(loadTimer); loadTimer = null; }
		if ($loading) $loading.css('display', 'none');
	}

	function close() {
		if (!$overlay) return;
		var refreshDetail = cfg.refreshDetailOnClose === true;
		cfg.refreshDetailOnClose = false;
		hideLoading();
		$overlay.css('display', 'none');
		$frame.attr('src', 'about:blank');
		$('body').removeClass('ppa-sql-open');
		if (refreshDetail) window.location.reload();
	}

	function ensureDialog() {
		if ($overlay) return $overlay;
		$overlay = $(
			'<div id="ppa-sql-overlay" role="dialog" aria-modal="true">' +
				'<div class="ppa-sql-dialog">' +
					'<div class="ppa-sql-head">' +
						'<span class="ppa-sql-title"></span>' +
						'<button type="button" class="ppa-sql-close" title="' + msg('close', 'Close') + '">&#10005;</button>' +
					'</div>' +
					'<div class="ppa-sql-body">' +
						'<iframe class="ppa-sql-frame" name="ppa_sql_frame" title=""></iframe>' +
						'<div class="ppa-sql-loading" role="status" aria-live="polite">' +
							'<span class="ppa-sql-spinner" aria-hidden="true"></span>' +
							'<span class="ppa-sql-loading-text"></span>' +
						'</div>' +
					'</div>' +
				'</div>' +
			'</div>'
		).css('display', 'none').appendTo('body');
		$frame = $overlay.find('.ppa-sql-frame');
		$title = $overlay.find('.ppa-sql-title');
		$loading = $overlay.find('.ppa-sql-loading').css('display', 'none');
		$loading.find('.ppa-sql-loading-text').text(loadingText());

		$frame.on('load', hideLoading);

		$overlay.find('.ppa-sql-close').on('click', close);
		$overlay.on('click', function (e) {
			if (e.target === $overlay[0]) close();
		});
		$(document).on('keydown', function (e) {
			if (e.key === 'Escape' && $overlay.css('display') !== 'none') close();
		});
		return $overlay;
	}

	function showDialog(title) {
		ensureDialog();
		$title.text(title || '');
		showLoading();
		$overlay.css('display', 'flex');
		$('body').addClass('ppa-sql-open');

		if (loadTimer) clearTimeout(loadTimer);
		loadTimer = setTimeout(hideLoading, LOAD_TIMEOUT);
	}

	function open(url, title) {
		showDialog(title);
		if (/(?:^|\/)tables\.php(?:[?#]|$)/i.test(url) &&
			/[?&]action=confirm_(?:drop|empty|vacuum|analyze|reindex)(?:&|$)/i.test(url) &&
			!/[?&]ppa_modal=/.test(url)) {
			url += (url.indexOf('?') === -1 ? '?' : '&') + 'ppa_modal=1';
		}
		$frame.attr('src', url);
	}

	function openForm($form, title) {
		showDialog(title);
		var action = $form.attr('action') || '';
		var confirmAction = $form.find('select[name="action"]').val() || '';
		if (/(?:^|\/)tables\.php(?:[?#]|$)/i.test(action) &&
			/^confirm_(?:drop|empty|vacuum|analyze|reindex)$/.test(confirmAction)) {
			if (!$form.find('input[name="ppa_modal"]').length)
				$('<input type="hidden" name="ppa_modal" value="1" />').appendTo($form);
			if (!/[?&]ppa_modal=/.test(action))
				$form.attr('action', action + (action.indexOf('?') === -1 ? '?' : '&') + 'ppa_modal=1');
		}
		$form.attr('target', 'ppa_sql_frame');
	}

	window.PPASQL = window.PPASQL || cfg;
	window.PPASQL.markDetailRefreshOnClose = function () {
		cfg.refreshDetailOnClose = true;
	};

	$(function () {
		ensureStyles();
		ensureDialog();

		$(document).on('submit', '#multi_form', function () {
			var $form = $(this);
			var $action = $form.find('select[name="action"]');
			var value = $action.val() || '';
			if (/^confirm_(?:drop(?:_[a-z]+)?|empty|vacuum|analyze|reindex)$/i.test(value))
				openForm($form, $action.find('option:selected').text().trim());
		});

		$(document).on('click', 'a[href]', function (e) {
			var href = $(this).attr('href') || '';
			if (/([?&])action=confirm_(drop(?:_[a-z]+)?|empty|vacuum|analyze|reindex)(?:&|$)/i.test(href)) {
				e.preventDefault();
				open(href, $(this).text().trim());
				return;
			}
			if ($(this).is('#toplink_sql, #toplink_find, #toplink_history')) {
				e.preventDefault();
				open(href, $(this).text().trim());
			}
		});
	});
})(jQuery);
