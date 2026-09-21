<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every word the application says, and what the school would rather it said.
 *
 * The application's own strings all go through `__()` already - 4,500 of them,
 * from the sign-in page to the last column heading - so nothing in a Blade
 * file has to change for a school to reword them. `source` is the string as
 * the code wrote it, which is also the key; `value` is the school's wording,
 * and null means the code's own.
 *
 * `key_hash` exists because the key is a sentence: MySQL cannot make a TEXT
 * column unique, and an index on the first 191 characters would collide
 * between two long strings that begin alike.
 *
 * `seen_on` is where `content:scan` found it - "Fees · Collect fees" - so the
 * list can be read by screen rather than as four thousand loose sentences. It
 * is a note, not a scope: one string reworded is reworded everywhere it
 * appears, which is what keeps the application speaking with one voice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ui_texts', function (Blueprint $table) {
            $table->id();
            $table->char('key_hash', 40);
            $table->text('source');
            $table->text('value')->nullable();
            // Where the scanner last saw it, and roughly what it is - a
            // heading, a label, a button, a sentence.
            $table->json('seen_on')->nullable();
            $table->string('kind', 16)->default('text');
            // A string with :placeholders cannot be matched in the rendered
            // page, so it is edited from the list rather than in place.
            $table->boolean('has_placeholders')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('key_hash', 'uq_ui_texts_key');
            // "Everything the school has actually changed", the common read.
            $table->index('updated_at', 'idx_ui_texts_updated');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ui_texts');
    }
};
