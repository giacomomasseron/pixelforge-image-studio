<?php

declare(strict_types=1);

namespace App\UseCases;

use App\Repositories\GenerationRepository;
use GiacomoMasseroni\PHPCleanArchitecture\BaseUseCase;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\UseCaseInterface;
use InvalidArgumentException;

/**
 * A user's generation history, newest first.
 */
final class ListGenerationsUseCase extends BaseUseCase implements UseCaseInterface
{
    private const PER_PAGE = 12;

    public function __construct(private readonly GenerationRepository $generations) {}

    /**
     * @return array<string, mixed> One page of generations, see GenerationRepository::pageForUser().
     */
    public function handle(mixed ...$arguments): mixed
    {
        [$userId, $page] = $arguments + [null, 1];

        if (! is_int($userId) || ! is_int($page)) {
            throw new InvalidArgumentException('ListGenerationsUseCase expects a user id and a page number.');
        }

        return $this->generations->pageForUser($userId, max(1, $page), self::PER_PAGE);
    }
}
