<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\User;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\RepositoryInterface;

final class UserRepository implements RepositoryInterface
{
    /**
     * Lock the user's row until the surrounding transaction ends.
     *
     * Two requests spending the same credits at the same moment then run one after the
     * other, so the second one sees what the first one held.
     */
    public function lock(int $userId): void
    {
        User::query()->whereKey($userId)->lockForUpdate()->first();
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array{name: string, email: string}>
     */
    public function namesAndEmails(array $ids): array
    {
        $users = [];

        foreach (User::query()->whereKey($ids)->get(['id', 'name', 'email']) as $user) {
            $users[$user->id] = ['name' => $user->name, 'email' => $user->email];
        }

        return $users;
    }
}
