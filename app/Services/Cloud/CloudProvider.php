<?php

namespace App\Services\Cloud;

use App\Models\CloudApp;
use App\Models\CloudDrive;

/**
 * Google Drive or Dropbox, through Meetly's own app (CloudApp). The server
 * signs in and opens each upload; the host's browser sends the video straight
 * to the provider (public/meet-app/js/meet-cloud.js). Every failure is a
 * RuntimeException with a message for people.
 */
interface CloudProvider
{
    /** Where the person allows Meetly to save into their Drive or Dropbox. */
    public function connectUrl(CloudApp $app, string $redirect, string $state): string;

    /**
     * The code the provider sent back → lasting access, and whose it is.
     *
     * @return array{access_token: string, refresh_token: string, expires_in: int, name: ?string, email: ?string, folder_id: ?string}
     */
    public function connect(CloudApp $app, string $code, string $redirect): array;

    /**
     * Opens the upload of one file: what the browser needs to send it there.
     *
     * @return array<string, mixed> google: {kind, url}; dropbox: {kind, token, expiresIn, path}
     */
    public function startUpload(CloudDrive $drive, CloudApp $app, string $name, string $mime, int $bytes, string $origin): array;

    /**
     * After the browser says it is there: checked (it is whole), with a link to it.
     *
     * @param  array<string, mixed>  $reported  what the provider told the browser
     * @return array{url: string, name: string}
     */
    public function check(CloudDrive $drive, CloudApp $app, array $reported, int $bytes): array;

    /** Meetly's access to the Drive or Dropbox ends (quietly: it is only cleaning up). */
    public function revoke(CloudDrive $drive, CloudApp $app): void;
}
