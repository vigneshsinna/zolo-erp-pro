<?php

declare(strict_types=1);

namespace App\Ai\Schemas;

use App\Ai\Contracts\ActionInputSchemaInterface;

final class UpdateCustomerInputSchema implements ActionInputSchemaInterface
{
    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        $createRules = (new CreateCustomerInputSchema())->rules();
        $createRules['name'] = ['nullable', 'string', 'max:255'];

        return ['customer_id' => ['required', 'integer', 'min:1']] + $createRules;
    }
}
