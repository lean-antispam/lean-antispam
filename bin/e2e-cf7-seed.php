<?php
/**
 * Stand fixture for the E2E contact-form spec: one Contact Form 7 form on one page.
 *
 * Run by `bin/e2e-env.sh` through WP-CLI (`wp eval-file`). Idempotent: a second run finds the form
 * and the page it created last time, so the stand is reusable between runs.
 *
 * @package AntiSpam\Tests
 */

// No `declare( strict_types = 1 )` here: WP-CLI runs an `eval-file` script inside a function, where
// the declaration is not the first statement and PHP refuses the file.

if ( ! \class_exists( 'WPCF7_ContactForm' ) ) {
	echo "contact-form-7 is not active; nothing to seed.\n";

	return;
}

$antispam_forms = \get_posts(
	array(
		'post_type'   => 'wpcf7_contact_form',
		'title'       => 'E2E contact form',
		'numberposts' => 1,
		'post_status' => 'any',
	)
);

$antispam_form = null;

if ( array() !== $antispam_forms ) {
	$antispam_form = \WPCF7_ContactForm::get_instance( $antispam_forms[0]->ID );
}

if ( ! $antispam_form instanceof \WPCF7_ContactForm ) {
	$antispam_form = \WPCF7_ContactForm::get_template(
		array(
			'title'  => 'E2E contact form',
			'locale' => 'en_US',
		)
	);
}

// Written on every run, not only at creation: a stand seeded before `skip_mail` existed still has
// a form that tries to send mail to a site with no mailer, and the clean submission would read
// `failed` instead of `sent`.
$antispam_form->set_properties(
	array(
		'form'                => '<p>[text* your-name] [email* your-email] [textarea your-message] [submit "Send"]</p>',
		// No mail server in the stand: CF7 reads `skip_mail` from the "Additional settings" box, not
		// from its own property bag, so the message is processed and simply not delivered.
		'additional_settings' => 'skip_mail: on',
	)
);

$antispam_form_id = $antispam_form->save();
$antispam_form_id = \is_int( $antispam_form_id ) ? $antispam_form_id : 0;

$antispam_page = \get_page_by_path( 'e2e-contact' );

if ( $antispam_page instanceof \WP_Post ) {
	$antispam_page_id = $antispam_page->ID;
} else {
	$antispam_page_id = \wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'E2E contact',
			'post_name'    => 'e2e-contact',
			'post_content' => '[contact-form-7 id="' . $antispam_form_id . '" title="E2E contact form"]',
		)
	);
}

echo 'form=' . $antispam_form_id . ' page=' . $antispam_page_id . "\n";
