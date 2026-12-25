<?php
/**
 * Restore job: fetch (download from cloud if needed) → verify checksums → database into
 * temporary tables → swap → files → done. Resumable like backups.
 *
 * A single-file backup is read in place: nothing is unpacked to disk first.
 *
 * @package Lifeboat_Backup
 */

defined( 'ABSPATH' ) || exit;

class Lifeboat_Restore {

	/** Parts that hold running code: replaced in one go at the end. */
	const STAGED = array( 'plugins', 'themes', 'core' );

	/**
	 * @param string $key Decryption key for an encrypted backup (raw, 32 bytes) or ''.
	 */
	public static function create_job( $backup_id, array $components, $source, $keep_url = true, $key = '' ) {
		return array(
			'type'       => 'restore',
			'id'         => 'restore-' . gmdate( 'Ymd-His' ),
			'backup'     => $backup_id,
			'components' => array_values( array_intersect( Lifeboat_Settings::COMPONENTS, $components ) ),
			'source'     => $source,
			'keep_url'   => (bool) $keep_url,
			'mode'       => 'rush',
			'status'     => 'running',
			'step'       => 'fetch',
			'started'    => time(),
			'message'    => __( 'Preparing restore…', 'lifeboat-backup' ),
			'percent'    => 1,
			'queue'      => array(),
			'dl'         => array( 'i' => 0, 'session' => null, 'retries' => 0 ),
			'db'         => array( 'mi' => 0, 'tables' => array() ),
			'files'      => array( 'pi' => 0, 'mi' => 0, 'tar' => array(), 'count' => 0, 'failed' => 0 ),
			'warnings'   => array(),
			'vault'      => '' !== (string) $key ? Lifeboat_Crypto::encrypt( $key ) : '',
		);
	}

	/** Key for an encrypted part ('' for a plain one). Held in the job, so it survives the database swap. */
	private static function key( array $job, array $part ) {
		if ( empty( $part['enc'] ) ) {
			return '';
		}
		$k = empty( $job['vault'] ) ? '' : Lifeboat_Crypto::decrypt( $job['vault'] );
		if ( 32 !== strlen( $k ) ) {
			throw new RuntimeException( __( 'This backup is encrypted. Start the restore again and enter its encryption password.', 'lifeboat-backup' ) );
		}
		return $k;
	}

	/** Name of the database part ("database.sql.gz", or "database.sql.gz.enc" when encrypted). */
	private static function db_part( array $job ) {
		foreach ( $job['parts'] as $name => $p ) {
			if ( 'db' === $p['component'] ) {
				return $name;
			}
		}
		return '';
	}

	private static function dir( array $job ) {
		return Lifeboat_History::local_dir( $job['backup'] );
	}

	/** File that holds a part: the part itself, or the single backup file. */
	private static function path( array $job, $name ) {
		return self::dir( $job ) . '/' . ( empty( $job['bundle'] ) ? $name : $job['bundle'] );
	}

	private static function read_member( array $job, $name, $index, callable $sink ) {
		$part                = $job['parts'][ $name ];
		list( $start, $end ) = Lifeboat_Archive_Reader::member_range( $part, $index );
		$at                  = isset( $part['at'] ) ? (int) $part['at'] : 0;
		Lifeboat_Archive_Reader::read_member( self::path( $job, $name ), $start, $end, $sink, self::key( $job, $part ), $at, $at ? (int) $part['size'] : 0 );
	}

	public static function step( array &$job, $deadline ) {
		while ( 'running' === $job['status'] && microtime( true ) < $deadline ) {
			switch ( $job['step'] ) {
				case 'fetch':
					self::fetch( $job );
					break;
				case 'download':
					self::download( $job, $deadline );
					if ( ! empty( $job['retry_at'] ) ) {
						return;
					}
					break;
				case 'verify':
					self::verify( $job, $deadline );
					break;
				case 'db':
					self::db( $job, $deadline );
					break;
				case 'swap':
					$job['message']        = __( 'Switching to the restored database…', 'lifeboat-backup' );
					$job['db']['swapping'] = true; // Saved first: if this is cut off, the next request knows how far it got.
					Lifeboat_Runner::save( $job );
					foreach ( Lifeboat_DB::swap_in( $job['db'], $job['keep_url'] ) as $problem ) {
						$job['warnings'][] = $problem;
					}
					$job['db']   = array( 'mi' => $job['db']['mi'], 'tables' => array(), 'statements' => isset( $job['db']['statements'] ) ? $job['db']['statements'] : 0 );
					$job['step'] = 'files';
					Lifeboat_Runner::checkpoint( $job );
					break;
				case 'files':
					self::files( $job, $deadline );
					break;
				case 'place':
					self::place( $job );
					break;
				case 'done':
					$job['status']   = 'done';
					$job['percent']  = 100;
					$job['finished'] = time();
					$job['problems'] = $job['files']['failed'];
					$job['message']  = $job['problems']
						/* translators: %s: number of files */
						? sprintf( _n( 'The restore finished, but %s file could not be written. Check the folder permissions, then restore again.', 'The restore finished, but %s files could not be written. Check the folder permissions, then restore again.', $job['problems'], 'lifeboat-backup' ), number_format_i18n( $job['problems'] ) )
						: sprintf( __( 'Restore complete in %s.', 'lifeboat-backup' ), human_time_diff( $job['started'], $job['finished'] ) );
					Lifeboat_Util::rrmdir( self::staging( $job ) );
					self::refresh_site();
					Lifeboat_History::sync_local();
					Lifeboat_Plugin::notify( $job );
					break;
				default:
					throw new RuntimeException( 'Unknown step ' . $job['step'] );
			}
		}
	}

	/** Work out which archive parts are needed and which must be downloaded. */
	private static function fetch( array &$job ) {
		$entry = Lifeboat_History::get( $job['backup'] );
		$dir   = self::dir( $job );
		wp_mkdir_p( $dir );
		Lifeboat_Util::protect_dir( $dir );
		if ( ! $entry ) {
			throw new RuntimeException( __( 'Backup not found.', 'lifeboat-backup' ) );
		}
		$job['bundle'] = isset( $entry['bundle'] ) ? $entry['bundle'] : '';
		$queue         = array();
		foreach ( $entry['files'] as $name => $f ) {
			if ( ! $job['bundle'] && ! in_array( $f['component'], $job['components'], true ) ) {
				continue;
			}
			$local = $dir . '/' . $name;
			if ( is_file( $local ) && filesize( $local ) === (int) $f['size'] ) {
				continue;
			}
			$queue[] = $name;
		}
		if ( ! $job['bundle'] && ! is_file( $dir . '/manifest.json' ) ) {
			array_unshift( $queue, 'manifest.json' );
		}
		if ( $queue ) {
			$src = 'local' === $job['source'] ? self::pick_source( $entry ) : $job['source'];
			if ( ! $src || empty( $entry['remote'][ $src ] ) ) {
				throw new RuntimeException( __( 'Some backup files are missing locally and no cloud copy is available.', 'lifeboat-backup' ) );
			}
			$job['source'] = $src;
		}
		$job['queue'] = $queue;
		$job['step']  = $queue ? 'download' : 'verify';
	}

	private static function pick_source( array $entry ) {
		foreach ( array_keys( (array) $entry['remote'] ) as $d ) {
			$dest = Lifeboat_Destination::get( $d );
			if ( $dest && $dest->is_connected() ) {
				return $d;
			}
		}
		return '';
	}

	private static function download( array &$job, $deadline ) {
		unset( $job['retry_at'] );
		$entry = Lifeboat_History::get( $job['backup'] );
		$dest  = Lifeboat_Destination::get( $job['source'] );
		$dl    =& $job['dl'];
		while ( microtime( true ) < $deadline ) {
			if ( $dl['i'] >= count( $job['queue'] ) ) {
				$job['step'] = 'verify';
				return;
			}
			$name = $job['queue'][ $dl['i'] ];
			$rid  = isset( $entry['remote'][ $job['source'] ][ $name ] ) ? $entry['remote'][ $job['source'] ][ $name ] : '';
			$size = 'manifest.json' === $name ? (int) ( isset( $entry['manifest_size'] ) ? $entry['manifest_size'] : 0 ) : (int) $entry['files'][ $name ]['size'];
			if ( ! $rid || ! $size ) {
				throw new RuntimeException( sprintf( __( '%1$s is not available on %2$s.', 'lifeboat-backup' ), $name, $dest->label() ) );
			}
			$job['message'] = sprintf( __( 'Downloading %1$s from %2$s…', 'lifeboat-backup' ), $name, $dest->label() );
			try {
				$s      = (array) $dl['session'];
				$before = isset( $s['offset'] ) ? (int) $s['offset'] : 0;
				$done   = $dest->download_chunk( $s, $rid, self::dir( $job ) . '/' . $name, $size );
				if ( isset( $s['offset'] ) && $s['offset'] > $before ) {
					$dl['retries'] = 0; // It is moving: only failures in a row count.
				}
				$dl['session'] = $s;
				$job['percent'] = 2 + (int) ( 28 * ( $dl['i'] + ( isset( $s['offset'] ) ? $s['offset'] / $size : 0 ) ) / max( 1, count( $job['queue'] ) ) );
				if ( $done ) {
					if ( 'manifest.json' !== $name && ! empty( $entry['files'][ $name ]['sha1'] ) && sha1_file( self::dir( $job ) . '/' . $name ) !== $entry['files'][ $name ]['sha1'] ) {
						throw new RuntimeException( sprintf( __( '%s failed its checksum after download. The cloud copy may be damaged.', 'lifeboat-backup' ), $name ) );
					}
					$dl['i']++;
					$dl['session'] = null;
					$dl['retries'] = 0;
				}
			} catch ( Lifeboat_Remote_Exception $e ) {
				$dl['retries']++;
				if ( $dl['retries'] > 6 || ! $e->retry ) {
					throw $e;
				}
				$job['retry_at'] = time() + 20 * $dl['retries'];
				$job['message']  = $e->getMessage();
				return;
			}
		}
	}

	/** Check every archive that will be restored before anything on the site changes. */
	private static function verify( array &$job, $deadline ) {
		if ( ! isset( $job['verify'] ) ) {
			self::load_manifest( $job );
			$job['verify'] = 0;
		}
		$names = array_keys( $job['parts'] );
		while ( $job['verify'] < count( $names ) ) {
			$name = $names[ $job['verify'] ];
			$p    = $job['parts'][ $name ];
			if ( '' !== $p['sha1'] && Lifeboat_Bundle::sha1_range( self::path( $job, $name ), isset( $p['at'] ) ? $p['at'] : 0, $p['size'] ) !== $p['sha1'] ) {
				throw new RuntimeException( sprintf( __( '%s in this backup is damaged, so nothing was restored.', 'lifeboat-backup' ), $name ) );
			}
			$job['verify']++;
			$job['message'] = sprintf( __( 'Checking the backup file… %1$d of %2$d', 'lifeboat-backup' ), $job['verify'], count( $names ) );
			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}
		if ( $job['verify'] < count( $names ) ) {
			return;
		}
		$dir = self::dir( $job );
		if ( ! is_file( $dir . '/manifest.json' ) ) {
			Lifeboat_Util::write_json( $dir . '/manifest.json', Lifeboat_Bundle::manifest( self::path( $job, '' ) ) ); // A complete copy now lives here.
		}
		$job['step'] = self::db_part( $job ) ? 'db' : 'files';
	}

	private static function load_manifest( array &$job ) {
		$file  = empty( $job['bundle'] ) ? self::dir( $job ) . '/manifest.json' : self::path( $job, '' );
		$m     = empty( $job['bundle'] ) ? Lifeboat_Util::read_json( $file ) : Lifeboat_Bundle::manifest( $file );
		$entry = Lifeboat_History::get( $job['backup'] );
		if ( ! $m || empty( $m['parts'] ) ) {
			throw new RuntimeException( __( 'The backup manifest is missing or damaged.', 'lifeboat-backup' ) );
		}
		// The fingerprint was kept on this site when the backup was made. A file that was swapped in
		// the cloud meanwhile doesn't have it.
		if ( $entry && ! empty( $entry['manifest_sha256'] ) && ! hash_equals( $entry['manifest_sha256'], Lifeboat_Bundle::fingerprint( $file, ! empty( $job['bundle'] ) ) ) ) {
			throw new RuntimeException( __( 'This file is not the backup this site made: it was changed after it was stored. Nothing was restored.', 'lifeboat-backup' ) );
		}
		$job['imported']   = $entry && ! empty( $entry['imported'] );
		$job['db']['from'] = isset( $m['prefix'] ) ? (string) $m['prefix'] : '';
		$parts = array();
		foreach ( $m['parts'] as $name => $p ) {
			if ( $entry && ! empty( $entry['encryption'] ) && empty( $p['enc'] ) ) {
				throw new RuntimeException( __( 'This backup should be encrypted, but the file is not. It was changed after it was made, so nothing was restored.', 'lifeboat-backup' ) );
			}
			if ( in_array( $p['component'], $job['components'], true ) ) {
				$parts[ $name ] = array(
					'component' => $p['component'],
					'members'   => $p['members'],
					'size'      => $p['size'],
					'sha1'      => isset( $p['sha1'] ) ? (string) $p['sha1'] : '',
				);
				if ( isset( $p['at'] ) && ! empty( $job['bundle'] ) ) {
					$parts[ $name ]['at'] = (int) $p['at'];
				}
				if ( ! empty( $p['enc'] ) ) {
					$parts[ $name ]['enc']        = true;
					$parts[ $name ]['plain_size'] = $p['plain_size'];
				}
			}
		}
		$job['parts'] = $parts;
		// Database first, then files in a stable order.
		$order = array_flip( Lifeboat_Settings::COMPONENTS );
		uasort(
			$job['parts'],
			function ( $a, $b ) use ( $order ) {
				return $order[ $a['component'] ] - $order[ $b['component'] ];
			}
		);
	}

	private static function db( array &$job, $deadline ) {
		$name = self::db_part( $job );
		if ( ! $name ) {
			$job['step'] = 'files';
			return;
		}
		$part           = $job['parts'][ $name ];
		$n              = count( $part['members'] );
		$job['message'] = $job['db']['mi'] ? $job['message'] : __( 'Restoring database…', 'lifeboat-backup' );
		Lifeboat_DB::begin_restore( $job['db'] );
		while ( $job['db']['mi'] < $n && microtime( true ) < $deadline ) {
			if ( ! Lifeboat_DB::begin_member( $job['db'], $job['db']['mi'] ) ) {
				Lifeboat_DB::drop_temp_tables();
				$job['db'] = array( 'mi' => 0, 'tables' => array(), 'from' => $job['db']['from'] );
				Lifeboat_Runner::save( $job );
				continue;
			}
			Lifeboat_Runner::save( $job );
			self::read_member(
				$job,
				$name,
				$job['db']['mi'],
				function ( $data ) use ( &$job ) {
					Lifeboat_DB::restore_member( $job['db'], $data );
				}
			);
			$job['db']['mi']++;
			Lifeboat_Runner::checkpoint( $job );
			$job['percent'] = 30 + (int) ( 35 * $job['db']['mi'] / max( 1, $n ) );
			$job['message'] = sprintf( __( 'Restoring database… %s statements', 'lifeboat-backup' ), number_format_i18n( isset( $job['db']['statements'] ) ? $job['db']['statements'] : 0 ) );
		}
		Lifeboat_DB::end_restore();
		if ( $job['db']['mi'] >= $n ) {
			if ( empty( $job['db']['tables'] ) ) {
				throw new RuntimeException( __( 'The database backup contained no tables.', 'lifeboat-backup' ) );
			}
			$job['step'] = 'swap';
		}
	}

	private static function files( array &$job, $deadline ) {
		$names = array_values(
			array_filter(
				array_keys( $job['parts'] ),
				function ( $n ) use ( $job ) {
					return 'db' !== $job['parts'][ $n ]['component'];
				}
			)
		);
		$f =& $job['files'];
		$roots = Lifeboat_Backup::roots();
		$self  = wp_normalize_path( untrailingslashit( LIFEBOAT_DIR ) );
		$bdir  = wp_normalize_path( Lifeboat_Util::backup_dir() );
		$config = wp_normalize_path( ABSPATH . 'wp-config.php' );
		while ( microtime( true ) < $deadline ) {
			if ( $f['pi'] >= count( $names ) ) {
				$job['step'] = 'place';
				return;
			}
			$name = $names[ $f['pi'] ];
			$part = $job['parts'][ $name ];
			$root = $roots[ $part['component'] ];
			if ( $f['mi'] >= count( $part['members'] ) ) {
				$f['pi']++;
				$f['mi']  = 0;
				$f['tar'] = array();
				continue;
			}
			// Never overwrite Lifeboat itself (it is running) or wp-config.php (database credentials).
			// Some disks treat upper and lower case as the same.
			$foreign = ! empty( $job['imported'] ) && 'uploads' === $part['component'];
			$filter  = function ( $rel ) use ( $root, $self, $bdir, $config, $foreign, &$job ) {
				$abs = $root . '/' . $rel;
				if ( 0 === stripos( $abs . '/', $self . '/' ) || 0 === stripos( $abs . '/', $bdir . '/' ) || 0 === strcasecmp( $abs, $config ) ) {
					return false;
				}
				if ( $foreign && preg_match( '/\.(php\d?|phtml|phar|pht|phps)(\.|$)|(^|\/)\.(htaccess|user\.ini)$/i', $rel ) ) {
					$job['warnings']['php'] = __( 'Programs and server settings inside the Uploads folder of this imported backup were left out: they do not belong there.', 'lifeboat-backup' );
					return false;
				}
				return true;
			};
			// Code is unpacked next to the site first and moved in at the end, in one go: a site can't
			// run on half-replaced plugins.
			$staged = in_array( $part['component'], self::STAGED, true );
			$x      = new Lifeboat_Tar_Extractor( $f['tar'], $staged ? self::staging( $job ) . '/' . $part['component'] : $root, $filter );
			self::read_member( $job, $name, $f['mi'], array( $x, 'feed' ) );
			$x->finish_slice();
			$f['count'] += $x->files;
			self::not_written( $job, $x->failed );
			$f['mi']++;
			Lifeboat_Runner::checkpoint( $job );
			$job['percent'] = 65 + (int) ( 34 * ( $f['pi'] + $f['mi'] / max( 1, count( $part['members'] ) ) ) / max( 1, count( $names ) ) );
			$job['message'] = sprintf( __( 'Restoring files: %1$s (%2$s files so far)', 'lifeboat-backup' ), $name, number_format_i18n( $f['count'] ) );
		}
	}

	/** Folder for unpacked code, on the same disk as the site. */
	private static function staging( array $job ) {
		return Lifeboat_Util::backup_dir() . '/' . sanitize_file_name( $job['id'] );
	}

	private static function not_written( array &$job, array $names ) {
		foreach ( $names as $name ) {
			if ( ++$job['files']['failed'] <= 10 ) {
				/* translators: %s: file name */
				$job['warnings'][] = sprintf( __( 'Could not write %s', 'lifeboat-backup' ), $name );
			}
		}
	}

	/** Move the unpacked plugins, themes and WordPress files into place. Can be repeated: only what is left is moved. */
	private static function place( array &$job ) {
		$job['message'] = __( 'Putting plugins and themes in place…', 'lifeboat-backup' );
		$roots          = Lifeboat_Backup::roots();
		foreach ( self::STAGED as $comp ) {
			$from = self::staging( $job ) . '/' . $comp;
			if ( ! is_dir( $from ) ) {
				continue;
			}
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $from, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
			foreach ( $it as $f ) {
				$rel = substr( wp_normalize_path( $f->getPathname() ), strlen( wp_normalize_path( $from ) ) + 1 );
				$to  = $roots[ $comp ] . '/' . $rel;
				if ( $f->isDir() ) {
					wp_mkdir_p( $to );
				} elseif ( is_dir( $to ) || ( ! @rename( $f->getPathname(), $to ) && ! @copy( $f->getPathname(), $to ) ) ) { // phpcs:ignore
					self::not_written( $job, array( $rel ) );
				}
			}
		}
		$job['step'] = 'done';
	}

	/** Everything WordPress and the other Prasat plugins remember about the old files and database. */
	private static function refresh_site() {
		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset(); // phpcs:ignore
		}
		wp_cache_flush();
		if ( class_exists( 'Slipstream_Cache' ) ) {
			Slipstream_Cache::write_config();
			Slipstream_Cache::purge_all();
		}
		do_action( 'lifeboat_restored' );
	}

	public static function cleanup( array $job ) {
		Lifeboat_Util::rrmdir( self::staging( $job ) );
		if ( in_array( 'db', $job['components'], true ) ) {
			Lifeboat_DB::drop_temp_tables();
		}
		// A download that never became a complete local copy only wastes disk space.
		if ( ! empty( $job['bundle'] ) && ! empty( $job['queue'] ) && ! Lifeboat_History::has_local( $job['backup'] ) ) {
			Lifeboat_Util::rrmdir( self::dir( $job ) );
		}
	}
}
