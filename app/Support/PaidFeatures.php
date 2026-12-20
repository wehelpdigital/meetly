<?php

namespace App\Support;

use App\Models\User;

/**
 * What a paid plan (Starter) adds on top of meetings, beyond more people and
 * longer meetings. One list, so the app's locks, the pricing page and the
 * compare page say the same thing. Every key needs a paid plan running; an
 * account whose plan ended keeps its settings, but they stop working until it
 * pays again (join forms are skipped, booking pages close).
 */
final class PaidFeatures
{
    /** @var array<string, array{label: string, text: string, icon: string}> */
    public const FEATURES = [
        'branding' => [
            'label' => 'Your brand on join pages',
            'text' => 'Your logo, colours and page style on the join, registration and booking pages and in the e-mails, and your logo or icon on the goodbye screen.',
            'icon' => 'palette',
        ],
        'joinForm' => [
            'label' => 'Join and registration forms',
            'text' => 'Ask for a name, e-mail, phone and your own questions before people join.',
            'icon' => 'clipboard-list',
        ],
        'reminders' => [
            'label' => 'E-mail reminders',
            'text' => 'Registrants get reminders before a scheduled meeting, with their personal link.',
            'icon' => 'bell-ring',
        ],
        'redirect' => [
            'label' => 'Thank-you link',
            'text' => 'Send people to your own page after they register for a scheduled meeting.',
            'icon' => 'external-link',
        ],
        'attendance' => [
            'label' => 'Who joined, with export',
            'text' => 'Registrations and attendance for every meeting, ready to download as a CSV.',
            'icon' => 'users-round',
        ],
        'webhooks' => [
            'label' => 'Webhooks',
            'text' => 'Send each registrant and joiner to your CRM, sheet or automation tool as it happens.',
            'icon' => 'webhook',
        ],
        'bookings' => [
            'label' => 'Booking pages',
            'text' => 'Clients pick a time in their own time zone; it lands on your calendar in yours, with reminders.',
            'icon' => 'calendar-check',
        ],
        'liveStream' => [
            'label' => 'Go live on other platforms',
            'text' => 'Send your meeting live to Facebook, YouTube, TikTok and more, through a small Windows app.',
            'icon' => 'radio',
        ],
        'storageBoost' => [
            'label' => 'More storage with credits',
            'text' => 'Add room for recordings and files whenever you need it.',
            'icon' => 'hard-drive',
        ],
    ];

    public static function allows(?User $user, string $feature): bool
    {
        return $user !== null && isset(self::FEATURES[$feature]) && $user->isPaying() && ! $user->isSuspended();
    }

    public static function label(string $feature): string
    {
        return self::FEATURES[$feature]['label'] ?? $feature;
    }

    /** The plan that unlocks them: "Starter". */
    public static function planName(): string
    {
        return Plans::get('starter')['name'];
    }
}
