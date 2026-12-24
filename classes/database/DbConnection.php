<?php

/**
 * PDO-backed replacement for the bundled ADODB library.
 *
 * It exposes the subset of the ADODB connection API that phpPgAdmin uses
 * (Execute, ErrorNo, ErrorMsg, Affected_Rows, BeginTrans/CommitTrans/
 * RollbackTrans, close, setFetchMode, debug, pgVersion, _connectionID) so
 * that existing call-sites do not need to change.
 *
 * A native pgsql handle is kept alongside PDO.  It is required because the
 * pgsql extension is the only way to stream COPY ... FROM STDIN (used by
 * Postgres::executeScript()) and it is referenced by the remaining pg_*
 * call-sites (pg_version, pg_parameter_status, pg_escape_string, ...).
 *
 * $Id: DbConnection.php
 */

include_once('./classes/database/DbRecordSet.php');

class DbConnection {

	// ADODB-compatible metadata used by ErrorMsg() and errorhandler.inc.php
	var $databaseType = 'postgres64';
	var $dataProvider = 'postgres';
	var $platform = 'UNKNOWN';

	var $debug = false;
	var $fetchMode = ADODB_FETCH_ASSOC;
	var $pgVersion = 0;
	var $raiseErrorFn = false;

	// Native pgsql connection handle (pg_version/pg_escape_string/COPY ...).
	var $_connectionID = false;
	var $_errorMsg = false;
	var $_affectedRows = -1;

	// Simple nested-transaction bookkeeping, mirroring ADODB.
	var $transCnt = 0;
	var $transOff = 0;

	var $pdo = null;
	var $_conninfo = '';
	var $_user = null;
	var $_password = null;

	/**
	 * Creates a connection.  $sslmode is applied to both the PDO DSN and the
	 * native libpq connection string when it is a recognised value.
	 */
	function __construct($host, $port, $sslmode, $user, $password, $database) {
		$this->raiseErrorFn = defined('ADODB_ERROR_HANDLER') ? ADODB_ERROR_HANDLER : false;

		$params = array();
		if ($host !== null && $host != '') $params['host'] = $host;
		if ($port !== null && $port != '') $params['port'] = $port;
		$params['dbname'] = $database;
		// The 'legacy' option used the removed requiressl libpq parameter;
		// its modern equivalent is sslmode=require.
		if ($sslmode == 'legacy') $sslmode = 'require';
		if (in_array($sslmode, array('disable', 'allow', 'prefer', 'require')))
			$params['sslmode'] = $sslmode;
		if ($user !== null && $user != '') $params['user'] = $user;
		if ($password !== null && $password != '') $params['password'] = $password;

		$this->_conninfo = $this->buildConninfo($params);

		$dsn = array();
		if (isset($params['host'])) $dsn[] = 'host=' . $params['host'];
		if (isset($params['port'])) $dsn[] = 'port=' . $params['port'];
		$dsn[] = 'dbname=' . $database;
		if (isset($params['sslmode'])) $dsn[] = 'sslmode=' . $params['sslmode'];

		$this->_user = ($user !== null && $user != '') ? $user : null;
		$this->_password = ($password !== null && $password != '') ? $password : null;

		try {
			$this->pdo = new PDO('pgsql:' . implode(';', $dsn), $this->_user, $this->_password,
				array(PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT));
			$this->pdo->exec("set datestyle='ISO'");
		} catch (PDOException $e) {
			$this->pdo = null;
			$this->_errorMsg = $e->getMessage();
			$this->raise('CONNECT', $e->getCode(), $e->getMessage());
			return;
		}

		// The native pgsql handle is opened lazily (see ensurePgHandle()).
		// Opening it eagerly would create a second session on the same
		// database, which makes CREATE/DROP DATABASE ... TEMPLATE=<current>
		// fail with "source database is being accessed by other users".

		$this->pgVersion = $this->fetchPgVersion();
	}

	/**
	 * Open the native pgsql handle on first use.  Only operations that
	 * genuinely need libpq (COPY ... FROM STDIN, scripts) trigger this, so
	 * ordinary requests keep a single connection to the database.
	 */
	protected function ensurePgHandle() {
		if ($this->_connectionID !== false) return;
		if (!function_exists('pg_connect')) return;
		$this->_connectionID = @pg_connect($this->_conninfo);
		if ($this->_connectionID !== false)
			@pg_query($this->_connectionID, "set datestyle='ISO'");
	}

	/**
	 * Build a libpq connection string, quoting values that need it.
	 */
	protected function buildConninfo($params) {
		$parts = array();
		foreach ($params as $k => $v) {
			if ($v === null) continue;
			if ($v === '' || preg_match('/[\s\'\\\\]/', $v))
				$v = "'" . str_replace(array('\\', "'"), array('\\\\', "\\'"), $v) . "'";
			$parts[] = $k . '=' . $v;
		}
		return implode(' ', $parts);
	}

	/**
	 * Determine the server version (eg. "19.0" -> 19.0).
	 */
	protected function fetchPgVersion() {
		$version = false;
		if ($this->_connectionID) {
			$info = @pg_version($this->_connectionID);
			if (is_array($info) && isset($info['server'])) $version = $info['server'];
		}
		if ($version === false && $this->pdo !== null) {
			$stmt = @$this->pdo->query("SELECT current_setting('server_version')");
			if ($stmt) {
				$row = $stmt->fetch(PDO::FETCH_NUM);
				if ($row) $version = $row[0];
			}
		}
		if ($version === false || $version === null || $version === '') return 0;
		return (float) substr($version, 0, 3);
	}

	/**
	 * Return the native pgsql handle, syncing the session settings of the
	 * PDO connection onto it first (needed before executing a SQL script
	 * that relies on the current search_path/client_encoding).
	 */
	function pgHandle() {
		$this->ensurePgHandle();
		$this->syncPgSession();
		return $this->_connectionID;
	}

	/**
	 * Copy session-level settings from the PDO connection to the native one.
	 */
	function syncPgSession() {
		if ($this->_connectionID === false || $this->pdo === null) return;
		foreach (array('client_encoding', 'DateStyle', 'standard_conforming_strings',
		               'bytea_output', 'search_path') as $name) {
			$val = $this->pdoSetting($name);
			if ($val === false) continue;
			@pg_query($this->_connectionID, "SELECT pg_catalog.set_config("
				. $this->pdo->quote($name) . ', ' . $this->pdo->quote($val) . ', false)');
		}
	}

	protected function pdoSetting($name) {
		$stmt = @$this->pdo->query('SHOW ' . $name);
		if (!$stmt) return false;
		$row = $stmt->fetch(PDO::FETCH_NUM);
		return ($row && isset($row[0])) ? $row[0] : false;
	}

	/**
	 * Escape a string for use inside a SQL literal.  Uses the native libpq
	 * handle when available (the historical behaviour) and falls back to
	 * PDO quoting otherwise.
	 */
	function escapeString($str) {
		if ($this->_connectionID !== false && function_exists('pg_escape_string'))
			return pg_escape_string($this->_connectionID, $str);
		if ($this->pdo !== null) {
			$q = $this->pdo->quote($str);
			if ($q !== false) return substr($q, 1, -1);
		}
		return str_replace("'", "''", $str);
	}

	/**
	 * Escape an identifier (table/column/schema name).
	 */
	function escapeIdentifier($str) {
		if ($this->_connectionID !== false && function_exists('pg_escape_identifier'))
			return pg_escape_identifier($this->_connectionID, $str);
		return '"' . str_replace('"', '""', $str) . '"';
	}

	/**
	 * Return a server parameter/status value (eg. server_encoding, is_superuser).
	 */
	function parameterStatus($name) {
		if ($this->_connectionID !== false && function_exists('pg_parameter_status')) {
			$v = @pg_parameter_status($this->_connectionID, $name);
			if ($v !== false) return $v;
		}
		return $this->pdoSetting($name);
	}

	/**
	 * Execute a query, returning a DbRecordSet on success or false on error.
	 * Mirrors ADODB's ADOConnection::_Execute().
	 */
	function Execute($sql, $inputarr = false) {
		if ($this->debug) $this->debugOut($sql);

		$this->_errorMsg = false;
		$this->_affectedRows = -1;

		if ($this->pdo === null) {
			$this->_errorMsg = 'No database connection';
			$this->raise('EXECUTE', -1, $this->_errorMsg, $sql, $inputarr);
			return false;
		}

		$stmt = false;
		if ($inputarr !== false && is_array($inputarr) && count($inputarr) > 0) {
			$stmt = @$this->pdo->prepare($sql);
			if ($stmt !== false && !@$stmt->execute(array_values($inputarr))) $stmt = false;
		} else {
			$stmt = @$this->pdo->query($sql);
		}

		if ($stmt === false || $stmt === null) {
			$info = $this->pdo->errorInfo();
			$this->_errorMsg = (is_array($info) && isset($info[2]) && $info[2] !== null)
				? $info[2] : 'Unknown error';
			$this->raise('EXECUTE', $this->ErrorNo(), $this->_errorMsg, $sql, $inputarr);
			return false;
		}

		$this->_affectedRows = $stmt->rowCount();
		return new DbRecordSet($stmt, $this->fetchMode);
	}

	function ErrorNo() { return $this->_errorMsg ? -1 : 0; }

	function ErrorMsg() {
		if ($this->_errorMsg === false || $this->_errorMsg === null || $this->_errorMsg === '')
			return '';
		return '!! ' . strtoupper($this->dataProvider . ' ' . $this->databaseType) . ': ' . $this->_errorMsg;
	}

	function Affected_Rows() {
		return ($this->_affectedRows < 0) ? false : $this->_affectedRows;
	}

	function BeginTrans() {
		if ($this->transOff) return true;
		$this->transCnt++;
		if ($this->transCnt > 1 || $this->pdo === null) return true;
		if ($this->pdo->inTransaction()) return true;
		if (!$this->pdo->beginTransaction()) {
			$info = $this->pdo->errorInfo();
			$this->_errorMsg = (is_array($info) && isset($info[2])) ? $info[2] : 'Unable to start transaction';
			return false;
		}
		return true;
	}

	function CommitTrans($ok = true) {
		if ($this->transOff || $this->pdo === null) return true;
		if ($this->transCnt <= 0) return false;
		$this->transCnt--;
		if ($this->transCnt > 0 || !$this->pdo->inTransaction()) return true;
		return $ok ? $this->pdo->commit() : $this->pdo->rollBack();
	}

	function RollbackTrans() {
		if ($this->transOff || $this->pdo === null) return true;
		if ($this->transCnt <= 0) return false;
		$this->transCnt = 0;
		if (!$this->pdo->inTransaction()) return true;
		return $this->pdo->rollBack();
	}

	function close() {
		if ($this->_connectionID !== false && function_exists('pg_close'))
			@pg_close($this->_connectionID);
		$this->_connectionID = false;
		$this->pdo = null;
	}

	function setFetchMode($mode) {
		$old = $this->fetchMode;
		$this->fetchMode = $mode;
		return $old;
	}

	protected function raise($fn, $errno, $errmsg, $p1 = false, $p2 = false) {
		if (!empty($this->raiseErrorFn) && is_callable($this->raiseErrorFn))
			call_user_func($this->raiseErrorFn, $this->databaseType, $fn, $errno, $errmsg, $p1, $p2, $this);
	}

	protected function debugOut($sql) {
		echo "<p style=\"font-family:monospace;background:#ffe;border:1px solid #cc0;\">"
			. htmlspecialchars($sql) . "</p>\n";
	}
}

?>
