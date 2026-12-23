<?php

namespace Database\Factories\SmartClass;

use App\Models\SmartClass\Document;
use App\Models\SmartClass\DocumentOpen;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * One time a PDF was opened.
 *
 * @extends Factory<DocumentOpen>
 */
class DocumentOpenFactory extends Factory
{
    protected $model = DocumentOpen::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'document_id' => Document::factory(),
            'user_id' => 1,
            'opened_at' => now(),
            'via' => DocumentOpen::WEB,
        ];
    }
}
