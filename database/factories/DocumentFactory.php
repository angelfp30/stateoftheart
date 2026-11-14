<?php

namespace Database\Factories;

use App\Models\Document;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Document> */
class DocumentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'original_name' => 'synthetic-test.pdf',
            'storage_disk' => 'documents',
            'private_path' => 'projects/'.Str::uuid().'/'.Str::uuid().'.pdf',
            'sha256' => hash('sha256', Str::uuid()->toString()),
            'mime' => 'application/pdf',
            'size' => 1024,
            'status' => 'stored',
            'pdf_structure_status' => 'valid_by_local_parser',
            'text_diagnostic' => 'not_recovered',
        ];
    }

    public function uploading(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'uploading',
            'upload_token' => Str::uuid()->toString(),
            'upload_expires_at' => now()->addMinutes(5),
            'pdf_structure_status' => 'not_checked',
            'text_diagnostic' => 'not_checked',
        ]);
    }
}
