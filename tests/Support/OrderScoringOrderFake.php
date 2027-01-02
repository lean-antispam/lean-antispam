<?php
/**
 * Test double: the parts of a WooCommerce order the scoring listener touches (ADR-080).
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

/**
 * The parts of a WooCommerce order the listener touches.
 */
final class OrderScoringOrderFake {

	/**
	 * Status the listener moved the order to, null when it did not.
	 *
	 * @var string|null
	 */
	public ?string $status = null;

	/**
	 * Note the listener attached.
	 *
	 * @var string|null
	 */
	public ?string $note = null;

	/**
	 * Builds the fake.
	 *
	 * @param string $email Billing address.
	 * @param string $total Order total.
	 */
	public function __construct(
		private readonly string $email,
		private readonly string $total
	) {
	}

	/**
	 * Billing address.
	 *
	 * @return string
	 */
	public function get_billing_email(): string {
		return $this->email;
	}

	/**
	 * Order total.
	 *
	 * @return string
	 */
	public function get_total(): string {
		return $this->total;
	}

	/**
	 * Order id.
	 *
	 * @return int
	 */
	public function get_id(): int {
		return 42;
	}

	/**
	 * Status change.
	 *
	 * @param string $status New status.
	 * @param string $note Order note.
	 * @return void
	 */
	public function update_status( string $status, string $note = '' ): void {
		$this->status = $status;
		$this->note   = $note;
	}
}
