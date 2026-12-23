<?php

use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\ReportLayoutService;
use App\Support\Access\RoleAbilities;
use App\Support\Context\SchoolContext;
use App\Support\Exams\LayoutPreviewData;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/*
| A layout - a built-in sample, or the school's own - filled with a made-up
| student (owner, 2026-09-30: "add a preview option with sample static
| data, if new layout add then also").
*/

afterEach(function () {
    File::deleteDirectory($this->diskRoot);
});

beforeEach(function () {
    $this->diskRoot = storage_path('framework/testing/disks/layout-preview-'.uniqid());
    Storage::set('local', Storage::build(['driver' => 'local', 'root' => $this->diskRoot]));

    $this->school = School::create(['name' => 'Preview Test School', 'board_code' => 'CBSE']);
    AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();
    app(RoleAbilities::class)->forget();

    $this->admin = User::factory()->create(['role_id' => Role::where('code', 'admin')->value('id')]);
    $this->actingAs($this->admin);

    $this->six = SchoolClass::create(['school_id' => $this->school->id, 'code' => 'VI', 'name' => 'Class VI', 'sequence' => 90]);
    $this->svc = app(ReportLayoutService::class);
});

it('previews every built-in sample filled with a made-up student', function () {
    $samples = $this->svc->samples();
    expect($samples)->not->toBeEmpty();

    foreach (array_keys($samples) as $key) {
        $this->get(route('exams.report.layouts.sample-preview', ['sample' => $key, 'pdf' => 1]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $html = $this->get(route('exams.report.layouts.sample-preview', $key).'?html=1')->assertOk()->getContent();
        expect($html)->toContain('Sample Student')->toContain('Rajesh Kumar Sharma');
    }

    $this->get(route('exams.report.layouts.sample-preview', 'no-such-sample'))->assertNotFound();
});

it('previews the school’s own layout as saved, before any class or marks', function () {
    $layout = $this->svc->create(['name' => 'Our card', 'paper' => 'A4', 'orientation' => 'portrait', 'class_ids' => []], $this->admin);
    $layout = $this->svc->addPage($layout, UploadedFile::fake()->image('page.png', 1240, 1754), $this->admin);
    $this->svc->saveFields($layout, [
        ['key' => 'student.name', 'page' => 0, 'x' => 20, 'y' => 40, 'w' => 80, 'h' => 7, 'size' => 11, 'align' => 'left', 'bold' => true, 'exam' => null, 'options' => []],
        ['key' => 'exam.marks', 'page' => 0, 'x' => 15, 'y' => 60, 'w' => 180, 'h' => 60, 'size' => 9, 'align' => 'center', 'bold' => false, 'exam' => 1,
            'options' => ['columns' => ['subject', 'parts', 'total', 'grade'], 'row_height' => 6, 'header' => true]],
        ['key' => 'result.percent', 'page' => 0, 'x' => 20, 'y' => 130, 'w' => 25, 'h' => 7, 'size' => 10, 'align' => 'left', 'bold' => false, 'exam' => null, 'options' => []],
    ], $this->admin);

    $this->get(route('exams.report.layouts.preview', [$layout->id, 'pdf' => 1]))->assertOk()->assertHeader('Content-Type', 'application/pdf');

    $html = $this->get(route('exams.report.layouts.preview', $layout->id).'?html=1')->assertOk()->getContent();
    // A layout with no classes is a middle-school card: Term I's parts and marked subjects.
    expect($html)->toContain('Sample Student')->toContain('Mathematics')->toContain('Term Exam (80)');
});

it('says a layout with no pages has nothing to preview, and needs exams.reports', function () {
    $layout = $this->svc->create(['name' => 'Empty', 'paper' => 'A4', 'orientation' => 'portrait', 'class_ids' => []], $this->admin);

    $this->get(route('exams.report.layouts.preview', $layout->id))->assertStatus(422)->assertSee('has no pages yet');

    $this->actingAs(User::factory()->create(['role_id' => Role::where('code', 'security')->value('id')]))
        ->get(route('exams.report.layouts.preview', $layout->id))->assertForbidden();
});

it('fills the kind of card the classes need', function () {
    expect(LayoutPreviewData::band(['NUR', 'LKG', 'UKG']))->toBe(LayoutPreviewData::PRE_PRIMARY)
        ->and(LayoutPreviewData::band(['IX', 'X', 'XI', 'XII']))->toBe(LayoutPreviewData::SENIOR)
        ->and(LayoutPreviewData::band(['I', 'V', 'VIII']))->toBe(LayoutPreviewData::PRIMARY)
        ->and(LayoutPreviewData::band([]))->toBe(LayoutPreviewData::PRIMARY);
});
