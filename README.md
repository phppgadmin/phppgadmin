# phpPgAdmin

phpPgAdmin is a web-based PostgreSQL administration tool with PHP 8+ support, PostgreSQL 19 compatibility, PDO connectivity, SQL import and export, and a resizable sidebar interface.

## Available features

- Browse servers, databases, schemas, tables, views, functions, and other PostgreSQL objects.
- Run SQL queries in an editor with autocomplete for SQL keywords and schema objects.
- Manage schemas, tables, columns, indexes, constraints, privileges, processes, and locks.
- View and edit table data in the browser.
- Export databases and table objects as PostgreSQL dumps.
- Import plain SQL, gzip, or zip files at the database and server levels.
- View live import logs, including the active statement and COPY block progress.
- Open the SQL editor, object finder, and query history in modal dialogs.
- Use a sidebar layout that can be collapsed and resized.
- Preserve the sidebar width and collapsed state in the browser.
- Use themes and multiple languages, with English as the primary language.
- Connect to PostgreSQL through a PDO-based compatibility layer.

## Screenshots

### Home page

The home page shows the PostgreSQL server sidebar and a content area with language, theme, and help links.

![Halaman awal phpPgAdmin](screenshots/home.png)

### Database details

The database details page provides navigation to schemas, the SQL editor, object search, processes, locks, privileges, export, and import.

![Detail database phpPgAdmin](screenshots/database-detail.png)

## Requirements

- PHP 8.0 or later
- PostgreSQL 7.4 or later
- The PHP extensions `pdo_pgsql`, `pgsql`, `zip`, and `mbstring`

See `INSTALL` and `conf/config.inc.php` for further configuration details.

## Development status

Recent changes and ongoing work are documented in [HISTORY](HISTORY).

## License

phpPgAdmin is free software distributed under the GNU General Public License, version 2 or any later version. See [LICENSE](LICENSE) for the complete license text.
