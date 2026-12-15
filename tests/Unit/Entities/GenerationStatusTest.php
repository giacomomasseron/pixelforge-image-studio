<?php

namespace Tests\Unit\Entities;

use App\Entities\GenerationStatus;
use PHPUnit\Framework\TestCase;

class GenerationStatusTest extends TestCase
{
    public function test_a_generation_only_moves_forward(): void
    {
        $this->assertTrue(GenerationStatus::Queued->canAdvanceTo(GenerationStatus::Processing));
        $this->assertTrue(GenerationStatus::Queued->canAdvanceTo(GenerationStatus::Succeeded));
        $this->assertTrue(GenerationStatus::Processing->canAdvanceTo(GenerationStatus::Failed));

        $this->assertFalse(GenerationStatus::Processing->canAdvanceTo(GenerationStatus::Queued));
        $this->assertFalse(GenerationStatus::Processing->canAdvanceTo(GenerationStatus::Processing));
    }

    public function test_a_finished_generation_never_changes_again(): void
    {
        foreach (GenerationStatus::cases() as $next) {
            $this->assertFalse(GenerationStatus::Succeeded->canAdvanceTo($next));
            $this->assertFalse(GenerationStatus::Failed->canAdvanceTo($next));
        }
    }
}
