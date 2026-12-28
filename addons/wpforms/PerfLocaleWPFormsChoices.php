<?php
/**
 * Choices of a translated WPForms form, loaded when such a form is rendered.
 *
 * @package PerfLocale
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shows a choice's translated label and posts the source form's value, the only one WPForms accepts at submit.
 */
final class PerfLocaleWPFormsChoices {

	/**
	 * Fields that post a choice's label. Never a payment field: its value is the price.
	 */
	private const LABEL_TYPES = [ 'select', 'radio', 'checkbox', 'gdpr-checkbox' ];

	/**
	 * Swap the choice labels by choice id; the source label becomes the value, as with WPForms' "Show Values".
	 *
	 * @param array<string, mixed>     $field      Source field with choices.
	 * @param array<int|string, mixed> $translated The translated field's choices.
	 * @return array<string, mixed>
	 */
	public static function translate( array $field, array $translated ): array {
		$type    = is_string( $field['type'] ?? null ) ? $field['type'] : '';
		$keep    = empty( $field['show_values'] ) && in_array( $type, self::LABEL_TYPES, true );
		$choices = is_array( $field['choices'] ?? null ) ? $field['choices'] : [];

		foreach ( $choices as $id => $choice ) {
			if ( ! is_array( $choice ) ) {
				continue;
			}

			if ( $keep ) {
				// WPForms starts the text box of an "Other" choice with its value.
				if ( ! empty( $choice['other'] ) ) {
					$field['perflocale_other_text'] = $choice['value'] ?? '';
					add_filter( "wpforms_field_{$type}_other_choice_default_value", [ self::class, 'other_text' ], 5, 2 );
				}

				$choice['value'] = $choice['label'] ?? '';
			}

			$copy = $translated[ $id ] ?? null;

			if ( ! empty( $choice['label'] ) && is_array( $copy ) && ! empty( $copy['label'] ) ) {
				$choice['label'] = $copy['label'];
			}

			$choices[ $id ] = $choice;
		}

		$field['choices'] = $choices;

		if ( $keep ) {
			$field['show_values'] = '1';

			// This type ignores show_values.
			if ( 'gdpr-checkbox' === $type ) {
				add_filter( 'wpforms_field_properties_gdpr-checkbox', [ self::class, 'gdpr_values' ], 10, 2 );
			}
		}

		return $field;
	}

	/**
	 * Start the text box of an "Other" choice with its stored text, not with the label translate() put there.
	 *
	 * @param mixed $text  Start text.
	 * @param mixed $field Field as translate() left it.
	 * @return mixed
	 */
	public static function other_text( $text, $field ) {
		return is_array( $field ) && isset( $field['perflocale_other_text'] ) ? $field['perflocale_other_text'] : $text;
	}

	/**
	 * Post the source label of a translated GDPR box.
	 *
	 * @param mixed $properties Field properties, after WPForms' own callback (priority 5).
	 * @param mixed $field      Field as translate() left it.
	 * @return mixed
	 */
	public static function gdpr_values( $properties, $field ) {
		if ( ! is_array( $properties ) || ! is_array( $field ) || empty( $field['show_values'] ) || ! is_array( $field['choices'] ?? null ) ) {
			return $properties;
		}

		$inputs = is_array( $properties['inputs'] ?? null ) ? $properties['inputs'] : [];

		foreach ( $field['choices'] as $id => $choice ) {
			$input = $inputs[ $id ] ?? null;
			$attr  = is_array( $input ) ? $input['attr'] ?? null : null;

			if ( is_array( $input ) && is_array( $attr ) && isset( $attr['value'] ) && is_array( $choice ) && isset( $choice['value'] ) ) {
				$attr['value'] = $choice['value'];
				$input['attr'] = $attr;
				$inputs[ $id ] = $input;
			}
		}

		if ( [] !== $inputs ) {
			$properties['inputs'] = $inputs;
		}

		return $properties;
	}
}
