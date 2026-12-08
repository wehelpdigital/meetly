<?php

namespace App\Services\Admin;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Who is doing an admin action: a signed-in Meetly admin, a DS AXIS staff
 * member (direct signed call; DS AXIS says who), or the console.
 */
final class AdminActor
{
    public function __construct(
        public readonly ?User $user,
        public readonly string $name,
        public readonly ?string $email,
        public readonly string $via,
        public readonly ?string $ip = null,
    ) {}

    public static function fromRequest(Request $request): self
    {
        /** @var User $user */
        $user = $request->user();

        return new self($user, $user->name, $user->email, 'meetly', $request->ip());
    }

    /** @param  array{name?: mixed, email?: mixed}  $by */
    public static function axis(array $by, ?string $ip = null): self
    {
        $name = mb_substr(trim((string) ($by['name'] ?? '')), 0, 120);
        $email = mb_substr(trim((string) ($by['email'] ?? '')), 0, 190);

        return new self(null, $name !== '' ? $name : 'DS AXIS staff', $email !== '' ? $email : null, 'axis', $ip);
    }

    public static function console(): self
    {
        return new self(null, 'Console', null, 'console');
    }

    public function isUser(User $other): bool
    {
        return $this->user !== null && $this->user->is($other);
    }

    /**
     * Who did it, as DS AXIS records it.
     *
     * @return array{name: string, email: ?string}
     */
    public function by(): array
    {
        return ['name' => $this->name, 'email' => $this->email];
    }
}
