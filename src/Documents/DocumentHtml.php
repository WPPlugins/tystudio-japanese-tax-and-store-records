<?php
/** Standalone UTF-8 print pages. Archived output contains no remote resources or scripts. */
declare(strict_types=1);
namespace TYStudio\TaxJP\Documents;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use TYStudio\TaxJP\Admin\TaxPreviewPage;

final class DocumentHtml {
	public static function titles(): array {
		return array(
			'invoice'  => __( 'Qualified invoice', 'tystudio-japanese-tax-and-store-records' ),
			'credit'   => __( 'Qualified credit note', 'tystudio-japanese-tax-and-store-records' ),
			'receipt'  => __( 'Receipt', 'tystudio-japanese-tax-and-store-records' ),
			'delivery' => __( 'Delivery note', 'tystudio-japanese-tax-and-store-records' ),
			'gift'     => __( 'Gift delivery note', 'tystudio-japanese-tax-and-store-records' ),
		);
	}

	/** Resolve only native absolute paths. Empty and relative paths would use the working directory. */
	private static function resolve_local_path( mixed $value ): string|false {
		if ( ! is_string( $value ) || '' === $value || str_contains( $value, "\0" ) ) {
			return false;
		}
		$normalized = str_replace( DIRECTORY_SEPARATOR, '/', $value );
		$absolute   = '\\' === DIRECTORY_SEPARATOR
			? 1 === preg_match( '~^[A-Za-z]:/~', $normalized )
			: '/' === $normalized[0] && ! str_starts_with( $normalized, '//' );
		return $absolute ? realpath( $value ) : false;
	}

	public static function image( mixed $id ): string {
		if ( ! is_int( $id ) || $id < 1 ) {
			return ''; }
		$uploads = wp_get_upload_dir();
		if ( false !== ( $uploads['error'] ?? null ) ) {
			throw new DomainException( 'image' );
		}
		$root = self::resolve_local_path( $uploads['basedir'] ?? null );
		if ( false === $root || ! is_dir( $root ) ) {
			throw new DomainException( 'image' );
		}
		$path = self::resolve_local_path( get_attached_file( $id, true ) );
		if ( false === $path || ! str_starts_with( $path, $root . DIRECTORY_SEPARATOR ) || ! is_file( $path ) ) {
			throw new DomainException( 'image' ); }
		$bytes = @file_get_contents( $path, false, null, 0, 262145 );
		$info  = is_string( $bytes ) && '' !== $bytes && strlen( $bytes ) <= 262144 ? @getimagesizefromstring( $bytes ) : false;
		if ( ! $info || ! in_array( $info['mime'], array( 'image/png', 'image/jpeg' ), true ) || min( $info[0], $info[1] ) < 1 || max( $info[0], $info[1] ) > 4096 ) {
			throw new DomainException( 'image' ); }
		// Decode only local PNG/JPEG and paint its pixels onto a new image. EXIF, text chunks and trailing bytes stay private.
		$ratio  = min( 1, 640 / $info[0], 320 / $info[1] );
		$width  = max( 1, (int) round( $info[0] * $ratio ) );
		$height = max( 1, (int) round( $info[1] * $ratio ) );
		if ( function_exists( 'imagecreatefromstring' ) && function_exists( 'imagepng' ) && function_exists( 'imagejpeg' ) ) {
			$source = @imagecreatefromstring( $bytes );
			if ( ! $source ) {
				throw new DomainException( 'image' ); }
			$canvas = imagecreatetruecolor( $width, $height );
			if ( ! $canvas ) {
				throw new DomainException( 'image' ); }
			imagealphablending( $canvas, false );
			imagesavealpha( $canvas, true );
			if ( ! imagecopyresampled( $canvas, $source, 0, 0, 0, 0, $width, $height, imagesx( $source ), imagesy( $source ) ) ) {
				throw new DomainException( 'image' ); }
			ob_start();
			try {
				$ok    = 'image/png' === $info['mime'] ? imagepng( $canvas, null, 6 ) : imagejpeg( $canvas, null, 88 );
				$clean = ob_get_contents();
			} finally {
				ob_end_clean(); }
			if ( ! $ok ) {
				throw new DomainException( 'image' ); }
		} elseif ( class_exists( 'Imagick', false ) ) {
			try {
				$source = new \Imagick();
				$source->readImageBlob( $bytes );
				$source->setIteratorIndex( 0 );
				$source->thumbnailImage( $width, $height );
				$canvas = new \Imagick();
				$canvas->newImage( $width, $height, 'transparent', 'image/png' === $info['mime'] ? 'png' : 'jpeg' );
				$canvas->compositeImage( $source, \Imagick::COMPOSITE_SRC, 0, 0 );
				$canvas->stripImage();
				$clean = $canvas->getImageBlob();
			} catch ( \Throwable $error ) {
				throw new DomainException( 'image' ); }
		} else {
			throw new DomainException( 'image_engine' ); }
		if ( ! is_string( $clean ) || '' === $clean || strlen( $clean ) > 262144 ) {
			throw new DomainException( 'image' ); }
		return 'data:' . $info['mime'] . ';base64,' . base64_encode( $clean );
	}

	public static function appearance(): array {
		$defaults = array(
			'accent'   => '#26374a',
			'spacing'  => 'comfortable',
			'heading'  => 'start',
			'ordering' => 'details_first',
			'logo_id'  => 0,
			'seal_id'  => 0,
		);
		$input    = apply_filters( 'tytj_document_appearance', $defaults );
		$input    = is_array( $input ) ? $input + $defaults : $defaults;
		return array(
			'accent'   => is_string( $input['accent'] ) && preg_match( '/\A#[a-fA-F0-9]{6}\z/', $input['accent'] ) ? $input['accent'] : $defaults['accent'],
			'spacing'  => 'compact' === $input['spacing'] ? 'compact' : 'comfortable',
			'heading'  => 'center' === $input['heading'] ? 'center' : 'start',
			'ordering' => 'summary_first' === $input['ordering'] ? 'summary_first' : 'details_first',
			'logo'     => self::image( $input['logo_id'] ),
			'seal'     => self::image( $input['seal_id'] ),
		);
	}

	private static function term( string $title, string $value ): string {
		return '' === $value ? '' : '<dt>' . esc_html( $title ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
	}

	/**
	 * Every calendar day (Y-m-d) in a saved value written the way the site language writes dates, for
	 * example "2026年12月6日" in Japanese. The document data keeps the ISO days; a range such as
	 * "2026-12-01 – 2026-12-05" keeps its separator. The untranslated pattern prints the ISO day.
	 */
	public static function day( string $text ): string {
		/* translators: A date printed on documents. 1: year, 2: month, 3: day of the month, each as a number. */
		$pattern = _x( '%1$s-%2$s-%3$s', 'document date', 'tystudio-japanese-tax-and-store-records' );
		// A translation with other placeholders than year, month and day would stop the document, so the ISO day is printed instead.
		if ( 1 !== preg_match( '/\A(?:[^%]|%%|%[1-3]\$s)*\z/', $pattern ) ) {
			$pattern = '%1$s-%2$s-%3$s';
		}
		$iso = '%1$s-%2$s-%3$s' === $pattern;
		return (string) preg_replace_callback(
			'/(?<![0-9])[0-9]{4}-[0-9]{2}-[0-9]{2}(?![0-9])/',
			static function ( array $match ) use ( $pattern, $iso ): string {
				$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $match[0], new DateTimeZone( 'Asia/Tokyo' ) );
				if ( false === $date || $date->format( 'Y-m-d' ) !== $match[0] ) {
					return $match[0]; }
				return sprintf( $pattern, $date->format( 'Y' ), $date->format( $iso ? 'm' : 'n' ), $date->format( $iso ? 'd' : 'j' ) );
			},
			$text
		);
	}

	/** The days a receipt lists as "2026-12-01, 2026-12-03", joined the way the site language lists items. */
	private static function days( string $text ): string {
		$days = explode( ', ', $text );
		return 1 === count( $days ) ? self::day( $text ) : wp_sprintf( '%l', array_map( array( self::class, 'day' ), $days ) );
	}

	/** A whole-yen amount for people to read: "1,080円" in Japanese. */
	private static function yen( int $amount ): string {
		/* translators: %s: whole-yen amount with thousands separators. */
		return sprintf( __( '%s yen', 'tystudio-japanese-tax-and-store-records' ), number_format( $amount ) );
	}

	private static function details( array $data ): string {
		$gift       = 'gift' === $data['type'];
		$categories = TaxPreviewPage::categories();
		// Each line names its own day only when the lines of this document have different days.
		$dated = count( array_unique( array_column( $data['lines'], 'date' ) ) ) > 1;
		$html  = '<table><caption>' . esc_html__( 'Items', 'tystudio-japanese-tax-and-store-records' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Description', 'tystudio-japanese-tax-and-store-records' ) . '</th><th scope="col">' . esc_html__( 'Quantity', 'tystudio-japanese-tax-and-store-records' ) . '</th>';
		if ( ! $gift ) {
			$html .= '<th scope="col">' . esc_html__( 'Tax classification', 'tystudio-japanese-tax-and-store-records' ) . '</th><th scope="col">' . esc_html__( 'Net amount (JPY)', 'tystudio-japanese-tax-and-store-records' ) . '</th>'; }
		$html .= '</tr></thead><tbody>';
		foreach ( $data['lines'] as $line ) {
			$day = '';
			if ( $dated && isset( $line['date'] ) ) {
				/* translators: %s: date of the transaction of this line, such as a delivery date. */
				$day = '<br><small>' . esc_html( sprintf( __( 'Transaction date: %s', 'tystudio-japanese-tax-and-store-records' ), self::day( (string) $line['date'] ) ) ) . '</small>';
			}
			$html .= '<tr><th scope="row">' . esc_html( $line['name'] ) . $day . '</th><td>' . esc_html( (string) $line['qty'] ) . '</td>';
			if ( ! $gift ) {
				$classification = $categories[ $line['category'] ] ?? '';
				// The label of reduced-rate food already states the reduced rate.
				if ( 'newspaper' === $line['category'] ) {
					$classification .= ' (' . __( 'Reduced-rate item', 'tystudio-japanese-tax-and-store-records' ) . ')'; }
				if ( null !== $line['rate'] ) {
					$classification .= ' ' . $line['rate'] . '%'; }
				$html .= '<td>' . esc_html( trim( $classification ) ) . '</td><td>' . esc_html( number_format( $line['net'] ) ) . '</td>';
			}
			$html .= '</tr>';
		}
		return $html . '</tbody></table>';
	}

	private static function summary( array $data ): string {
		if ( 'gift' === $data['type'] ) {
			return ''; }
		$categories = TaxPreviewPage::categories();
		// Reissues retain the original amounts but can acquire a later refund status.
		$discounts = '' === ( $data['refund_status'] ?? '' ) ? ( $data['discounts'] ?? array() ) : array();
		$html      = '<table><caption>' . esc_html__( 'Tax breakdown (JPY)', 'tystudio-japanese-tax-and-store-records' ) . '</caption><thead><tr><th scope="col">' . esc_html_x( 'Tax rate', 'document column', 'tystudio-japanese-tax-and-store-records' ) . '</th><th scope="col">' . esc_html__( 'Net amount (JPY)', 'tystudio-japanese-tax-and-store-records' ) . '</th><th scope="col">' . esc_html__( 'Tax (JPY)', 'tystudio-japanese-tax-and-store-records' ) . '</th>';
		if ( $discounts ) {
			$html .= '<th scope="col">' . esc_html__( 'Discount already included (before tax, JPY)', 'tystudio-japanese-tax-and-store-records' ) . '</th>'; }
		$html .= '</tr></thead><tbody>';
		foreach ( $data['groups'] as $key => $group ) {
			$label = null === $group['rate'] ? $categories[ $key ] : $group['rate'] . '%';
			$html .= '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( number_format( $group['net'] ) ) . '</td><td>' . esc_html( null === $group['rate'] ? '—' : number_format( $group['tax'] ) ) . '</td>';
			if ( $discounts ) {
				$html .= '<td>' . esc_html( isset( $discounts[ $key ] ) ? number_format( $discounts[ $key ] ) : '—' ) . '</td>'; }
			$html .= '</tr>';
		}
		$html .= '</tbody></table>';
		$days  = array();
		foreach ( $data['lines'] as $line ) {
			if ( isset( $line['date'] ) ) {
				$days[ $line['date'] ] = ( $days[ $line['date'] ] ?? 0 ) + $line['net']; }
		}
		if ( count( $days ) > 1 ) {
			ksort( $days );
			$html .= '<table><caption>' . esc_html__( 'Net subtotals by transaction date (JPY)', 'tystudio-japanese-tax-and-store-records' ) . '</caption><tbody>';
			foreach ( $days as $day => $net ) {
				$html .= '<tr><th scope="row">' . esc_html( self::day( (string) $day ) ) . '</th><td>' . esc_html( number_format( $net ) ) . '</td></tr>'; }
			$html .= '</tbody></table>';
		}
		if ( count( $data['payments'] ?? array() ) > 1 ) {
			$html .= '<table><caption>' . esc_html__( 'Payments received by date (JPY)', 'tystudio-japanese-tax-and-store-records' ) . '</caption><tbody>';
			foreach ( $data['payments'] as $day => $received ) {
				$html .= '<tr><th scope="row">' . esc_html( self::day( (string) $day ) ) . '</th><td>' . esc_html( number_format( $received ) ) . '</td></tr>'; }
			$html .= '</tbody></table>';
		}
		// One form on every document: on a credit note the total is the refund, as its title says.
		return $html . '<p><strong>' . esc_html__( 'Total (including tax)', 'tystudio-japanese-tax-and-store-records' ) . ' &nbsp;' . esc_html( self::yen( $data['total'] ) ) . '</strong></p>';
	}

	/** The mark of a refunded order. A credit note says that it describes the original order. */
	private static function refund_mark( array $data ): string {
		$full = 'full' === $data['refund_status'];
		if ( 'credit' === $data['type'] ) {
			return $full ? __( 'Original order: refunded in full', 'tystudio-japanese-tax-and-store-records' ) : __( 'Original order: partially refunded', 'tystudio-japanese-tax-and-store-records' );
		}
		return $full ? __( 'Refunded', 'tystudio-japanese-tax-and-store-records' ) : __( 'Partially refunded', 'tystudio-japanese-tax-and-store-records' );
	}

	public static function render( array $data, string $number, int $version, string $issued ): string {
		$a     = $data['appearance'];
		$title = self::titles()[ $data['type'] ];
		$style = 'body{max-width:48rem;margin:2rem auto;padding:0 1rem;font:1rem/1.55 sans-serif;color:#151a20}h1{margin-block:.5em;border-bottom:3px solid ' . $a['accent'] . ';text-align:' . $a['heading'] . '}table{width:100%;border-collapse:collapse;margin-block:1.3em}th,td{border-bottom:1px solid #777;text-align:start;padding:' . ( 'compact' === $a['spacing'] ? '.2em' : '.55em' ) . '}caption{font-weight:bold;text-align:start}dt{font-weight:bold}dd{margin:0 0 .4em}img{max-width:10rem;max-height:5rem}p.mark{font-size:1.4em;font-weight:bold;border:2px solid;padding:.4em}@media print{body{margin:0;max-width:none}.help{display:none}tr{break-inside:avoid}thead{display:table-header-group}}';
		$html  = '<!doctype html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html( $title . ' ' . $number ) . '</title><style>' . $style . '</style></head><body><main>';
		if ( isset( $data['periods'] ) ) {
			$index = 0;
			foreach ( $data['periods'] as $period ) {
				$html .= '<article style="break-before:' . ( $index ? 'page' : 'auto' ) . '">' . self::article( array_replace( $data, $period ), $number . '-' . sprintf( '%02d', ++$index ), $version, $issued ) . '</article>';
			}
		} else {
			$html .= self::article( $data, $number, $version, $issued ); }
		return $html . '</main></body></html>';
	}

	private static function article( array $data, string $number, int $version, string $issued ): string {
		$a     = $data['appearance'];
		$title = self::titles()[ $data['type'] ];
		$html  = '';
		if ( '' !== $a['logo'] ) {
			$html .= '<img alt="" src="' . esc_attr( $a['logo'] ) . '">'; }
		$html .= '<h1>' . esc_html( $title ) . '</h1><p class="help">' . esc_html__( 'Use your browser’s Print command to print or save a PDF.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		if ( $version > 1 ) {
			/* translators: %d: version number of the reissued copy, 2 or more. */
			$html .= '<p class="mark">' . esc_html( sprintf( __( 'Reissue (version %d)', 'tystudio-japanese-tax-and-store-records' ), $version ) ) . '</p>'; }
		if ( 'receipt' === $data['type'] ) {
			// Only the order's own amount; no purpose ("tadashi-gaki") is added that the shop did not enter.
			$html .= '<p class="mark">' . esc_html__( 'Amount received (including tax)', 'tystudio-japanese-tax-and-store-records' ) . ' &nbsp;' . esc_html( self::yen( $data['total'] ) ) . '</p><p>' . esc_html__( 'We have received the amount above.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		}
		if ( 'invoice' === $data['type'] && isset( $data['transfer_note'] ) ) {
			$html .= '<p><strong>' . esc_html__( 'Payment instructions as of the issue date', 'tystudio-japanese-tax-and-store-records' ) . '</strong><br>' . nl2br( esc_html( $data['transfer_note'] ), false ) . '</p>';
		}
		if ( '' !== $data['refund_status'] && 'gift' !== $data['type'] ) {
			$html .= '<p class="mark">' . esc_html( self::refund_mark( $data ) ) . '</p>';
		}
		$html .= '<dl>' . self::term( __( 'Document number', 'tystudio-japanese-tax-and-store-records' ), $number ) . self::term( __( 'Issue date (Japan)', 'tystudio-japanese-tax-and-store-records' ), self::day( $issued ) )
			. self::term( __( 'Transaction date', 'tystudio-japanese-tax-and-store-records' ), self::day( $data['date'] ) ) . self::term( __( 'Return date', 'tystudio-japanese-tax-and-store-records' ), self::day( $data['return_date'] ?? '' ) ) . self::term( __( 'Payment date', 'tystudio-japanese-tax-and-store-records' ), self::days( $data['paid_date'] ?? '' ) )
			. self::term( __( 'Recipient', 'tystudio-japanese-tax-and-store-records' ), $data['recipient'] ) . self::term( __( 'Buyer registration number', 'tystudio-japanese-tax-and-store-records' ), $data['buyer_registration'] )
			. self::term( __( 'Issuer', 'tystudio-japanese-tax-and-store-records' ), $data['issuer'] ) . self::term( __( 'Issuer registration number', 'tystudio-japanese-tax-and-store-records' ), $data['registration'] ) . '</dl>';
		$html .= 'summary_first' === $a['ordering'] ? self::summary( $data ) . self::details( $data ) : self::details( $data ) . self::summary( $data );
		if ( '' !== $a['seal'] ) {
			$html .= '<img alt="" src="' . esc_attr( $a['seal'] ) . '">'; }
		return $html;
	}
}
