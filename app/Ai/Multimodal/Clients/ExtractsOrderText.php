<?php

declare(strict_types=1);

namespace App\Ai\Multimodal\Clients;

use App\Ai\DTOs\AiPrincipal;
use App\Ai\Multimodal\DTOs\PerceptionResult;
use App\Ai\Multimodal\Enums\ModelPurpose;

/** Tool-free text input on the same approved, metered perception channel as order photos. */
trait ExtractsOrderText
{
    public function extractOrderText(AiPrincipal $actor, string $id, string $system, string $text): PerceptionResult
    {
        return $this->dispatchPerception(
            $actor, $id, ModelPurpose::PerceptionVision, $system,
            [['type' => 'text', 'text' => $text]], strlen($system) + strlen($text), ['max_retries' => 0],
        );
    }
}
