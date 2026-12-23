<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Report layouts (owner, 2026-09-30): the school uploads its report card as it
 * is printed - a picture or a PDF, a page or two - and places each value on it
 * by dragging (name, roll no, the marks table, total, rank...). A layout is
 * for a range of classes; the report card of a class prints from its layout.
 * These replace the fixed I-VIII / IX-XII cards.
 *
 *   - report_layouts.pages: [{path, width_px, height_px}] - the uploaded
 *     pages as PNG on the private disk, in order;
 *   - report_layouts.fields: [{id, key, page, x, y, w, h, size, align, bold,
 *     exam, options}] - where each value prints, in mm from the page's top
 *     left (App\Support\Exams\LayoutFields is the catalogue of keys);
 *   - report_layout_classes: the classes a layout prints - a class in at most
 *     one layout (ReportLayoutService keeps it so).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('report_layouts')) {
            Schema::create('report_layouts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->string('name', 80);
                // A4 | A3 | LETTER, portrait | landscape: the paper it prints on.
                $table->string('paper', 10)->default('A4');
                $table->string('orientation', 10)->default('portrait');
                $table->json('pages');
                $table->json('fields');
                // Print the uploaded picture under the values (plain paper), or
                // values only (the school's printed stationery).
                $table->boolean('print_background')->default(false);
                // The built-in sample it was started from, if any.
                $table->string('sample_key', 40)->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('report_layout_classes')) {
            Schema::create('report_layout_classes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('school_id')->constrained()->cascadeOnDelete();
                $table->foreignId('report_layout_id')->constrained()->cascadeOnDelete();
                $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['school_id', 'school_class_id'], 'uq_report_layout_class');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('report_layout_classes');
        Schema::dropIfExists('report_layouts');
    }
};
