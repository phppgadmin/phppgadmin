<?php

/**
 * A lightweight, ADODB-compatible recordset backed by a PDO statement.
 *
 * PDO returns native PHP types, while phpPgAdmin (via the old ADODB/pg_*
 * layer) expects the string-oriented representation produced by libpq:
 * booleans as 't'/'f', integers and floats as strings, bytea as
 * escape-format text and NULL preserved as NULL.  Rows are therefore
 * buffered and normalised on construction.
 *
 * $Id: DbRecordSet.php
 */

if (!defined('ADODB_FETCH_DEFAULT')) define('ADODB_FETCH_DEFAULT', 0);
if (!defined('ADODB_FETCH_NUM'))     define('ADODB_FETCH_NUM', 1);
if (!defined('ADODB_FETCH_ASSOC'))   define('ADODB_FETCH_ASSOC', 2);
if (!defined('ADODB_FETCH_BOTH'))    define('ADODB_FETCH_BOTH', 3);
if (!defined('ADODB_ASSOC_CASE'))    define('ADODB_ASSOC_CASE', 2);

class DbRecordSet {

	// Current row as an array (assoc and/or numeric depending on fetchMode),
	// or false when the result set is empty.  Mirrors ADODB.
	var $fields = false;
	var $EOF = true;
	var $fetchMode = ADODB_FETCH_ASSOC;

	var $_numOfRows = 0;
	var $_numOfFields = 0;
	var $_currentRow = -1;

	var $_rows = array();
	var $_meta = array();
	var $_index = array();

	/**
	 * @param $stmt A PDOStatement already executed (or null for an empty set)
	 * @param $fetchMode One of the ADODB_FETCH_* constants
	 */
	function __construct($stmt = null, $fetchMode = ADODB_FETCH_ASSOC) {
		$this->fetchMode = $fetchMode;
		if ($stmt === null) return;

		if (method_exists($stmt, 'columnCount'))
			$this->_numOfFields = (int) $stmt->columnCount();

		for ($i = 0; $i < $this->_numOfFields; $i++) {
			$m = method_exists($stmt, 'getColumnMeta') ? @$stmt->getColumnMeta($i) : false;
			if (!is_array($m)) $m = array();
			$this->_meta[$i] = $m;
			if (isset($m['name']) && !isset($this->_index[$m['name']]))
				$this->_index[$m['name']] = $i;
		}

		if ($this->_numOfFields > 0) {
			$raw = $stmt->fetchAll(PDO::FETCH_NUM);
			if (is_array($raw)) {
				foreach ($raw as $row) $this->_rows[] = $this->convertRow($row);
			}
		}

		$this->_numOfRows = count($this->_rows);
		if ($this->_numOfRows > 0) {
			$this->_currentRow = 0;
			$this->fields = $this->_rows[0];
			$this->EOF = false;
		}
	}

	/**
	 * Build a fields array for one raw (numeric) row according to fetchMode.
	 */
	protected function convertRow($row) {
		$assoc = ($this->fetchMode != ADODB_FETCH_NUM);
		$num = ($this->fetchMode == ADODB_FETCH_NUM || $this->fetchMode == ADODB_FETCH_BOTH);
		$out = array();
		$n = count($row);
		for ($i = 0; $i < $n; $i++) {
			$v = $this->convertValue($row[$i]);
			if ($assoc) {
				$name = isset($this->_meta[$i]['name']) ? $this->_meta[$i]['name'] : $i;
				$out[$name] = $v;
			}
			if ($num) $out[$i] = $v;
		}
		return $out;
	}

	/**
	 * Normalise a single PDO value into the ADODB/libpq string form.
	 */
	protected function convertValue($v) {
		if ($v === null) return null;
		if (is_bool($v)) return $v ? 't' : 'f';
		if (is_resource($v)) return self::byteaToEscape(stream_get_contents($v));
		if (is_int($v)) return (string) $v;
		if (is_float($v)) return (string) $v;
		return $v;
	}

	/**
	 * Convert raw bytea bytes into PostgreSQL escape-format text, matching
	 * what libpq produces when bytea_output = escape.
	 */
	public static function byteaToEscape($raw) {
		$out = '';
		$len = strlen($raw);
		for ($i = 0; $i < $len; $i++) {
			$c = $raw[$i];
			$o = ord($c);
			if ($o < 0x20 || $o > 0x7e)
				$out .= '\\' . str_pad(decoct($o), 3, '0', STR_PAD_LEFT);
			elseif ($c === '\\')
				$out .= '\\\\';
			else
				$out .= $c;
		}
		return $out;
	}

	function recordCount() { return $this->_numOfRows; }
	function FieldCount() { return $this->_numOfFields; }

	function moveNext() {
		$this->_currentRow++;
		if ($this->_currentRow >= 0 && $this->_currentRow < $this->_numOfRows)
			$this->fields = $this->_rows[$this->_currentRow];
		else
			$this->EOF = true;
	}

	function moveFirst() {
		if ($this->_numOfRows > 0) {
			$this->_currentRow = 0;
			$this->fields = $this->_rows[0];
			$this->EOF = false;
		} else {
			$this->EOF = true;
		}
	}

	/**
	 * @param $off Numeric field offset or a field name
	 * @return An object with name/type/max_length, mirroring pg_fieldname/type/size
	 */
	function fetchField($off = 0) {
		if (is_string($off)) $off = isset($this->_index[$off]) ? $this->_index[$off] : -1;
		$o = new stdClass();
		if (isset($this->_meta[$off])) {
			$m = $this->_meta[$off];
			$o->name = isset($m['name']) ? $m['name'] : false;
			$o->type = isset($m['native_type']) ? $m['native_type'] : false;
			$o->max_length = isset($m['len']) ? $m['len'] : -1;
		} else {
			$o->name = false; $o->type = false; $o->max_length = -1;
		}
		return $o;
	}

	function Fields($colname) {
		if (is_array($this->fields) && array_key_exists($colname, $this->fields))
			return $this->fields[$colname];
		return false;
	}

	/**
	 * Return up to $nRows rows (all rows when $nRows == -1), mirroring ADODB.
	 */
	function GetArray($nRows = -1) {
		$results = array();
		$cnt = 0;
		while (!$this->EOF && $nRows != $cnt) {
			$results[] = $this->fields;
			$cnt++;
			$this->moveNext();
		}
		return $results;
	}

	function Close() {
		$this->_rows = array();
		$this->fields = false;
		$this->EOF = true;
	}
}

?>
