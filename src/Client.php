<?php

declare(strict_types=1);

namespace Tangible\Licensing;

use Tangible\Foundation\Plugin;

\defined('ABSPATH') || exit;

/**
 * The only code that contacts tangible.one, through its API v1.
 *
 * The key travels in a header, over verified TLS: never in a URL, where
 * servers and proxies would log it.
 *
 * A site talks to another server with TANGIBLE_CLOUD_API or
 * TANGIBLE_CLOUD_URL in wp-config.php. Both may hold the bare address or the
 * older form ending in /api/edd.
 */
final class Client {
    private const SERVER = 'https://api.tangible.one';

    /** @param string $product the plugin's name on tangible.one */
    public function __construct(
        private readonly Plugin $plugin,
        private readonly string $product,
        private readonly Store $store,
    ) {
    }

    /** Ask whether a key is good. Doesn't say whether this site is activated. */
    public function validate(#[\SensitiveParameter] string $key): Answer {
        return $this->ask($key, 'licenses/validate');
    }

    /** Activate this site. Repeating it uses no second activation. */
    public function activate(#[\SensitiveParameter] string $key): Answer {
        return $this->ask($key, 'activations', ['action' => 'activate']);
    }

    public function deactivate(#[\SensitiveParameter] string $key): Answer {
        return $this->ask($key, 'activations', ['action' => 'deactivate']);
    }

    /**
     * Ask for the newest version. With a good key the answer has a download
     * link, which expires within hours.
     *
     * tangible.one also activates a site that sends a good key and was never
     * activated. One that was deactivated stays so.
     */
    public function checkForUpdate(#[\SensitiveParameter] string $key): Answer {
        return $this->ask($key, 'updates/check', [
            'channel' => 'stable',
            'requirements' => [
                'wp_version' => wp_get_wp_version(),
                'php_version' => \PHP_VERSION,
            ],
        ]);
    }

    /** @param array<string, mixed> $more */
    private function ask(#[\SensitiveParameter] string $key, string $path, array $more = []): Answer {
        $answer = $this->send($path, $more, '' === $key ? [] : ['Authorization' => 'License '.$key]);
        if ('' !== $key && 'LICENSE_INVALID' === $answer->error) {
            // Some hosts strip the Authorization header on the way out, and
            // then a good key looks like a missing one.
            return $this->send($path, $more, ['X-License-Key' => $key]);
        }

        return $answer;
    }

    /**
     * @param array<string, mixed> $more
     * @param array<string, string> $headers
     */
    private function send(string $path, array $more, #[\SensitiveParameter] array $headers): Answer {
        $response = wp_remote_post(self::server().'/api/v1/'.$path, [
            'timeout' => 15,
            // A redirect would carry the key to wherever it points.
            'redirection' => 0,
            'headers' => $headers + ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            'body' => (string) wp_json_encode([
                'asset' => ['slug' => $this->product],
                'current_version' => $this->plugin->version,
                'install_id' => $this->store->installId(),
                'site_url' => home_url(),
                'environment' => wp_get_environment_type(),
            ] + $more),
        ]);
        if (is_wp_error($response)) {
            return new Answer(false);
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!\is_array($data)) {
            return new Answer(false);
        }
        // Some errors come with status 200, so the body decides.
        $error = $data['error'] ?? null;
        if (null === $error) {
            return new Answer(200 === (int) wp_remote_retrieve_response_code($response), '', $data);
        }
        $code = \is_array($error) && \is_string($error['code'] ?? null) ? $error['code'] : '';
        // Its own fault, or something it didn't name: no answer about the license.
        if ('' === $code || 'INTERNAL_ERROR' === $code) {
            return new Answer(false);
        }

        return new Answer(true, $code, $data);
    }

    /** tangible.one's address, without a trailing slash. */
    private static function server(): string {
        foreach (['TANGIBLE_CLOUD_API', 'TANGIBLE_CLOUD_URL'] as $name) {
            $given = \defined($name) ? \constant($name) : null;
            if (\is_string($given) && '' !== trim($given)) {
                return (string) preg_replace('#/api/edd$#', '', rtrim(trim($given), '/'));
            }
        }

        return self::SERVER;
    }
}
