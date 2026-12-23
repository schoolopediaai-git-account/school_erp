<?php

use App\Models\AcademicSession;
use App\Models\Role;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Support\Access\Abilities;
use App\Support\Api\ApiExceptionRenderer;
use App\Support\Context\SchoolContext;
use App\Support\Lookups\LookupCatalogue;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/*
| The standards every /api/v1 endpoint keeps (M01-12): the prefix, the auth,
| the ability check, the envelope every failure comes back in, and the fact
| that none of it is written twice.
|
| These are the tests that break when somebody adds an endpoint the wrong way,
| which is the whole point of having them.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-09-09 10:00'));

    $this->school = School::create(['name' => 'Test School', 'board_code' => 'CBSE']);
    $this->session = AcademicSession::create([
        'school_id' => $this->school->id,
        'name' => '2026-27', 'starts_on' => '2026-04-01', 'ends_on' => '2027-03-31', 'is_current' => true,
    ]);

    app(SchoolContext::class)->forget();
    app(LookupCatalogue::class)->forget();

    $this->teacherRole = Role::firstOrCreate(['code' => 'teacher'], ['name' => 'Teacher']);
    $this->adminRole = Role::firstOrCreate(['code' => 'admin'], ['name' => 'Administrator']);
});

// ------------------------------------------------------------------ shape

it('lives under a version, so a released app never breaks', function () {
    // The unversioned address is nothing at all.
    $this->getJson('/api/students')->assertNotFound();
    $this->getJson('/api/v1/students')->assertUnauthorized();
});

it('answers in JSON even when the client forgot to ask', function () {
    // No Accept header at all - the first thing every curl does.
    $response = $this->get('/api/v1/students', ['Accept' => 'text/html']);

    $response->assertUnauthorized();
    expect($response->headers->get('content-type'))->toContain('application/json');
});

it('turns down anybody without a token', function () {
    $this->getJson('/api/v1/students')
        ->assertUnauthorized()
        ->assertJson(['code' => 'unauthenticated'])
        ->assertJsonStructure(['message', 'code']);
});

it('opens only the sign-in screen without a token, and puts nothing personal on it', function () {
    User::factory()->create(['role_id' => $this->adminRole->id, 'email' => 'office@school.test']);

    $response = $this->getJson('/api/v1/sign-in')->assertOk();

    // What the web's sign-in page already shows anybody: the school, the look
    // and the words. Never an account.
    expect(array_keys($response->json('data')))->toBe(['school', 'look', 'texts'])
        ->and($response->getContent())->not->toContain('office@school.test');
});

it('will not take a session cookie instead of a token', function () {
    // Signed in on the screens, which must buy nothing here (ADR-003).
    $this->actingAs(User::factory()->create(['role_id' => $this->adminRole->id]), 'web');

    $this->getJson('/api/v1/students')->assertUnauthorized();
});

// -------------------------------------------------------------- abilities

it('refuses a token that was not granted the ability, and names what it needs', function () {
    Sanctum::actingAs(User::factory()->create(['role_id' => $this->teacherRole->id]), ['students.view']);

    // A teacher's token carries students.view but never staff.view.
    $this->getJson('/api/v1/students')->assertOk();

    $this->getJson('/api/v1/staff')
        ->assertForbidden()
        // Not Sanctum's "Invalid ability provided", which reads as a malformed
        // request and names nothing the caller can fix.
        ->assertJson(['code' => 'missing_ability'])
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'staff.view'));
});

it('looks through the HTTP exception Laravel wraps an authorization failure in', function () {
    // The framework converts these before any render callback runs, so an
    // unwrapped renderer reports every one of them as a generic http_error.
    $response = ApiExceptionRenderer::render(
        new AccessDeniedHttpException(
            'Forbidden', new AuthorizationException('That is somebody else’s application.'),
        ),
        Request::create('/api/v1/leave/requests'),
    );

    expect($response->getStatusCode())->toBe(403)
        ->and($response->getData(true)['code'])->toBe('forbidden')
        ->and($response->getData(true)['message'])->toBe('That is somebody else’s application.');
});

it('gives each role the abilities the sidebar uses, and an account with no role nothing', function () {
    $teacher = User::factory()->create(['role_id' => $this->teacherRole->id]);
    $nobody = User::factory()->create(['role_id' => null]);

    expect(Abilities::for($teacher))->toContain('attendance.mark')
        ->and(Abilities::for($teacher))->not->toContain('settings.roles')
        ->and(Abilities::for($nobody))->toBe([]);
});

// ---------------------------------------------------------- the envelope

it('says the same thing in the same shape for every kind of failure', function () {
    Sanctum::actingAs(User::factory()->create(['role_id' => $this->adminRole->id]), ['*']);

    // Not there.
    $this->getJson('/api/v1/students/9999')
        ->assertNotFound()
        ->assertJson(['code' => 'not_found'])
        ->assertJsonStructure(['message', 'code']);

    // Wrong method. (Not /students: a phone admits a child there.)
    $this->postJson('/api/v1/staff')
        ->assertStatus(405)
        ->assertJson(['code' => 'method_not_allowed']);

    // Badly formed body: the fields come back in Laravel's own shape, so a
    // client has one parser for validation and for a refused rule.
    $this->postJson('/api/v1/attendance/section', ['class' => 'NOPE'])
        ->assertStatus(422)
        ->assertJson(['code' => 'validation_failed'])
        ->assertJsonStructure(['message', 'code', 'errors' => ['class', 'date']]);
});

it('reports a rule of the school as 422 with the sentence a person reads', function () {
    Sanctum::actingAs(User::factory()->create(['role_id' => $this->adminRole->id]), ['*']);

    // No timetable has ever been published here.
    $this->getJson('/api/v1/timetable/section?class=VI')
        ->assertStatus(422)
        ->assertJson([
            'code' => 'domain_refusal',
            'message' => 'No timetable has been published yet.',
        ]);
});

it('classifies a plain exception as a server error and says nothing else', function () {
    config(['app.debug' => false]);

    $response = ApiExceptionRenderer::render(
        new Exception('password is hunter2'),
        Request::create('/api/v1/students'),
    );

    expect($response->getStatusCode())->toBe(500)
        ->and($response->getData(true))->toBe([
            'message' => 'Something went wrong at our end.',
            'code' => 'server_error',
        ]);
});

it("leaves the screens' own error pages alone", function () {
    // Not an API request: the renderer must not answer for it at all, or a
    // 404 on a Livewire page would start returning JSON.
    expect(ApiExceptionRenderer::render(
        new Exception('anything'),
        Request::create('/students'),
    ))->toBeNull();
});

// ------------------------------------------------------------ pagination

it('pages a list and never returns the whole school at once', function () {
    Sanctum::actingAs(User::factory()->create(['role_id' => $this->adminRole->id]), ['*']);

    Student::factory()->count(12)->create(['school_id' => $this->school->id]);

    $this->getJson('/api/v1/students?per_page=5')
        ->assertOk()
        ->assertJsonCount(5, 'data')
        ->assertJsonPath('meta.per_page', 5)
        ->assertJsonPath('meta.total', 12)
        ->assertJsonStructure(['data', 'links', 'meta']);

    // A client asking for everything is held to the cap.
    $this->getJson('/api/v1/students?per_page=5000')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 100);
});

it('never sends an Aadhaar number, only its last four digits', function () {
    Sanctum::actingAs(User::factory()->create(['role_id' => $this->adminRole->id]), ['*']);

    $student = Student::factory()->create(['school_id' => $this->school->id, 'aadhaar' => '123412341234']);

    $response = $this->getJson("/api/v1/students/{$student->id}")->assertOk();

    expect($response->getContent())->not->toContain('123412341234');
    $response->assertJsonPath('data.aadhaar_masked', 'XXXX XXXX 1234');
});
