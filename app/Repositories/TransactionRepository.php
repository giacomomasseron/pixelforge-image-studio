<?php

declare(strict_types=1);

namespace App\Repositories;

use Closure;
use GiacomoMasseroni\PHPCleanArchitecture\Contracts\RepositoryInterface;
use Illuminate\Support\Facades\DB;

/**
 * Lets a use case make several repository calls succeed or fail together.
 */
final class TransactionRepository implements RepositoryInterface
{
    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public function run(Closure $callback): mixed
    {
        return DB::transaction($callback);
    }
}
