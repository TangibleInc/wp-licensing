<?php

declare(strict_types=1);

namespace Tangible\Licensing;

\defined('ABSPATH') || exit;

/**
 * The plugin's updates, handed to WordPress through its own hooks.
 *
 * WordPress asks `update_plugins_{host}` about every plugin with an
 * `Update URI` header, where {host} is the header's. From the answer on,
 * everything is WordPress's: the Plugins screen, automatic updates, WP-CLI.
 * The header is only a name. The server asked is always the Client's.
 */
final class Updates {
    private const A_DAY = 86400;

    /** Why the download was refused at the last moment, for the error shown. */
    private ?string $refusal = null;

    public function __construct(
        private readonly Licensing $licensing,
        private readonly Client $client,
        private readonly Store $store,
    ) {
    }

    public function hook(): void {
        // The first hook of an update check. Waiting for it saves reading the
        // plugin's header on every page view.
        add_filter('plugins_update_check_locales', [$this, 'join']);
        add_filter('upgrader_package_options', [$this, 'renewLink']);
        add_filter('upgrader_pre_download', [$this, 'refuse'], 10, 4);
        add_filter('plugins_api', [$this, 'describe'], 20, 3);
        add_action('in_plugin_update_message-'.$this->licensing->plugin->basename(), [$this, 'explain'], 10, 2);
    }

    /**
     * An update check has begun: be there when WordPress asks about this plugin.
     *
     * @param mixed $locales passed through
     *
     * @return mixed
     */
    public function join($locales) {
        $file = $this->licensing->plugin->file;
        $header = is_readable($file) ? get_file_data($file, ['uri' => 'Update URI'])['uri'] : '';
        $host = wp_parse_url($header, \PHP_URL_HOST);
        if (!\is_string($host) || '' === $host) {
            _doing_it_wrong(__METHOD__, esc_html("\"{$this->licensing->plugin->slug}\" gets no updates: its header needs an Update URI, such as https://tangible.one/plugins/{$this->licensing->plugin->slug}"), '0.1.0');
        } elseif (false === has_filter('update_plugins_'.$host, [$this, 'answer'])) {
            add_filter('update_plugins_'.$host, [$this, 'answer'], 10, 3);
        }

        return $locales;
    }

    /**
     * WordPress asks for the newest version.
     *
     * @param mixed $update
     * @param mixed $headers
     *
     * @return mixed
     */
    public function answer($update, $headers, string $file) {
        $plugin = $this->licensing->plugin;
        if ($file !== $plugin->basename()) {
            return $update;
        }
        if (Status::Unconfirmed === $this->licensing->status() || time() - $this->store->checkedAt() > self::A_DAY) {
            $this->licensing->refresh();
        }
        $answer = $this->ask();
        if (!$answer->isYes()) {
            return $update;
        }
        $page = \is_array($headers) && \is_string($headers['PluginURI'] ?? null) ? $headers['PluginURI'] : '';
        if (true !== ($answer->data['update'] ?? null) || '' === $answer->text('version')) {
            // Saying so is what lets WordPress offer the automatic updates switch.
            return ['slug' => $plugin->slug, 'version' => $plugin->version, 'url' => $page, 'package' => ''];
        }
        $release = $answer->part('release');
        $needs = $answer->part('min_required');

        return [
            'slug' => $plugin->slug,
            'version' => $answer->text('version'),
            'url' => $page,
            'package' => $answer->text('download_url'),
            'requires' => (string) ($needs['wp_version'] ?? ''),
            'requires_php' => (string) ($needs['php_version'] ?? ''),
            // Not WordPress's. It keeps them, for describe() and explain().
            'tangible_changelog' => (string) ($release['changelog'] ?? ''),
            'tangible_published' => (string) ($release['published_at'] ?? ''),
            'tangible_blocked' => $answer->text('download_blocked_reason'),
        ];
    }

    /**
     * Someone clicked Update. The link WordPress kept may be 12 hours old, and
     * links last less, so get a new one.
     *
     * @param mixed $options
     *
     * @return mixed
     */
    public function renewLink($options) {
        if (!\is_array($options) || !$this->isOurs($options['hook_extra'] ?? null)) {
            return $options;
        }
        $this->refusal = null;
        $answer = $this->ask();
        if ('' !== $answer->text('download_url')) {
            $options['package'] = $answer->text('download_url');
        } elseif ('' !== $answer->text('download_blocked_reason')) {
            $this->refusal = $this->reason($answer->text('download_blocked_reason'));
        }

        // Without an answer, the link WordPress has may still work.
        return $options;
    }

    /**
     * Stop a download tangible.one just refused, and say why.
     *
     * @param mixed $reply
     * @param mixed $package
     * @param mixed $upgrader
     * @param mixed $extra
     *
     * @return mixed
     */
    public function refuse($reply, $package = '', $upgrader = null, $extra = null) {
        if (null === $this->refusal || !$this->isOurs($extra)) {
            return $reply;
        }

        return new \WP_Error('tangible_licensing', $this->refusal);
    }

    /**
     * "View details". Without this WordPress would ask wordpress.org, and
     * might show another plugin of the same name.
     *
     * @param mixed $result
     *
     * @return mixed
     */
    public function describe($result, string $action = '', ?object $args = null) {
        $plugin = $this->licensing->plugin;
        if ('plugin_information' !== $action || $plugin->slug !== ($args->slug ?? null)) {
            return $result;
        }
        $headers = get_plugin_data($plugin->file);
        $update = get_site_transient('update_plugins')->response[$plugin->basename()] ?? null;
        $changelog = (string) ($update->tangible_changelog ?? '');

        return (object) [
            'name' => $plugin->title,
            'slug' => $plugin->slug,
            'version' => (string) ($update->new_version ?? $plugin->version),
            'author' => $headers['Author'],
            'homepage' => $headers['PluginURI'],
            'requires' => '' !== (string) ($update->requires ?? '') ? $update->requires : $headers['RequiresWP'],
            'requires_php' => '' !== (string) ($update->requires_php ?? '') ? $update->requires_php : $headers['RequiresPHP'],
            'last_updated' => (string) ($update->tangible_published ?? ''),
            'download_link' => (string) ($update->package ?? ''),
            'sections' => [
                'description' => wpautop($headers['Description']),
            ] + ('' !== $changelog ? ['changelog' => wp_kses_post($changelog)] : []),
        ];
    }

    /**
     * On the Plugins screen, after "Automatic update is unavailable": why.
     *
     * @param mixed $headers
     * @param mixed $update
     */
    public function explain($headers, $update = null): void {
        $blocked = \is_object($update) ? (string) ($update->tangible_blocked ?? '') : '';
        if ('' === $blocked) {
            return;
        }
        echo ' '.esc_html($this->reason($blocked));
        if ('' !== $this->licensing->licensePage && 'requirements_not_met' !== $blocked && $this->licensing->canManage()) {
            echo ' <a href="'.esc_url($this->licensing->licensePage).'">'.esc_html__('Open license settings', 'tangible-licensing').'</a>';
        }
    }

    /** Ask for the newest version, and note what the answer says about the license. */
    private function ask(): Answer {
        $answer = $this->client->checkForUpdate($this->store->key());
        $status = $this->licensing->status();
        if (!$answer->isYes() || Status::None === $status) {
            return $answer;
        }
        $blocked = $answer->text('download_blocked_reason');
        $now = '' !== $blocked ? Status::fromCode($blocked) : null;
        if ('' !== $answer->text('download_url')) {
            $now = Status::Active;
        }
        if (null !== $now && $now !== $status) {
            $this->store->saveStatus($now);
        }

        return $answer;
    }

    private function reason(string $blocked): string {
        if ('requirements_not_met' === $blocked) {
            return __('This version needs a newer WordPress or PHP than this site has.', 'tangible-licensing');
        }
        if (Status::None === $this->licensing->status()) {
            return Status::None->sentence();
        }

        return (Status::fromCode($blocked) ?? Status::Invalid)->sentence();
    }

    /** @param mixed $extra what the upgrader says it is updating */
    private function isOurs($extra): bool {
        return \is_array($extra) && $this->licensing->plugin->basename() === ($extra['plugin'] ?? null);
    }
}
