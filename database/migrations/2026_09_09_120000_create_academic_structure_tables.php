<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Class and section masters, the class-section assignment, per-user session
 * selection, and the school profile.
 *
 * Enrollment stops carrying class_code/section strings and points at the
 * masters instead. A master that nothing references is decoration: rename a
 * class and every historical enrolment would still say the old string.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_classes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('code', 10);
            $table->string('name', 60);
            // Classes are ordered by teaching progression, not alphabetically -
            // "X" sorts before "II" in every other ordering.
            $table->unsignedSmallInteger('sequence')->default(0);
            $table->string('stream_code', 10)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['school_id', 'code'], 'uq_school_classes_school_code');
            $table->index(['school_id', 'sequence'], 'idx_school_classes_sequence');
        });

        Schema::create('sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->string('name', 10);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['school_id', 'name'], 'uq_sections_school_name');
        });

        // Which sections a class actually runs, and how many seats each holds.
        Schema::create('school_class_section', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('section_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('capacity')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['school_class_id', 'section_id'], 'uq_class_section');
        });

        Schema::table('academic_sessions', function (Blueprint $table) {
            $table->string('code', 20)->nullable()->after('name');
            $table->text('note')->nullable()->after('is_locked');
        });

        Schema::table('users', function (Blueprint $table) {
            // The session this user is working in. Null means "follow the
            // school default", so a new user needs no setup and switching
            // affects nobody else.
            $table->foreignId('academic_session_id')->nullable()->after('email_verified_at')
                ->constrained()->nullOnDelete();
        });

        Schema::table('schools', function (Blueprint $table) {
            $table->string('code', 30)->nullable()->after('name');
            $table->string('principal_name', 120)->nullable()->after('address');
            $table->string('website')->nullable()->after('principal_name');
            $table->string('city', 80)->nullable()->after('website');
            $table->string('district', 80)->nullable()->after('city');
            $table->string('state', 80)->nullable()->after('district');
            $table->string('pin', 6)->nullable()->after('state');
            $table->unsignedSmallInteger('established_year')->nullable()->after('pin');
            // Logo goes through UploadHandler like every other file: private
            // disk, WebP, reached only through the app.
            $table->string('logo_disk', 30)->nullable()->after('established_year');
            $table->string('logo_path', 255)->nullable()->after('logo_disk');
        });

        Schema::table('enrollments', function (Blueprint $table) {
            $table->foreignId('school_class_id')->nullable()->after('student_id')->constrained()->nullOnDelete();
            $table->foreignId('section_id')->nullable()->after('school_class_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('enrollments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('school_class_id');
            $table->dropConstrainedForeignId('section_id');
        });

        Schema::table('schools', function (Blueprint $table) {
            $table->dropColumn([
                'code', 'principal_name', 'website', 'city', 'district', 'state',
                'pin', 'established_year', 'logo_disk', 'logo_path',
            ]);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('academic_session_id');
        });

        Schema::table('academic_sessions', function (Blueprint $table) {
            $table->dropColumn(['code', 'note']);
        });

        Schema::dropIfExists('school_class_section');
        Schema::dropIfExists('sections');
        Schema::dropIfExists('school_classes');
    }
};
