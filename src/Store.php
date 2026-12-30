<?php

declare(strict_types=1);

namespace Tangible\Licensing;

\defined('ABSPATH') || exit;

/**
 * What one plugin's license is stored as: the key alone in its own option,
 * so it can be encrypted later without touching anything else, and beside it
 * what tangible.one last said.
 *
 * On multisite both belong to the network, as they did with
 * `tangible/updater`: plugins are updated for the whole network.
 *
 * A plugin that used `tangible/updater` keeps its license. The first read
 * copies the key, its status and the install id from the plugin's old
 * settings, and leaves them there so that going back to an older version
 * still works. The install id matters: with a new one, tangible.one would
 * count this site as another activation.
 */
final class Store {
    private const KEY = 'tangible_license_key__';

    private const RECORD = 'tangible_license__';

    /** @param string $oldSettings the option `tangible/updater` kept this plugin's license in, or '' */
    public function __construct(
        private readonly string $slug,
        private readonly string $oldSettings,
    ) {
    }

    public function key(): string {
        $this->carryOver();
        $key = get_site_option(self::KEY.$this->slug, '');

        return \is_string($key) ? $key : '';
    }

    /** Save another key. What was known about the previous one no longer counts. */
    public function saveKey(#[\SensitiveParameter] string $key): void {
        $this->carryOver();
        update_site_option(self::KEY.$this->slug, trim($key));
        $this->write(['install_id' => $this->installId()]);
    }

    /** Forget the key. The option stays, empty, so an old one isn't copied in again. */
    public function removeKey(): void {
        $this->saveKey('');
    }

    /** The key's last characters, to recognize it by. */
    public function keyEnding(): string {
        $key = $this->key();

        // Too short a key would be given away by its ending.
        return \strlen($key) >= 12 ? substr($key, -4) : '';
    }

    public function status(): Status {
        if ('' === $this->key()) {
            return Status::None;
        }
        $status = $this->record()['status'] ?? '';
        $known = Status::tryFrom(\is_string($status) ? $status : '') ?? Status::None;

        return Status::None === $known ? Status::Unconfirmed : $known;
    }

    /** When the license ends, as a timestamp, or null: it never does, or nobody said. */
    public function expires(): ?int {
        $expires = $this->record()['expires'] ?? null;

        return \is_int($expires) ? $expires : null;
    }

    /** When tangible.one last answered about this license. */
    public function checkedAt(): int {
        return (int) ($this->record()['checked_at'] ?? 0);
    }

    /** Remember an answer. Leave $expires out to keep the date already known. */
    public function saveStatus(Status $status, int|false|null $expires = false): void {
        $record = $this->record();
        $record['status'] = $status->value;
        $record['checked_at'] = time();
        if (false !== $expires) {
            $record['expires'] = $expires;
        }
        $this->write($record);
    }

    /** This site's lasting identity for its license: it survives a change of address. */
    public function installId(): string {
        $this->carryOver();
        $record = $this->record();
        $id = $record['install_id'] ?? '';
        if (\is_string($id) && '' !== $id) {
            return $id;
        }
        $id = wp_generate_uuid4();
        $this->write(['install_id' => $id] + $record);

        return $id;
    }

    /** @return array<string, mixed> */
    private function record(): array {
        $record = get_site_option(self::RECORD.$this->slug, []);

        return \is_array($record) ? $record : [];
    }

    /** @param array<string, mixed> $record */
    private function write(array $record): void {
        update_site_option(self::RECORD.$this->slug, $record);
    }

    /** Copy what `tangible/updater` stored. Once: afterwards the key's option exists, even when empty. */
    private function carryOver(): void {
        if ('' === $this->oldSettings || false !== get_site_option(self::KEY.$this->slug, false)) {
            return;
        }
        $old = get_site_option($this->oldSettings, []);
        $text = static fn (string $name): string => \is_array($old) && \is_string($old[$name] ?? null) ? trim($old[$name]) : '';
        $key = $text('license_key');
        update_site_option(self::KEY.$this->slug, $key);
        $record = $this->record();
        if ('' !== $text('install_id')) {
            $record['install_id'] = $text('install_id');
        }
        if ('' !== $key) {
            $record['status'] = match ($text('status_key')) {
                'valid', 'active' => Status::Active->value,
                'expired' => Status::Expired->value,
                'inactive', 'deactivated', 'License cleared and deactivated' => Status::Deactivated->value,
                default => Status::Unconfirmed->value,
            };
        }
        if ([] !== $record) {
            $this->write($record);
        }
    }
}
