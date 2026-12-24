<?php

	/**
	 * Returns the schema objects (relations, columns, functions and schemas)
	 * used to power the autocompletion of the SQL editor.
	 *
	 * Responds with a JSON array of { "v": <name>, "t": <type> } entries.
	 */

	include_once('./libraries/lib.inc.php');

	header('Content-Type: application/json; charset=utf-8');

	$out = array();

	if (isset($conf['autocomplete']) && $conf['autocomplete'] == 'disable') {
		echo json_encode($out);
		exit;
	}

	/**
	 * Appends the "name" column of a recordset to the result set, tagged with
	 * the given type and dropping duplicates.
	 */
	function sqlAutocompleteAdd(&$out, &$seen, $rs, $type) {
		if (!is_object($rs)) return;
		while (!$rs->EOF) {
			$name = isset($rs->fields['name']) ? $rs->fields['name'] : null;
			if ($name !== null && $name !== '' && !isset($seen[$name])) {
				$seen[$name] = true;
				$out[] = array('v' => $name, 't' => $type);
			}
			$rs->moveNext();
		}
	}

	$seen = array();

	// Tables, views, materialized views, sequences and foreign tables
	sqlAutocompleteAdd($out, $seen, $data->selectSet("
		SELECT c.relname AS name
		FROM pg_catalog.pg_class c
		JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
		WHERE c.relkind IN ('r','p','v','m','S','f')
			AND n.nspname NOT IN ('pg_catalog','information_schema')
			AND n.nspname NOT LIKE 'pg\_temp%'
			AND n.nspname NOT LIKE 'pg\_toast%'
		ORDER BY c.relname
		LIMIT 1000"), 'relation');

	// Columns
	sqlAutocompleteAdd($out, $seen, $data->selectSet("
		SELECT DISTINCT a.attname AS name
		FROM pg_catalog.pg_attribute a
		JOIN pg_catalog.pg_class c ON c.oid = a.attrelid
		JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
		WHERE a.attnum > 0 AND NOT a.attisdropped
			AND c.relkind IN ('r','p','v','m','f')
			AND n.nspname NOT IN ('pg_catalog','information_schema')
			AND n.nspname NOT LIKE 'pg\_temp%'
		ORDER BY a.attname
		LIMIT 2000"), 'column');

	// Functions and procedures
	sqlAutocompleteAdd($out, $seen, $data->selectSet("
		SELECT DISTINCT p.proname AS name
		FROM pg_catalog.pg_proc p
		JOIN pg_catalog.pg_namespace n ON n.oid = p.pronamespace
		WHERE n.nspname NOT IN ('pg_catalog','information_schema')
			AND n.nspname NOT LIKE 'pg\_temp%'
		ORDER BY p.proname
		LIMIT 1000"), 'function');

	// Schemas
	sqlAutocompleteAdd($out, $seen, $data->selectSet("
		SELECT nspname AS name
		FROM pg_catalog.pg_namespace
		WHERE nspname NOT IN ('pg_catalog','information_schema')
			AND nspname NOT LIKE 'pg\_temp%'
			AND nspname NOT LIKE 'pg\_toast%'
		ORDER BY nspname
		LIMIT 200"), 'schema');

	echo json_encode($out);

?>
