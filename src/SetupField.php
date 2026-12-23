<?php

declare(strict_types=1);

namespace Tangible\Licensing;

use Tangible\Foundation\Plugin;

\defined('ABSPATH') || exit;

/**
 * The license key on Welcome, the first page of a plugin's setup. A free
 * plugin has the tangible.one account card in the same place, from Connect.
 *
 * It joins `tangible/wp-onboarder` through its hooks and uses none of its
 * code. Without it those hooks never fire, and nothing here runs. They fire
 * for every plugin with a setup, so each callback first checks the plugin.
 *
 * The onboarder has checked the nonce and that the person can
 * `manage_options`. The markup uses its stylesheet.
 */
final class SetupField {
    public function __construct(private readonly Licensing $licensing) {
    }

    public function hook(): void {
        add_action('tangible_onboarder_welcome_form', [$this, 'print']);
        add_filter('tangible_onboarder_welcome_submit', [$this, 'receive'], 10, 2);
    }

    public function print(Plugin $plugin): void {
        if (!$this->asks($plugin)) {
            return;
        }
        $form = new Form($this->licensing);
        $status = $this->licensing->status(); ?>
        <h3 class="tgbl-card__title"><?php esc_html_e('Your license key', 'tangible-licensing'); ?></h3>
        <p class="tgbl-card__text"><?php $form->printWhereToFindIt(); ?> <?php esc_html_e('It activates this site and unlocks updates.', 'tangible-licensing'); ?></p>
        <label class="tui-visually-hidden" for="tgbl-license-key"><?php esc_html_e('License key', 'tangible-licensing'); ?></label>
        <input type="text" id="tgbl-license-key" name="license_key" class="tgbl-input code" autocomplete="off" spellcheck="false" value="" placeholder="<?php echo esc_attr($form->hint()); ?>" />
        <?php
        if (Status::None !== $status) {
            echo '<p class="tgbl-status'.(Status::Active === $status ? ' is-ok' : '').'">'.esc_html($status->sentence()).'</p>';
        }
    }

    /**
     * "Get started". An empty field means the key already saved.
     *
     * @param mixed $ok true, or what keeps Welcome open: false or a WP_Error
     *
     * @return mixed
     */
    public function receive($ok, Plugin $plugin) {
        if (true !== $ok || !$this->asks($plugin)) {
            return $ok;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the onboarder verified the nonce.
        $key = wp_unslash($_POST['license_key'] ?? '');
        $key = \is_string($key) ? trim(sanitize_text_field($key)) : '';
        if ('' !== $key) {
            return $this->licensing->enterKey($key);
        }

        return match ($this->licensing->status()) {
            Status::Active => true,
            Status::None => new \WP_Error('missing', __('Enter your license key to continue. You can find it in your tangible.one account.', 'tangible-licensing')),
            default => $this->licensing->activate(),
        };
    }

    /** On multisite the key is the network's, so a single site's admin isn't asked for it. */
    private function asks(Plugin $plugin): bool {
        return $plugin->slug === $this->licensing->plugin->slug && $this->licensing->canManage();
    }
}
