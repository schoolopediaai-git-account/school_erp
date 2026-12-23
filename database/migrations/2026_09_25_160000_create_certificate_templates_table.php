<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The school's own wording for the certificates it writes itself (M14-04):
 * one row per school and kind - CHARACTER now, BONAFIDE when it is built.
 *
 * `design` is the whole template as JSON (title, body with {tokens}, closing,
 * place, signatories with their scanned signatures, photo, letterhead, border,
 * font size), kept to what the renderer knows by
 * App\Support\Printing\CharacterCertificateLayout::normalise on the way in and
 * out. An issued certificate never reads this again: it keeps its own
 * snapshot.
 *
 * Guarded so a run that stopped half way can be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('certificate_templates')) {
            return;
        }

        Schema::create('certificate_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->json('design');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'kind'], 'uq_certificate_template');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('certificate_templates');
    }
};
