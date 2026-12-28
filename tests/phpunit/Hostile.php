<?php
/**
 * The hostile applicant input shared by the escaping tests (SPEC §12, §13).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Tests;

/**
 * One payload, fed to every applicant-typed field.
 */
final class Hostile {

	public const PAYLOAD = '<script>alert(1)</script>"><img src=x onerror=1>';

	/**
	 * Every field with the payload; the email stays a valid address, with a quote.
	 *
	 * @return array<string,string>
	 */
	public static function fields(): array {
		return array(
			'name'    => self::PAYLOAD,
			'company' => self::PAYLOAD,
			'email'   => "o'neil+x@example.com",
			'phone'   => self::PAYLOAD,
			'message' => self::PAYLOAD,
		);
	}
}
