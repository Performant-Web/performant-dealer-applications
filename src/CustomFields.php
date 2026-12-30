<?php
/**
 * The owner's extra form questions: up to five text fields (SPEC §9, F9).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications;

/**
 * Reads and sanitises the field definitions saved on the Settings tab. Each field keeps a stable id,
 * so renaming it does not orphan answers already stored with their own label.
 */
final class CustomFields {

	/** Option holding the definitions (autoload off). */
	public const OPTION = 'perfda_custom_fields';

	/** Prefix of the form's POST name and field key: x_<id>. */
	public const PREFIX = 'x_';

	/** Most fields the owner may define. */
	public const MAX = 5;

	/** Longest answer, in characters. */
	public const ANSWER_MAX = 1000;

	/** Longest label, in characters. */
	public const LABEL_MAX = 100;

	/**
	 * The saved definitions, in saved order.
	 *
	 * @return array<string,array{label:string,required:bool,multiline:bool}> Keyed by field id.
	 */
	public static function definitions(): array {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			return array();
		}
		$fields = array();
		foreach ( $saved as $id => $field ) {
			if ( ! is_array( $field ) || ! isset( $field['label'] ) || ! is_string( $field['label'] ) || '' === $field['label'] ) {
				continue;
			}
			$fields[ (string) $id ] = array(
				'label'     => $field['label'],
				'required'  => ! empty( $field['required'] ),
				'multiline' => ! empty( $field['multiline'] ),
			);
		}
		return array_slice( $fields, 0, self::MAX, true );
	}

	/**
	 * Map cleaned form values to the answers to store, with the label as it is now.
	 * Empty optional answers are left out.
	 *
	 * @param array<string,string> $values Cleaned values keyed by form field name (x_<id>).
	 * @return array<string,array{label:string,value:string}>
	 */
	public static function answers( array $values ): array {
		$answers = array();
		foreach ( self::definitions() as $id => $field ) {
			$value = $values[ self::PREFIX . $id ] ?? '';
			if ( '' === $value ) {
				continue;
			}
			$answers[ $id ] = array(
				'label' => $field['label'],
				'value' => $value,
			);
		}
		return $answers;
	}

	/**
	 * Settings API sanitiser. The posted value is a list of rows, each with id, label, required, multiline.
	 *
	 * @param mixed $value Posted value.
	 * @return array<string,mixed> The definitions to store, or the stored ones when the input is not an array.
	 */
	public static function sanitize( $value ): array {
		if ( ! is_array( $value ) ) {
			$stored = get_option( self::OPTION, array() );
			return is_array( $stored ) ? $stored : array();
		}

		$clean = array();
		$seen  = 0;
		foreach ( $value as $key => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$label = self::clean_label( $row['label'] ?? '' );
			if ( '' === $label ) {
				continue;
			}
			++$seen;
			if ( $seen > self::MAX ) {
				add_settings_error(
					self::OPTION,
					'too_many',
					__( 'You can add up to 5 fields.', 'performant-dealer-applications' )
				);
				break;
			}
			$id = self::clean_id( $row['id'] ?? $key ); // Already-saved definitions are keyed by id, so saving them again is stable.
			if ( isset( $clean[ $id ] ) ) {
				continue; // A repeated id keeps the first.
			}
			$clean[ $id ] = array(
				'label'     => $label,
				'required'  => ! empty( $row['required'] ),
				'multiline' => ! empty( $row['multiline'] ),
			);
		}
		return $clean;
	}

	/**
	 * A plain-text label cut to the limit.
	 *
	 * @param mixed $label Posted label.
	 */
	private static function clean_label( $label ): string {
		if ( ! is_string( $label ) ) {
			return '';
		}
		return mb_substr( sanitize_text_field( $label ), 0, self::LABEL_MAX );
	}

	/**
	 * The posted id when it is f_ plus 8 lowercase letters or digits, else a new one.
	 *
	 * @param mixed $id Posted id.
	 */
	private static function clean_id( $id ): string {
		if ( is_string( $id ) && 1 === preg_match( '/^f_[a-z0-9]{8}$/', $id ) ) {
			return $id;
		}
		return 'f_' . strtolower( wp_generate_password( 8, false ) );
	}
}
