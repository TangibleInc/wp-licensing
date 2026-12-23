<?php

declare(strict_types=1);

namespace Tangible\Licensing;

use Tangible\Foundation\Identity;
use Tangible\Foundation\Plugin;

\defined('ABSPATH') || exit;

/**
 * A paid plugin's license: its key, this site's activation, and its updates.
 *
 *   $licensing = Licensing::register($plugin, [
 *       'license_page' => admin_url('options-general.php?page=my-plugin&tab=license'),
 *   ]);
 *
 * register() is the package's one static entry point. What it returns is an
 * ordinary object that belongs to the plugin. It is also the plugin's
 * identity, for a package that needs to say who is asking.
 */
final class Licensing implements Identity {
    /** @var array<string, self> */
    private static array $registered = [];

    private readonly Store $store;

    private readonly Client $client;

    private readonly Form $form;

    private function __construct(
        public readonly Plugin $plugin,
        string $product,
        string $oldSettings,
        /** Where the license form is, or '' when the plugin didn't say. */
        public readonly string $licensePage,
        private readonly bool $inSetup,
    ) {
        $this->store = new Store($plugin->slug, $oldSettings);
        $this->client = new Client($plugin, $product, $this->store);
        $this->form = new Form($this);
    }

    /**
     * Tell Licensing about a plugin. Call it when the plugin's main file loads.
     *
     * The plugin's header needs an `Update URI`, such as
     * `https://tangible.one/plugins/my-plugin`. WordPress uses it to leave
     * the plugin's updates to this package.
     *
     * $args, all optional:
     *
     *   license_page  the address of the screen that prints the form, for the
     *                 links in notices
     *   setup         whether the first page of the plugin's setup asks for
     *                 the key. Default: true
     *   product       the plugin's name on tangible.one. Default: its slug
     *   old_settings  the option `tangible/updater` kept this plugin's license
     *                 in ("{setting_prefix}_settings"), to carry it over
     *
     * The same plugin registering again gets the Licensing it already has. A
     * different plugin (another file) under a slug already taken is refused.
     *
     * @param array{license_page?: string, setup?: bool, product?: string, old_settings?: string} $args
     */
    public static function register(Plugin $plugin, array $args = []): self {
        $slug = $plugin->slug;
        $known = self::$registered[$slug] ?? null;
        if (null !== $known) {
            if ($known->plugin->file !== $plugin->file) {
                throw new \LogicException(esc_html("Licensing::register(): the slug \"{$slug}\" is already registered by another plugin"));
            }

            return $known;
        }
        $unknown = array_diff(array_keys($args), ['license_page', 'setup', 'product', 'old_settings']);
        if ([] !== $unknown) {
            // A misspelt one would otherwise be ignored, and nobody would know why.
            throw new \InvalidArgumentException(esc_html("Licensing::register(): \"{$slug}\" gives unknown arguments: ".implode(', ', $unknown)));
        }

        $licensing = self::$registered[$slug] = new self(
            $plugin,
            $args['product'] ?? $slug,
            $args['old_settings'] ?? '',
            $args['license_page'] ?? '',
            $args['setup'] ?? true,
        );
        $licensing->wire();

        return $licensing;
    }

    // ── what is known ─────────────────────────────────────────────────────

    /** The license key, or null while there is none. */
    public function credential(): ?string {
        $key = $this->store->key();

        return '' !== $key ? $key : null;
    }

    /** What tangible.one last said. For display: never switch a feature off because of it. */
    public function status(): Status {
        return $this->store->status();
    }

    /** When the license ends, as a timestamp, or null: it never does, or nobody said. */
    public function expires(): ?int {
        return $this->store->expires();
    }

    /** The key's last four characters, or '' without a key. The key itself is never shown again. */
    public function keyEnding(): string {
        return $this->store->keyEnding();
    }

    /** Whether the person asking may see and change the license. On multisite it is the network's. */
    public function canManage(): bool {
        return current_user_can(is_multisite() ? 'manage_network_plugins' : 'manage_options');
    }

    // ── what someone can do ───────────────────────────────────────────────

    /** Print the license form. Works anywhere on an admin page, inside another form too. */
    public function printForm(): void {
        $this->form->print();
    }

    /**
     * Save a key and activate this site with it.
     *
     * A key tangible.one turns down isn't saved, so it can't replace one that
     * works. When tangible.one can't be reached the key is saved and checked
     * later: our outage must not stop anyone's setup.
     *
     * The caller has checked that this person may do it.
     *
     * @return true|\WP_Error the error's code is a Status value, or 'unavailable'
     */
    public function enterKey(#[\SensitiveParameter] string $key): true|\WP_Error {
        $key = trim($key);
        if ('' === $key) {
            return self::error(Status::None);
        }
        $previous = $this->store->key();
        if ($key === $previous) {
            return $this->activate();
        }
        $answer = $this->client->activate($key);
        $status = self::statusAfterActivating($answer);
        if (null === $status) {
            return self::unavailable();
        }
        if (!self::isAccepted($status)) {
            return self::error($status);
        }
        if ('' !== $previous) {
            // Give the old license its activation back. If this fails, its
            // owner can still remove the site on tangible.one.
            $this->client->deactivate($previous);
        }
        $this->store->saveKey($key);
        $this->remember($status);

        return true;
    }

    /**
     * Activate this site with the key it already has.
     *
     * @return true|\WP_Error as for enterKey()
     */
    public function activate(): true|\WP_Error {
        $key = $this->store->key();
        if ('' === $key) {
            return self::error(Status::None);
        }
        $status = self::statusAfterActivating($this->client->activate($key));
        if (Status::Unconfirmed === $status) {
            // Nobody answered, so whatever was known still stands.
            return Status::Unconfirmed === $this->status() ? true : self::unavailable();
        }
        if (null === $status) {
            return self::unavailable();
        }
        $this->remember($status);

        return self::isAccepted($status) ? true : self::error($status);
    }

    /**
     * Give this site's activation back and keep the key. Updates stop until
     * someone activates it again.
     */
    public function deactivate(): true|\WP_Error {
        $key = $this->store->key();
        if ('' === $key) {
            return self::error(Status::None);
        }
        if (!$this->client->deactivate($key)->reached) {
            return self::unavailable();
        }
        $this->store->saveStatus(Status::Deactivated);
        $this->forgetUpdates();

        return true;
    }

    /** Give the activation back and forget the key. Forgets it even when tangible.one can't be reached. */
    public function removeKey(): void {
        $key = $this->store->key();
        if ('' === $key) {
            return;
        }
        $this->client->deactivate($key);
        $this->store->removeKey();
        $this->forgetUpdates();
    }

    /** Ask tangible.one how the license stands. A site someone deactivated is left alone. */
    public function refresh(): void {
        $status = $this->status();
        if (\in_array($status, [Status::None, Status::Deactivated], true)) {
            return;
        }
        $key = $this->store->key();
        if (Status::Active !== $status) {
            // Renewed, approved, or an activation freed since: this finds out.
            $now = self::statusAfterActivating($this->client->activate($key));
            if (null !== $now && Status::Unconfirmed !== $now) {
                $this->store->saveStatus($now);
            }
            if (Status::Active !== $now) {
                return;
            }
        }
        $this->readValidation($this->client->validate($key));
    }

    // ── inside ────────────────────────────────────────────────────────────

    private function wire(): void {
        $this->form->hook();
        (new Updates($this, $this->client, $this->store))->hook();
        (new Notices($this))->hook();
        if ($this->inSetup) {
            (new SetupField($this))->hook();
        }
    }

    private function remember(Status $status): void {
        $this->store->saveStatus($status);
        if (Status::Active === $status) {
            // Activating doesn't say when the license ends.
            $this->readValidation($this->client->validate($this->store->key()));
        }
        $this->forgetUpdates();
    }

    private function readValidation(Answer $answer): void {
        if (!$answer->reached) {
            return;
        }
        if ('' !== $answer->error) {
            $status = Status::fromCode($answer->error);
            if (null !== $status) {
                $this->store->saveStatus($status);
            }

            return;
        }
        $expires = strtotime($answer->text('expires'));
        $this->store->saveStatus(match ($answer->text('status')) {
            'active' => Status::Active,
            'expired' => Status::Expired,
            'revoked' => Status::Revoked,
            // Its word for a good key that doesn't cover this plugin.
            'inactive' => Status::WrongProduct,
            default => Status::Invalid,
        }, false !== $expires ? $expires : null);
    }

    /** What an activation makes of the license, or null when the answer isn't about it. */
    private static function statusAfterActivating(Answer $answer): ?Status {
        if (!$answer->reached) {
            return Status::Unconfirmed;
        }
        if ('' !== $answer->error) {
            return Status::fromCode($answer->error);
        }

        return match ($answer->part('connection')['state'] ?? 'approved') {
            'pending' => Status::AwaitingApproval,
            'rejected' => Status::SiteRefused,
            default => Status::Active,
        };
    }

    /** Good enough to keep, and to carry on with setup. */
    private static function isAccepted(Status $status): bool {
        return \in_array($status, [Status::Active, Status::Unconfirmed, Status::AwaitingApproval], true);
    }

    private static function error(Status $status): \WP_Error {
        return new \WP_Error(Status::None === $status ? 'missing' : $status->value, $status->sentence());
    }

    private static function unavailable(): \WP_Error {
        return new \WP_Error('unavailable', self::unavailableSentence());
    }

    /** What to say when tangible.one gave no usable answer. */
    public static function unavailableSentence(): string {
        return __('tangible.one couldn\'t answer just now. Nothing was changed. Try again in a few minutes.', 'tangible-licensing');
    }

    /** What WordPress knows about updates came with the old state of the license, so it asks again. */
    private function forgetUpdates(): void {
        delete_site_transient('update_plugins');
    }
}
