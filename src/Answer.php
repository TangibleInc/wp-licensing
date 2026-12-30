<?php

declare(strict_types=1);

namespace Tangible\Licensing;

\defined('ABSPATH') || exit;

/**
 * What tangible.one said to one request.
 *
 * `reached` is the important part: false means nobody knows, because of a
 * timeout, an error page or a server fault. It must never be read as "no".
 */
final readonly class Answer {
    /**
     * @param bool $reached whether tangible.one gave an answer at all
     * @param string $error its error code, such as LICENSE_EXPIRED, or '' when it said yes
     * @param array<string, mixed> $data the rest of the answer
     */
    public function __construct(
        public bool $reached,
        public string $error = '',
        public array $data = [],
    ) {
    }

    public function isYes(): bool {
        return $this->reached && '' === $this->error;
    }

    /** A text value from the answer, or ''. */
    public function text(string $key): string {
        $value = $this->data[$key] ?? '';

        return \is_string($value) ? $value : '';
    }

    /**
     * A nested part of the answer, or an empty array.
     *
     * @return array<string, mixed>
     */
    public function part(string $key): array {
        $value = $this->data[$key] ?? [];

        return \is_array($value) ? $value : [];
    }
}
