<?php

declare(strict_types=1);

namespace Tangible\Licensing;

\defined('ABSPATH') || exit;

/**
 * Where a plugin's license stands on this site, as tangible.one last said.
 *
 * For display only. tangible.one decides who may download an update, so
 * nothing may switch a feature off because of this.
 */
enum Status: string {
    /** No key has been entered. */
    case None = '';
    /** A key is saved, but tangible.one hasn't confirmed it yet. */
    case Unconfirmed = 'unconfirmed';
    case Active = 'active';
    /** Someone deactivated this site. The key is kept. */
    case Deactivated = 'deactivated';
    /** The account's owner approves new sites by hand, and hasn't yet. */
    case AwaitingApproval = 'awaiting_approval';
    /** The account doesn't allow this site. */
    case SiteRefused = 'site_refused';
    case NoActivationsLeft = 'no_activations_left';
    case Expired = 'expired';
    case Revoked = 'revoked';
    /** The key is fine, but doesn't cover this plugin. */
    case WrongProduct = 'wrong_product';
    case Invalid = 'invalid';

    /** The status behind an error code or a reason for blocking a download, or null when it isn't about the license. */
    public static function fromCode(string $code): ?self {
        return match (strtolower($code)) {
            'license_invalid' => self::Invalid,
            'license_expired' => self::Expired,
            'license_revoked' => self::Revoked,
            'no_entitlement' => self::WrongProduct,
            'no_activations_left' => self::NoActivationsLeft,
            'activation_required' => self::Deactivated,
            'connection_pending' => self::AwaitingApproval,
            'connection_rejected' => self::SiteRefused,
            default => null,
        };
    }

    /** Whether someone has to do something before updates arrive. */
    public function needsAttention(): bool {
        return match ($this) {
            self::Active, self::Unconfirmed => false,
            default => true,
        };
    }

    /** One plain sentence about it, translated. */
    public function sentence(): string {
        return match ($this) {
            self::None => __('No license key has been entered.', 'tangible-licensing'),
            self::Unconfirmed => __('The key is saved. tangible.one couldn\'t be reached to confirm it, so it will be checked again shortly.', 'tangible-licensing'),
            self::Active => __('Your license is active on this site.', 'tangible-licensing'),
            self::Deactivated => __('Your license isn\'t active on this site.', 'tangible-licensing'),
            self::AwaitingApproval => __('This site is waiting for approval in the tangible.one account that owns the license.', 'tangible-licensing'),
            self::SiteRefused => __('The tangible.one account that owns the license doesn\'t allow this site.', 'tangible-licensing'),
            self::NoActivationsLeft => __('Your license is already active on as many sites as it allows.', 'tangible-licensing'),
            self::Expired => __('Your license has expired.', 'tangible-licensing'),
            self::Revoked => __('Your license has been revoked.', 'tangible-licensing'),
            self::WrongProduct => __('This license doesn\'t cover this plugin.', 'tangible-licensing'),
            self::Invalid => __('tangible.one doesn\'t recognize this license key.', 'tangible-licensing'),
        };
    }
}
