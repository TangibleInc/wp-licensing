<?php

declare(strict_types=1);

namespace Tangible\Licensing;

\defined('ABSPATH') || exit;

/**
 * The license form, and the handler behind it.
 *
 * A settings screen usually wraps its tabs in a form of its own, and HTML
 * doesn't allow one form inside another. So the fields name their form, which
 * is printed, empty, at the end of the page.
 *
 * The saved key is never sent back to the browser: only its last characters.
 */
final class Form {
    private const ACTION = 'tangible_licensing_';

    /** The address parameter that carries an outcome back to the form. */
    private const OUTCOME = 'tangible_license_';

    private bool $printed = false;

    public function __construct(private readonly Licensing $licensing) {
    }

    public function hook(): void {
        add_action('admin_post_'.$this->action(), [$this, 'receive']);
    }

    public function print(): void {
        if (!$this->licensing->canManage()) {
            echo '<p>'.esc_html__('Only an administrator can change this license.', 'tangible-licensing').'</p>';

            return;
        }
        if (!$this->printed) {
            $this->printed = true;
            add_action('admin_footer', [$this, 'printEmptyForm']);
        }
        $status = $this->licensing->status();
        $has = Status::None !== $status;
        $form = $this->id();
        $this->printOutcome(); ?>
        <table class="form-table" role="presentation">
          <?php if ($has) { ?>
            <tr>
              <th scope="row"><?php esc_html_e('Status', 'tangible-licensing'); ?></th>
              <td><p data-tangible-license-status="<?php echo esc_attr($status->value); ?>"><?php echo esc_html($this->standing()); ?></p></td>
            </tr>
          <?php } ?>
          <tr>
            <th scope="row"><label for="<?php echo esc_attr($form); ?>-key"><?php esc_html_e('License key', 'tangible-licensing'); ?></label></th>
            <td>
              <input type="text" class="regular-text code" id="<?php echo esc_attr($form); ?>-key" name="license_key" form="<?php echo esc_attr($form); ?>"
                     value="" placeholder="<?php echo esc_attr($this->hint()); ?>" autocomplete="off" spellcheck="false" />
              <button type="submit" class="button <?php echo $has ? '' : 'button-primary'; ?>" name="do" value="enter" form="<?php echo esc_attr($form); ?>"><?php echo $has ? esc_html__('Use this key instead', 'tangible-licensing') : esc_html__('Activate', 'tangible-licensing'); ?></button>
              <p class="description"><?php $this->printWhereToFindIt(); ?></p>
            </td>
          </tr>
          <?php if ($has) { ?>
            <tr>
              <th scope="row"><?php esc_html_e('This site', 'tangible-licensing'); ?></th>
              <td>
                <?php if (Status::Active === $status) { ?>
                  <button type="submit" class="button" name="do" value="deactivate" form="<?php echo esc_attr($form); ?>"><?php esc_html_e('Deactivate this site', 'tangible-licensing'); ?></button>
                <?php } else { ?>
                  <button type="submit" class="button button-primary" name="do" value="activate" form="<?php echo esc_attr($form); ?>"><?php esc_html_e('Activate this site', 'tangible-licensing'); ?></button>
                <?php } ?>
                <button type="submit" class="button-link button-link-delete" name="do" value="remove" form="<?php echo esc_attr($form); ?>"><?php esc_html_e('Remove the key', 'tangible-licensing'); ?></button>
                <p class="description"><?php esc_html_e('Deactivating frees the license for another site and stops updates here. The plugin keeps working.', 'tangible-licensing'); ?></p>
              </td>
            </tr>
          <?php } ?>
        </table>
        <?php
    }

    /** WordPress calls this at the end of a page that has the fields. */
    public function printEmptyForm(): void {
        ?>
        <form id="<?php echo esc_attr($this->id()); ?>" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
          <input type="hidden" name="action" value="<?php echo esc_attr($this->action()); ?>" />
          <?php wp_nonce_field($this->action()); ?>
        </form>
        <?php
    }

    /** WordPress calls this when the form is sent. */
    public function receive(): never {
        check_admin_referer($this->action());
        if (!$this->licensing->canManage()) {
            wp_die(esc_html__('Only an administrator can change this license.', 'tangible-licensing'), '', ['response' => 403]);
        }
        $post = wp_unslash($_POST);
        $key = $post['license_key'] ?? '';
        $do = $post['do'] ?? '';
        $outcome = match ($do) {
            'enter' => $this->licensing->enterKey(\is_string($key) ? sanitize_text_field($key) : ''),
            'activate' => $this->licensing->activate(),
            'deactivate' => $this->licensing->deactivate(),
            'remove' => $this->licensing->removeKey(),
            default => null,
        };
        $code = is_wp_error($outcome) ? (string) $outcome->get_error_code() : '';
        $back = wp_get_referer();
        $back = remove_query_arg($this->outcome(), false !== $back ? $back : admin_url());
        wp_safe_redirect('' !== $code ? add_query_arg($this->outcome(), $code, $back) : $back);
        exit;
    }

    /** What went wrong, after coming back. The address only picks one of our own sentences. */
    private function printOutcome(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which fixed sentence is shown.
        $code = $_GET[$this->outcome()] ?? null;
        $sentence = match (true) {
            !\is_string($code) => null,
            'missing' === $code => __('Enter a license key first.', 'tangible-licensing'),
            'unavailable' === $code => Licensing::unavailableSentence(),
            default => Status::tryFrom($code)?->sentence(),
        };
        if (null !== $sentence) {
            echo '<div class="notice notice-error inline"><p>'.esc_html($sentence).'</p></div>';
        }
    }

    /** How the license stands, with its end date when that is known. */
    private function standing(): string {
        $status = $this->licensing->status();
        $expires = $this->licensing->expires();
        if (Status::Active !== $status || null === $expires) {
            return $status->sentence();
        }

        /* translators: 1: "Your license is active on this site." 2: a date */
        return \sprintf(__('%1$s It runs until %2$s.', 'tangible-licensing'), $status->sentence(), wp_date((string) get_option('date_format'), $expires));
    }

    /** What stands in the empty field: the saved key's ending, or what a key looks like. */
    public function hint(): string {
        $ending = $this->licensing->keyEnding();
        if ('' !== $ending) {
            /* translators: %s: the last four characters of the license key */
            return \sprintf(__('Saved, ends in %s', 'tangible-licensing'), $ending);
        }

        return Status::None === $this->licensing->status() ? 'XXXX-XXXX-XXXX-XXXX' : __('Saved', 'tangible-licensing');
    }

    public function printWhereToFindIt(): void {
        printf(
            /* translators: %s: a link, "tangible.one account" */
            esc_html__('Find it in your %s.', 'tangible-licensing'),
            '<a href="https://tangible.one/licensing" target="_blank" rel="noopener">'.esc_html__('tangible.one account', 'tangible-licensing').'</a>'
        );
    }

    private function id(): string {
        return 'tangible-license-'.$this->licensing->plugin->slug;
    }

    private function action(): string {
        return self::ACTION.$this->licensing->plugin->slug;
    }

    private function outcome(): string {
        return self::OUTCOME.$this->licensing->plugin->slug;
    }
}
