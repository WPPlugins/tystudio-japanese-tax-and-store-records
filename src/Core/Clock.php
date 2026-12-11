<?php
/**
 * UTC clock for a single operation or preview.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Core;

use DateTimeImmutable;
use DateTimeZone;

final class Clock {
	private DateTimeZone $utc;
	private ?DateTimeImmutable $instant;

	public function __construct( ?DateTimeImmutable $instant = null ) {
		$this->utc     = new DateTimeZone( 'UTC' );
		$this->instant = $instant ? $instant->setTimezone( $this->utc ) : null;
	}

	public function now(): DateTimeImmutable {
		return $this->instant ?? new DateTimeImmutable( 'now', $this->utc );
	}
}
