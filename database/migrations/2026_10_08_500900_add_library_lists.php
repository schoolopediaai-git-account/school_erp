<?php

use App\Support\Lookups\LookupBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A library book's category and language (LIBRARY_PLAN.md §4.1): two lists
 * the school manages on Settings -> Lists -> Library, picked on the book
 * form and matched by name on the Excel import. Starting values only - a
 * school renames, adds and switches off as it likes (ADR-017).
 *
 * insertOrIgnore on the list's unique key, so running it again adds nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        LookupBackfill::seed('library_category', [
            ['STORY', 'Story'],
            ['NOVEL', 'Novel'],
            ['POETRY', 'Poetry'],
            ['SCIENCE', 'Science'],
            ['MATHS', 'Mathematics'],
            ['HISTORY', 'History'],
            ['GEOGRAPHY', 'Geography'],
            ['GK', 'General knowledge'],
            ['BIOGRAPHY', 'Biography'],
            ['REFERENCE', 'Reference'],
            ['DICTIONARY', 'Dictionary'],
            ['TEXTBOOK', 'Textbook'],
            ['COMICS', 'Comics'],
            ['MAGAZINE', 'Magazine'],
            ['RELIGION', 'Religion and moral'],
            ['ART', 'Art and craft'],
            ['COMPUTER', 'Computer'],
            ['COMPETITIVE', 'Competitive exams'],
            ['OTHER', 'Other'],
        ]);

        LookupBackfill::seed('library_language', [
            ['ENGLISH', 'English'],
            ['HINDI', 'Hindi'],
            ['BENGALI', 'Bengali'],
            ['SANSKRIT', 'Sanskrit'],
            ['URDU', 'Urdu'],
            ['ODIA', 'Odia'],
            ['ASSAMESE', 'Assamese'],
            ['NEPALI', 'Nepali'],
            ['MARATHI', 'Marathi'],
            ['GUJARATI', 'Gujarati'],
            ['PUNJABI', 'Punjabi'],
            ['TAMIL', 'Tamil'],
            ['TELUGU', 'Telugu'],
            ['KANNADA', 'Kannada'],
            ['MALAYALAM', 'Malayalam'],
            ['FRENCH', 'French'],
            ['GERMAN', 'German'],
            ['OTHER', 'Other'],
        ]);
    }

    public function down(): void
    {
        DB::table('lookups')->where('school_id', 0)->whereIn('type', ['library_category', 'library_language'])->delete();
    }
};
