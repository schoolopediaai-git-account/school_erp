<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Report card designs (M12-06, F-06).
 *
 * A design is a list of blocks - letterhead, title, student details, marks,
 * co-scholastic, summary, remark, signatures, a note - in the order they are
 * printed, each on or off and with its own settings; and the look of the page
 * around them. Nothing about a card's layout is written in a template file
 * any more: ReportCardLayout reads the design and the blocks print it.
 *
 *   - `layout`    the blocks, in order (ReportCardLayout::normalise keeps it
 *                 to blocks and settings the renderer knows)
 *   - `settings`  colour, text size, paper, orientation, watermark
 *
 * A school can have several designs - Primary, Middle, Board classes - and one
 * is its default. A result setup says which design its cards are printed in;
 * none means the default, and no design at all means the built-in one, which
 * is exactly the card the school printed before designs existed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_card_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->json('layout');
            $table->json('settings');
            $table->boolean('is_default')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'name'], 'uq_report_card_template_name');
        });

        Schema::table('result_setups', function (Blueprint $table) {
            // Removing a design sends its results back to the school's default.
            $table->foreignId('report_card_template_id')->nullable()->after('report_title')
                ->constrained('report_card_templates')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('result_setups', function (Blueprint $table) {
            $table->dropConstrainedForeignId('report_card_template_id');
        });

        Schema::dropIfExists('report_card_templates');
    }
};
