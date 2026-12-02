<?php

namespace Database\Seeders;

use App\Models\QcWorkflow;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the default QC workflow (Metadata → Artwork → Audio) the first time the Quality Control
 * feature is set up. Idempotent: it does nothing once any workflow exists, so a label's own
 * workflows and edits are never overwritten on upgrade.
 */
class QcWorkflowSeeder extends Seeder
{
    public function run(): void
    {
        if (! Schema::hasTable('qc_workflows') || QcWorkflow::query()->exists()) {
            return;
        }

        $workflow = QcWorkflow::query()->create([
            'name' => __('Standard release QC'),
            'description' => __('The default three-stage check every release passes before delivery.'),
            'is_active' => true,
            'is_default' => true,
        ]);

        $steps = [
            [__('Metadata Validation'), __('Check the release and track metadata before anything else.'), implode("\n", [
                __('• Release title (no version text in the title)'),
                __('• Primary and featured artists'),
                __('• Label information'),
                __('• Genre and sub-genre'),
                __('• Language and explicit flag'),
                __('• ISRC and UPC/EAN'),
                __('• Contributors and songwriters (composer and lyricist)'),
                __('• Release date, original release date and © / ℗ lines'),
            ])],
            [__('Artwork Validation'), __('Check the cover art against the stores’ requirements.'), implode("\n", [
                __('• Resolution and dimensions (square, min size)'),
                __('• File size and supported format'),
                __('• Clarity and quality'),
                __('• Copyright and ownership'),
                __('• No prohibited content'),
                __('• Text and branding compliance'),
            ])],
            [__('Audio Validation'), __('Check every master audio file.'), implode("\n", [
                __('• File format, sample rate and bit depth'),
                __('• Duration and track sequencing'),
                __('• Technical integrity: no clipping, distortion, silence or corruption'),
                __('• Audio matches the metadata'),
                __('• Store-specific audio requirements'),
            ])],
        ];

        foreach ($steps as $i => [$name, $description, $instructions]) {
            $workflow->steps()->create([
                'name' => $name,
                'description' => $description,
                'instructions' => $instructions,
                'position' => $i + 1,
            ]);
        }
    }
}
