<?php
/**
 * Practitioner application form: the designed three-step form (Detoxamin design, page "practitioner-apply").
 *
 * The markup and its data-* hooks match the design so the design plugin's forms.js (account.js block
 * "Practitioner application") and site.css drive it unchanged: [data-apply] > form[data-apf] with three
 * .ap-s[data-ap] steps, .ptype chips, fields fn/ln/email/tel/pname/paddr/web/lic/lst/file/msg/agree.
 * Only one form per page (the script looks for the first [data-apf]).
 *
 * A theme can override this file in smartway-practitioner-manager/registration/form.php.
 *
 * Available: $atts (eyebrow_tag p|h1|h2, wrap yes|no, terms_url), $spm_states (US state codes),
 * $before (HTML printed above the form inside the page wrapper: the declined status box or a staff note; already escaped).
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$spm_tag   = in_array( $atts['eyebrow_tag'], array( 'p', 'h1', 'h2' ), true ) ? $atts['eyebrow_tag'] : 'p';
$spm_wrap  = 'no' !== $atts['wrap'];
$spm_terms = '' !== $atts['terms_url'] ? $atts['terms_url'] : home_url( '/terms-conditions/' );
$spm_types = SPM_Registration::practitioner_types();
$spm_chip  = array(
	'Medical doctor (MD/DO)'          => __( 'Medical doctor (MD/DO)', 'smartway-practitioner-manager' ),
	'Naturopathic doctor (ND)'        => __( 'Naturopathic doctor (ND)', 'smartway-practitioner-manager' ),
	'Chiropractor (DC)'               => __( 'Chiropractor (DC)', 'smartway-practitioner-manager' ),
	'Nurse practitioner (NP)'         => __( 'Nurse practitioner (NP)', 'smartway-practitioner-manager' ),
	'Integrative / functional clinic' => __( 'Integrative / functional clinic', 'smartway-practitioner-manager' ),
	'Pharmacist'                      => __( 'Pharmacist', 'smartway-practitioner-manager' ),
	'Other licensed practitioner'     => __( 'Other licensed practitioner', 'smartway-practitioner-manager' ),
);
$spm_opt   = ' <i>' . esc_html__( '(optional)', 'smartway-practitioner-manager' ) . '</i>';
?>
<?php if ( $spm_wrap ) : ?>
<div class="co-main spm-apply"><section class="co-sec auth"><div class="wrap">
<?php endif; ?>
<?php echo $before; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped templates. ?>
<div class="ap-g"><div class="ap-card" data-apply><div class="ap-top"><<?php echo esc_attr( $spm_tag ); ?> class="eyebrow"><?php esc_html_e( 'Practitioner application', 'smartway-practitioner-manager' ); ?></<?php echo esc_attr( $spm_tag ); ?>><span class="ap-c" data-apc><?php esc_html_e( 'Step 1 of 3', 'smartway-practitioner-manager' ); ?></span></div>
<div class="ap-bar"><i data-apbar></i></div><form data-apf novalidate method="post"><div class="ap-s on" data-ap="1"><h2><?php esc_html_e( 'Your details', 'smartway-practitioner-manager' ); ?></h2><p class="muted"><?php esc_html_e( 'No password needed now. Once we approve you, we create your account and email you a link to set your password.', 'smartway-practitioner-manager' ); ?></p>
<div class="g2"><label class="fld "><span><?php esc_html_e( 'First name', 'smartway-practitioner-manager' ); ?></span><input name="fn" type="text" autocomplete="given-name" placeholder="" maxlength="100" required ></label><label class="fld "><span><?php esc_html_e( 'Last name', 'smartway-practitioner-manager' ); ?></span><input name="ln" type="text" autocomplete="family-name" placeholder="" maxlength="100" required ></label></div><label class="fld "><span><?php esc_html_e( 'Work email', 'smartway-practitioner-manager' ); ?></span><input name="email" type="email" autocomplete="email" placeholder="<?php esc_attr_e( 'you@yourclinic.com', 'smartway-practitioner-manager' ); ?>" maxlength="190" required ></label><label class="fld "><span><?php esc_html_e( 'Phone', 'smartway-practitioner-manager' ); ?></span><input name="tel" type="tel" autocomplete="tel" placeholder="" maxlength="40" required ></label></div><div class="ap-s" data-ap="2"><h2><?php esc_html_e( 'Your practice', 'smartway-practitioner-manager' ); ?></h2><p class="muted"><?php esc_html_e( 'Tell us where you practise.', 'smartway-practitioner-manager' ); ?></p><p class="bb-l"><?php esc_html_e( 'Practitioner type', 'smartway-practitioner-manager' ); ?></p><div class="ptypes" data-tchips><?php foreach ( $spm_types as $spm_type ) : ?><button type="button" class="ptype" data-v="<?php echo esc_attr( $spm_type ); ?>"><?php echo esc_html( isset( $spm_chip[ $spm_type ] ) ? $spm_chip[ $spm_type ] : $spm_type ); ?></button><?php endforeach; ?></div>
<label class="fld "><span><?php esc_html_e( 'Practice or clinic name', 'smartway-practitioner-manager' ); ?></span><input name="pname" type="text" autocomplete="organization" placeholder="" maxlength="190" required ></label><label class="fld "><span><?php esc_html_e( 'Practice address', 'smartway-practitioner-manager' ); ?></span><input name="paddr" type="text" autocomplete="street-address" placeholder="<?php esc_attr_e( 'Street, city, state, ZIP', 'smartway-practitioner-manager' ); ?>" maxlength="255" required ></label><label class="fld "><span><?php esc_html_e( 'Practice website', 'smartway-practitioner-manager' ); ?><?php echo $spm_opt; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?></span><input name="web" type="url" autocomplete="url" placeholder="https://" maxlength="255" ></label></div><div class="ap-s" data-ap="3"><h2><?php esc_html_e( 'Verification', 'smartway-practitioner-manager' ); ?></h2><p class="muted"><?php esc_html_e( 'Give us one thing we can check: your website, a license number or a certificate. Our team reviews every application by hand. It’s never shown publicly.', 'smartway-practitioner-manager' ); ?></p>
<div class="g2"><label class="fld "><span><?php esc_html_e( 'License number', 'smartway-practitioner-manager' ); ?><?php echo $spm_opt; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?></span><input name="lic" type="text" autocomplete="off" placeholder="" maxlength="100" ></label><label class="fld"><span><?php esc_html_e( 'Issuing state', 'smartway-practitioner-manager' ); ?><?php echo $spm_opt; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?></span><select name="lst"><option value=""><?php esc_html_e( 'Choose', 'smartway-practitioner-manager' ); ?></option><?php foreach ( $spm_states as $spm_state ) : ?><option><?php echo esc_html( $spm_state ); ?></option><?php endforeach; ?></select></label></div>
<label class="drop" data-drop><input type="file" accept=".pdf,.jpg,.jpeg,.png" hidden><span><svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 16V4M7 9l5-5 5 5"/><path d="M4 16v4h16v-4"/></svg></span><b><?php esc_html_e( 'Upload a license or certificate', 'smartway-practitioner-manager' ); ?></b><small><?php esc_html_e( 'PDF, JPG or PNG', 'smartway-practitioner-manager' ); ?></small><em data-file></em></label>
<label class="fld"><span><?php esc_html_e( 'How can we help?', 'smartway-practitioner-manager' ); ?><?php echo $spm_opt; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?></span><textarea name="msg" rows="3" maxlength="2000" placeholder="<?php esc_attr_e( 'For example, how many patients you expect to start on Detoxamin', 'smartway-practitioner-manager' ); ?>"></textarea></label>
<label class="chk"><input type="checkbox" name="agree" required><span><?php
printf(
	/* translators: %s: link to the practitioner terms, with the word "terms" */
	esc_html__( 'I agree to the practitioner %s and confirm the details above are accurate.', 'smartway-practitioner-manager' ),
	'<a href="' . esc_url( $spm_terms ) . '">' . esc_html__( 'terms', 'smartway-practitioner-manager' ) . '</a>'
);
?></span></label></div><p class="err" data-err hidden></p>
<div class="ap-nav"><button type="button" class="linkb" data-ap-back hidden><?php esc_html_e( '← Back', 'smartway-practitioner-manager' ); ?></button><span class="saved" data-saved><?php esc_html_e( 'Progress saved', 'smartway-practitioner-manager' ); ?></span><button type="submit" class="btn-ink" data-ap-next><?php esc_html_e( 'Continue', 'smartway-practitioner-manager' ); ?></button></div></form></div>
<aside class="ap-side"><h3><?php esc_html_e( 'How it works', 'smartway-practitioner-manager' ); ?></h3><ol class="ap-tl"><li><b><?php esc_html_e( 'Apply', 'smartway-practitioner-manager' ); ?></b><span><?php esc_html_e( 'About 3 minutes. No password, no sign-up needed.', 'smartway-practitioner-manager' ); ?></span></li><li><b><?php esc_html_e( 'We review it by hand', 'smartway-practitioner-manager' ); ?></b><span><?php esc_html_e( 'Our team checks your website, license or certificate.', 'smartway-practitioner-manager' ); ?></span></li>
<li><b><?php esc_html_e( 'We create your account', 'smartway-practitioner-manager' ); ?></b><span><?php esc_html_e( 'You get an email with a link to set your password.', 'smartway-practitioner-manager' ); ?></span></li><li><b><?php esc_html_e( 'Order at wholesale', 'smartway-practitioner-manager' ); ?></b><span><?php esc_html_e( 'Sign in with that email. Your prices appear everywhere on the site.', 'smartway-practitioner-manager' ); ?></span></li></ol>
<div class="ap-help"><b><?php esc_html_e( 'Prefer to talk to us?', 'smartway-practitioner-manager' ); ?></b><span>info@detoxamin.com<br><?php esc_html_e( '1‑800‑522‑8974 (US) · 1‑619‑354‑2728 (international)', 'smartway-practitioner-manager' ); ?></span></div></aside></div>
<?php if ( $spm_wrap ) : ?>
</div></section></div>
<?php endif; ?>
