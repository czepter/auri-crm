<?php

namespace Database\Factories\Documents;

use App\Documents\Enums\LegacyDocumentType;
use App\Documents\Models\LegacyDocument;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LegacyDocument>
 */
class LegacyDocumentFactory extends Factory
{
    protected $model = LegacyDocument::class;

    public function definition(): array
    {
        return [
            'type' => LegacyDocumentType::Invoice,
            'number' => '2019-'.fake()->unique()->numerify('####'),
            'issued_on' => '2019-06-21',
            'amount' => 185000,
        ];
    }
}
