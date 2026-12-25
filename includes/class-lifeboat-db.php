<?php
/**
 * Database dump and restore.
 *
 * Dump: one statement per line, rows read in batches using the integer primary key when there
 * is one (constant speed on huge tables, unlike LIMIT/OFFSET).
 * Restore: every table is first rebuilt under a temporary name, then all tables are swapped in
 * at the end, so the live site keeps working until the restore is complete.
 *
 * @package Lifeboat_Backup
 */

defined( 'ABSPATH' ) || exit;

class Lifeboat_DB {

	const BATCH      = 500;
	const STMT_BYTES = 1048576;
	const TMP        = 'lbr_';
	const OLD        = 'lbo_';

	/** @var bool Any triggers or views were seen (they are not part of a backup). */
	public static $views = 0;

	public static function tables() {
		global $wpdb;
		$prefix = $wpdb->base_prefix;
		$rows   = $wpdb->get_results( 'SHOW FULL TABLES', ARRAY_N ); // phpcs:ignore
		$all    = array();
		if ( $rows ) {
			foreach ( $rows as $r ) {
				if ( ! isset( $r[1] ) || 'VIEW' !== strtoupper( $r[1] ) ) {
					$all[] = $r[0];
				} elseif ( 0 === strpos( $r[0], $prefix ) ) {
					self::$views++;
				}
			}
		} else {
			$all = (array) $wpdb->get_col( 'SHOW TABLES' ); // phpcs:ignore
		}
		$pick = function ( $find ) use ( $all, $prefix ) {
			return array_values(
				array_filter(
					$all,
					function ( $t ) use ( $find, $prefix ) {
						return 0 === $find( $t, $prefix ) && 0 !== strpos( $t, self::TMP ) && 0 !== strpos( $t, self::OLD );
					}
				)
			);
		};
		$tables = $pick( 'strpos' );
		return $tables ? $tables : $pick( 'stripos' ); // MySQL on Windows stores table names in lower case.
	}

	/** How to page through a table: its integer key, the columns to sort by, and the columns that hold real data. */
	private static function shape( $table ) {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$keys     = (array) $wpdb->get_results( "SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'", ARRAY_A ); // phpcs:ignore
		$cols     = (array) $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A ); // phpcs:ignore
		$wpdb->suppress_errors( $suppress );
		$shape = array( 'pk' => null, 'order' => array(), 'cols' => array() );
		foreach ( $keys as $k ) {
			$shape['order'][] = $k['Column_name'];
		}
		$computed = false;
		foreach ( $cols as $c ) {
			if ( isset( $c['Extra'] ) && preg_match( '/\b(VIRTUAL|STORED|PERSISTENT)\b/i', $c['Extra'] ) ) {
				$computed = true; // The database works these out itself and refuses to have them written.
				continue;
			}
			$shape['cols'][] = $c['Field'];
			if ( 1 === count( $keys ) && $c['Field'] === $keys[0]['Column_name'] && preg_match( '/int/i', $c['Type'] ) ) {
				$shape['pk'] = $c['Field'];
			}
		}
		if ( ! $computed ) {
			$shape['cols'] = array();
		}
		return $shape;
	}

	/** Lifeboat's own secrets: whoever holds a backup must not get the cloud accounts with it. */
	private static function is_secret( $option ) {
		return 0 === strpos( $option, 'lifeboat_dest_' ) || in_array( $option, array( 'lifeboat_encryption', 'lifeboat_dir_key' ), true ) || 0 === strpos( $option, '_transient_lifeboat_relay_pending' );
	}

	/**
	 * @return bool True when the whole database has been written.
	 */
	public static function dump_step( array &$st, Lifeboat_Archive_Writer $w, $deadline, $throttle ) {
		global $wpdb;
		if ( ! isset( $st['tables'] ) ) {
			$st = array(
				'tables' => self::tables(),
				'ti'     => 0,
				'phase'  => 'create',
				'rows'   => 0,
				'limit'  => isset( $st['limit'] ) ? $st['limit'] : self::BATCH,
			);
			if ( ! $st['tables'] ) {
				throw new RuntimeException( __( 'No database tables were found to back up.', 'lifeboat-backup' ) );
			}
			$charset = preg_match( '/^[a-z0-9_]+$/i', (string) $wpdb->charset ) ? $wpdb->charset : 'utf8mb4';
			$w->write(
				'-- Lifeboat Backup ' . LIFEBOAT_VERSION . ' | ' . home_url() . ' | ' . gmdate( 'c' ) . "\n"
				. '-- prefix: ' . $wpdb->base_prefix . "\n"
				. "SET NAMES {$charset};\nSET foreign_key_checks = 0;\nSET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n"
			);
		}
		while ( microtime( true ) < $deadline ) {
			if ( $st['ti'] >= count( $st['tables'] ) ) {
				$w->write( "SET foreign_key_checks = 1;\n-- end\n" );
				return true;
			}
			$t = $st['tables'][ $st['ti'] ];

			if ( 'create' === $st['phase'] ) {
				$row = $wpdb->get_row( "SHOW CREATE TABLE `{$t}`", ARRAY_N ); // phpcs:ignore
				if ( ! $row || empty( $row[1] ) ) {
					$st['skipped'][] = $t;
					$st['ti']++;
					continue;
				}
				$create = preg_replace( '/\s*[\r\n]+\s*/', ' ', $row[1] );
				$w->write( "DROP TABLE IF EXISTS `{$t}`;\n{$create};\n" );
				$shape        = self::shape( $t );
				$st['phase']  = 'rows';
				$st['pk']     = $shape['pk'];
				$st['order']  = $shape['order'];
				$st['cols']   = $shape['cols'];
				$st['last']   = null;
				$st['offset'] = 0;
				continue;
			}

			$limit  = max( 1, isset( $st['limit'] ) ? (int) $st['limit'] : self::BATCH );
			$select = empty( $st['cols'] ) ? '*' : '`' . implode( '`,`', $st['cols'] ) . '`';
			if ( $st['pk'] ) {
				$pk    = $st['pk'];
				$where = null === $st['last'] ? '' : $wpdb->prepare( "WHERE `{$pk}` > %d", $st['last'] ); // phpcs:ignore
				$rows  = $wpdb->get_results( "SELECT {$select} FROM `{$t}` {$where} ORDER BY `{$pk}` ASC LIMIT {$limit}", ARRAY_A ); // phpcs:ignore
			} else {
				// A fixed order, or rows edited meanwhile could be read twice or not at all.
				$order = empty( $st['order'] ) ? '' : 'ORDER BY `' . implode( '`,`', $st['order'] ) . '`';
				$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT {$select} FROM `{$t}` {$order} LIMIT %d, %d", $st['offset'], $limit ), ARRAY_A ); // phpcs:ignore
			}
			if ( $wpdb->last_error && ! $rows ) {
				throw new RuntimeException( 'Database read failed on ' . $t . ': ' . $wpdb->last_error );
			}
			if ( ! $rows ) {
				$st['ti']++;
				$st['phase'] = 'create';
				$w->maybe_rotate();
				continue;
			}

			$cols    = '`' . implode( '`,`', array_keys( $rows[0] ) ) . '`';
			$head    = "INSERT INTO `{$t}` ({$cols}) VALUES ";
			$stmt    = '';
			$bytes   = 0;
			$options = 'options' === substr( $t, -7 ) && isset( $rows[0]['option_name'] );
			foreach ( $rows as $r ) {
				if ( $options && self::is_secret( $r['option_name'] ) ) {
					continue;
				}
				$vals = array();
				foreach ( $r as $v ) {
					$vals[] = null === $v ? 'NULL' : "'" . $wpdb->_real_escape( $v ) . "'";
				}
				$tuple  = '(' . implode( ',', $vals ) . ')';
				$bytes += strlen( $tuple );
				if ( '' !== $stmt && strlen( $stmt ) + strlen( $tuple ) > self::STMT_BYTES ) {
					$w->write( $wpdb->remove_placeholder_escape( $head . $stmt ) . ";\n" );
					$stmt = '';
				}
				$stmt .= ( '' === $stmt ? '' : ',' ) . $tuple;
			}
			if ( '' !== $stmt ) {
				$w->write( $wpdb->remove_placeholder_escape( $head . $stmt ) . ";\n" );
			}
			$count = count( $rows );
			if ( $st['pk'] ) {
				$last       = end( $rows );
				$st['last'] = (int) $last[ $st['pk'] ];
			} else {
				$st['offset'] += $count;
			}
			$st['rows'] += $count;
			$wpdb->flush();
			unset( $rows, $stmt );
			if ( $bytes > 16777216 && $limit > 10 ) {
				$st['limit'] = max( 10, intdiv( $limit, 2 ) ); // Very large rows: read fewer at a time.
			}
			if ( $count < $limit ) {
				$st['ti']++;
				$st['phase'] = 'create';
			}
			$w->maybe_rotate();
			if ( $throttle ) {
				usleep( 20000 ); // Easy mode: let the database breathe between batches.
			}
		}
		return false;
	}

	/** Number of triggers on this site's tables (not included in backups). */
	public static function triggers() {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$rows     = (array) $wpdb->get_results( 'SHOW TRIGGERS', ARRAY_A ); // phpcs:ignore
		$wpdb->suppress_errors( $suppress );
		$n = 0;
		foreach ( $rows as $r ) {
			$n += isset( $r['Table'] ) && 0 === strpos( $r['Table'], $wpdb->base_prefix ) ? 1 : 0;
		}
		return $n;
	}

	/* =============================================================== restore */

	/** Real MySQL/MariaDB connection, or null (another database behind WordPress). */
	private static function dbh() {
		global $wpdb;
		return class_exists( 'mysqli', false ) && $wpdb->dbh instanceof mysqli ? $wpdb->dbh : null;
	}

	/**
	 * Run one statement. Straight to MySQL where possible: $wpdb refuses some valid rows (for
	 * example an emoji in a table that mixes character sets).
	 *
	 * @return string '' on success, otherwise the error.
	 */
	private static function run( $sql ) {
		global $wpdb;
		$dbh = self::dbh();
		if ( $dbh ) {
			try {
				return false === mysqli_query( $dbh, $sql ) ? ( mysqli_error( $dbh ) ? mysqli_error( $dbh ) : 'unknown error' ) : '';
			} catch ( Throwable $e ) {
				return $e->getMessage();
			}
		}
		$suppress = $wpdb->suppress_errors( true );
		$ok       = $wpdb->query( $sql ); // phpcs:ignore
		$wpdb->suppress_errors( $suppress );
		return false === $ok ? ( $wpdb->last_error ? $wpdb->last_error : 'unknown error' ) : '';
	}

	/** Working name of a table. MySQL allows 64 characters. */
	private static function working( $table, $kind = self::TMP ) {
		return $kind . ( strlen( $table ) > 60 ? substr( $table, 0, 27 ) . '_' . md5( $table ) : $table );
	}

	/** This site's name for a table of the backup (the table prefix may differ). */
	private static function map( array $st, $table ) {
		global $wpdb;
		$from = isset( $st['from'] ) && '' !== $st['from'] ? (string) $st['from'] : $wpdb->base_prefix;
		if ( 0 !== stripos( $table, $from ) || strlen( $table ) <= strlen( $from ) ) {
			throw new RuntimeException( sprintf( __( 'This backup contains a table that does not belong to it (%s). Nothing on your site was changed.', 'lifeboat-backup' ), $table ) );
		}
		return $wpdb->base_prefix . substr( $table, strlen( $from ) );
	}

	/** Every request is a new connection: repeat the settings the dump was written with. */
	public static function begin_restore( array $st ) {
		global $wpdb;
		if ( self::dbh() ) {
			$wpdb->check_connection( false );
		}
		foreach ( array_merge( array( 'SET foreign_key_checks = 0', "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" ), isset( $st['sets'] ) ? (array) $st['sets'] : array() ) as $sql ) {
			self::run( $sql );
		}
	}

	/** Back to the settings WordPress uses. */
	public static function end_restore() {
		global $wpdb;
		if ( self::dbh() ) {
			self::run( 'SET foreign_key_checks = 1' );
			self::run( 'SET SESSION sql_mode = @@GLOBAL.sql_mode' );
			$wpdb->set_charset( $wpdb->dbh );
			$wpdb->set_sql_mode();
		}
	}

	/**
	 * Before a member is read: was it started before and cut off? Its first rows may then be in
	 * the temporary table already.
	 *
	 * @return bool False when the database has to be read again from the start.
	 */
	public static function begin_member( array &$st, $index ) {
		$st['replay'] = isset( $st['begun'] ) && $st['begun'] === $index;
		$st['begun']  = $index;
		if ( $st['replay'] && ! empty( $st['cur'] ) && false === stripos( $st['creates'][ $st['cur'] ], 'PRIMARY KEY' ) ) {
			return false; // Without a key, repeated rows can't be told apart.
		}
		return true;
	}

	/**
	 * Execute the statements of one archive member in temporary tables. Only the statements a
	 * Lifeboat dump consists of are accepted, and only for this site's own tables.
	 */
	public static function restore_member( array &$st, $data ) {
		$buffer      = ( isset( $st['carry'] ) ? $st['carry'] : '' ) . $data;
		$lines       = explode( "\n", $buffer );
		$st['carry'] = array_pop( $lines );
		foreach ( $lines as $line ) {
			$line = rtrim( $line, "\r" );
			if ( '' === $line || 0 === strpos( $line, '--' ) ) {
				if ( empty( $st['from'] ) && preg_match( '/^-- prefix: (\w+)$/D', $line, $m ) ) {
					$st['from'] = $m[1];
				}
				continue;
			}
			if ( preg_match( "/^SET (NAMES \w+|foreign_key_checks = [01]|sql_mode = '[A-Z_]*');$/D", $line, $m ) ) {
				if ( 0 === strpos( $m[1], 'NAMES' ) ) {
					$st['sets'] = array( 'SET ' . $m[1] );
					self::run( 'SET ' . $m[1] );
				}
				continue;
			}
			if ( preg_match( '/^DROP TABLE IF EXISTS `([^`]+)`;$/D', $line, $m ) ) {
				self::run( 'DROP TABLE IF EXISTS `' . self::working( self::map( $st, $m[1] ) ) . '`' );
				continue;
			}
			if ( preg_match( '/^CREATE TABLE `([^`]+)` \(/', $line, $m ) ) {
				$table                   = self::map( $st, $m[1] );
				$body                    = self::check_create( $st, $table, rtrim( substr( $line, strlen( $m[0] ) ), ';' ) );
				$st['creates'][ $table ] = "CREATE TABLE `{$table}` (" . $body;
				$st['cur']               = $table;
				$st['replay']            = false; // Everything from here on starts with an empty table.
				self::must( $st, 'CREATE TABLE `' . self::working( $table ) . '` (' . $body, $table );
				$st['tables'][ $table ] = true;
				continue;
			}
			if ( preg_match( '/^INSERT INTO `([^`]+)` \((?:`[^`]+`,?)+\) VALUES \(/', $line, $m ) && self::only_values( substr( $line, strlen( $m[0] ) - 1 ) ) ) {
				$table = self::map( $st, $m[1] );
				self::must( $st, ( empty( $st['replay'] ) ? 'INSERT' : 'REPLACE' ) . ' INTO `' . self::working( $table ) . '`' . substr( $line, strlen( 'INSERT INTO ``' . $m[1] ) ), $table );
				continue;
			}
			throw new RuntimeException( __( 'This backup contains database commands that Lifeboat never writes, so it was not restored. Nothing on your site was changed.', 'lifeboat-backup' ) );
		}
	}

	/** A restore that can't be complete must stop before the live tables are touched. */
	private static function must( array &$st, $sql, $table ) {
		$error = self::run( $sql );
		if ( '' !== $error ) {
			throw new RuntimeException( sprintf( /* translators: 1: table, 2: error */ __( 'Table %1$s could not be restored, so nothing on your site was changed. The database said: %2$s', 'lifeboat-backup' ), $table, substr( $error, 0, 300 ) ) );
		}
		$st['statements'] = isset( $st['statements'] ) ? $st['statements'] + 1 : 1;
	}

	/** Only quoted text, numbers and NULL between the brackets: no functions, no sub-queries. */
	private static function only_values( $sql ) {
		$rest = preg_replace( "/'(?:[^'\\\\]++|\\\\.)*+'/s", '', $sql );
		return null === $rest || ! preg_match( '/[^(),;\sNUL0-9.\-]/', $rest );
	}

	/** Check a table definition, and set its foreign keys aside: their names must be unique in the whole database. */
	private static function check_create( array &$st, $table, $body ) {
		$plain = (string) preg_replace( "/'(?:[^'\\\\]++|\\\\.|'')*+'|`[^`]*+`/s", '', $body );
		if ( preg_match( '/\b(?:(?:DATA|INDEX)\s+DIRECTORY|CONNECTION|SELECT)\b|;/i', $plain ) ) {
			throw new RuntimeException( sprintf( __( 'The definition of table %s is not one Lifeboat accepts, so nothing on your site was changed.', 'lifeboat-backup' ), $table ) );
		}
		unset( $st['fks'][ $table ] );
		$cols = '\((?:`[^`]+`(?:, ?)?)+\)';
		$body = preg_replace_callback(
			"/,\s*(CONSTRAINT `[^`]+` FOREIGN KEY {$cols}) REFERENCES `([^`]+)` ({$cols}(?: ON (?:DELETE|UPDATE) (?:CASCADE|SET NULL|SET DEFAULT|NO ACTION|RESTRICT))*)/",
			function ( $m ) use ( &$st, $table ) {
				$st['fks'][ $table ][] = $m[1] . ' REFERENCES `' . self::map( $st, $m[2] ) . '` ' . $m[3];
				return '';
			},
			$body
		);
		return preg_replace( '/CONSTRAINT `[^`]+` CHECK/', 'CHECK', $body );
	}

	private static function table_exists( $t ) {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ); // phpcs:ignore
		return null !== $found && 0 === strcasecmp( $t, $found );
	}

	private static function count_rows( $t ) {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$t}`" ); // phpcs:ignore
	}

	/**
	 * Put the rebuilt tables in place, all at once. Lifeboat's own settings (cloud connections) and,
	 * optionally, the current site address are written into the new tables first, so the site never
	 * runs without them.
	 *
	 * Safe to repeat: when it was cut off after the switch, only the tidying up is done.
	 *
	 * @return string[] Problems worth telling the owner about.
	 */
	public static function swap_in( array &$st, $keep_url ) {
		global $wpdb;
		$tables = array_keys( $st['tables'] );
		$left   = array();
		foreach ( $tables as $t ) {
			if ( self::table_exists( self::working( $t ) ) ) {
				$left[] = $t;
			}
		}
		$again = ! empty( $st['swapping'] ) && ( ! $left || ! self::dbh() );
		if ( count( $left ) !== count( $tables ) && ! $again ) {
			throw new RuntimeException( __( 'Some rebuilt tables have disappeared, so the live database was left unchanged. Start the restore again.', 'lifeboat-backup' ) );
		}
		self::begin_restore( $st );
		if ( count( $left ) === count( $tables ) ) {
			self::rename_prefixed( $st, $tables );
			if ( in_array( $wpdb->options, $tables, true ) ) {
				self::carry_over( $keep_url );
			}
		}
		$st['swapping'] = true;
		if ( $left ) {
			self::switch_tables( $left, $st );
		}

		foreach ( $tables as $t ) {
			self::run( 'DROP TABLE IF EXISTS `' . self::working( $t, self::OLD ) . '`' );
		}
		$problems = array();
		foreach ( isset( $st['fks'] ) ? (array) $st['fks'] : array() as $t => $list ) {
			foreach ( $list as $fk ) {
				$error = self::run( "ALTER TABLE `{$t}` ADD {$fk}" );
				if ( '' !== $error && false === stripos( $error, 'duplicate' ) ) {
					$problems[] = sprintf( /* translators: 1: table, 2: error */ __( 'A link between tables could not be put back on %1$s: %2$s', 'lifeboat-backup' ), $t, substr( $error, 0, 200 ) );
				}
			}
		}
		self::end_restore();
		wp_cache_flush();
		return $problems;
	}

	private static function switch_tables( array $tables, array $st ) {
		$moves = array();
		foreach ( $tables as $t ) {
			$old = self::working( $t, self::OLD );
			self::run( "DROP TABLE IF EXISTS `{$old}`" ); // Left by an earlier restore.
			if ( self::table_exists( $t ) ) {
				$moves[] = "`{$t}` TO `{$old}`";
			}
			$moves[] = '`' . self::working( $t ) . "` TO `{$t}`";
		}
		$error = self::run( 'RENAME TABLE ' . implode( ', ', $moves ) ); // MySQL does all of it or none of it.
		$todo  = array();
		foreach ( $tables as $t ) {
			if ( self::table_exists( self::working( $t ) ) || ! self::table_exists( $t ) ) {
				$todo[] = $t;
			}
		}
		if ( ! $todo ) {
			return;
		}
		if ( self::dbh() ) {
			throw new RuntimeException( sprintf( __( 'The restored tables could not be put in place, so the live database was left unchanged. The database said: %s', 'lifeboat-backup' ), substr( $error, 0, 300 ) ) );
		}
		// Other databases may not know RENAME TABLE: copy the rows instead, and check the result.
		foreach ( $todo as $t ) {
			$tmp = self::working( $t );
			if ( ! self::table_exists( $tmp ) ) {
				continue;
			}
			$expected = self::count_rows( $tmp );
			self::run( "DROP TABLE IF EXISTS `{$t}`" );
			$error = self::run( $st['creates'][ $t ] );
			$error = $error ? $error : self::run( "INSERT INTO `{$t}` SELECT * FROM `{$tmp}`" );
			$got   = self::table_exists( $t ) ? self::count_rows( $t ) : -1;
			if ( $got < $expected ) {
				throw new RuntimeException( sprintf( 'Table %1$s has %2$d rows after restore, expected %3$d. Error: %4$s', $t, $got, $expected, $error ) );
			}
			self::run( "DROP TABLE IF EXISTS `{$tmp}`" );
		}
	}

	/** Names stored inside the tables that begin with the table prefix: user roles and permissions. */
	private static function rename_prefixed( array $st, array $tables ) {
		global $wpdb;
		$to   = $wpdb->base_prefix;
		$from = isset( $st['from'] ) ? (string) $st['from'] : $to;
		if ( '' === $from || $from === $to ) {
			return;
		}
		foreach ( $tables as $t ) {
			$is_options = (bool) preg_match( '/^' . preg_quote( $to, '/' ) . '(\d+_)?options$/D', $t );
			if ( ! $is_options && $t !== $to . 'usermeta' ) {
				continue;
			}
			$tmp   = self::working( $t );
			$col   = $is_options ? 'option_name' : 'meta_key';
			$names = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT `{$col}` FROM `{$tmp}` WHERE `{$col}` LIKE %s", $wpdb->esc_like( $from ) . ( $is_options ? '%user_roles' : '%' ) ) ); // phpcs:ignore
			foreach ( (array) $names as $name ) {
				if ( 0 === strpos( $name, $from ) ) {
					$wpdb->query( $wpdb->prepare( "UPDATE `{$tmp}` SET `{$col}` = %s WHERE `{$col}` = %s", $to . substr( $name, strlen( $from ) ), $name ) ); // phpcs:ignore
				}
			}
		}
	}

	/** Write what must survive the restore into the rebuilt options table. */
	private static function carry_over( $keep_url ) {
		global $wpdb;
		$tmp  = self::working( $wpdb->options );
		$keep = (array) $wpdb->get_results( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE 'lifeboat\\_%'" . ( $keep_url ? " OR option_name IN ('siteurl','home')" : '' ), ARRAY_A ); // phpcs:ignore
		$wpdb->query( "DELETE FROM `{$tmp}` WHERE option_name LIKE 'lifeboat\\_%'" ); // phpcs:ignore
		foreach ( $keep as $o ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM `{$tmp}` WHERE option_name = %s", $o['option_name'] ) ); // phpcs:ignore
			if ( false === $wpdb->insert( $tmp, $o ) ) { // phpcs:ignore
				throw new RuntimeException( sprintf( __( 'The setting %s could not be carried over, so the live database was left unchanged.', 'lifeboat-backup' ), $o['option_name'] ) );
			}
		}
		// Keep Lifeboat active even if the backup predates it.
		$active   = (array) get_option( 'active_plugins', array() );
		$restored = maybe_unserialize( $wpdb->get_var( "SELECT option_value FROM `{$tmp}` WHERE option_name = 'active_plugins'" ) ); // phpcs:ignore
		$restored = is_array( $restored ) ? $restored : array();
		$me       = plugin_basename( LIFEBOAT_FILE );
		if ( in_array( $me, $active, true ) && ! in_array( $me, $restored, true ) ) {
			$restored[] = $me;
			$wpdb->update( $tmp, array( 'option_value' => maybe_serialize( $restored ) ), array( 'option_name' => 'active_plugins' ) ); // phpcs:ignore
		}
		// Addresses of pages are worked out again for this site.
		$wpdb->query( "DELETE FROM `{$tmp}` WHERE option_name = 'rewrite_rules'" ); // phpcs:ignore
	}

	/** Remove leftovers of an interrupted restore. */
	public static function drop_temp_tables() {
		global $wpdb;
		// By name, not from the job: a cut-off request may have made tables it had no time to note down.
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::TMP . $wpdb->base_prefix ) . '%' ) ) as $t ) {
			self::run( 'DROP TABLE IF EXISTS `' . str_replace( '`', '``', $t ) . '`' );
		}
	}
}
