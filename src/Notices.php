<?php

declare(strict_types=1);

namespace Tangible\Licensing;

\defined('ABSPATH') || exit;

/**
 * One message in wp-admin when a plugin won't get updates: its key is
 * missing, or tangible.one turned it down.
 *
 * Only on the Dashboard, Plugins and Updates screens, and never beside the
 * onboarder's "setup" notice for the same plugin: that one leads to the key
 * field already.
 */
final class Notices {
    private const SCREENS = ['dashboard', 'plugins', 'update-core'];

    /** Whether the onboarder is speaking for this plugin on this page. */
    private bool $setupSpeaks = false;

    public function __construct(private readonly Licensing $licensing) {
    }

    public function hook(): void {
        add_filter('tangible_onboarder_notice', [$this, 'joinSetupNotice'], 10, 2);
        // After the onboarder's own, which decides whether this one is needed.
        add_action('admin_notices', [$this, 'print'], 20);
        add_action('network_admin_notices', [$this, 'print'], 20);
    }

    /**
     * Setup isn't finished and says so. While the key is missing on a live
     * site that notice can't be closed: without it there are no updates.
     *
     * @param mixed $notice
     *
     * @return mixed
     */
    public function joinSetupNotice($notice, string $slug = '') {
        if (!\is_array($notice) || $slug !== $this->licensing->plugin->slug) {
            return $notice;
        }
        $this->setupSpeaks = true;
        if (Status::None === $this->licensing->status() && $this->licensing->canManage()) {
            $notice['text'] ??= __('add your license key to finish setup.', 'tangible-licensing');
            $notice['sticky'] = !\in_array(wp_get_environment_type(), ['local', 'development'], true);
        }

        return $notice;
    }

    public function print(): void {
        $screen = get_current_screen();
        $status = $this->licensing->status();
        if ($this->setupSpeaks || null === $screen || !\in_array($screen->base, [...self::SCREENS, ...array_map(static fn (string $base): string => $base.'-network', self::SCREENS)], true)) {
            return;
        }
        if (!$status->needsAttention() || !$this->licensing->canManage()) {
            return;
        }
        $page = $this->licensing->licensePage; ?>
        <div class="notice notice-warning" data-tangible-license-notice="<?php echo esc_attr($this->licensing->plugin->slug); ?>">
          <p><strong><?php echo esc_html($this->licensing->plugin->title); ?>:</strong>
          <?php echo esc_html($status->sentence()); ?>
          <?php esc_html_e('It works as before, but gets no updates.', 'tangible-licensing'); ?>
          <?php if ('' !== $page) { ?>
            <a href="<?php echo esc_url($page); ?>"><?php esc_html_e('Open license settings', 'tangible-licensing'); ?></a>
          <?php } ?></p>
        </div>
        <?php
    }
}
