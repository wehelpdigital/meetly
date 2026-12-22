<?php

namespace App\Support;

/**
 * The platforms a meeting can go live on. `server` is the platform's usual
 * address for a stream key (its own page shows the exact one); `account` says
 * Meetly can connect a Page or channel there and make the live video itself.
 */
final class StreamPlatforms
{
    /** @var array<string, array{name: string, account: bool, server: ?string}> */
    public const ALL = [
        'facebook' => ['name' => 'Facebook', 'account' => true, 'server' => 'rtmps://live-api-s.facebook.com:443/rtmp/'],
        'youtube' => ['name' => 'YouTube', 'account' => true, 'server' => 'rtmps://a.rtmps.youtube.com/live2'],
        'tiktok' => ['name' => 'TikTok', 'account' => false, 'server' => null],
        'custom' => ['name' => 'Another platform', 'account' => false, 'server' => null],
    ];

    /** The ones with their own app to connect. */
    public const WITH_ACCOUNTS = ['facebook', 'youtube'];

    /**
     * Shown as "coming soon": shopping platforms whose sellers go live in their own apps. A seller whose account
     * gives them a stream key (an OBS or RTMP address) can already use it under "Another platform".
     *
     * @var array<string, array{name: string, colour: string}>
     */
    public const SOON = [
        'shopee' => ['name' => 'Shopee Live', 'colour' => '#ee4d2d'],
        'lazada' => ['name' => 'Lazada Live', 'colour' => '#0f146d'],
    ];

    public static function name(string $platform): string
    {
        return self::ALL[$platform]['name'] ?? $platform;
    }

    /** An RTMP server address: rtmp:// or rtmps://, a host and a path, nothing a browser would open. */
    public static function isServerUrl(string $url): bool
    {
        return strlen($url) <= 500 && preg_match('~^rtmps?://[A-Za-z0-9.\-]+(:\d{1,5})?(/[^\s\x00-\x1f]*)?$~', $url) === 1;
    }
}
