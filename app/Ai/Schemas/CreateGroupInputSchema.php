<?php

declare(strict_types=1);

namespace App\Ai\Schemas;

use App\Ai\Contracts\ActionInputSchemaInterface;

final class CreateGroupInputSchema implements ActionInputSchemaInterface
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return (new CreateCompanyGroupInputSchema())->rules();
    }
}

