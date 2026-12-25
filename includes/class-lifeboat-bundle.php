<?php
/**
 * One file per backup.
 *
 * A bundle is a plain .tar that holds manifest.json first, then every archive of the backup
 * (database.sql.gz, plugins.tar.gz, uploads.tar.gz, …) unchanged. The archives are already
 * compressed, so the outer tar is not: a restore can jump to any byte of any archive inside it
 * without unpacking, and any archive tool can open it.
 *
 * Packing is resumable and moves one archive at a time, deleting each original once its copy has
 * been checked, so it needs spare disk space for the largest archive only, not for a second backup.
 *
 * @package Lifeboat_Backup
 */

defined( 'ABSPATH' ) || exit;

class Lifeboat_Bundle {

	const BUF          = 4194304;
	const MANIFEST     = 'manifest.json';
	const MANIFEST_MAX = 33554432;
	const ENTRY_MAX    = 8589934591; // Largest file a tar header can describe.

	/** Files over 2 GB need 64-bit integers. */
	public static function supported() {
		return PHP_INT_SIZE >= 8;
	}

	public static function name( $id ) {
		return sanitize_file_name( Lifeboat_Util::site_slug() . '-' . $id . '.tar' );
	}

	/** True for a file name that is safe to create inside a backup folder. */
	private static function is_name( $name ) {
		return is_string( $name ) && preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,190}\.tar$/', $name ) && false === strpos( $name, '..' );
	}

	/* ============================================================= packing */

	/**
	 * Move the archives of $dir into one file, a time slice at a time.
	 *
	 * @param array    $st    JSON-safe state, kept between slices.
	 * @param string   $dir   Backup folder.
	 * @param string   $name  Bundle file name.
	 * @param array    $parts Archive name => [ sha1, … ], in the order they are stored.
	 * @param callable $save  Persists the job. Called before an original is deleted.
	 * @return bool True when the bundle is complete.
	 */
	public static function pack_step( array &$st, $dir, $name, array $parts, $deadline, $easy, callable $save ) {
		$out  = $dir . '/' . $name;
		$tmp  = $out . '.partial';
		$list = array_merge( array( self::MANIFEST ), array_keys( $parts ) );
		$st  += array( 'i' => 0, 'size' => 0, 'at' => null, 'done' => 0 );
		if ( is_file( $out ) && ! is_file( $tmp ) ) {
			return true; // Finished just before the last slice was cut off.
		}
		$fh = @fopen( $tmp, 'c+b' ); // phpcs:ignore
		if ( ! $fh ) {
			throw new RuntimeException( __( 'Cannot write the backup file. Check that the backup folder is writable.', 'lifeboat-backup' ) );
		}
		// Continue exactly where the saved state ends; anything after it is from a slice that was cut off.
		ftruncate( $fh, $st['size'] );
		fseek( $fh, $st['size'] );
		try {
			while ( $st['i'] < count( $list ) ) {
				$part = $list[ $st['i'] ];
				// The manifest only appears under its real name once the bundle is complete.
				$src  = $dir . '/' . ( self::MANIFEST === $part ? '.' . $part : $part );
				clearstatcache( true, $src );
				$size = @filesize( $src ); // phpcs:ignore
				if ( false === $size ) {
					throw new RuntimeException( sprintf( __( '%s is missing from the backup folder.', 'lifeboat-backup' ), $part ) );
				}
				if ( null === $st['at'] ) {
					self::write( $fh, Lifeboat_Archive_Writer::raw_header( $part, $size, time(), '0', 0644 ) );
					$st['at']   = ftell( $fh );
					$st['done'] = 0;
					$st['size'] = $st['at'];
				}
				$in = fopen( $src, 'rb' );
				fseek( $in, $st['done'] );
				while ( $st['done'] < $size ) {
					$data = fread( $in, min( self::BUF, $size - $st['done'] ) );
					if ( false === $data || '' === $data ) {
						fclose( $in );
						throw new RuntimeException( sprintf( __( 'Cannot read %s.', 'lifeboat-backup' ), $part ) );
					}
					self::write( $fh, $data );
					$st['done'] += strlen( $data );
					$st['size']  = ftell( $fh );
					Lifeboat_Runner::throttle( strlen( $data ), $easy );
					if ( $st['done'] < $size && microtime( true ) >= $deadline ) {
						fclose( $in );
						return false;
					}
				}
				fclose( $in );
				self::write( $fh, str_repeat( "\0", Lifeboat_Archive_Writer::pad( $size ) ) );
				fflush( $fh );
				// Check the copy before letting go of the original.
				if ( self::MANIFEST !== $part && self::sha1_range( $tmp, $st['at'], $size ) !== $parts[ $part ]['sha1'] ) {
					throw new RuntimeException( sprintf( __( '%s was not copied correctly into the backup file. Check the disk.', 'lifeboat-backup' ), $part ) );
				}
				$st['size'] = ftell( $fh );
				$st['at']   = null;
				$st['done'] = 0;
				$st['i']++;
				$save();
				if ( self::MANIFEST !== $part ) {
					@unlink( $src ); // phpcs:ignore
				}
				if ( microtime( true ) >= $deadline && $st['i'] < count( $list ) ) {
					return false;
				}
			}
			self::write( $fh, str_repeat( "\0", 1024 ) );
		} finally {
			fclose( $fh );
		}
		if ( ! @rename( $tmp, $out ) ) { // phpcs:ignore
			throw new RuntimeException( __( 'Cannot write the backup file. Check that the backup folder is writable.', 'lifeboat-backup' ) );
		}
		return true;
	}

	private static function write( $fh, $data ) {
		if ( '' !== $data && fwrite( $fh, $data ) !== strlen( $data ) ) {
			throw new RuntimeException( __( 'Could not write the backup file: the disk is probably full.', 'lifeboat-backup' ) );
		}
	}

	/* ============================================================= reading */

	/**
	 * Where each archive sits inside the bundle.
	 *
	 * @return array name => [ at, size ]
	 * @throws RuntimeException When the file is not a complete Lifeboat backup.
	 */
	public static function index( $file ) {
		clearstatcache( true, $file );
		$total = @filesize( $file ); // phpcs:ignore
		$fh    = @fopen( $file, 'rb' ); // phpcs:ignore
		if ( ! $fh ) {
			throw new RuntimeException( sprintf( __( 'Cannot read %s', 'lifeboat-backup' ), basename( $file ) ) );
		}
		$out = array();
		$pos = 0;
		$end = false;
		while ( $pos + 512 <= $total && count( $out ) < 10000 ) {
			fseek( $fh, $pos );
			$h = (string) fread( $fh, 512 );
			if ( '' === trim( $h, "\0" ) ) {
				$end = true;
				break;
			}
			$sum = octdec( trim( substr( $h, 148, 8 ), "\0 " ) );
			if ( 512 !== strlen( $h ) || 'ustar' !== substr( $h, 257, 5 ) || $sum !== array_sum( unpack( 'C*', substr_replace( $h, '        ', 148, 8 ) ) ) ) {
				break;
			}
			$name = rtrim( substr( $h, 0, 100 ), "\0" );
			$size = (int) octdec( trim( substr( $h, 124, 12 ), "\0 " ) );
			if ( ! $out && self::MANIFEST !== $name ) {
				break; // Some other tar file.
			}
			$out[ $name ] = array( 'at' => $pos + 512, 'size' => $size );
			$pos         += 512 + $size + Lifeboat_Archive_Writer::pad( $size );
		}
		fclose( $fh );
		if ( ! $out ) {
			throw new RuntimeException( __( 'This is not a Lifeboat backup file.', 'lifeboat-backup' ) );
		}
		if ( ! $end ) {
			throw new RuntimeException( __( 'This backup file is incomplete. Download or upload it again.', 'lifeboat-backup' ) );
		}
		return $out;
	}

	/** The manifest stored in a bundle, with each archive's position added as 'at'. */
	public static function manifest( $file ) {
		$index = self::index( $file );
		$m     = null;
		if ( $index[ self::MANIFEST ]['size'] <= self::MANIFEST_MAX ) {
			$m = json_decode( (string) file_get_contents( $file, false, null, $index[ self::MANIFEST ]['at'], $index[ self::MANIFEST ]['size'] ), true ); // phpcs:ignore
		}
		self::check( $m );
		foreach ( $m['parts'] as $name => $p ) {
			if ( ! isset( $index[ $name ], $p['sha1'] ) || $index[ $name ]['size'] !== (int) $p['size'] ) {
				throw new RuntimeException( sprintf( __( '%s is missing or damaged in this backup file.', 'lifeboat-backup' ), $name ) );
			}
			$m['parts'][ $name ]['at'] = $index[ $name ]['at'];
		}
		return $m;
	}

	/**
	 * Is this a manifest Lifeboat could have written? The file may come from anywhere.
	 *
	 * @throws RuntimeException When it is not.
	 */
	public static function check( $m ) {
		$ok = is_array( $m ) && isset( $m['id'], $m['time'], $m['parts'], $m['components'] )
			&& is_string( $m['id'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}-\d{6}-[a-z0-9]{6}$/D', $m['id'] )
			&& is_int( $m['time'] ) && $m['time'] > 0 && $m['time'] <= time() + DAY_IN_SECONDS
			&& is_array( $m['components'] ) && $m['components'] && ! array_diff( array_filter( $m['components'], 'is_string' ), Lifeboat_Settings::COMPONENTS ) && count( $m['components'] ) === count( array_filter( $m['components'], 'is_string' ) )
			&& is_array( $m['parts'] ) && $m['parts'];
		foreach ( array( 'trigger', 'home', 'siteurl', 'prefix', 'bundle' ) as $k ) {
			$ok = $ok && ( ! isset( $m[ $k ] ) || is_string( $m[ $k ] ) );
		}
		$ok = $ok && ( empty( $m['encryption'] ) || is_array( $m['encryption'] ) );
		foreach ( $ok ? $m['parts'] : array() as $name => $p ) {
			$ok = $ok && is_string( $name ) && preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$/D', $name ) && is_array( $p )
				&& isset( $p['size'], $p['component'], $p['members'] ) && is_int( $p['size'] ) && in_array( $p['component'], Lifeboat_Settings::COMPONENTS, true )
				&& is_array( $p['members'] ) && count( $p['members'] ) === count( array_filter( $p['members'], 'is_int' ) )
				&& ( ! isset( $p['sha1'] ) || is_string( $p['sha1'] ) ) && ( ! isset( $p['plain_size'] ) || is_int( $p['plain_size'] ) );
		}
		if ( ! $ok ) {
			throw new RuntimeException( __( 'The backup manifest is missing or damaged.', 'lifeboat-backup' ) );
		}
	}

	/** SHA-256 of a backup's manifest, which in turn holds the checksum of every archive. */
	public static function fingerprint( $file, $bundle = true ) {
		$at = $bundle ? self::index( $file )[ self::MANIFEST ] : null;
		return hash( 'sha256', $at ? (string) file_get_contents( $file, false, null, $at['at'], min( $at['size'], self::MANIFEST_MAX ) ) : (string) file_get_contents( $file ) ); // phpcs:ignore
	}

	public static function sha1_range( $file, $at, $size ) {
		$fh = @fopen( $file, 'rb' ); // phpcs:ignore
		if ( ! $fh ) {
			return '';
		}
		fseek( $fh, $at );
		$ctx  = hash_init( 'sha1' );
		$read = $size ? hash_update_stream( $ctx, $fh, $size ) : 0;
		fclose( $fh );
		return $read === (int) $size ? hash_final( $ctx ) : '';
	}

	/* ============================================================ adopting */

	/**
	 * Take in a backup file that was uploaded, or copied into the backup folder by FTP.
	 *
	 * @param string $file Its current path; the file is moved into its own backup folder.
	 * @return string Backup id.
	 */
	public static function adopt( $file ) {
		$m   = self::manifest( $file );
		$id  = $m['id'];
		$dir = Lifeboat_History::local_dir( $id );
		$old = Lifeboat_History::get( $id );
		$fp  = self::fingerprint( $file );
		if ( $old ) {
			// A backup this site knows: it must be that one, not a file that only carries its name.
			$same = empty( $old['manifest_sha256'] ) || empty( $old['bundle'] ) || hash_equals( $old['manifest_sha256'], $fp );
			foreach ( $m['parts'] as $name => $p ) {
				$same = $same && ( ! empty( $old['bundle'] ) || ( isset( $old['files'][ $name ]['sha1'] ) && $old['files'][ $name ]['sha1'] === $p['sha1'] ) );
				$same = $same && ( empty( $old['encryption'] ) || ! empty( $p['enc'] ) );
			}
			if ( ! $same ) {
				throw new RuntimeException( __( 'This file has the name of a backup this site made, but it was changed since. It was not added.', 'lifeboat-backup' ) );
			}
		}
		if ( Lifeboat_History::has_local( $id ) ) {
			@unlink( $file ); // phpcs:ignore -- The same backup is already here.
		} else {
			$name = isset( $m['bundle'] ) && self::is_name( $m['bundle'] ) ? $m['bundle'] : self::name( $id );
			if ( ! wp_mkdir_p( $dir ) ) {
				throw new RuntimeException( __( 'Cannot create the backup folder. Check that wp-content is writable.', 'lifeboat-backup' ) );
			}
			Lifeboat_Util::protect_dir( $dir );
			if ( ! @rename( $file, $dir . '/' . $name ) ) { // phpcs:ignore
				throw new RuntimeException( __( 'Cannot move the backup file into the backup folder.', 'lifeboat-backup' ) );
			}
			$m['bundle'] = $name;
			Lifeboat_Util::write_json( $dir . '/' . self::MANIFEST, $m );
		}
		if ( $old && ( ! empty( $old['bundle'] ) || empty( $m['bundle'] ) || ! is_file( $dir . '/' . $m['bundle'] ) ) ) {
			$old['local'] = true;
			Lifeboat_History::put( $old );
		} else {
			$entry                    = Lifeboat_History::entry_from_manifest( Lifeboat_Util::read_json( $dir . '/' . self::MANIFEST ) );
			$entry['manifest_sha256'] = $fp;
			$entry['imported']        = ! $old;
			$entry['remote']          = $old ? $old['remote'] : array();
			Lifeboat_History::put( $entry );
		}
		return $id;
	}

	/** Backup files dropped straight into the backup folder (by FTP or a file manager). */
	public static function adopt_dropped() {
		foreach ( (array) glob( Lifeboat_Util::backup_dir() . '/*.tar' ) as $f ) {
			try {
				self::adopt( $f );
			} catch ( Throwable $e ) {
				continue; // Still being copied, or not one of ours.
			}
		}
	}

	/* ================================================= older, split backups */

	/**
	 * Send a backup made before version 1.1 (several files) to the browser as one bundle.
	 *
	 * @return bool False when a file is missing.
	 */
	public static function stream( $id ) {
		$dir = Lifeboat_History::local_dir( $id );
		$m   = Lifeboat_Util::read_json( $dir . '/' . self::MANIFEST );
		if ( ! $m || empty( $m['parts'] ) ) {
			return false;
		}
		$m['bundle'] = self::name( $id );
		unset( $m['bundle_size'] );
		$json  = wp_json_encode( $m );
		$total = 512 + strlen( $json ) + Lifeboat_Archive_Writer::pad( strlen( $json ) ) + 1024;
		foreach ( $m['parts'] as $name => $p ) {
			$size = @filesize( $dir . '/' . $name ); // phpcs:ignore
			if ( false === $size || $size !== (int) $p['size'] || empty( $p['sha1'] ) ) {
				return false;
			}
			$total += 512 + $size + Lifeboat_Archive_Writer::pad( $size );
		}
		header( 'Content-Disposition: attachment; filename="' . $m['bundle'] . '"' );
		header( 'Content-Length: ' . $total );
		echo Lifeboat_Archive_Writer::raw_header( self::MANIFEST, strlen( $json ), time(), '0', 0644 ), $json, str_repeat( "\0", Lifeboat_Archive_Writer::pad( strlen( $json ) ) ); // phpcs:ignore
		foreach ( $m['parts'] as $name => $p ) {
			echo Lifeboat_Archive_Writer::raw_header( $name, (int) $p['size'], (int) $m['time'], '0', 0644 ); // phpcs:ignore
			readfile( $dir . '/' . $name ); // phpcs:ignore
			echo str_repeat( "\0", Lifeboat_Archive_Writer::pad( (int) $p['size'] ) ); // phpcs:ignore
		}
		echo str_repeat( "\0", 1024 ); // phpcs:ignore
		return true;
	}
}
