<?php

	/**
	 * Imports a SQL script into a database by streaming it through the SQL
	 * lexer of the driver and executing every statement in turn.
	 *
	 * $Id: dbimport.php
	 */

	// Prevent timeouts on large imports (non-safe mode only)
	if (!ini_get('safe_mode')) set_time_limit(0);

	// Include application functions
	include_once('./libraries/lib.inc.php');

	global $lang;

	function flushImportOutput() {
		global $async, $stream;

		if (!$async || $stream) return;

		echo "<!--", str_repeat(' ', 4096), "-->\n";
		if (ob_get_level() > 0) ob_flush();
		flush();
	}

	function emitImportEvent($type, $message, $details = array()) {
		global $stream;

		if (!$stream) return;

		$event = array_merge(array(
			'type' => $type,
			'message' => $message,
			'padding' => str_repeat(' ', 4096),
		), $details);
		$json = json_encode($event, JSON_INVALID_UTF8_SUBSTITUTE);
		if ($json === false)
			throw new RuntimeException('Unable to encode import progress: ' . json_last_error_msg());

		echo $json, "\n";
		if (ob_get_level() > 0) ob_flush();
		flush();
	}

	function importQuerySummary($query) {
		$query = preg_replace('/\s+/', ' ', trim($query));

		if (preg_match('/^(COPY)\s+([^\s(]+)/i', $query, $matches))
			return strtoupper($matches[1]) . ' ' . $matches[2];

		if (preg_match('/^(CREATE|ALTER|DROP)\s+(?:OR\s+REPLACE\s+)?([A-Z]+)\s+([^\s(]+)/i', $query, $matches))
			return strtoupper($matches[1]) . ' ' . strtoupper($matches[2]) . ' ' . $matches[3];

		if (preg_match('/^(SET|RESET)\s+([^\s=;]+)/i', $query, $matches))
			return strtoupper($matches[1]) . ' ' . $matches[2];

		if (preg_match('/^(INSERT|UPDATE|DELETE|TRUNCATE|SELECT|GRANT|REVOKE|COMMENT|DO|BEGIN|COMMIT)\b/i', $query, $matches))
			return strtoupper($matches[1]);

		return 'SQL statement';
	}

	function importProgressCallback($query, $lineno, $filename, $bytes = null, $complete = false) {
		global $lang, $misc, $stream;

		$summary = importQuerySummary($query);
		if ($bytes === null) {
			$message = sprintf($lang['strimportstatementprogress'], $lineno, $summary);
			$sql = trim($query);
			if (strlen($sql) > 16384)
				$sql = substr($sql, 0, 16384) . "\n... SQL text truncated ...";
			if ($stream) {
				emitImportEvent('statement', $message, array('sql' => $sql));
				return;
			}
		}
		elseif ($complete) {
			$message = sprintf($lang['strimportcopycomplete'], $summary, $misc->formatBytes($bytes));
		}
		else {
			$message = sprintf($lang['strimportcopyprogress'], $summary, $misc->formatBytes($bytes));
		}

		if ($stream) {
			emitImportEvent('copy_progress', $message);
			return;
		}

		echo '<p>', htmlspecialchars($message), "</p>\n";
		flushImportOutput();
	}

	/**
	 * Callback invoked for every statement executed by the script lexer.
	 * Prints a short report of the statement result.
	 * @param $query The SQL statement that was executed
	 * @param $rs The result resource, or false on failure
	 * @param $lineno The line number the statement started on
	 * @param $filename Name of the imported script
	 */
	function importCallback($query, $rs, $lineno, $filename = '') {
		global $misc, $lang, $_connection, $stream;

		if ($rs === false) {
			$error = $_connection->getLastError();
			if ($stream) {
				emitImportEvent('error', $filename . ':' . $lineno . ': ' . ($error === null ? '' : $error));
				return;
			}
			echo htmlspecialchars($filename), ':', $lineno, ': ',
				nl2br(htmlspecialchars($error === null ? '' : $error)), "<br/>\n";
			flushImportOutput();
			return;
		}

		$status = pg_result_status($rs);
		if ($stream) {
			if ($status == 4)
				emitImportEvent('info', 'COPY input started.');
			elseif ($status == PGSQL_COMMAND_OK || $status == PGSQL_TUPLES_OK)
				emitImportEvent('result', pg_result_status($rs, PGSQL_STATUS_STRING));
			return;
		}
		if ($status == 4)
			echo "<p>COPY input started.</p>\n";
		elseif ($status == PGSQL_COMMAND_OK || $status == PGSQL_TUPLES_OK)
			echo htmlspecialchars(pg_result_status($rs, PGSQL_STATUS_STRING)), "<br/>\n";
		flushImportOutput();
	}

	$subject = (isset($_REQUEST['subject']) && $_REQUEST['subject'] == 'server') ? 'server' : 'database';

	// Asynchronous imports return either a live NDJSON event stream or an HTML
	// fragment for the hidden-iframe fallback.
	$async = isset($_REQUEST['ppa_async']) && $_REQUEST['ppa_async'];
	$stream = isset($_REQUEST['ppa_async']) && $_REQUEST['ppa_async'] === 'stream';

	if (!$async) {
		$misc->printHeader($lang['strimport']);
		$misc->printBody();
		$misc->printTrail($subject);
		$misc->printTabs($subject, 'import');
		$misc->printTitle($lang['strimport']);
	}
	elseif ($stream) {
		while (ob_get_level() > 0) {
			if (!ob_end_flush()) break;
		}
		ob_implicit_flush(true);
		header('Content-Type: application/x-ndjson; charset=utf-8');
		header('Cache-Control: no-cache, no-transform');
	}
	else {
		while (ob_get_level() > 0) {
			if (!ob_end_flush()) break;
		}
		ob_implicit_flush(true);
		header('Content-Type: text/html; charset=utf-8');
	}

	// Check that a file was specified and is a valid upload
	if (isset($_FILES['source']) && is_uploaded_file($_FILES['source']['tmp_name']) && is_readable($_FILES['source']['tmp_name'])) {
		$import_message = sprintf($lang['strimportingfile'], $_FILES['source']['name']);
		if ($stream) emitImportEvent('info', $import_message);

		$is_temp = false;
		$path = $misc->decompressUploadedFile($_FILES['source']['tmp_name'], $_FILES['source']['name'], $is_temp);

		if ($path !== false) {
			// Optionally switch to the requested target database (server import)
			$current_db = isset($_REQUEST['database']) ? $_REQUEST['database'] : '';
			if (isset($_REQUEST['targetdb']) && $_REQUEST['targetdb'] !== '' && $_REQUEST['targetdb'] !== $current_db) {
				$_REQUEST['database'] = $_REQUEST['targetdb'];
				$data = $misc->getDatabaseAccessor($_REQUEST['targetdb']);
			}

			if (!$stream)
				echo "<p>", htmlspecialchars($import_message), "</p>\n";
			flushImportOutput();

			if ($data->executeScriptFile($path, 'importCallback', 'importProgressCallback')) {
				$_reload_browser = true;
				if ($stream) emitImportEvent('complete', $lang['strfileimported']);
				else echo "<p>{$lang['strfileimported']}</p>\n";
			} else {
				if ($stream) emitImportEvent('error', $lang['strimporterror']);
				else echo "<p>{$lang['strimporterror']}</p>\n";
			}
		}
		else {
			// File could not be decompressed
			if ($stream) emitImportEvent('error', $lang['strimporterror-fileformat']);
			else $misc->printMsg($lang['strimporterror-fileformat']);
		}

		if ($is_temp) @unlink($path);
	}
	else {
		// Upload went wrong
		if ($stream) emitImportEvent('error', $lang['strimporterror-uploadedfile']);
		else $misc->printMsg($lang['strimporterror-uploadedfile']);
	}

	flushImportOutput();
	if ($stream) emitImportEvent('end', '');

	if (!$async) {
		$navlinks = array();
		$fields = array(
			'server' => $_REQUEST['server'],
			'database' => isset($_REQUEST['database']) ? $_REQUEST['database'] : '',
		);

		$navlinks['sql'] = array (
			'attr'=> array (
				'href' => array (
					'url' => 'database.php',
					'urlvars' => array_merge($fields, array (
						'action' => 'sql',
						'new' => 1,
					))
				)
			),
			'icon' => $misc->icon('SqlEditor'),
			'content' => $lang['strsql']
		);

		$misc->printNavLinks($navlinks, 'dbimport', get_defined_vars());

		$misc->printFooter();
	}
	elseif ($stream && isset($_reload_browser)) {
		emitImportEvent('reload', '');
	}
	elseif (isset($_reload_browser)) {
		$misc->printReload(false, true);
	}

?>
