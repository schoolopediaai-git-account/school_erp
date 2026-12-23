<?php

use App\Models\SmartClass\Chapter;
use App\Models\SmartClass\Document;
use App\Models\SmartClass\ElibraryClass;
use App\Models\SmartClass\Subject;
use App\Models\SmartClass\Topic;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Dusk\Browser;

/*
| Manage E-library and E-library settings on a real browser
| (smart-class-elibrary-plan.md 3.3, 9.2, 9.4; E15.1; ADR-018): the explorer
| with a topic open, the tree (a click opens a folder; the Folders drawer
| below 1024 px), the upload drawer, the class drawer from a row's menu, the
| general subjects tab and the settings page at 360 / 768 / 1280, with no
| sideways scroll.
|
| It writes one E-library class, a class subject and a general subject, their
| chapters, topics and PDFs to the dev smart class database, and removes
| exactly those rows and files afterwards.
*/

it('shows Manage E-library and its settings at every width', function () {
    // DUSK_BASE: another local server on the dusk database, when :8001 runs a database where user 1 lacks the ticks.
    $base = env('DUSK_BASE', 'http://localhost:8001');
    $me = User::query()->findOrFail(1);

    if (! $me->can('elibrary.manage') || ! $me->can('elibrary.general') || ! $me->can('smartclass.subjects')) {
        $this->markTestSkipped('User 1 cannot manage the E-library on the dev database (Smart class needs the licence module and the ticks).');
    }

    $stamp = now()->format('His');
    $paths = [];
    $pdf = function (string $title, array $attributes) use (&$paths, $me) {
        $path = 'smartclass/elibrary/dusk/'.md5($title.microtime()).'.pdf';
        Storage::disk('local')->put($path, "%PDF-1.4\n1 0 obj << /Type /Page >> endobj\n%%EOF\n");
        $paths[] = $path;

        return Document::query()->create([
            'title' => $title, 'file_path' => $path, 'file_size' => 2_400_000, 'page_count' => 14,
            'sha256' => hash('sha256', $path), 'original_name' => $title.'.pdf', 'uploaded_by' => $me->id,
            ...$attributes,
        ]);
    };

    $class = ElibraryClass::query()->create(['name' => 'Dusk Class V '.$stamp, 'sort_order' => 999, 'is_active' => true]);
    $maths = Subject::query()->create(['sc_class_id' => $class->id, 'name' => 'Dusk Mathematics with a long name '.$stamp, 'is_active' => true]);
    Subject::query()->create(['sc_class_id' => $class->id, 'name' => 'Dusk English '.$stamp, 'is_active' => false, 'sort_order' => 2]);
    $novel = Subject::query()->create(['sc_class_id' => null, 'name' => 'Dusk Novel '.$stamp, 'is_active' => true]);

    try {
        $chapter = Chapter::query()->create(['subject_id' => $maths->id, 'number' => '3', 'name' => 'Fractions', 'sort_order' => 1, 'is_active' => true]);
        Chapter::query()->create(['subject_id' => $maths->id, 'number' => '4', 'name' => 'Decimals and their place values on the number line', 'sort_order' => 2, 'is_active' => true]);
        $adding = Topic::query()->create(['chapter_id' => $chapter->id, 'name' => 'Adding fractions with the same denominator', 'sort_order' => 1, 'is_active' => true]);
        Topic::query()->create(['chapter_id' => $chapter->id, 'name' => 'Subtracting fractions', 'sort_order' => 2, 'is_active' => true]);
        $part = Chapter::query()->create(['subject_id' => $novel->id, 'name' => 'Part one', 'sort_order' => 1, 'is_active' => true]);

        $where = ['subject_id' => $maths->id, 'chapter_id' => $chapter->id];
        $pdf('Fractions - full chapter notes', $where + ['sort_order' => 1]);
        $pdf('Adding fractions part 1', $where + ['topic_id' => $adding->id, 'sort_order' => 1]);
        $pdf('Adding fractions worksheet with answers for practice at home', $where + ['topic_id' => $adding->id, 'sort_order' => 2, 'is_active' => false, 'for_parents' => false]);
        $pdf('Malgudi Days', ['subject_id' => $novel->id, 'author' => 'R. K. Narayan', 'language' => 'English', 'sort_order' => 1]);
        $pdf('Panchatantra stories', ['subject_id' => $novel->id, 'chapter_id' => $part->id, 'language' => 'Hindi', 'sort_order' => 1]);

        $classUrl = $base.'/smart-class/elibrary/manage?'.http_build_query(['class' => $class->id, 'subject' => $maths->id, 'chapter' => $chapter->id, 'topic' => $adding->id]);
        $generalUrl = $base.'/smart-class/elibrary/manage?'.http_build_query(['tab' => 'general', 'subject' => $novel->id]);
        $noScroll = 'return document.documentElement.scrollWidth <= document.documentElement.clientWidth';

        // A real PDF to pick in the upload box (removed with the rest afterwards).
        $upload = storage_path('framework/testing/Dusk upload '.$stamp.'.pdf');
        @mkdir(dirname($upload), 0777, true);
        file_put_contents($upload, '%PDF-1.4
1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj
2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj
3 0 obj << /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >> endobj
trailer << /Root 1 0 R >>
%%EOF
');

        $this->browse(function (Browser $browser) use ($base, $classUrl, $generalUrl, $class, $chapter, $noScroll, $upload, $stamp) {
            $browser->visit($base.'/_dusk/login/1/web');

            foreach ([360 => 800, 768 => 1024, 1280 => 900] as $width => $height) {
                $wide = $width >= 1024;

                $browser->resize($width, $height)
                    ->visit($classUrl)
                    ->waitForText('Adding fractions part 1')
                    ->screenshot("elibrary-manage-topic-{$width}");
                expect($browser->script($noScroll)[0])->toBeTrue("class tab scrolls sideways at {$width}");

                // The tree: a click on the chapter opens it (its topics, then its whole-chapter PDFs).
                if ($wide) {
                    $browser->click('[role=tree] [data-key="h'.$chapter->id.'"]');
                } else {
                    $browser->click('@open-folders')->waitFor('[role=dialog] [role=tree]')->pause(400)
                        ->screenshot("elibrary-manage-folders-{$width}")
                        ->click('[role=dialog] [role=tree] [data-key="h'.$chapter->id.'"]');
                }
                $browser->waitForText('Fractions - full chapter notes')->assertSee('Subtracting fractions')
                    ->screenshot("elibrary-manage-chapter-{$width}");

                $browser->click($wide ? '@upload-pdf' : '@upload-pdf-phone')
                    ->waitForText('Choose PDF files')
                    ->pause(400)
                    ->screenshot("elibrary-manage-upload-{$width}");

                if ($width === 1280) {
                    // Picked = uploaded: the progress cover, then back to the list with the toast.
                    $browser->attach('@pdf-files', $upload)
                        ->waitFor('@upload-ready', 20)
                        ->screenshot("elibrary-manage-upload-ready-{$width}")
                        ->press('Upload')
                        ->waitForText('1 PDF uploaded.', 20)
                        ->waitForText('Dusk upload '.$stamp)
                        ->assertMissing('@upload-box')
                        ->screenshot("elibrary-manage-uploaded-{$width}");

                    $browser->click('@upload-settings')
                        ->waitForText('For every new PDF you upload')
                        ->pause(400)
                        ->screenshot("elibrary-manage-upload-settings-{$width}")
                        ->keys('', '{escape}')
                        ->pause(400);
                } else {
                    $browser->press('Cancel')->pause(400);
                }

                // A class's ⋯ menu -> Edit.
                $browser->click('@go-up')->pause(300)->click('@go-up')->pause(300)->click('@go-up')
                    ->waitFor('@menu-c'.$class->id)
                    ->click('@menu-c'.$class->id.' button')
                    ->pause(200)
                    ->screenshot("elibrary-manage-row-menu-{$width}")
                    ->click('@edit-c'.$class->id)
                    ->waitForText('E-library class')
                    ->pause(400)
                    ->screenshot("elibrary-manage-class-drawer-{$width}")
                    ->keys('', '{escape}')
                    ->pause(400);

                $browser->visit($generalUrl)
                    ->waitForText('Malgudi Days')
                    ->assertSee('Part one')
                    ->screenshot("elibrary-manage-general-{$width}");
                expect($browser->script($noScroll)[0])->toBeTrue("general tab scrolls sideways at {$width}");

                $browser->visit($base.'/settings/elibrary')
                    ->waitForText('Biggest PDF (MB)')
                    ->screenshot("elibrary-settings-{$width}");
                expect($browser->script($noScroll)[0])->toBeTrue("settings scroll sideways at {$width}");
            }
        });
    } finally {
        $sc = DB::connection('smartclass');
        $subjectIds = $sc->table('sc_subjects')->where('sc_class_id', $class->id)->orWhere('id', $novel->id)->pluck('id')->all();
        $chapterIds = $sc->table('sc_chapters')->whereIn('subject_id', $subjectIds)->pluck('id')->all();
        // The PDF uploaded through the box too.
        $paths = [...$paths, ...$sc->table('sc_documents')->whereIn('subject_id', $subjectIds)->pluck('file_path')->all()];
        @unlink(storage_path('framework/testing/Dusk upload '.$stamp.'.pdf'));
        $sc->table('sc_documents')->whereIn('subject_id', $subjectIds)->delete();
        $sc->table('sc_topics')->whereIn('chapter_id', $chapterIds)->delete();
        $sc->table('sc_chapters')->whereIn('id', $chapterIds)->delete();
        $sc->table('sc_subjects')->whereIn('id', $subjectIds)->delete();
        $sc->table('sc_classes')->where('id', $class->id)->delete();
        Storage::disk('local')->delete($paths);
    }
});
