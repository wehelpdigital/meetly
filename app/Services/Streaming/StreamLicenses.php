<?php

namespace App\Services\Streaming;

use App\Models\StreamLicense;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * The licence code that ties Meetly Streamer (the Windows app) to an account:
 * one code per account, one computer at a time. Typing the code on another
 * computer signs the first one out; a new code signs every computer out. The
 * app then works with a device token, of which only the hash is kept here.
 */
final class StreamLicenses
{
    /** No 0/O, 1/I/L: the code is read from a screen and typed. */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private const GROUPS = 4;

    private const GROUP_LENGTH = 5;

    /** The account's licence, made the first time it is asked for. */
    public function for(User $user): StreamLicense
    {
        return StreamLicense::where('user_id', $user->id)->first() ?? $this->renew($user);
    }

    /** A new code; the old one and the computer that used it stop working. */
    public function renew(User $user): StreamLicense
    {
        $code = $this->newCode();

        return StreamLicense::updateOrCreate(['user_id' => $user->id], [
            'code' => $code,
            'code_hash' => $this->codeHash($code),
            ...$this->noComputer(),
        ]);
    }

    /** Signs the computer out; the code still works. */
    public function disconnect(StreamLicense $license): void
    {
        $license->forceFill($this->noComputer())->save();
    }

    /**
     * Signs a computer in with the code (in place of the one before).
     *
     * @param  array{device_id: string, device_name?: ?string, version?: ?string}  $device
     * @return array{license: StreamLicense, token: string}|null
     */
    public function activate(string $code, array $device): ?array
    {
        $license = StreamLicense::with('user')->where('code_hash', $this->codeHash($code))->first();
        if (! $license || ! $license->user) {
            return null;
        }
        $token = Str::random(64);
        $license->forceFill([
            'token_hash' => hash('sha256', $token),
            'device_id' => $device['device_id'],
            'device_name' => $device['device_name'] ?? null,
            'app_version' => $device['version'] ?? null,
            'port' => null,
            'ready_at' => null,
            'activated_at' => now(),
        ])->save();

        return ['license' => $license, 'token' => $token];
    }

    public function byToken(?string $token): ?StreamLicense
    {
        if (! is_string($token) || strlen($token) !== 64) {
            return null;
        }

        return StreamLicense::with('user')->where('token_hash', hash('sha256', $token))->first();
    }

    /** @return array<string, null> */
    private function noComputer(): array
    {
        return array_fill_keys(['token_hash', 'device_id', 'device_name', 'app_version', 'port', 'activated_at', 'ready_at'], null);
    }

    /** MTLY-7KQ2M-… : about 99 bits, so it can't be guessed. */
    private function newCode(): string
    {
        $groups = [];
        for ($g = 0; $g < self::GROUPS; $g++) {
            $group = '';
            for ($i = 0; $i < self::GROUP_LENGTH; $i++) {
                $group .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $groups[] = $group;
        }

        return 'MTLY-'.implode('-', $groups);
    }

    /** Typed with or without dashes, spaces or capitals, it is the same code. */
    private function codeHash(string $code): string
    {
        $plain = (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($code));

        return hash('sha256', str_starts_with($plain, 'MTLY') ? $plain : 'MTLY'.$plain);
    }
}
