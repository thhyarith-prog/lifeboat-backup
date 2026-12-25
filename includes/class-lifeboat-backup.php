<?php
/**
 * The backup job: database → files (per component, split into parts) → checksums and manifest →
 * uploads to each destination → retention → done. Every step is resumable.
 *
 * @package Lifeboat_Backup
 */

defined( 'ABSPATH' ) || exit;

class Lifeboat_Backup {

	const FILE_COMPONENTS = array( 'plugins', 'themes', 'uploads', 'others', 'core' );
	const READ            = 4194304;

	public static function create_job( $trigger, $mode, ?array $components = null, ?array $destinations = null ) {
		$components   = array_values( array_intersect( Lifeboat_Settings::COMPONENTS, null === $components ? (array) Lifeboat_Settings::get( 'components' ) : $components ) );
		$destinations = null === $destinations ? (array) Lifeboat_Settings::get( 'destinations' ) : $destinations;
		$ready        = array();
		$lost         = array();
		foreach ( $destinations as $d ) {
			$dest = Lifeboat_Destination::get( $d );
			if ( $dest && $dest->is_connected() ) {
				$ready[] = $d;
			} elseif ( $dest ) {
				/* translators: %s: cloud storage name */
				$lost[ $d ] = sprintf( __( '%s is no longer connected, so nothing was sent there. Open Lifeboat → Cloud storage and connect it again.', 'lifeboat-backup' ), $dest->label() );
			}
		}
		$destinations = $ready;
		$vault = Lifeboat_Vault::params();
		if ( $vault ) {
			$key          = Lifeboat_Vault::site_key();
			$vault['key'] = $key ? Lifeboat_Crypto::encrypt( $key ) : '';
		}
		return array(
			'type'         => 'backup',
			'id'           => gmdate( 'Y-m-d-His' ) . '-' . strtolower( wp_generate_password( 6, false ) ),
			'trigger'      => $trigger,
			'mode'         => 'rush' === $mode ? 'rush' : 'easy',
			'components'   => $components,
			'destinations' => $destinations,
			'status'       => 'running',
			'step'         => 'prepare',
			'started'      => time(),
			'message'      => __( 'Preparing…', 'lifeboat-backup' ),
			'percent'      => 1,
			'parts'        => array(),
			'db'           => array(),
			'ci'           => 0,
			'scan'         => null,
			'upload'       => array( 'qi' => 0, 'session' => null, 'retries' => 0 ),
			'remote'       => array(),
			'warnings'     => array_values( $lost ),
			'failed_dest'  => $lost,
			'missed'       => 0,
			'vault'        => $vault,
		);
	}

	public static function dir( array $job ) {
		return Lifeboat_History::local_dir( $job['id'] );
	}

	public static function step( array &$job, $deadline ) {
		while ( 'running' === $job['status'] && microtime( true ) < $deadline ) {
			switch ( $job['step'] ) {
				case 'prepare':
					self::prepare( $job );
					break;
				case 'db':
					self::db( $job, $deadline );
					break;
				case 'files':
					self::files( $job, $deadline );
					break;
				case 'encrypt':
					self::encrypt( $job, $deadline );
					break;
				case 'manifest':
					self::manifest( $job, $deadline );
					break;
				case 'pack':
					self::pack( $job, $deadline );
					break;
				case 'upload':
					self::upload( $job, $deadline );
					if ( ! empty( $job['retry_at'] ) ) {
						return; // Back off; the runner resumes later.
					}
					break;
				case 'retention':
					self::retention( $job );
					break;
				case 'done':
					self::finish( $job );
					break;
				default:
					throw new RuntimeException( 'Unknown step ' . $job['step'] );
			}
		}
	}

	private static function prepare( array &$job ) {
		$dir = self::dir( $job );
		if ( ! wp_mkdir_p( $dir ) ) {
			throw new RuntimeException( __( 'Cannot create the backup folder. Check that wp-content is writable.', 'lifeboat-backup' ) );
		}
		Lifeboat_Util::protect_dir( $dir );
		if ( ! empty( $job['vault'] ) && ( empty( $job['vault']['key'] ) || ! Lifeboat_Vault::available() ) ) {
			throw new RuntimeException( __( 'Backup encryption is on, but its password needs to be entered again on this site (Schedule & settings → Encryption). No unencrypted backup was made.', 'lifeboat-backup' ) );
		}
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false; // phpcs:ignore
		if ( false !== $free && $free < 104857600 ) {
			throw new RuntimeException( sprintf( __( 'Only %s of disk space left. Free up space or turn off local copies.', 'lifeboat-backup' ), Lifeboat_Util::bytes( $free ) ) );
		}
		// The last backup of the same parts shows how much room this one needs.
		foreach ( Lifeboat_History::all() as $e ) {
			if ( empty( $e['imported'] ) && array_values( $e['components'] ) === $job['components'] ) {
				if ( false !== $free && $free < $e['size'] * 1.05 ) {
					throw new RuntimeException( sprintf( /* translators: 1: free space, 2: size of the last backup */ __( 'Only %1$s of disk space left, and the last backup of the same parts took %2$s. Free up space, or keep fewer copies on this server.', 'lifeboat-backup' ), Lifeboat_Util::bytes( $free ), Lifeboat_Util::bytes( $e['size'] ) ) );
				}
				break;
			}
		}
		$job['step'] = in_array( 'db', $job['components'], true ) ? 'db' : 'files';
	}

	/** Something could not be put in the backup: say so, instead of calling it complete. */
	private static function miss( array &$job, $message, $counts = true ) {
		if ( $counts ) {
			$job['missed'] = ( isset( $job['missed'] ) ? (int) $job['missed'] : 0 ) + 1;
		}
		if ( count( $job['warnings'] ) < 50 ) {
			$job['warnings'][] = $message;
		}
	}

	/* ============================================================ database */

	private static function db( array &$job, $deadline ) {
		if ( ! isset( $job['parts']['database.sql.gz'] ) ) {
			$job['parts']['database.sql.gz'] = array(
				'component' => 'db',
				'file'      => 'database.sql.gz',
			);
		}
		if ( ! empty( $job['attempts'] ) && $job['attempts'] > 1 ) {
			// The last try was cut off, perhaps by very large rows: read fewer at a time.
			$job['db']['limit'] = max( 5, intdiv( isset( $job['db']['limit'] ) ? (int) $job['db']['limit'] : Lifeboat_DB::BATCH, 4 ) );
		}
		$part =& $job['parts']['database.sql.gz'];
		$ws   = self::writer_state( $job, $part );
		$w    = new Lifeboat_Archive_Writer( $ws, self::level( $job ) );
		try {
			$done = Lifeboat_DB::dump_step( $job['db'], $w, $deadline, 'easy' === $job['mode'] );
		} finally {
			$w->close();
			self::merge_writer( $part, $ws );
			unset( $part );
		}
		$t = count( $job['db']['tables'] );
		$job['message'] = sprintf( __( 'Database: table %1$d of %2$d (%3$s rows)', 'lifeboat-backup' ), min( $t, $job['db']['ti'] + 1 ), $t, number_format_i18n( $job['db']['rows'] ) );
		$job['percent'] = 2 + (int) ( 13 * ( $t ? $job['db']['ti'] / $t : 1 ) );
		if ( $done ) {
			foreach ( isset( $job['db']['skipped'] ) ? $job['db']['skipped'] : array() as $name ) {
				/* translators: %s: table name */
				self::miss( $job, sprintf( __( 'Table %s could not be read and is not in this backup.', 'lifeboat-backup' ), $name ) );
			}
			if ( Lifeboat_DB::triggers() ) {
				self::miss( $job, __( 'This database uses triggers, which are not part of backups.', 'lifeboat-backup' ), false );
			}
			$job['step'] = 'files';
		}
	}

	/** Writer state for a part: absolute path plus the gzip members written so far. */
	private static function writer_state( array $job, array $part ) {
		$ws = array( 'file' => self::dir( $job ) . '/' . $part['file'] );
		if ( ! empty( $part['members'] ) ) {
			$ws['members'] = $part['members'];
			$ws['raw']     = $part['raw'];
			$ws['size']    = $part['size'];
		}
		return $ws;
	}

	private static function merge_writer( array &$part, array $ws ) {
		$part['members'] = $ws['members'];
		$part['raw']     = $ws['raw'];
		$part['size']    = isset( $ws['size'] ) ? $ws['size'] : 0;
	}

	private static function level( array $job ) {
		return 'rush' === $job['mode'] ? 4 : 1;
	}

	/* =============================================================== files */

	public static function roots() {
		$up = wp_upload_dir( null, false );
		return array(
			'plugins' => wp_normalize_path( WP_PLUGIN_DIR ),
			'themes'  => wp_normalize_path( get_theme_root() ),
			'uploads' => wp_normalize_path( $up['basedir'] ),
			'others'  => wp_normalize_path( WP_CONTENT_DIR ),
			'core'    => wp_normalize_path( untrailingslashit( ABSPATH ) ),
		);
	}

	private static function file_components( array $job ) {
		return array_values( array_intersect( self::FILE_COMPONENTS, $job['components'] ) );
	}

	private static function files( array &$job, $deadline ) {
		$comps = self::file_components( $job );
		if ( $job['ci'] >= count( $comps ) ) {
			$job['step'] = empty( $job['vault'] ) ? 'manifest' : 'encrypt';
			return;
		}
		$comp = $comps[ $job['ci'] ];
		$root = self::roots()[ $comp ];
		if ( null === $job['scan'] ) {
			$job['scan'] = array(
				'comp'  => $comp,
				'stack' => array( '' ),
				'list'  => '.list-' . $comp . '.txt',
				'count' => 0,
				'bytes' => 0,
				'phase' => is_dir( $root ) ? 'scan' : 'done',
				'pos'   => 0,
				'cur'   => null,
				'part'  => 1,
				'done_files' => 0,
			);
			@unlink( self::dir( $job ) . '/' . $job['scan']['list'] ); // phpcs:ignore
		}
		$sc =& $job['scan'];
		if ( 'scan' === $sc['phase'] ) {
			self::scan( $job, $root, $deadline );
			$job['message'] = sprintf( __( 'Listing %1$s files… %2$s found', 'lifeboat-backup' ), self::label( $comp ), number_format_i18n( $sc['count'] ) );
			return;
		}
		if ( 'archive' === $sc['phase'] ) {
			self::archive( $job, $root, $deadline );
			$share          = 70 / max( 1, count( $comps ) );
			$job['percent'] = (int) ( 15 + $share * $job['ci'] + $share * ( $sc['count'] ? $sc['done_files'] / $sc['count'] : 1 ) );
			$job['message'] = sprintf( __( 'Archiving %1$s: %2$s of %3$s files', 'lifeboat-backup' ), self::label( $comp ), number_format_i18n( $sc['done_files'] ), number_format_i18n( $sc['count'] ) );
			return;
		}
		$list        = self::dir( $job ) . '/' . $sc['list'];
		$job['scan'] = null;
		$job['ci']++;
		Lifeboat_Runner::checkpoint( $job ); // First: a job that still points at this list could not go on without it.
		@unlink( $list ); // phpcs:ignore
	}

	public static function label( $comp ) {
		$l = array(
			'db'      => __( 'Database', 'lifeboat-backup' ),
			'plugins' => __( 'Plugins', 'lifeboat-backup' ),
			'themes'  => __( 'Themes', 'lifeboat-backup' ),
			'uploads' => __( 'Uploads', 'lifeboat-backup' ),
			'others'  => __( 'Other content', 'lifeboat-backup' ),
			'core'    => __( 'WordPress core', 'lifeboat-backup' ),
		);
		return isset( $l[ $comp ] ) ? $l[ $comp ] : $comp;
	}

	/** Paths excluded from a component (other components, backup folders, user patterns). */
	private static function excluded( $comp, $abs, $is_dir ) {
		static $cache = array();
		if ( ! isset( $cache[ $comp ] ) ) {
			$roots = self::roots();
			$skip  = array( wp_normalize_path( Lifeboat_Util::backup_dir() ), $roots['others'] . '/bastion-waf/quarantine' ); // Malware Bastion Security locked away stays out.
			if ( 'others' === $comp ) {
				$skip = array_merge( $skip, array( $roots['plugins'], $roots['themes'], $roots['uploads'] ) );
			}
			if ( 'core' === $comp ) {
				$skip[] = $roots['others'];
			}
			$cache[ $comp ] = array(
				'skip'     => $skip,
				'patterns' => (array) Lifeboat_Settings::get( 'exclude' ),
				'max'      => (int) Lifeboat_Settings::get( 'max_file_mb' ) * 1048576,
				'abspath'  => wp_normalize_path( ABSPATH ),
				'content'  => wp_normalize_path( WP_CONTENT_DIR ),
			);
		}
		$c = $cache[ $comp ];
		foreach ( $c['skip'] as $s ) {
			if ( $abs === $s || 0 === strpos( $abs, $s . '/' ) ) {
				return true;
			}
		}
		// Patterns match the path as seen from the site root, e.g. "wp-content/cache".
		if ( 0 === strpos( $abs, $c['content'] . '/' ) ) {
			$rel = 'wp-content/' . substr( $abs, strlen( $c['content'] ) + 1 );
		} else {
			$rel = 0 === strpos( $abs, $c['abspath'] ) ? substr( $abs, strlen( $c['abspath'] ) ) : $abs;
		}
		$base = basename( $abs );
		foreach ( $c['patterns'] as $p ) {
			$p = trim( $p, '/' );
			if ( '' === $p ) {
				continue;
			}
			if ( false !== strpos( $p, '*' ) ) {
				if ( fnmatch( $p, $base ) || fnmatch( $p, $rel ) ) {
					return true;
				}
			} elseif ( $rel === $p || 0 === strpos( $rel, $p . '/' ) || false !== strpos( '/' . $rel . '/', '/' . $p . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function scan( array &$job, $root, $deadline ) {
		$sc   =& $job['scan'];
		$list = fopen( self::dir( $job ) . '/' . $sc['list'], 'c+b' );
		$at   = isset( $sc['listed'] ) ? (int) $sc['listed'] : 0;
		// Lines after this point are from a slice that was cut off, and are about to be written again.
		if ( ! $list || ! ftruncate( $list, $at ) || 0 !== fseek( $list, $at ) ) {
			throw new RuntimeException( __( 'Could not write the list of files. Check free disk space and the permissions of the backup folder.', 'lifeboat-backup' ) );
		}
		$max  = (int) Lifeboat_Settings::get( 'max_file_mb' ) * 1048576;
		while ( $sc['stack'] && microtime( true ) < $deadline ) {
			$rel_dir = array_pop( $sc['stack'] );
			$abs_dir = '' === $rel_dir ? $root : $root . '/' . $rel_dir;
			$items   = @scandir( $abs_dir ); // phpcs:ignore
			if ( false === $items ) {
				self::miss( $job, sprintf( __( 'Could not read folder %s', 'lifeboat-backup' ), $abs_dir ) );
				continue;
			}
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$abs = $abs_dir . '/' . $item;
				$rel = '' === $rel_dir ? $item : $rel_dir . '/' . $item;
				$is_dir = is_dir( $abs );
				if ( self::excluded( $sc['comp'], $abs, $is_dir ) ) {
					continue;
				}
				if ( is_link( $abs ) ) {
					/* translators: %s: path */
					self::miss( $job, sprintf( __( '%s is a link to somewhere else and is not in this backup.', 'lifeboat-backup' ), $rel ) );
					continue;
				}
				if ( $is_dir ) {
					$sc['stack'][] = $rel;
					continue;
				}
				$size = @filesize( $abs ); // phpcs:ignore
				if ( false === $size || ! is_readable( $abs ) || false !== strpos( $rel, "\n" ) ) {
					self::miss( $job, sprintf( __( 'Skipped unreadable file %s', 'lifeboat-backup' ), $rel ) );
					continue;
				}
				if ( $max && $size > $max ) {
					self::miss( $job, sprintf( __( 'Skipped %1$s (%2$s, over the size limit)', 'lifeboat-backup' ), $rel, Lifeboat_Util::bytes( $size ) ), false ); // The owner's own setting.
					continue;
				}
				if ( $size > 8589934591 ) {
					self::miss( $job, sprintf( __( 'Skipped %s (larger than 8 GB)', 'lifeboat-backup' ), $rel ) );
					continue;
				}
				$line = $rel . "\t" . $size . "\n";
				if ( fwrite( $list, $line ) !== strlen( $line ) ) {
					throw new RuntimeException( __( 'Could not write the list of files. Check free disk space and the permissions of the backup folder.', 'lifeboat-backup' ) );
				}
				$sc['count']++;
				$sc['bytes'] += $size;
			}
		}
		$sc['listed'] = ftell( $list );
		fclose( $list );
		if ( ! $sc['stack'] ) {
			$sc['phase'] = $sc['count'] ? 'archive' : 'done';
		}
	}

	private static function part_name( $comp, $n ) {
		return $comp . ( $n > 1 ? '-' . $n : '' ) . '.tar.gz';
	}

	private static function archive( array &$job, $root, $deadline ) {
		$sc    =& $job['scan'];
		$dir   = self::dir( $job );
		$name  = self::part_name( $sc['comp'], $sc['part'] );
		$split = (int) Lifeboat_Settings::get( 'split_mb' ) * 1048576;
		$easy  = 'easy' === $job['mode'];
		if ( ! isset( $job['parts'][ $name ] ) ) {
			$job['parts'][ $name ] = array(
				'component' => $sc['comp'],
				'file'      => $name,
			);
		}
		$ws   = self::writer_state( $job, $job['parts'][ $name ] );
		$path = $ws['file'];
		$w    = new Lifeboat_Archive_Writer( $ws, self::level( $job ) );
		$list = fopen( $dir . '/' . $sc['list'], 'rb' );
		if ( ! $list ) {
			throw new RuntimeException( __( 'The backup folder was emptied while a backup was running.', 'lifeboat-backup' ) );
		}
		fseek( $list, $sc['pos'] );
		$rotate = false;

		try {
			while ( microtime( true ) < $deadline ) {
				if ( ! $sc['cur'] ) {
					$line = fgets( $list );
					if ( false === $line ) {
						$w->tar_end();
						$sc['phase'] = 'done';
						break;
					}
					$sc['pos'] = ftell( $list );
					$rel       = substr( $line, 0, (int) strrpos( $line, "\t" ) );
					$abs = $root . '/' . $rel;
					if ( ! is_file( $abs ) ) {
						$sc['done_files']++;
						continue; // Deleted since the scan.
					}
					$size = (int) @filesize( $abs ); // phpcs:ignore
					$w->tar_header( $rel, $size, (int) @filemtime( $abs ) ); // phpcs:ignore
					$sc['cur'] = array( 'rel' => $rel, 'size' => $size, 'done' => 0 );
				}
				$cur =& $sc['cur'];
				$abs = $root . '/' . $cur['rel'];
				if ( $cur['done'] < $cur['size'] ) {
					$fh = @fopen( $abs, 'rb' ); // phpcs:ignore
					if ( $fh ) {
						fseek( $fh, $cur['done'] );
					}
					while ( $cur['done'] < $cur['size'] && microtime( true ) < $deadline ) {
						$want = min( self::READ, $cur['size'] - $cur['done'] );
						$data = $fh ? (string) fread( $fh, $want ) : '';
						if ( strlen( $data ) < $want && ( ! $fh || feof( $fh ) ) ) {
							$data .= str_repeat( "\0", $want - strlen( $data ) ); // File shrank while reading.
							if ( empty( $cur['short'] ) ) {
								$cur['short'] = true;
								/* translators: %s: path */
								self::miss( $job, sprintf( __( '%s changed or disappeared while it was being read; its copy in this backup is not usable.', 'lifeboat-backup' ), $cur['rel'] ) );
							}
						}
						$w->write( $data );
						$cur['done'] += strlen( $data );
						Lifeboat_Runner::throttle( strlen( $data ), $easy );
					}
					if ( $fh ) {
						fclose( $fh );
					}
					if ( $cur['done'] < $cur['size'] ) {
						break; // Out of time mid-file; continue next slice.
					}
				}
				$w->tar_pad( $cur['size'] );
				$sc['cur'] = null;
				unset( $cur );
				$sc['done_files']++;
				$w->maybe_rotate();
				clearstatcache( true, $path );
				if ( $split && @filesize( $path ) >= $split ) { // phpcs:ignore
					$w->tar_end();
					$rotate = true;
					break;
				}
			}
		} finally {
			fclose( $list );
			$w->close();
			self::merge_writer( $job['parts'][ $name ], $ws );
		}
		if ( $rotate ) {
			$sc['part']++;
		}
	}

	/* ========================================================== encryption */

	/** Encrypt every archive part (name → name.enc) and remove the unencrypted copy. */
	private static function encrypt( array &$job, $deadline ) {
		$key = Lifeboat_Crypto::decrypt( $job['vault']['key'] );
		if ( 32 !== strlen( $key ) ) {
			throw new RuntimeException( __( 'The encryption key could not be unlocked. Enter the encryption password again under Schedule & settings.', 'lifeboat-backup' ) );
		}
		$dir   = self::dir( $job );
		$total = count( $job['parts'] );
		while ( microtime( true ) < $deadline ) {
			$name = '';
			$n    = 0;
			foreach ( $job['parts'] as $k => $p ) {
				if ( empty( $p['enc'] ) ) {
					$name = $k;
					break;
				}
				$n++;
			}
			if ( '' === $name ) {
				unset( $job['enc_state'] );
				$job['step'] = 'manifest';
				return;
			}
			if ( ! isset( $job['enc_state'] ) || $job['enc_state']['name'] !== $name ) {
				$job['enc_state'] = array( 'name' => $name );
			}
			$src  = $dir . '/' . $name;
			$dst  = $src . Lifeboat_Vault::SUFFIX;
			$done = Lifeboat_Vault::encrypt_step( $job['enc_state'], $src, $dst, $key, $job['vault'], $deadline, 'easy' === $job['mode'] );
			$size = (int) @filesize( $src ); // phpcs:ignore
			$job['message'] = sprintf( __( 'Encrypting %1$s… %2$d%%', 'lifeboat-backup' ), $name, $size ? (int) ( 100 * min( $job['enc_state']['done'], $size ) / $size ) : 100 );
			$job['percent'] = 85;
			if ( ! $done ) {
				return;
			}
			clearstatcache();
			$part               = $job['parts'][ $name ];
			$part['file']       = $name . Lifeboat_Vault::SUFFIX;
			$part['enc']        = true;
			$part['plain_size'] = $size;
			$part['size']       = filesize( $dst );
			$parts              = array();
			foreach ( $job['parts'] as $k => $p ) { // Rename in place, keeping the order.
				if ( $k === $name ) {
					$parts[ $part['file'] ] = $part;
				} else {
					$parts[ $k ] = $p;
				}
			}
			$job['parts'] = $parts;
			unset( $job['enc_state'] );
			Lifeboat_Runner::checkpoint( $job ); // Before the original goes: a cut-off must not lose track of the copy.
			@unlink( $src ); // phpcs:ignore
			if ( $n + 1 >= $total ) {
				$job['step'] = 'manifest';
				return;
			}
		}
	}

	/* ===================================================== manifest/upload */

	private static function manifest( array &$job, $deadline ) {
		global $wpdb, $wp_version;
		$dir = self::dir( $job );
		foreach ( $job['parts'] as $name => &$p ) {
			if ( empty( $p['sha1'] ) ) {
				if ( microtime( true ) > $deadline ) {
					return;
				}
				$job['message'] = sprintf( __( 'Verifying %s…', 'lifeboat-backup' ), $name );
				$p['sha1']      = sha1_file( $dir . '/' . $name );
				$p['size']      = filesize( $dir . '/' . $name );
			}
		}
		unset( $p );
		$manifest = array(
			'lifeboat'   => LIFEBOAT_VERSION,
			'id'         => $job['id'],
			'time'       => $job['started'],
			'trigger'    => $job['trigger'],
			'home'       => home_url(),
			'siteurl'    => site_url(),
			'prefix'     => $wpdb->base_prefix,
			'wp'         => $wp_version,
			'php'        => PHP_VERSION,
			'components' => $job['components'],
			'parts'      => $job['parts'],
			'roots'      => self::roots(),
		);
		if ( ! empty( $job['vault'] ) ) {
			$manifest['encryption'] = array_diff_key( $job['vault'], array( 'key' => 1 ) );
		}
		if ( self::can_pack( $job, $dir ) ) {
			$job['bundle']      = Lifeboat_Bundle::name( $job['id'] );
			$manifest['bundle'] = $job['bundle'];
			// Kept under a hidden name until the single file is complete.
			Lifeboat_Util::write_json( $dir . '/.manifest.json', $manifest );
			$job['pack'] = array();
			$job['step'] = 'pack';
			return;
		}
		Lifeboat_Util::write_json( $dir . '/manifest.json', $manifest );
		self::register( $job, $manifest );
	}

	/** Can (and should) this backup become one file? */
	private static function can_pack( array &$job, $dir ) {
		if ( ! Lifeboat_Settings::get( 'one_file' ) || ! Lifeboat_Bundle::supported() ) {
			return false;
		}
		$largest = 0;
		foreach ( $job['parts'] as $p ) {
			$largest = max( $largest, (int) $p['size'] );
		}
		if ( $largest > Lifeboat_Bundle::ENTRY_MAX ) {
			$job['warnings'][] = __( 'This backup was kept as several files because one of its archives is larger than 8 GB.', 'lifeboat-backup' );
			return false;
		}
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false; // phpcs:ignore
		if ( false !== $free && $free < $largest + 52428800 ) {
			// A backup in several files is better than no backup.
			$job['warnings'][] = sprintf( __( 'This backup was kept as several files because the server has only %s of disk space left.', 'lifeboat-backup' ), Lifeboat_Util::bytes( $free ) );
			return false;
		}
		return true;
	}

	/** Put the manifest and every archive into one file. */
	private static function pack( array &$job, $deadline ) {
		$dir  = self::dir( $job );
		$done = Lifeboat_Bundle::pack_step(
			$job['pack'],
			$dir,
			$job['bundle'],
			$job['parts'],
			$deadline,
			'easy' === $job['mode'],
			function () use ( &$job ) {
				Lifeboat_Runner::checkpoint( $job );
			}
		);
		$total = 0;
		foreach ( $job['parts'] as $p ) {
			$total += (int) $p['size'];
		}
		$job['message'] = sprintf( __( 'Making one backup file… %d%%', 'lifeboat-backup' ), $total ? (int) min( 100, 100 * $job['pack']['size'] / $total ) : 100 );
		$job['percent'] = 85;
		if ( ! $done ) {
			return;
		}
		if ( is_file( $dir . '/.manifest.json' ) ) {
			rename( $dir . '/.manifest.json', $dir . '/manifest.json' ); // phpcs:ignore
		}
		unset( $job['pack'] );
		self::register( $job, Lifeboat_Util::read_json( $dir . '/manifest.json' ) );
	}

	/** List the finished backup and queue its uploads. */
	private static function register( array &$job, array $manifest ) {
		$entry                  = Lifeboat_History::entry_from_manifest( $manifest );
		$entry['status']        = 'uploading';
		$entry['manifest_size'] = filesize( self::dir( $job ) . '/manifest.json' );
		// Kept on this site only. A restore refuses a cloud copy that doesn't match it.
		$entry['manifest_sha256'] = hash_file( 'sha256', self::dir( $job ) . '/manifest.json' );
		Lifeboat_History::put( $entry );

		// Upload queue: the single file, or every part and then the manifest (its presence marks a complete remote backup).
		$files = empty( $job['bundle'] ) ? array_merge( array_keys( $job['parts'] ), array( 'manifest.json' ) ) : array( $job['bundle'] );
		$queue = array();
		foreach ( $job['destinations'] as $d ) {
			foreach ( $files as $name ) {
				$queue[] = array( $d, $name );
			}
		}
		$job['upload']['queue'] = $queue;
		$job['step']            = $queue ? 'upload' : 'retention';
		$job['percent']         = 86;
	}

	public static function remote_name( array $job, $file ) {
		return ! empty( $job['bundle'] ) && $file === $job['bundle'] ? $file : $job['id'] . '-' . $file;
	}

	private static function upload( array &$job, $deadline ) {
		$u =& $job['upload'];
		unset( $job['retry_at'] );
		while ( microtime( true ) < $deadline ) {
			if ( $u['qi'] >= count( $u['queue'] ) ) {
				$job['step'] = 'retention';
				return;
			}
			list( $dest_id, $file ) = $u['queue'][ $u['qi'] ];
			$dest  = Lifeboat_Destination::get( $dest_id );
			$local = self::dir( $job ) . '/' . $file;
			$size  = filesize( $local );
			$job['message'] = sprintf( __( 'Uploading %1$s to %2$s…', 'lifeboat-backup' ), $file, $dest->label() );
			try {
				if ( empty( $u['session'] ) ) {
					$u['session'] = $dest->upload_start( $local, self::remote_name( $job, $file ), $size );
				}
				$done = false;
				while ( ! $done && microtime( true ) < $deadline ) {
					$before = isset( $u['session']['offset'] ) ? (int) $u['session']['offset'] : 0;
					$done   = $dest->upload_chunk( $u['session'], $local, $size );
					$after  = isset( $u['session']['offset'] ) ? (int) $u['session']['offset'] : $size;
					if ( $after > $before ) {
						$u['retries'] = 0; // It is moving: only failures in a row count.
						if ( isset( $job['attempts'] ) ) {
							$job['attempts'] = 1;
						}
					}
					Lifeboat_Runner::throttle( max( 0, $after - $before ), 'easy' === $job['mode'] );
					if ( $size ) {
						$job['message'] = sprintf( __( 'Uploading %1$s to %2$s… %3$d%%', 'lifeboat-backup' ), $file, $dest->label(), (int) ( 100 * min( $after, $size ) / $size ) );
					}
				}
				if ( $done ) {
					$job['remote'][ $dest_id ][ $file ] = $u['session']['remote_id'];
					$u['session']                       = null;
					$u['retries']                       = 0;
					$u['restarts']                      = 0;
					$u['qi']++;
					$job['percent'] = 86 + (int) ( 12 * $u['qi'] / max( 1, count( $u['queue'] ) ) );
				}
			} catch ( Lifeboat_Remote_Exception $e ) {
				$u['retries']++;
				if ( $e->restart ) {
					$u['session']  = null;
					$u['restarts'] = isset( $u['restarts'] ) ? $u['restarts'] + 1 : 1; // Counted apart: progress doesn't clear it.
					$dest->forget_folder(); // Perhaps it was deleted in the cloud: look it up again.
				}
				if ( $u['retries'] > 6 || ( isset( $u['restarts'] ) && $u['restarts'] > 4 ) || ( ! $e->retry && ! $e->restart ) ) {
					// Give up on this destination for this backup; keep going with the others.
					$job['warnings'][] = $e->getMessage();
					$job['failed_dest'][ $dest_id ] = $e->getMessage();
					unset( $job['remote'][ $dest_id ] );
					while ( $u['qi'] < count( $u['queue'] ) && $u['queue'][ $u['qi'] ][0] === $dest_id ) {
						$u['qi']++;
					}
					$u['session']  = null;
					$u['retries']  = 0;
					$u['restarts'] = 0;
				} else {
					$job['retry_at'] = time() + min( 600, 20 * (int) pow( 2, $u['retries'] - 1 ) );
					$job['message']  = sprintf( __( '%s — retrying shortly', 'lifeboat-backup' ), $e->getMessage() );
					return;
				}
			}
		}
	}

	/* =========================================================== retention */

	private static function retention( array &$job ) {
		$history = Lifeboat_History::all();
		$entry   = isset( $history[ $job['id'] ] ) ? $history[ $job['id'] ] : null;
		if ( $entry ) {
			$entry['remote'] = $job['remote'];
			$entry['status'] = 'done';
			Lifeboat_History::put( $entry );
		}
		$history = Lifeboat_History::all();
		$kind    = Lifeboat_History::kind( $job['components'] );

		// Local copies.
		$keep_local = (int) Lifeboat_Settings::get( 'keep_local' );
		$local      = array_filter(
			$history,
			function ( $e ) use ( $kind ) {
				return ! empty( $e['local'] ) && empty( $e['imported'] ) && $kind === $e['kind'] && 'done' === $e['status']; // Files the owner added are theirs to delete.
			}
		);
		$uploaded_ok = ! empty( $job['remote'] );
		$i           = 0;
		foreach ( $local as $id => $e ) {
			$i++;
			// Never delete the only copy of the backup we just made if its upload failed.
			if ( $id === $job['id'] && ( ! $uploaded_ok || $keep_local > 0 ) ) {
				continue;
			}
			if ( $i > $keep_local || ( $id === $job['id'] && 0 === $keep_local ) ) {
				Lifeboat_Util::rrmdir( Lifeboat_History::local_dir( $id ) );
				$history[ $id ]['local'] = false;
				Lifeboat_History::put( $history[ $id ] );
			}
		}

		// Remote copies, per destination.
		$keep_remote = (int) Lifeboat_Settings::get( 'keep_remote' );
		foreach ( Lifeboat_Destination::registry() as $dest_id => $dest ) {
			if ( ! $dest->is_connected() ) {
				continue;
			}
			$n = 0;
			foreach ( Lifeboat_History::all() as $id => $e ) {
				if ( $kind !== $e['kind'] || empty( $e['remote'][ $dest_id ] ) ) {
					continue;
				}
				$n++;
				if ( $n <= $keep_remote ) {
					continue;
				}
				$e['remote'][ $dest_id ] = self::delete_remote( $dest, (array) $e['remote'][ $dest_id ], $job['warnings'] );
				if ( ! $e['remote'][ $dest_id ] ) {
					unset( $e['remote'][ $dest_id ] );
				}
				if ( empty( $e['remote'] ) && empty( $e['local'] ) ) {
					Lifeboat_History::remove( $id );
				} else {
					Lifeboat_History::put( $e );
				}
			}
		}
		$job['step'] = 'done';
	}

	/**
	 * Delete files from a cloud storage.
	 *
	 * @return array The files that could not be deleted (they stay listed, to be tried again).
	 */
	public static function delete_remote( Lifeboat_Destination $dest, array $files, array &$errors ) {
		foreach ( $files as $file => $rid ) {
			try {
				$dest->delete( $rid );
				unset( $files[ $file ] );
			} catch ( Exception $ex ) {
				$errors[] = $ex->getMessage();
			}
		}
		return $files;
	}

	/** The backup itself is finished; only sending it to the cloud or tidying up remains. */
	public static function is_complete( array $job ) {
		return in_array( $job['step'], array( 'upload', 'retention', 'done' ), true );
	}

	/** Remember how a backup went: the last one, and the last one of its kind. */
	public static function record( array $job, array $values ) {
		$values += array( 'time' => time(), 'id' => $job['id'], 'trigger' => $job['trigger'], 'kind' => Lifeboat_History::kind( $job['components'] ) );
		update_option( 'lifeboat_last_backup', $values, false );
		$kinds                    = (array) get_option( 'lifeboat_last_by_kind', array() );
		$kinds[ $values['kind'] ] = $values;
		update_option( 'lifeboat_last_by_kind', $kinds, false );
	}

	private static function finish( array &$job ) {
		$dir = self::dir( $job );
		foreach ( (array) glob( $dir . '/.list-*.txt' ) as $f ) {
			@unlink( $f ); // phpcs:ignore
		}
		$job['status']   = 'done';
		$job['percent']  = 100;
		$job['finished'] = time();
		$size            = 0;
		foreach ( $job['parts'] as $p ) {
			$size += isset( $p['size'] ) ? $p['size'] : 0;
		}
		$where = array();
		foreach ( array_keys( $job['remote'] ) as $d ) {
			$where[] = Lifeboat_Destination::get( $d )->label();
		}
		if ( Lifeboat_History::has_local( $job['id'] ) ) {
			$where[] = __( 'this server', 'lifeboat-backup' );
		}
		$job['message'] = sprintf(
			/* translators: 1: size, 2: duration, 3: locations */
			__( 'Backup complete: %1$s in %2$s, stored on %3$s.', 'lifeboat-backup' ),
			Lifeboat_Util::bytes( $size ),
			human_time_diff( $job['started'], $job['finished'] ),
			$where ? implode( ', ', $where ) : '—'
		);
		$missed = isset( $job['missed'] ) ? (int) $job['missed'] : 0;
		if ( $missed ) {
			/* translators: %s: number of items */
			$job['message'] .= ' ' . sprintf( _n( '%s item could not be included.', '%s items could not be included.', $missed, 'lifeboat-backup' ), number_format_i18n( $missed ) );
		}
		$failed = array_keys( isset( $job['failed_dest'] ) ? (array) $job['failed_dest'] : array() );
		$entry  = Lifeboat_History::get( $job['id'] );
		if ( $entry ) {
			$entry['failed']   = $failed;
			$entry['missed']   = $missed;
			$entry['duration'] = $job['finished'] - $job['started'];
			Lifeboat_History::put( $entry );
		}
		self::record(
			$job,
			array(
				'status'  => $failed ? 'partial' : 'ok',
				'size'    => $size,
				'where'   => $where,
				'missed'  => $missed,
				'message' => $job['message'],
			)
		);
		Lifeboat_Plugin::notify( $job );
	}

	/** Remove the partial files of a failed or cancelled backup. */
	public static function cleanup( array $job ) {
		$e = Lifeboat_History::get( $job['id'] );
		if ( $e && self::is_complete( $job ) && Lifeboat_History::has_local( $job['id'] ) ) {
			// Stopped while it was being sent: the copy here is whole. Keep it, and what already arrived.
			$e['status'] = 'done';
			$e['remote'] = array();
			foreach ( (array) $job['remote'] as $d => $files ) {
				$whole = empty( $job['bundle'] ) ? isset( $files['manifest.json'] ) : isset( $files[ $job['bundle'] ] );
				$dest  = Lifeboat_Destination::get( $d );
				$left  = $whole || ! $dest ? $files : self::delete_remote( $dest, $files, $job['warnings'] );
				if ( $left ) {
					$e['remote'][ $d ] = $left;
				}
			}
			$e['failed'] = array_values( array_diff( array_merge( $job['destinations'], array_keys( isset( $job['failed_dest'] ) ? (array) $job['failed_dest'] : array() ) ), array_keys( $e['remote'] ) ) );
			$e['missed'] = isset( $job['missed'] ) ? (int) $job['missed'] : 0;
			Lifeboat_History::put( $e );
			return;
		}
		Lifeboat_Util::rrmdir( self::dir( $job ) );
		if ( $e && empty( $e['remote'] ) ) {
			Lifeboat_History::remove( $job['id'] );
		}
	}
}
