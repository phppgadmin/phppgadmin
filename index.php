<?php

	/**
	 * Main access point to the app.
	 *
	 * $Id: index.php,v 1.13 2007/04/18 14:08:48 mr-russ Exp $
	 */

	// Include application functions
	$_no_db_connection = true;
	$_no_bottom_link = true;
	include_once('./libraries/lib.inc.php');

	$rtl = (strcasecmp($lang['applangdir'], 'rtl') == 0);
	$sidebar_width = (int)$conf['left_width'];

	// Optional deep link: only allow a local script name plus optional query string.
	$detail = isset($_GET['detail']) ? $_GET['detail'] : 'intro.php';
	if (!preg_match('/^[A-Za-z0-9_\-]+\.php(\?.*)?$/', $detail))
		$detail = 'intro.php';

	// Styles and the collapsed-state bootstrap live in the head so the sidebar
	// does not flash open before the stored state is applied.
	$head = '
	<style type="text/css">
		html { --ppa-sidebar-width: ' . $sidebar_width . 'px; }
		html, body.layout { height: 100%; }
		body.layout { margin: 0; padding: 0; overflow: hidden; }
		#ppa-layout { display: flex; flex-direction: row; height: 100vh; width: 100%; }
		#ppa-layout[dir="rtl"] { flex-direction: row-reverse; }
		#ppa-sidebar {
			flex: 0 0 auto;
			width: var(--ppa-sidebar-width);
			height: 100%;
			overflow: hidden;
			border-right: 1px solid #c0c0c0;
			background-color: #efefef;
			transition: width .18s ease;
		}
		html.ppa-collapsed #ppa-sidebar { width: 0; border-right-width: 0; }
		#ppa-sidebar iframe, #ppa-content iframe {
			display: block; border: 0; width: 100%; height: 100%;
		}
		#ppa-content { position: relative; flex: 1 1 auto; height: 100%; }
		#ppa-sidebar-resizer {
			position: fixed; top: 0; bottom: 0; z-index: 40;
			left: calc(var(--ppa-sidebar-width) - 3px);
			width: 6px;
			cursor: col-resize;
			background-color: transparent;
			transition: left .18s ease, background-color .12s ease;
		}
		#ppa-sidebar-resizer:hover, html.ppa-resizing #ppa-sidebar-resizer {
			background-color: rgba(183, 183, 138, 0.55);
		}
		html.ppa-collapsed #ppa-sidebar-resizer { display: none; }
		#ppa-layout[dir="rtl"] #ppa-sidebar-resizer {
			left: auto; right: calc(var(--ppa-sidebar-width) - 3px);
		}
		#ppa-sidebar-toggle {
			position: fixed; top: 6px; z-index: 50; padding: 0;
			left: calc(var(--ppa-sidebar-width) - 12px);
			width: 22px; height: 22px;
			border: 1px solid #b7b78a; border-radius: 0 3px 3px 0;
			background-color: #CECF9C; color: #333333;
			font-size: 12px; line-height: 20px; text-align: center;
			cursor: pointer;
			transition: left .18s ease;
		}
		#ppa-sidebar-toggle:hover { background-color: #DEDFB7; }
		html.ppa-collapsed #ppa-sidebar-toggle { left: 0; }
		#ppa-layout[dir="rtl"] #ppa-sidebar-toggle {
			left: auto; right: calc(var(--ppa-sidebar-width) - 12px);
			border-radius: 3px 0 0 3px;
		}
		html.ppa-collapsed #ppa-layout[dir="rtl"] #ppa-sidebar-toggle { right: 0; }
		html.ppa-resizing { cursor: col-resize; user-select: none; }
		html.ppa-resizing #ppa-sidebar, html.ppa-resizing #ppa-content { pointer-events: none; }
		html.ppa-resizing #ppa-sidebar,
		html.ppa-resizing #ppa-sidebar-toggle,
		html.ppa-resizing #ppa-sidebar-resizer { transition: none; }
		#ppa-content-loading {
			position: absolute; top: 0; right: 0; bottom: 0; left: 0; z-index: 10;
			display: flex; align-items: center; justify-content: center; gap: 8px;
			background-color: #FFFFFF; color: #4B5B3A;
		}
		#ppa-content-loading.hidden { display: none; }
		#ppa-content-loading .ppa-spinner {
			display: inline-block; width: 16px; height: 16px;
			border: 2px solid #C3CCB8; border-top-color: #4B5B3A;
			border-radius: 50%; animation: ppa-spin .7s linear infinite;
		}
		@keyframes ppa-spin { to { transform: rotate(360deg); } }
	</style>
	<script type="text/javascript">// <!--
	try {
		if (localStorage.getItem(\'ppa_sidebar_collapsed\') === \'1\') document.documentElement.className += \' ppa-collapsed\';
		var __ppaW = parseInt(localStorage.getItem(\'ppa_sidebar_width\'), 10);
		if (__ppaW >= 120 && __ppaW <= 600) document.documentElement.style.setProperty(\'--ppa-sidebar-width\', __ppaW + \'px\');
	} catch (e) {}
	// --></script>';

	$misc->printHeader('', $head, false, true);
	$misc->printBody('layout');
?>
<div id="ppa-layout"<?php echo $rtl ? ' dir="rtl"' : ''; ?>>
	<div id="ppa-sidebar">
		<iframe id="browser" name="browser" src="browser.php" frameborder="0" title="<?php echo htmlspecialchars($lang['strservers']); ?>"></iframe>
	</div>
	<div id="ppa-sidebar-resizer" role="separator" aria-orientation="vertical" title="<?php echo htmlspecialchars($lang['strresize']); ?>"></div>
	<button id="ppa-sidebar-toggle" type="button" aria-expanded="true" title="<?php echo htmlspecialchars($lang['strcollapse']); ?>">&#8249;</button>
	<div id="ppa-content">
		<div id="ppa-content-loading">
			<span class="ppa-spinner" aria-hidden="true"></span>
			<span><?php echo htmlspecialchars($lang['strloading']); ?></span>
		</div>
		<iframe id="detail" name="detail" src="<?php echo htmlspecialchars($detail); ?>"></iframe>
	</div>
</div>
<script type="text/javascript">// <!--
(function () {
	var html = document.documentElement;
	var KEY = 'ppa_sidebar_collapsed';
	var WIDTH_KEY = 'ppa_sidebar_width';
	var MIN_WIDTH = 120, MAX_WIDTH = 600;
	var DEFAULT_WIDTH = <?php echo (int)$sidebar_width; ?>;
	var TITLE_COLLAPSE = <?php echo json_encode($lang['strcollapse']); ?>;
	var TITLE_EXPAND = <?php echo json_encode($lang['strexpand']); ?>;
	var btn = document.getElementById('ppa-sidebar-toggle');
	var resizer = document.getElementById('ppa-sidebar-resizer');
	var layout = document.getElementById('ppa-layout');
	var rtl = layout && layout.getAttribute('dir') === 'rtl';

	function apply(collapsed) {
		if (collapsed) html.classList.add('ppa-collapsed');
		else html.classList.remove('ppa-collapsed');
		btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
		btn.title = collapsed ? TITLE_EXPAND : TITLE_COLLAPSE;
		btn.innerHTML = collapsed ? '&#8250;' : '&#8249;';
	}

	var collapsed = false;
	try { collapsed = localStorage.getItem(KEY) === '1'; } catch (e) {}
	apply(collapsed);

	btn.addEventListener('click', function () {
		collapsed = !collapsed;
		try { localStorage.setItem(KEY, collapsed ? '1' : '0'); } catch (e) {}
		apply(collapsed);
	});

	// Drag the handle between the sidebar and the content to set its width.
	if (resizer) {
		var dragging = false;
		var currentWidth = function () {
			var w = parseInt(window.getComputedStyle(html).getPropertyValue('--ppa-sidebar-width'), 10);
			return isNaN(w) ? DEFAULT_WIDTH : w;
		};
		var setWidth = function (w) {
			w = Math.max(MIN_WIDTH, Math.min(MAX_WIDTH, w));
			html.style.setProperty('--ppa-sidebar-width', w + 'px');
		};

		resizer.addEventListener('pointerdown', function (e) {
			if (collapsed) return;
			e.preventDefault();
			dragging = true;
			html.classList.add('ppa-resizing');
			if (resizer.setPointerCapture) {
				try { resizer.setPointerCapture(e.pointerId); } catch (err) {}
			}
		});

		window.addEventListener('pointermove', function (e) {
			if (!dragging) return;
			setWidth(rtl ? (window.innerWidth - e.clientX) : e.clientX);
		});

		var endDrag = function () {
			if (!dragging) return;
			dragging = false;
			html.classList.remove('ppa-resizing');
			try { localStorage.setItem(WIDTH_KEY, String(currentWidth())); } catch (err) {}
		};
		window.addEventListener('pointerup', endDrag);
		window.addEventListener('pointercancel', endDrag);
	}

	// Hide the content loading overlay once the detail frame has loaded.
	var detail = document.getElementById('detail');
	var loading = document.getElementById('ppa-content-loading');
	if (detail && loading) {
		var done = false;
		var hide = function () { if (!done) { done = true; loading.className = 'hidden'; } };
		detail.addEventListener('load', hide);
		setTimeout(hide, 15000);
	}
})();
// --></script>
<?php
	$misc->printFooter();
?>
